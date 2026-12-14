<?php

namespace App\Services\Afrit6;

use App\Models\Afrit6\Statement;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\User;
use App\Services\Finance\PreInvoices;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Afrit 6 monthly statements: the bill of one contract month becomes a proforma in pre-invoicing.
 * Made by hand on the member's page, and automatically the day after each member's contract month ends.
 */
class Statements
{
    /** The statement of the contract month around $day; null when there is nothing to bill or it exists already. */
    public static function make(Member $member, Carbon $day, ?User $by = null): ?Statement
    {
        $bill = (new StatementBuilder($member))->build($day);
        if (! $bill['lines'] || Statement::where('member_id', $member->id)->whereDate('period_start', $bill['start']->toDateString())->exists()) {
            return null;
        }
        $statement = Statement::create([
            'member_id' => $member->id, 'company_id' => $member->company_id, 'period_start' => $bill['start'], 'period_end' => $bill['end'],
            'lines' => $bill['lines'], 'total_cents' => $bill['total_cents'], 'created_by_id' => $by?->id,
        ]);
        PreInvoices::make('afrit6', $statement, $by);
        AuditLog::record('afrit6.statement_created', $member, [
            'period' => $bill['start']->format('d/m/Y').' – '.$bill['end']->format('d/m/Y'), 'total' => Pricing::eur($statement->total_cents),
            'auto' => $by ? null : true,
        ], $by);

        return $statement;
    }

    /** The proforma of a statement (the latest one, cancelled or not). */
    public static function proforma(Statement $s): ?\App\Models\Finance\PreInvoice
    {
        return \App\Models\Finance\PreInvoice::where('source_type', 'afrit6')->where('source_id', $s->id)->latest('id')->first();
    }

    /** Can still be changed: not sent to the customer yet. */
    public static function open(Statement $s): bool
    {
        $pf = self::proforma($s);

        return ! $pf || in_array($pf->status, ['check', 'back', 'cancelled'], true);
    }

    /**
     * Fix a mistake before it is invoiced: the statement is made again from what is in the app now
     * (corrected places, dates, services), and its proforma follows. Nothing left to bill: it is not invoiced.
     */
    public static function recalculate(Statement $s, User $by): Statement
    {
        abort_unless(self::open($s), 409);
        $bill = (new StatementBuilder($s->member))->build($s->period_start);
        if (! $bill['lines']) {
            self::dontInvoice($s, __('workspace.statement.nothing_left'), $by);

            return $s;
        }
        $old = $s->total_cents;
        $s->update(['lines' => $bill['lines'], 'total_cents' => $bill['total_cents']]);
        PreInvoices::make('afrit6', $s, $by);
        AuditLog::record('afrit6.statement_recalculated', $s->member, [
            'period' => $s->period_start->format('d/m/Y').' – '.$s->period_end->format('d/m/Y'), 'total' => Pricing::eur($old).' → '.Pricing::eur($s->total_cents),
        ], $by);

        return $s;
    }

    /** Not invoiced at all (a customer's mistake, a test, a gesture): the proforma leaves pre-invoicing, with the reason. */
    public static function dontInvoice(Statement $s, string $reason, User $by): void
    {
        abort_unless(self::open($s), 409);
        $pf = self::proforma($s);
        if ($pf && ($pf->status !== 'cancelled' || ! $pf->no_invoice_reason)) {
            $pf->update(['status' => 'cancelled', 'no_invoice_reason' => $reason, 'cancelled_by_id' => $by->id, 'cancelled_at' => now()]);
            AuditLog::record('finance.pf_cancelled', $pf, ['reason' => $reason], $by);
        }
        AuditLog::record('afrit6.statement_not_invoiced', $s->member, ['period' => $s->period_start->format('d/m/Y').' – '.$s->period_end->format('d/m/Y'), 'reason' => $reason], $by);
    }

    /** Members whose contract month ends today and who have something on the bill: their statement is made tomorrow morning. */
    public static function endingToday(): \Illuminate\Support\Collection
    {
        return Member::with('company')->where('status', Member::ACTIVE)->get()->filter(function (Member $m) {
            try {
                $b = new StatementBuilder($m);
                [, $end] = $b->period(today());

                return $end->isToday() && $b->build(today())['lines'];
            } catch (Throwable) {
                return false;
            }
        })->values();
    }

    /** Every member whose contract month ended yesterday (or earlier, not billed yet in the last 7 days): the statement is made. */
    public static function monthly(?Carbon $today = null): int
    {
        $today = ($today ?? today())->copy()->startOfDay();
        $n = 0;
        foreach (Member::where('status', Member::ACTIVE)->get() as $m) {
            try {
                $builder = new StatementBuilder($m);
                for ($back = 1; $back <= 7; $back++) {
                    $day = $today->copy()->subDays($back);
                    [$start, $end] = $builder->period($day);
                    if ($end->isSameDay($day) && self::make($m, $day)) {
                        $n++;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Afrit 6 statement failed', ['member' => $m->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        Cache::put('afrit6.statements.ran', now()->toIso8601String(), 86400 * 7);

        return $n;
    }
}
