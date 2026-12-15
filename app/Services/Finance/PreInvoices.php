<?php

namespace App\Services\Finance;

use App\Models\Afrit6\Statement;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyDetail;
use App\Models\Factory\Booking;
use App\Models\Finance\PreInvoice;
use App\Models\Finance\Reminder;
use App\Models\ProductSales\SalesQuote;
use App\Models\Rental\Order;
use App\Models\Rental\SubhireRequest;
use App\Models\User;
use App\Models\VatRate;
use App\Models\Warehouse\Charge;
use App\Notifications\Confirmation;
use App\Services\Afrit6\Pricing;
use App\Services\Finance\OkiOki\OkiOki;
use App\Support\StaffMail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pre-invoicing: every proforma passes the accountant. Automatic checks flag what
 * could be wrong (company data, VAT, PO, margin, amounts, customer); red flags block
 * unless the accountant accepts them by hand. Then OkiOki makes the invoice.
 */
class PreInvoices
{
    /** VAT code on late-payment interest proformas: damages, not subject to VAT. */
    public const NOT_SUBJECT = 'NS';

    public const TYPES = ['rental', 'charges', 'factory', 'sales', 'afrit6'];

    /** Approved rental orders that have no pre-invoice yet: ready to be sent to pre-invoicing. */
    public static function readyRental()
    {
        // An order with a proforma, or completed without invoice (proforma cancelled with a reason), is not "ready" any more.
        $made = PreInvoice::where('source_type', 'rental')->where(fn ($q) => $q->where('status', '!=', 'cancelled')->orWhereNotNull('no_invoice_reason'))->pluck('source_id');

        return Order::with(['company', 'contact', 'handedBy'])->where('status', 'approved')->whereNotIn('id', $made)->orderBy('use_until')->get();
    }

    /** Make (or refresh) the pre-invoice of a source document. */
    public static function make(string $type, Model $src, ?User $by): PreInvoice
    {
        $data = self::build($type, $src);
        $existing = PreInvoice::where('source_type', $type)->where('source_id', $src->getKey())->where('status', '!=', 'cancelled')->first();
        if ($existing && in_array($existing->status, ['sent', 'paid'], true)) {
            return $existing;
        }

        return DB::transaction(function () use ($existing, $data, $type, $src, $by) {
            if ($existing) {
                $existing->update($data + ['status' => 'check']);
                $pf = $existing;
            } else {
                $pf = PreInvoice::create($data + ['number' => PreInvoice::nextNumber(), 'source_type' => $type, 'source_id' => $src->getKey(), 'made_by_id' => $by?->id, 'status' => 'check']);
                AuditLog::record('finance.pf_made', $pf, ['source' => $pf->source_code, 'total' => Pricing::eur($pf->gross_cents)], $by);
            }
            $pf->update(['checks' => self::checks($pf->fresh(['company', 'member']))]);

            return $pf->fresh();
        });
    }

    /** @return array<string, mixed> */
    private static function build(string $type, Model $src): array
    {
        $line = fn (string $d, $q, int $unit, int $amount, ?string $note = null) => ['d' => $d, 'q' => (string) $q, 'unit_cents' => $unit, 'amount_cents' => $amount, 'note' => $note];
        $me = CompanyDetail::current();
        $belgian = fn () => VatRate::forCode((string) $me->vat_default_be, today()->toDateString());

        [$company, $member, $owner, $module, $desc, $lines, $cost, $po, $date, $code, $rate] = match ($type) {
            'rental' => (function () use ($src, $line) {
                /** @var Order $src */
                $src->loadMissing(['lines', 'company', 'quote', 'subhires.lines']);
                $cost = (int) $src->subhires->where('status', 'accepted')->sum(fn (SubhireRequest $r) => $r->lines->sum('amount_cents'));

                $lines = $src->lines->map(fn ($l) => $line($l->nameWithNote().($l->kind === 'item' && (float) $l->factor !== 1.0 ? ' · factor '.rtrim(rtrim(number_format((float) $l->factor, 2, '.', ''), '0'), '.') : ''), $l->qtyLabel(), (int) $l->unit_price_cents, (int) $l->amount_cents))->values();
                if ($src->discount_cents) {
                    $lines->push($line(__('quotes.project_discount', [], $src->language).' '.rtrim(rtrim(number_format($src->project_discount_bp / 100, 2, '.', ''), '0'), '.').'%', 1, -(int) $src->discount_cents, -(int) $src->discount_cents));
                }
                if ($t = $src->transportCharged()) {
                    $lines->push($line(__('quotes.transport.transport_line', [], $src->language).($src->transport_note ? ' · '.$src->transport_note : ''), 1, $t, $t));
                }

                return [$src->company, null, $src->handedBy, 'dryhire', $src->title.' · '.$src->use_from->format('d/m').'–'.$src->use_until->format('d/m'),
                    $lines->all(),
                    $cost, $src->po_number, $src->use_from, str_replace('R-OC', 'R-PF', $src->number), $src->company?->vatRate($src->use_from->toDateString())];
            })(),
            'charges' => (function () use ($src, $line) {
                /** @var Order $src */
                $ch = Charge::where('order_id', $src->id)->where('status', 'approved')->get();

                return [$src->company, null, $src->handedBy, 'dryhire', $src->title.' · '.__('finance.charges_desc'),
                    $ch->map(fn ($c) => $line($c->label, $c->qty, (int) round($c->amount_cents / max(1, $c->qty)), (int) $c->amount_cents))->all(),
                    0, $src->po_number, $src->returned_at ?? today(), str_replace('R-OC', 'R-CH', $src->number), $src->company?->vatRate()];
            })(),
            'factory' => (function () use ($src, $line, $belgian) {
                /** @var Booking $src */
                $q = $src->currentQuote()?->load('lines');

                return [$src->company, null, $src->owner, 'factory', $src->title.' · '.$src->start_date->format('d/m/Y'),
                    collect($q?->lines ?? [])->map(fn ($l) => $line($l->nameWithNote(), $l->qtyLabel(), (int) $l->unit_price_cents, (int) $l->amount_cents))->all(),
                    0, $q?->po_number, $src->start_date, 'F-PF-'.Str::after($src->number, 'F-'), $belgian()];
            })(),
            'sales' => (function () use ($src, $line) {
                /** @var SalesQuote $src */
                $src->loadMissing(['lines', 'company']);

                return [$src->company, null, $src->owner, 'sales', $src->title,
                    $src->lines->where('kind', '!=', 'text')->map(fn ($l) => $line($l->name, $l->qty, (int) $l->unit_cents, (int) $l->amount_cents))->values()->all(),
                    (int) $src->cost_cents, $src->po_number, $src->delivered_at ?? today(), $src->docCode('S-PF'), $src->company?->vatRate()];
            })(),
            'afrit6' => (function () use ($src, $line, $belgian) {
                /** @var Statement $src */
                $src->loadMissing(['member.company']);
                $m = $src->member;

                return [$m?->company, $m, null, 'afrit6', __('finance.statement_desc', ['from' => $src->period_start->format('d/m'), 'to' => $src->period_end->format('d/m/Y')]),
                    collect($src->lines)->map(fn ($l) => $line($l['text'], rtrim(rtrim(number_format((float) $l['qty'], 2, '.', ''), '0'), '.'), (int) $l['unit_cents'], (int) $l['amount_cents']))->all(),
                    0, null, $src->period_start, 'A6S-'.$src->period_start->format('Y-m').'-'.$src->member_id, $belgian()];
            })(),
            'interest' => (function () use ($src, $line) {
                /** @var Reminder $src */
                $orig = $src->preInvoice()->with(['company', 'member', 'owner'])->first();
                $lang = $orig->company?->language ?: $orig->member?->locale ?: 'en';
                $rows = [];
                if ($src->interest_cents > 0) {
                    $rows[] = $line(__('finance.interest.line', ['number' => $orig->invoice_number ?? $orig->number, 'days' => $src->days, 'rate' => config('afrit6.payment.statutory_rate')], $lang), 1, (int) $src->interest_cents, (int) $src->interest_cents);
                }
                if ($src->fixed_cents > 0) {
                    $rows[] = $line(__('finance.interest.fixed', ['number' => $orig->invoice_number ?? $orig->number], $lang), 1, (int) $src->fixed_cents, (int) $src->fixed_cents);
                }

                return [$orig->company, $orig->member, $orig->owner, $orig->module, __('finance.interest.desc', ['number' => $orig->invoice_number ?? $orig->number], $lang),
                    $rows, 0, $orig->po_number, today(), 'LP-'.($orig->invoice_number ?? $orig->number), null];
            })(),
            'interest_more' => (function () use ($src, $line) {
                /** @var \App\Models\Finance\InterestCharge $src */
                $orig = $src->reminder->preInvoice()->with(['company', 'member', 'owner'])->first();
                $lang = $orig->company?->language ?: $orig->member?->locale ?: 'en';
                $no = $orig->invoice_number ?? $orig->number;
                $rows = [$line(__('finance.interest.line_more', ['number' => $no, 'from' => $src->from_on->format('d/m/Y'), 'to' => $src->until_on->format('d/m/Y'), 'days' => $src->days,
                    'rate' => config('afrit6.payment.statutory_rate'), 'open' => Pricing::eur($src->open_cents)], $lang), 1, (int) $src->interest_cents, (int) $src->interest_cents)];

                return [$orig->company, $orig->member, $orig->owner, $orig->module, __('finance.interest.desc_more', ['number' => $no, 'month' => $src->until_on->format('m/Y')], $lang),
                    $rows, 0, $orig->po_number, today(), 'LP-'.$no.'-'.$src->until_on->format('Ymd'), null];
            })(),
        };
        // Late-payment interest and the fixed compensation are damages: not subject to VAT.
        $noVat = in_array($type, ['interest', 'interest_more'], true);
        $rate = $noVat ? null : ($rate ?? $belgian());
        $net = (int) collect($lines)->sum('amount_cents');
        $vat = (int) round($net * ($rate?->rate_bp ?? 0) / 10000);

        return [
            'module' => $module, 'company_id' => $company?->id, 'member_id' => $member?->id, 'owner_id' => $owner?->id, 'description' => mb_substr($desc, 0, 200),
            'lines' => $lines, 'vat_code' => $noVat ? self::NOT_SUBJECT : $rate?->code, 'vat_rate_bp' => $rate?->rate_bp ?? 0, 'net_cents' => $net, 'cost_cents' => $cost, 'vat_cents' => $vat, 'gross_cents' => $net + $vat,
            'po_number' => $po, 'payment_days' => (int) ($company?->customer_payment_days ?? $me->payment_term_days ?? 0), 'service_date' => $date, 'source_code' => $code,
        ];
    }

    /** The automatic checks: [level ok|warn|bad, category, key, params]. */
    public static function checks(PreInvoice $pf): array
    {
        $c = [];
        $add = function (string $level, string $cat, string $key, array $p = []) use (&$c) {
            $c[] = ['level' => $level, 'cat' => $cat, 'key' => $key, 'p' => $p];
        };
        $co = $pf->company;
        if (! $co) {
            $pf->member ? $add('ok', 'company', 'private_member') : $add('bad', 'company', 'no_company');
        } else {
            if (! $co->vat_number) {
                $co->country === 'BE' ? $add('warn', 'company', 'no_vat_be') : $add('bad', 'company', 'no_vat');
            } elseif ($co->vies_status === 'valid') {
                $add('ok', 'company', 'vies_valid');
            } elseif ($co->vies_status === 'invalid') {
                $add('bad', 'company', 'vies_invalid', ['vat' => $co->vat_number]);
            } else {
                $add('warn', 'company', 'vies_unknown', ['vat' => $co->vat_number]);
            }
            $co->street && $co->city ? $add('ok', 'company', 'address_ok') : $add('bad', 'company', 'address_missing');
            if ($co->po_required) {
                $pf->po_number ? $add('ok', 'company', 'po_ok', ['po' => $pf->po_number]) : $add('bad', 'company', 'po_missing');
            }
            // VAT: the rate must fit the customer (the venue and Afrit 6 are always Belgian VAT).
            $expected = in_array($pf->source_type, ['interest', 'interest_more'], true) ? self::NOT_SUBJECT : (in_array($pf->module, ['factory', 'afrit6'], true) ? (string) CompanyDetail::current()->vat_default_be : $co->vatCode());
            $pf->vat_code === $expected ? $add('ok', 'vat', 'vat_fits', ['code' => $pf->vat_code, 'pct' => $pf->vat_rate_bp / 100]) : $add('bad', 'vat', 'vat_wrong', ['code' => (string) $pf->vat_code, 'expected' => $expected]);
            // Customer: unpaid invoices past their due date.
            $late = PreInvoice::where('company_id', $co->id)->where('id', '!=', $pf->id)->where('status', 'sent')->whereDate('due_date', '<', today())->get();
            $late->isEmpty() ? $add('ok', 'customer', 'no_overdue') : $add('warn', 'customer', 'overdue', ['n' => $late->count(), 'amount' => Pricing::eur((int) $late->sum('gross_cents'))]);
        }
        if ($pf->net_cents <= 0) {
            $add('bad', 'amounts', 'zero');
        }
        // Amounts against the accepted quote, and the margin.
        if ($pf->source_type === 'rental' && ($o = Order::with('quote')->find($pf->source_id)) && $o->quote) {
            // Transport added or changed after the quote was won is expected: compare without it.
            $extra = $o->transportCharged() - $o->quote->transportCharged();
            $o->quote->net_cents + $extra === $pf->net_cents
                ? $add('ok', 'amounts', $extra ? 'matches_quote_transport' : 'matches_quote', ['quote' => $o->quote->code(), 'transport' => Pricing::eur($extra)])
                : $add('warn', 'amounts', 'differs_quote', ['quote' => $o->quote->code(), 'diff' => Pricing::eur($pf->net_cents - $o->quote->net_cents - $extra)]);
            if ($o->transportToPrice()) {
                $add('warn', 'amounts', 'transport_missing');
            }
        }
        if ($pf->source_type === 'sales' && ($q = SalesQuote::with('lines')->find($pf->source_id))) {
            $low = $q->lowLines();
            if ($low->isNotEmpty() && $q->approved_sig !== $q->signature()) {
                $add('bad', 'margin', 'low_no_approval', ['lines' => $low->pluck('name')->implode(', ')]);
            } elseif ($low->isNotEmpty()) {
                $add('warn', 'margin', 'low_approved', ['name' => $q->approvedBy?->name ?? '—']);
            } else {
                $add('ok', 'margin', 'margin_ok', ['pct' => number_format($q->marginBp() / 100, 1, ',', '')]);
            }
        }
        if ($pf->cost_cents > 0 && $pf->net_cents > 0) {
            $m = ($pf->net_cents - $pf->cost_cents) / $pf->net_cents;
            $m < 0.1 ? $add('warn', 'margin', 'cost_margin', ['pct' => number_format($m * 100, 1, ',', ''), 'cost' => Pricing::eur($pf->cost_cents)]) : $add('ok', 'margin', 'cost_margin_ok', ['pct' => number_format($m * 100, 1, ',', '')]);
        }

        return $c;
    }

    /**
     * The accountant approves: the invoice is made. With the OkiOki link on, the app gives the number
     * and mails the e-invoice to OkiOki (true = sent, false = to send again); otherwise the number made
     * in OkiOki is typed in (null).
     */
    public static function accept(PreInvoice $pf, User $by, ?string $invoiceNumber, bool $override): ?bool
    {
        abort_unless($pf->status === 'check', 409);
        $pf->update(['checks' => self::checks($pf->load(['company', 'member']))]);
        if ($pf->reds() > 0 && ! $override) {
            throw ValidationException::withMessages(['override' => __('finance.errors.red_flags')]);
        }
        $okioki = OkiOki::on();
        if ($okioki && ($problems = OkiOki::problems($pf))) {
            throw ValidationException::withMessages(['override' => implode(' ', $problems)]);
        }
        $number = $okioki ? OkiOki::nextNumber() : ($invoiceNumber ?: null);
        $pf->update(['status' => 'sent', 'sent_at' => now(), 'sent_by_id' => $by->id, 'override_by_id' => $pf->reds() ? $by->id : null,
            'invoice_number' => $number, 'invoice_date' => today(), 'due_date' => today()->addDays($pf->payment_days)]);
        AuditLog::record('finance.pf_sent', $pf, ['invoice' => $number, 'override' => $pf->reds() ? $pf->reds() : null, 'total' => Pricing::eur($pf->gross_cents)], $by);

        return $okioki ? OkiOki::send($pf->fresh(['company', 'member']), $by) : null;
    }

    public static function back(PreInvoice $pf, User $by, string $reason, string $note): void
    {
        abort_unless($pf->status === 'check', 409);
        $pf->update(['status' => 'back', 'back_note' => __('finance.reasons.'.$reason).' · '.$note]);
        AuditLog::record('finance.pf_back', $pf, ['reason' => __('finance.reasons.'.$reason), 'note' => $note], $by);
        if ($pf->madeBy && ! $pf->madeBy->is($by)) {
            StaffMail::send($pf->madeBy, 'pf_back', (new Confirmation(
                subject: __('finance.mail.back_subject', ['number' => $pf->number], $pf->madeBy->locale ?: 'en'),
                greeting: __('mails.hello', ['name' => $pf->madeBy->first_name], $pf->madeBy->locale ?: 'en'),
                intro: [__('finance.mail.back_intro', ['number' => $pf->number, 'customer' => $pf->customerName()], $pf->madeBy->locale ?: 'en'), $pf->back_note],
                button: [__('finance.mail.back_button', [], $pf->madeBy->locale ?: 'en'), route('finance.index', ['pf' => $pf->id])],
                signer: $by,
            ))->locale($pf->madeBy->locale ?: 'en'));
        }
    }

    /** The maker fixed it: rebuilt from the source and back to the accountant. */
    public static function resend(PreInvoice $pf, User $by, ?string $reply): PreInvoice
    {
        abort_unless($pf->status === 'back', 409);
        $src = self::source($pf);
        $new = $src ? self::make($pf->source_type, $src, $by) : $pf;
        $new->update(['status' => 'check', 'checks' => self::checks($new->fresh(['company', 'member']))]);
        AuditLog::record('finance.pf_resent', $new, ['reply' => $reply], $by);

        return $new;
    }

    public static function paid(PreInvoice $pf, User $by): void
    {
        abort_unless($pf->status === 'sent', 409);
        // Monthly interest: the last part, up to the day it is paid.
        if (($r = $pf->reminder) && $r->decision === 'monthly' && $r->interest_until && today()->gt($r->interest_until)) {
            self::followUp($r, today(), $by);
        }
        $pf->update(['status' => 'paid', 'paid_at' => now()]);
        AuditLog::record('finance.pf_paid', $pf, [], $by);
        // "Invoice it when they pay": the interest up to today goes to pre-invoicing now.
        if (($r = $pf->reminder) && $r->decision === 'on_payment' && ! $r->pre_invoice_made_id) {
            self::interestProforma($pf, $r, $by);
        }
    }

    public static function source(PreInvoice $pf): ?Model
    {
        return match ($pf->source_type) {
            'rental', 'charges' => Order::find($pf->source_id),
            'factory' => Booking::find($pf->source_id),
            'sales' => SalesQuote::find($pf->source_id),
            'afrit6' => Statement::find($pf->source_id),
            'interest' => Reminder::find($pf->source_id),
            'interest_more' => \App\Models\Finance\InterestCharge::find($pf->source_id),
            default => null,
        };
    }

    /** Late payment: interest at the statutory rate (simple, on the invoice amount) and the fixed compensation. */
    public static function lateFee(PreInvoice $pf, ?Carbon $until = null): array
    {
        $days = $pf->due_date ? max(0, (int) $pf->due_date->diffInDays($until ?? today(), false)) : 0;
        $interest = self::interestOn($pf->openCents(), $days);

        return ['days' => $days, 'interest' => $interest, 'fixed' => (int) config('afrit6.payment.fixed_compensation')];
    }

    /** Simple interest at the statutory rate on an open amount for a number of days. */
    public static function interestOn(int $open, int $days): int
    {
        return (int) round($open * (float) config('afrit6.payment.statutory_rate') / 100 * $days / 365);
    }

    /**
     * Monthly follow-up: the interest on what is still open, from the day after the last interest invoice
     * until $until, as a new proforma. The fixed compensation is only on the first one.
     */
    public static function followUp(Reminder $r, Carbon $until, ?User $by): ?PreInvoice
    {
        $pf = $r->preInvoice;
        $last = $r->interest_until;
        if (! $pf || ! $last || ! $until->copy()->startOfDay()->gt($last)) {
            return null;
        }
        $days = (int) $last->diffInDays($until->copy()->startOfDay());
        $interest = self::interestOn($pf->openCents(), $days);
        if ($interest <= 0) {
            return null;
        }

        return DB::transaction(function () use ($r, $pf, $last, $until, $days, $interest, $by) {
            $c = \App\Models\Finance\InterestCharge::create(['reminder_id' => $r->id, 'from_on' => $last->copy()->addDay(), 'until_on' => $until->copy()->startOfDay(),
                'days' => $days, 'open_cents' => $pf->openCents(), 'interest_cents' => $interest]);
            $new = self::make('interest_more', $c, $by);
            $c->update(['pre_invoice_id' => $new->id]);
            $r->update(['interest_until' => $until->copy()->startOfDay(), 'pre_invoice_made_id' => $new->id]);
            AuditLog::record('finance.interest_more', $pf, ['days' => $days, 'interest' => Pricing::eur($interest), 'proforma' => $new->number], $by);

            return $new;
        });
    }

    /** Interest and late-payment proformas that are overdue themselves: no interest on them, but they have to be followed up. */
    public static function openInterest(): \Illuminate\Database\Eloquent\Builder
    {
        return PreInvoice::whereIn('source_type', ['interest', 'interest_more'])->where('status', 'sent')->whereDate('due_date', '<', today());
    }

    /** The main invoice an interest proforma belongs to. */
    public static function mainOf(PreInvoice $pf): ?PreInvoice
    {
        return match ($pf->source_type) {
            'interest' => Reminder::find($pf->source_id)?->preInvoice,
            'interest_more' => \App\Models\Finance\InterestCharge::find($pf->source_id)?->reminder?->preInvoice,
            default => null,
        };
    }

    /** All interest proformas made for a main invoice. */
    public static function interestOf(PreInvoice $pf): \Illuminate\Support\Collection
    {
        $r = $pf->reminder;
        if (! $r) {
            return collect();
        }

        return PreInvoice::where(fn ($q) => $q->where(fn ($q) => $q->where('source_type', 'interest')->where('source_id', $r->id))
            ->orWhere(fn ($q) => $q->where('source_type', 'interest_more')->whereIn('source_id', $r->charges()->pluck('id'))))
            ->where('status', '!=', 'cancelled')->orderBy('id')->get();
    }

    /** Every month a new interest proforma for invoices that stay open (decision "monthly"). Runs once a day. */
    public static function monthlyInterest(): int
    {
        $n = 0;
        foreach (Reminder::with('preInvoice')->where('decision', 'monthly')->whereNotNull('interest_until')->whereDate('interest_until', '<=', today()->subMonth())->get() as $r) {
            if ($r->preInvoice?->status === 'sent' && self::followUp($r, today(), null)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * An invoice made before the app (or in another program): registered so the app follows the payment
     * and the late-payment interest. It is not sent to the accountant again.
     */
    public static function registerEarlier(array $d, User $by): PreInvoice
    {
        $pf = PreInvoice::create([
            'number' => PreInvoice::nextNumber(), 'source_type' => 'earlier', 'source_id' => 0, 'source_code' => $d['invoice_number'], 'module' => $d['module'],
            'company_id' => $d['company_id'], 'made_by_id' => $by->id, 'description' => $d['description'], 'status' => $d['paid_cents'] >= $d['gross_cents'] ? 'paid' : 'sent',
            'lines' => [['d' => $d['description'], 'q' => '1', 'unit_cents' => $d['net_cents'], 'amount_cents' => $d['net_cents'], 'note' => null]],
            'vat_code' => $d['vat_code'] ?? null, 'vat_rate_bp' => $d['net_cents'] ? (int) round($d['vat_cents'] / $d['net_cents'] * 10000) : 0,
            'net_cents' => $d['net_cents'], 'cost_cents' => 0, 'vat_cents' => $d['vat_cents'], 'gross_cents' => $d['gross_cents'], 'paid_cents' => $d['paid_cents'],
            'po_number' => $d['po_number'] ?? null, 'payment_days' => max(0, (int) $d['invoice_date']->diffInDays($d['due_date'], false)), 'service_date' => $d['invoice_date'],
            'invoice_number' => $d['invoice_number'], 'invoice_date' => $d['invoice_date'], 'due_date' => $d['due_date'], 'sent_at' => $d['invoice_date'], 'sent_by_id' => $by->id,
            'original_pdf' => $d['original_pdf'] ?? null, 'checks' => [],
        ]);
        AuditLog::record('finance.earlier_registered', $pf, ['invoice' => $pf->invoice_number, 'total' => Pricing::eur($pf->gross_cents), 'open' => Pricing::eur($pf->openCents())], $by);

        return $pf;
    }

    public static function decide(PreInvoice $pf, string $decision, ?string $reason, User $by): Reminder
    {
        // Once interest is invoiced, it keeps going every month until the invoice is paid.
        $decision = $decision === 'now' ? 'monthly' : $decision;
        $fee = self::lateFee($pf, $pf->paid_at);
        $r = Reminder::updateOrCreate(['pre_invoice_id' => $pf->id], ['decision' => $decision, 'reason' => $reason, 'interest_cents' => $fee['interest'], 'fixed_cents' => $fee['fixed'],
            'days' => $fee['days'], 'decided_by_id' => $by->id, 'decided_at' => now()]);
        AuditLog::record('finance.late_'.$decision, $pf, ['days' => $fee['days'], 'interest' => Pricing::eur($fee['interest']), 'fixed' => Pricing::eur($fee['fixed']), 'reason' => $reason], $by);
        // "Invoice it now" / "now and every month", or "when they pay" for an invoice that is paid already: the interest proforma is made.
        if (! $r->pre_invoice_made_id && (in_array($decision, ['now', 'monthly'], true) || ($decision === 'on_payment' && $pf->status === 'paid'))) {
            self::interestProforma($pf, $r, $by);
        }

        return $r;
    }

    /** The proforma for the late-payment interest and the fixed compensation (to pre-invoicing, checked by the accountant). */
    public static function interestProforma(PreInvoice $pf, Reminder $r, User $by): ?PreInvoice
    {
        $fee = self::lateFee($pf, $pf->paid_at);
        $r->update(['interest_cents' => $fee['interest'], 'fixed_cents' => $fee['fixed'], 'days' => $fee['days'], 'interest_until' => ($pf->paid_at ?? today())->copy()->startOfDay()]);
        if ($fee['interest'] + $fee['fixed'] <= 0) {
            return null;
        }
        $new = self::make('interest', $r->fresh(), $by);
        $r->update(['pre_invoice_made_id' => $new->id]);

        return $new;
    }

    /** Is this customer a private person (consumer rules for late payment)? */
    public static function isPrivate(PreInvoice $pf): bool
    {
        return ! $pf->company || ! $pf->company->vat_number;
    }
}
