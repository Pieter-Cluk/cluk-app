<?php

namespace App\Services\Mail;

use App\Models\Company;
use App\Models\Contact;
use App\Models\EmailBlock;
use App\Models\Member;
use App\Models\User;
use App\Notifications\Confirmation;
use App\Support\InLocale;
use App\Support\StaffMail;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Mails that could not be delivered, explained: what went wrong (the cause) and what the account owner should
 * check. New problems are mailed to the account owner (one mail per person, with all their addresses), else to
 * who sent the mailing, else to the first admin. The red commercial task stays until the card is fixed.
 */
class MailProblems
{
    /**
     * unknown_mailbox: the address does not exist (left the company, typo before the @)
     * unknown_domain:  the part after the @ does not exist or takes no mail
     * mailbox_full:    the address is fine, the mailbox is full
     * refused:         their mail server refused our mail (spam filter, policy)
     * too_big:         the mail was too large for their server
     * invalid:         not a valid email address (refused when sending)
     * other:           something else
     */
    public const CAUSES = ['unknown_mailbox', 'unknown_domain', 'mailbox_full', 'refused', 'too_big', 'invalid', 'other'];

    /** The cause, from the text of the bounce or the error of the mail server. */
    public static function cause(?string $detail, string $reason = 'bounce'): string
    {
        $t = mb_strtolower((string) $detail);
        if ($reason === 'invalid' && ! preg_match('/5\.1\.1|not found|does not exist|unknown/', $t)) {
            return 'invalid';
        }
        // The status code of the mail server first (5.1.1 …), then the words around it.
        $codes = [
            'mailbox_full' => '/\b[45]\.2\.2\b/',
            'too_big' => '/\b5\.3\.4\b|\b5\.2\.3\b/',
            'unknown_domain' => '/\b5\.1\.2\b|\b5\.4\.4\b|\b5\.4\.310\b/',
            'unknown_mailbox' => '/\b5\.1\.1\b|\b5\.1\.10\b|\b5\.1\.0\b|\b5\.2\.1\b/',
            'refused' => '/\b5\.7\.\d+\b/',
        ];
        $words = [
            'mailbox_full' => '/mailbox (is )?full|quota|insufficient (storage|space)|exceeded storage/',
            'too_big' => '/too (large|big)|size limit|message size/',
            'unknown_domain' => '/domain (not found|does not exist|name not found)|host (or domain name )?not found|unrouteable|no mx|nxdomain|unable to route/',
            'unknown_mailbox' => '/recip\w*notfound|user unknown|unknown user|no such (user|recipient|mailbox)|does not exist|mailbox unavailable|recipient (address )?(not found|rejected)|wasn\'t found|not found at|account (is )?disabled|deactivated/',
            'refused' => '/spam|blocked|blacklist|block ?list|policy|not (authorized|permitted|allowed)|access denied|reputation|\bspf\b|dmarc|dkim/',
            'invalid' => '/invalid (email )?address|not a valid|malformed|syntax|errorinvalidrecipients|invalid ?recipient/',
        ];
        foreach ([$codes, $words] as $rules) {
            foreach ($rules as $cause => $re) {
                if (preg_match($re, $t)) {
                    return $cause;
                }
            }
        }

        return $reason === 'invalid' ? 'invalid' : 'other';
    }

    /**
     * A mail that the mail server refused while sending: is it the address (never retried, the address is blocked)
     * or a passing problem (busy, no connection: tried again later)?
     */
    public static function permanent(string $error): bool
    {
        $t = mb_strtolower($error);
        if (preg_match('/throttl|too many|rate limit|timed? ?out|timeout|temporar|try again|connection|could not resolve host|service unavailable|\b429\b|\b50[234]\b|token/', $t)) {
            return false;
        }

        return (bool) preg_match('/invalid ?recipient|errorinvalidrecipients|invalid (email )?address|not a valid|malformed|recipient (address )?rejected|\b5\.1\.\d+\b|mailbox unavailable|does not exist|user unknown/', $t);
    }

    /**
     * Where the address is used: companies (general address), contacts and Afrit 6 members.
     *
     * @return array{companies: Collection, contacts: Collection, members: Collection}
     */
    public static function cards(string $email): array
    {
        $e = mb_strtolower(trim($email));

        return [
            'companies' => Company::active()->whereRaw('lower(email) = ?', [$e])->get(),
            'contacts' => Contact::with(['companies' => fn ($q) => $q->whereNull('archived_at')])->whereRaw('lower(email) = ?', [$e])->notOnlyAtClosed()->get(),
            'members' => Member::whereRaw('lower(email) = ?', [$e])->get(),
        ];
    }

    /**
     * Who has to check it: per user id, the cards (company and contact) concerned. Same rule as the red task:
     * the company's account owner, else who sent the mail, else the first admin.
     *
     * @return array<int, array<int, array{company: ?Company, contact: ?Contact, member: ?Member}>>
     */
    public static function owners(EmailBlock $b): array
    {
        $admin = User::where('status', User::STATUS_ACTIVE)->whereHas('role', fn ($q) => $q->where('slug', 'admin'))->orderBy('id')->value('id');
        $fallback = $b->notify_user_id ?? $admin;
        $c = self::cards($b->email);
        $out = [];
        $add = function (?Company $co, ?Contact $ct, ?Member $mb) use (&$out, $fallback) {
            $who = $co?->account_owner_id ?? $fallback;
            if ($who) {
                $out[$who][] = ['company' => $co, 'contact' => $ct, 'member' => $mb];
            }
        };
        foreach ($c['contacts'] as $ct) {
            $ct->companies->isEmpty() ? $add(null, $ct, null) : $ct->companies->each(fn ($co) => $add($co, $ct, null));
        }
        foreach ($c['companies'] as $co) {
            $add($co, null, null);
        }
        foreach ($c['members'] as $mb) {
            $add(null, null, $mb);
        }
        if (! $out && $fallback) {
            $out[$fallback][] = ['company' => null, 'contact' => null, 'member' => null]; // e.g. only a website account
        }

        return $out;
    }

    /** One line for a card: "Demo Events BV · Jo Peeters". */
    public static function label(array $card): string
    {
        $contact = $card['contact'] ? trim($card['contact']->first_name.' '.$card['contact']->last_name) : null;
        $member = $card['member'] ? trim($card['member']->first_name.' '.$card['member']->last_name).' (Afrit 6)' : null;

        return collect([$card['company']?->name, $contact, $member])->filter()->implode(' · ');
    }

    /**
     * Mail the account owners about the addresses that were blocked since the last time: what failed, why, and
     * what to check. Each block is mailed about once.
     */
    public static function notify(): int
    {
        $new = EmailBlock::active()->whereNull('notified_at')->orderBy('id')->limit(200)->get();
        if ($new->isEmpty()) {
            return 0;
        }
        $per = [];
        foreach ($new as $b) {
            foreach (self::owners($b) as $userId => $cards) {
                $per[$userId][] = [$b, $cards];
            }
        }
        $sent = 0;
        foreach ($per as $userId => $items) {
            $u = User::find($userId);
            if (! $u || ! $u->isActive()) {
                continue;
            }
            try {
                $loc = $u->locale ?: 'en';
                $mail = InLocale::run($loc, function () use ($u, $items) {
                    $intro = [trans_choice('mailproblems.mail.intro', count($items), ['n' => count($items)])];
                    foreach ($items as [$b, $cards]) {
                        $where = collect($cards)->map(fn ($c) => self::label($c))->filter()->unique()->implode(', ');
                        // Two spaces before a line break keep the lines apart in the mail (Markdown).
                        $intro[] = implode("  \n", array_filter([
                            '**'.$b->email.'**'.($where !== '' ? ' — '.$where : ''),
                            __('mailproblems.why').' '.__('mailproblems.causes.'.$b->causeKey()),
                            __('mailproblems.check').' '.__('mailproblems.todo.'.$b->causeKey()),
                            $b->subject ? __('mailproblems.mail_was', ['subject' => Str::limit($b->subject, 80)]) : null,
                        ]));
                    }

                    return new Confirmation(
                        subject: trans_choice('mailproblems.mail.subject', count($items), ['n' => count($items)]),
                        greeting: __('mails.hello', ['name' => $u->first_name]),
                        intro: $intro,
                        next: [__('mailproblems.mail.after')],
                        button: [__('mailproblems.mail.button'), route('salestasks.index', ['who' => 'me'])],
                    );
                });
                if (StaffMail::send($u, 'mail_bounce', $mail->locale($loc))) {
                    $sent++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        EmailBlock::whereKey($new->pluck('id'))->update(['notified_at' => now()]);

        return $sent;
    }

    /**
     * The delivery report of a mailing: how many went out, wait, failed, were left out (blocked before) or bounced
     * afterwards, with the addresses that need a check.
     *
     * @return array{counts: array<string, int>, problems: Collection}
     */
    public static function report(\App\Models\Media\Message $m): array
    {
        $by = $m->sends()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $blocks = EmailBlock::active()->whereIn('email', $m->sends()->select('email'))->get()->keyBy('email');
        $bouncedAfter = $m->sends()->where('status', 'sent')->whereIn('email', $blocks->keys())->get()
            ->filter(fn ($s) => $blocks[$s->email]->bounced_at && $s->sent_at && $blocks[$s->email]->bounced_at->gte($s->sent_at->copy()->subMinute()));
        $problems = $m->sends()->with(['contact', 'member', 'company', 'customerAccount'])->whereIn('status', ['failed', 'blocked'])->orderBy('email')->limit(200)->get()
            ->merge($bouncedAfter->load(['contact', 'member', 'company', 'customerAccount']))
            ->map(function ($s) use ($blocks) {
                $b = $blocks[$s->email] ?? null;
                $cause = $b?->causeKey() ?? ($s->error ? self::cause($s->error, 'invalid') : 'other');
                $owners = $b ? array_keys(self::owners($b)) : [];

                return (object) [
                    'email' => $s->email, 'status' => $b && $s->status === 'sent' ? 'bounced' : $s->status, 'cause' => $cause,
                    'who' => $s->company?->name ?? trim(($s->contact?->first_name ?? $s->member?->first_name ?? $s->customerAccount?->first_name ?? '').' '.($s->contact?->last_name ?? $s->member?->last_name ?? $s->customerAccount?->last_name ?? '')),
                    'owner' => $owners ? User::whereKey($owners)->get()->map(fn ($u) => $u->name)->implode(', ') : '—',
                    'detail' => $b?->detail ?? $s->error,
                ];
            })->values();

        return [
            'counts' => [
                'sent' => (int) ($by['sent'] ?? 0), 'queued' => (int) ($by['queued'] ?? 0), 'failed' => (int) ($by['failed'] ?? 0),
                'blocked' => (int) ($by['blocked'] ?? 0), 'skipped' => (int) ($by['skipped'] ?? 0), 'bounced' => $bouncedAfter->count(),
            ],
            'problems' => $problems,
        ];
    }

    /** Sent documents that can be found back by the address they went to (the audit log keeps "to"). */
    public const DOCUMENT_ACTIONS = ['quote.sent', 'psales.sent', 'psales.docs_sent', 'order.proforma_sent', 'warehouse.costs_sent', 'subhire.sent'];

    /**
     * The mail that came back: a mailing (can be sent again to the corrected address) or a document (quote,
     * pro forma…: to be checked and sent again by hand). Null when it cannot be told.
     *
     * @return array{kind: string, subject: ?string, at: ?\Illuminate\Support\Carbon, message?: \App\Models\Media\Message, label?: string, url?: ?string}|null
     */
    public static function bouncedMail(string $email): ?array
    {
        $e = mb_strtolower(trim($email));
        $b = EmailBlock::whereRaw('lower(email) = ?', [$e])->latest('id')->first();
        if (! $b) {
            return null;
        }
        $at = $b->bounced_at ?? $b->created_at;
        // A mailing: the send to this address shortly before the bounce (or refused while sending).
        $send = \App\Models\Media\MessageSend::with('message')->whereRaw('lower(email) = ?', [$e])
            ->whereIn('status', ['sent', 'failed', 'blocked'])->where(fn ($q) => $q->whereNull('sent_at')->orWhereBetween('sent_at', [$at->copy()->subDays(4), $at->copy()->addMinutes(5)]))
            ->when($b->message_id, fn ($q) => $q->orderByRaw('message_id = ? desc', [$b->message_id]))->latest('id')->first();
        if ($send?->message && in_array($send->message->kind, \App\Models\Media\Message::MAILED, true)) {
            return ['kind' => 'mailing', 'message' => $send->message, 'subject' => $send->message->text('subject', $send->locale) ?: $b->subject, 'at' => $send->sent_at ?? $at];
        }
        // A document: the last one sent to this address before the bounce.
        $log = \App\Models\AuditLog::whereIn('action', self::DOCUMENT_ACTIONS)->whereBetween('created_at', [$at->copy()->subDays(7), $at->copy()->addMinutes(5)])
            ->where('data', 'like', '%'.$e.'%')->latest('id')->first();
        if ($log) {
            $sub = $log->subject;
            $url = match (true) {
                $sub instanceof \App\Models\Sales\Quote => route('quotes.show', $sub),
                $sub instanceof \App\Models\ProductSales\SalesQuote => route('psales.show', $sub),
                default => null,
            };
            $code = $sub && method_exists($sub, 'code') ? $sub->code() : null;

            return ['kind' => 'document', 'label' => \App\Support\AuditText::action($log).($code ? ' '.$code : ''), 'url' => $url, 'subject' => $b->subject, 'at' => $log->created_at];
        }

        return $b->subject ? ['kind' => 'unknown', 'subject' => $b->subject, 'at' => $at] : null;
    }
}
