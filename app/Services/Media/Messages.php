<?php

namespace App\Services\Media;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Media\Message;
use App\Models\Media\MessageSend;
use App\Models\Member;
use App\Models\User;
use App\Notifications\MessageMail;
use App\Services\Mail\Bounces;
use App\Services\Mail\MailProblems;
use App\Services\Sales\CommercialTasks;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Sending greetings, newsletters and promotions: a message is put on its list once
 * (everyone gets it once, never twice), then mailed in small batches. A
 * scheduled message goes out once at its time; nothing is ever sent again
 * by itself.
 */
class Messages
{
    public const BATCH = 25;

    /** A mail the mail server refused for a passing reason (busy, no connection) is tried this many times. */
    public const TRIES = 3;

    /** Tests: deliver a mail with this instead of the mail service. */
    public static ?Closure $deliverUsing = null;

    /** Attach the PDF when it is small enough for Microsoft 365, else a link. */
    public const ATTACH_MAX = 3 * 1024 * 1024;

    /** Translate the English subject and text into nl, fr, es (keeps what was typed by hand when nothing changed). */
    public static function translate(Message $m, bool $force = false): bool
    {
        if (! $force && ! $m->translationsOutdated()) {
            return true;
        }
        $out = app(Translator::class)->translate(['subject' => $m->subject['en'] ?? '', 'body' => $m->body['en'] ?? '']);
        if ($out === null) {
            return false;
        }
        $subject = ['en' => $m->subject['en'] ?? ''];
        $body = ['en' => $m->body['en'] ?? ''];
        foreach (['nl', 'fr', 'es'] as $l) {
            $subject[$l] = $out[$l]['subject'] ?? '';
            $body[$l] = $out[$l]['body'] ?? '';
        }
        $m->update(['subject' => $subject, 'body' => $body, 'source_hash' => $m->sourceHash()]);

        return true;
    }

    /**
     * Who gets it: a newsletter goes to people who said yes to the newsletter;
     * a promotion to every contact and member with an email who did not unsubscribe.
     *
     * @return array<string, array{email: string, contact_id: ?int, member_id: ?int, locale: string}>
     */
    public static function recipients(Message $m): array
    {
        if ($m->kind === 'invitation') {
            return self::invitees();
        }
        if ($m->kind === 'greeting') {
            return self::everyone();
        }
        $list = [];
        $contacts = Contact::with('companies:id,language')->whereNotNull('email')->notOnlyAtClosed()
            ->when($m->kind === 'newsletter', fn ($q) => $q->where('newsletter', true), fn ($q) => $q->where('promo_opt_out', false))->get();
        foreach ($contacts as $c) {
            $email = mb_strtolower(trim($c->email));
            $list[$email] ??= ['email' => $email, 'contact_id' => $c->id, 'member_id' => null, 'locale' => self::locale($c->language ?: $c->companies->first()?->language)];
        }
        $members = Member::whereNotNull('email')->where('status', Member::ACTIVE)
            ->when($m->kind === 'newsletter', fn ($q) => $q->where('newsletter', true), fn ($q) => $q->where('promo_opt_out', false))->get();
        foreach ($members as $mb) {
            $email = mb_strtolower(trim($mb->email));
            $list[$email] ??= ['email' => $email, 'contact_id' => null, 'member_id' => $mb->id, 'locale' => self::locale($mb->locale)];
        }

        return array_diff_key($list, Bounces::blocked());
    }

    /**
     * Greetings go to every email address we have: contacts, the general address of companies, Afrit 6 members and
     * website accounts. Left out: an address that unsubscribed from promotions anywhere, addresses blocked after a
     * bounce and what is not a valid email address. Each address once (a person before a company's general address).
     *
     * @return array<string, array{email: string, contact_id: ?int, member_id: ?int, company_id: ?int, customer_account_id: ?int, locale: string}>
     */
    public static function everyone(): array
    {
        $list = [];
        $out = [];
        $put = function (?string $email, array $who, ?string $locale, bool $optOut) use (&$list, &$out) {
            $email = mb_strtolower(trim((string) $email));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            if ($optOut) {
                $out[$email] = true;

                return;
            }
            $list[$email] ??= ['email' => $email, 'contact_id' => null, 'member_id' => null, 'company_id' => null, 'customer_account_id' => null]
                + ['locale' => self::locale($locale)];
            foreach ($who as $k => $v) {
                $list[$email][$k] ??= $v;
            }
        };
        foreach (Contact::with('companies:id,language')->whereNotNull('email')->where('email', '!=', '')->notOnlyAtClosed()->orderBy('id')->get() as $c) {
            $put($c->email, ['contact_id' => $c->id], $c->language ?: $c->companies->first()?->language, (bool) $c->promo_opt_out);
        }
        foreach (Member::whereNotNull('email')->where('status', Member::ACTIVE)->orderBy('id')->get() as $mb) {
            $put($mb->email, ['member_id' => $mb->id], $mb->locale, (bool) $mb->promo_opt_out);
        }
        foreach (DB::table('customer_accounts')->whereNotNull('email')->orderBy('id')->get(['id', 'email', 'locale', 'promo_opt_out']) as $a) {
            $put($a->email, ['customer_account_id' => $a->id], $a->locale, (bool) $a->promo_opt_out);
        }
        foreach (\App\Models\Company::active()->whereNotNull('email')->where('email', '!=', '')->orderBy('id')->get(['id', 'email', 'language', 'promo_opt_out']) as $co) {
            $put($co->email, ['company_id' => $co->id], $co->language, (bool) $co->promo_opt_out);
        }

        return array_diff_key($list, $out, Bounces::blocked());
    }

    /** Countries first in the plan (in this order); the others follow by size, people without a country last. */
    public const FIRST_COUNTRIES = ['BE', 'NL', 'LU', 'FR', 'GB', 'DE'];

    /** Invitation hours (Brussels): mails go out on weekdays between these hours only. */
    public const HOURS = [9, 16];

    /**
     * Invitation to register on the website: contacts of customer companies with a VAT number (checked with VIES or
     * not), with an email address, except who unsubscribed from promotions, who already has a website account and
     * addresses blocked after a bounce. Country = the customer company's country.
     *
     * @return array<string, array{email: string, contact_id: int, member_id: null, locale: string, country: ?string}>
     */
    public static function invitees(): array
    {
        $registered = array_flip(DB::table('customer_accounts')->pluck('email')->map(fn ($e) => mb_strtolower(trim((string) $e)))->all());
        $blocked = Bounces::blocked();
        $list = [];
        $customer = fn ($q) => $q->where('is_customer', true)->whereNull('archived_at')->whereNotNull('vat_number')->where('vat_number', '!=', '');
        $contacts = Contact::with(['companies' => fn ($q) => $customer($q)->select('companies.id', 'country', 'language')])
            ->whereNotNull('email')->where('email', '!=', '')->where('promo_opt_out', false)
            ->whereHas('companies', $customer)->orderBy('id')->get();
        foreach ($contacts as $c) {
            $email = mb_strtolower(trim($c->email));
            if (isset($registered[$email]) || isset($blocked[$email]) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $co = $c->companies->first();
            $country = strtoupper(trim((string) $co?->country));
            $list[$email] ??= ['email' => $email, 'contact_id' => $c->id, 'member_id' => null, 'locale' => self::locale($c->language ?: $co?->language),
                'country' => preg_match('/^[A-Z]{2}$/', $country) ? ($country === 'UK' ? 'GB' : $country) : null];
        }

        return $list;
    }

    /**
     * The sending plan: country by country in the plan's order, each country starting on a new day, at most
     * $perDay people a day, weekdays only.
     *
     * @param  array<int, array{country: ?string}>  $people
     * @return array{days: array<int, array{date: string, country: string, n: int}>, countries: array<string, array{n: int, from: string, until: string}>, rows: array<int, string>}
     */
    public static function plan(array $people, Carbon $start, int $perDay, array $first = self::FIRST_COUNTRIES): array
    {
        $byCountry = collect($people)->groupBy(fn ($p) => $p['country'] ?? '')->map->values();
        $order = collect($first)->filter(fn ($c) => $byCountry->has($c))
            ->merge($byCountry->keys()->reject(fn ($c) => $c === '' || in_array($c, $first, true))->sortByDesc(fn ($c) => $byCountry[$c]->count())->values())
            ->when($byCountry->has(''), fn ($o) => $o->push(''))->values();
        $day = $start->copy()->startOfDay();
        $next = function (Carbon $d): Carbon {
            while ($d->isWeekend()) {
                $d->addDay();
            }

            return $d;
        };
        $day = $next($day);
        $days = $countries = $rows = [];
        $i = 0;
        foreach ($order as $country) {
            $people = $byCountry[$country];
            foreach ($people->chunk(max(1, $perDay)) as $k => $chunk) {
                if ($i > 0) {
                    $day = $next($day->copy()->addDay());
                }
                $i++;
                $days[] = ['date' => $day->toDateString(), 'country' => $country, 'n' => $chunk->count()];
                foreach ($chunk as $p) {
                    $rows[$p['email'] ?? count($rows)] = $day->toDateString();
                }
                $countries[$country]['n'] = ($countries[$country]['n'] ?? 0) + $chunk->count();
                $countries[$country]['from'] ??= $day->toDateString();
                $countries[$country]['until'] = $day->toDateString();
            }
        }

        return ['days' => $days, 'countries' => $countries, 'rows' => $rows];
    }

    /** Whether invitations may go out now (weekdays, office hours in Brussels). */
    public static function invitationHours(?Carbon $now = null): bool
    {
        $now = ($now ?? now())->copy()->timezone('Europe/Brussels');

        return ! $now->isWeekend() && $now->hour >= self::HOURS[0] && $now->hour < self::HOURS[1];
    }

    public static function locale(?string $l): string
    {
        return in_array($l, Message::LOCALES, true) ? $l : 'en';
    }

    /** "Send now": put everyone on the list and start mailing. */
    public static function start(Message $m, User $by, bool $sendFirstBatch = true): int
    {
        abort_unless(in_array($m->kind, Message::MAILED, true) && in_array($m->status, ['draft', 'scheduled'], true), 409);
        $people = self::recipients($m);
        if ($m->kind === 'invitation') {
            $plan = $m->plan ?? [];
            $dates = self::plan($people, Carbon::parse($plan['start'] ?? now()->toDateString(), 'Europe/Brussels'), (int) ($plan['per_day'] ?? 200), $plan['countries'] ?? self::FIRST_COUNTRIES)['rows'];
            foreach ($people as $email => $r) {
                $people[$email]['planned_on'] = $dates[$email] ?? null;
            }
        }
        foreach ($people as $r) {
            MessageSend::firstOrCreate(['message_id' => $m->id, 'email' => $r['email']], $r + ['status' => 'queued']);
        }
        $m->update(['status' => 'sending', 'sent_by_id' => $by->id, 'send_at' => $m->send_at ?? now()]);
        AuditLog::record('messages.send_started', $m, ['kind' => $m->kind, 'people' => $m->sends()->count()], $by);
        if ($sendFirstBatch) {
            self::work(self::BATCH);
        }

        return $m->sends()->count();
    }

    /** Scheduled messages whose time has come start; then a batch of mails goes out. */
    public static function work(int $limit = self::BATCH): int
    {
        foreach (Message::where('status', 'scheduled')->where('send_at', '<=', now())->get() as $due) {
            self::start($due, $due->sentBy ?? $due->createdBy ?? User::orderBy('id')->firstOrFail(), false);
        }
        $done = $blocked = 0;
        $stop = false;
        foreach (Message::where('status', 'sending')->get() as $m) {
            $invite = $m->kind === 'invitation';
            if ($invite && ! self::invitationHours()) {
                continue;
            }
            $registered = $invite ? DB::table('customer_accounts')->pluck('email')->map(fn ($e) => mb_strtolower(trim((string) $e)))->flip() : collect();
            $due = $m->sends()->where('status', 'queued')
                ->when($invite, fn ($q) => $q->where(fn ($w) => $w->whereNull('planned_on')->orWhereDate('planned_on', '<=', now()->timezone('Europe/Brussels')->toDateString())))
                ->orderBy('planned_on')->orderBy('id')->limit(max(0, $limit - $done))->get();
            foreach ($due as $s) {
                if ($invite && $registered->has($s->email)) {
                    $s->update(['status' => 'skipped']); // registered on the website in the meantime

                    continue;
                }
                if (Bounces::isBlocked($s->email)) {
                    $s->update(['status' => 'blocked']); // bounced before: no more mails

                    continue;
                }
                $error = self::deliver($m, $s);
                $done++;
                if ($error === null) {
                    $s->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);

                    continue;
                }
                $tries = $s->attempts + 1;
                if (MailProblems::permanent($error)) {
                    // The address itself was refused: block it, the account owner gets a mail with what to check.
                    $blocked += Bounces::block($s->email, $error, $m->text('subject', 'en'), null, 'invalid') ? 1 : 0;
                    $s->update(['status' => 'failed', 'error' => $error, 'attempts' => $tries, 'sent_at' => now()]);

                    continue;
                }
                // A passing problem of the mail service: this mail is tried again later; the round stops here.
                $s->update(['status' => $tries >= self::TRIES ? 'failed' : 'queued', 'error' => $error, 'attempts' => $tries]);
                $stop = true;
                break;
            }
            if (! $m->sends()->where('status', 'queued')->exists()) {
                $m->update(['status' => 'sent', 'sent_at' => now(), 'sent_count' => $m->sends()->where('status', 'sent')->count()]);
                AuditLog::record('messages.sent', $m, ['people' => $m->sent_count], $m->sentBy);
            }
            if ($done >= $limit || $stop) {
                break;
            }
        }
        if ($blocked) {
            CommercialTasks::refresh();
            MailProblems::notify();
        }

        return $done;
    }

    /** Send one mail of a mailing. Null when it left, else what the mail service answered. */
    private static function deliver(Message $m, MessageSend $s): ?string
    {
        try {
            $mail = self::mail($m, $s->locale, $s, ['name' => $s->firstName()]);
            self::$deliverUsing ? (self::$deliverUsing)($s, $mail) : Notification::route('mail', $s->email)->notify($mail);

            return null;
        } catch (Throwable $e) {
            Log::warning('Mailing: a mail could not be sent', ['message' => $m->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return mb_substr(trim($e->getMessage()) ?: class_basename($e), 0, 300);
        }
    }

    /**
     * Fill {name} (any capitals) in a subject or text. Without a first name it
     * disappears neatly: "Hi {name}," becomes "Hi,".
     */
    public static function fill(string $text, array $vars): string
    {
        $out = preg_replace_callback('/\s*\{\s*(\w+)\s*\}/u', function ($m) use ($vars) {
            $v = trim((string) ($vars[strtolower($m[1])] ?? ''));

            return $v === '' ? '' : (preg_match('/^\s/', $m[0]) ? ' ' : '').$v;
        }, $text);
        // Tidy what an empty name leaves behind: "birthday,!" → "birthday!", ", our deals" → "our deals".
        $out = preg_replace('/,\s*([!?.])/u', '$1', $out);
        $out = preg_replace_callback('/^\s*,\s*(.)/mu', fn ($m) => mb_strtoupper($m[1]), $out);

        return trim($out);
    }

    public static function mail(Message $m, string $locale, ?MessageSend $s = null, array $vars = []): MessageMail
    {
        $repl = fn (string $t) => self::fill($t, $vars);
        $files = [];
        $pdfLink = null;
        if ($m->pdf_path && Storage::disk('local')->exists($m->pdf_path)) {
            if (Storage::disk('local')->size($m->pdf_path) <= self::ATTACH_MAX) {
                $files[] = ['path' => Storage::disk('local')->path($m->pdf_path), 'name' => $m->pdf_name ?: 'CLUK.pdf'];
            }
            $pdfLink = [__('messages.read_pdf', [], $locale), URL::signedRoute('messages.public.pdf', $m)];
        }
        $unsub = $s && in_array($m->kind, Message::MAILED, true)
            ? URL::signedRoute('messages.unsubscribe', ['list' => $m->kind === 'newsletter' ? 'newsletter' : 'promo', 'send' => $s->id])
            : null;
        $button = $m->kind === 'invitation'
            ? [__('messages.invite.button', [], $locale), self::registerUrl($locale, $s?->email)]
            : null;

        return (new MessageMail(
            subject: $repl($m->text('subject', $locale)),
            body: $repl($m->text('body', $locale)),
            imageUrl: $m->image_path ? URL::signedRoute('messages.public.image', $m) : null,
            pdfLink: $pdfLink,
            unsubscribeUrl: $unsub,
            files: $files,
            button: $button,
        ))->locale($locale);
    }

    /** The website's registration page in the person's language, with the email address filled in. */
    public static function registerUrl(string $locale, ?string $email = null): string
    {
        $url = route('site.account.register', array_filter(['lang' => $locale, 'email' => $email]));

        return $url;
    }

    /** The ready-made invitation to register on the website (en, nl, fr, es), as a draft to plan. */
    public static function invitationDraft(): Message
    {
        $subject = [
            'en' => '{name}, your own CLUK account on our new website',
            'nl' => '{name}, je eigen CLUK-account op onze nieuwe website',
            'fr' => '{name}, votre propre compte CLUK sur notre nouveau site',
            'es' => '{name}, tu propia cuenta CLUK en nuestra nueva web',
        ];
        $body = [
            'en' => "Hi {name},\n\nOur new website is online, and as a customer of CLUK you can now have your own account on it.\n\nWith your account you can:\n• see our dry-hire and sales range with your own prices\n• put together a dry-hire or sales basket and send it to us as a request\n• follow your quotes, orders and invoices, and download your invoices\n• add colleagues to your company account\n\nRegistering takes two minutes. We then link your account to your company, and from that moment you see your own prices and conditions.\n\nQuestions? Just reply to this mail.",
            'nl' => "Hallo {name},\n\nOnze nieuwe website staat online, en als klant van CLUK kan je er nu je eigen account op aanmaken.\n\nMet je account kan je:\n• ons dry-hire- en verkoopaanbod bekijken met je eigen prijzen\n• een dry-hire- of verkoopmandje samenstellen en het als aanvraag naar ons sturen\n• je offertes, orders en facturen opvolgen en je facturen downloaden\n• collega's toevoegen aan je bedrijfsaccount\n\nRegistreren duurt twee minuten. Daarna koppelen wij je account aan je bedrijf, en vanaf dan zie je je eigen prijzen en voorwaarden.\n\nVragen? Antwoord gewoon op deze mail.",
            'fr' => "Bonjour {name},\n\nNotre nouveau site est en ligne et, en tant que client de CLUK, vous pouvez maintenant y créer votre propre compte.\n\nAvec votre compte, vous pouvez :\n• consulter notre offre de location (dry-hire) et de vente avec vos propres prix\n• composer un panier de location ou de vente et nous l’envoyer comme demande\n• suivre vos offres, commandes et factures, et télécharger vos factures\n• ajouter des collègues au compte de votre société\n\nL’inscription prend deux minutes. Nous lions ensuite votre compte à votre société et, dès ce moment, vous voyez vos propres prix et conditions.\n\nDes questions ? Répondez simplement à ce mail.",
            'es' => "Hola {name}:\n\nNuestra nueva web ya está en línea y, como cliente de CLUK, ahora puedes crear tu propia cuenta en ella.\n\nCon tu cuenta puedes:\n• ver nuestra oferta de alquiler (dry-hire) y de venta con tus propios precios\n• preparar una cesta de alquiler o de venta y enviárnosla como solicitud\n• seguir tus presupuestos, pedidos y facturas, y descargar tus facturas\n• añadir compañeros a la cuenta de tu empresa\n\nRegistrarte lleva dos minutos. Después vinculamos tu cuenta a tu empresa y, desde ese momento, ves tus propios precios y condiciones.\n\n¿Preguntas? Responde a este correo.",
        ];
        return Message::create([
            'kind' => 'invitation', 'title' => 'Invitation to register on the new website', 'status' => 'draft',
            'subject' => $subject, 'body' => $body,
            'source_hash' => hash('sha256', $subject['en']."\n".$body['en']),
            'plan' => ['countries' => self::FIRST_COUNTRIES, 'per_day' => 200],
            'sent_count' => 0,
        ]);
    }

    /** A ready-made Christmas and New Year greeting (en, nl, fr, es), as a draft to adjust and send. */
    public static function greetingDraft(?User $by = null): Message
    {
        $year = (string) now()->addMonth()->year;
        $subject = [
            'en' => 'Merry Christmas and a happy '.$year.', {name}!',
            'nl' => 'Prettige feestdagen en een gelukkig '.$year.', {name}!',
            'fr' => 'Joyeuses fêtes et bonne année '.$year.', {name} !',
            'es' => '¡Felices fiestas y feliz '.$year.', {name}!',
        ];
        $body = [
            'en' => "Hi {name},\n\nThank you for working with CLUK this year: for the shows, the hires and your trust.\n\nThe whole team wishes you warm and restful holidays and a happy, healthy $year, full of beautiful events.\n\nSee you next year!\n\nThe CLUK team",
            'nl' => "Hallo {name},\n\nBedankt om dit jaar met CLUK samen te werken: voor de shows, de verhuringen en je vertrouwen.\n\nHet hele team wenst je warme en rustige feestdagen en een gelukkig, gezond $year, vol mooie events.\n\nTot volgend jaar!\n\nHet CLUK-team",
            'fr' => "Bonjour {name},\n\nMerci d’avoir travaillé avec CLUK cette année : pour les spectacles, les locations et votre confiance.\n\nToute l’équipe vous souhaite de chaleureuses fêtes de fin d’année et une année $year heureuse, en bonne santé et pleine de beaux événements.\n\nÀ l’année prochaine !\n\nL’équipe CLUK",
            'es' => "Hola {name}:\n\nGracias por trabajar con CLUK este año: por los espectáculos, los alquileres y tu confianza.\n\nTodo el equipo te desea unas fiestas cálidas y tranquilas y un feliz $year, con salud y lleno de eventos bonitos.\n\n¡Hasta el año que viene!\n\nEl equipo CLUK",
        ];

        return Message::create([
            'kind' => 'greeting', 'title' => 'Christmas and New Year '.$year, 'status' => 'draft',
            'subject' => $subject, 'body' => $body, 'source_hash' => hash('sha256', $subject['en']."\n".$body['en']),
            'created_by_id' => $by?->id, 'sent_count' => 0,
        ]);
    }

    /**
     * Send a mailing once more to one (corrected) address, e.g. from the call sheet after a bounce. Returns
     * whether it left. A blocked or invalid address gets nothing.
     *
     * @param  array{contact_id?: ?int, company_id?: ?int}  $who
     */
    public static function resend(Message $m, string $email, array $who = [], ?string $locale = null): bool
    {
        $email = mb_strtolower(trim($email));
        if (! in_array($m->kind, Message::MAILED, true) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || isset(Bounces::blocked()[$email])) {
            return false;
        }
        $s = MessageSend::firstOrNew(['message_id' => $m->id, 'email' => $email]);
        $s->fill(['contact_id' => $who['contact_id'] ?? $s->contact_id, 'company_id' => $who['company_id'] ?? $s->company_id,
            'locale' => self::locale($locale), 'status' => 'queued', 'attempts' => 0, 'error' => null])->save();
        $error = self::deliver($m, $s->fresh(['contact', 'member', 'company', 'customerAccount']));
        $s->update($error === null ? ['status' => 'sent', 'sent_at' => now(), 'error' => null] : ['status' => 'failed', 'error' => $error, 'attempts' => 1]);
        if ($error === null) {
            $m->increment('sent_count');
        }
        AuditLog::record('messages.resent', $m, ['to' => $email, 'ok' => $error === null]);

        return $error === null;
    }
}
