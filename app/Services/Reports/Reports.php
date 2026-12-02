<?php

namespace App\Services\Reports;

use App\Models\Afrit6\DeskRental;
use App\Models\Afrit6\Space;
use App\Models\Equipment\Item;
use App\Models\Factory\Booking;
use App\Models\Finance\PreInvoice;
use App\Models\Media\MessageSend;
use App\Models\ProductSales\SalesQuote;
use App\Models\Rental\Order;
use App\Models\Rental\OrderLine;
use App\Models\Rental\SubhireRequest;
use App\Models\Sales\Deal;
use App\Models\Sales\Quote;
use App\Models\Social\Account;
use App\Models\Social\Daily;
use App\Models\Social\Post;
use App\Models\Storage\StorageContract;
use App\Models\Storage\StoredPiece;
use App\Models\User;
use App\Models\Website\Chat;
use App\Models\Website\DownloadLog;
use App\Services\Website\WebActivity;
use App\Support\Charts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The reports for managers. Each report is a list of sections; a section holds blocks
 * (key figures, a written summary, charts, tables) that the same view draws on the
 * screen and in the PDF. Revenue = what went through pre-invoicing (invoiced or paid),
 * excl. VAT, on the invoice date — the same as Management.
 */
class Reports
{
    public const KEYS = ['business', 'sales', 'operations', 'media'];

    public const MODULES = ['dryhire', 'factory', 'sales', 'afrit6', 'warehouse'];

    public static function build(string $key, Period $p): array
    {
        return match ($key) {
            'business' => self::business($p),
            'sales' => self::sales($p),
            'operations' => self::operations($p),
            'media' => self::media($p),
        };
    }

    // ================================================================ Business

    public static function business(Period $p): array
    {
        $since = $p->lyFrom()->copy()->min(today()->subYear()->startOfYear());
        $all = PreInvoice::with(['company', 'member.company'])->whereIn('status', ['sent', 'paid'])->whereNotNull('invoice_date')
            ->whereDate('invoice_date', '>=', $since)->get();
        $cur = $all->filter(fn ($x) => $x->invoice_date->between($p->from, $p->to));
        $prev = $all->filter(fn ($x) => $x->invoice_date->between($p->lyFrom(), $p->lyTo()));
        $rev = (int) $cur->sum('net_cents');
        $revLy = (int) $prev->sum('net_cents');
        $cost = (int) $cur->sum('cost_cents');
        $margin = $rev > 0 ? ($rev - $cost) / $rev * 100 : null;
        $marginLy = $revLy > 0 ? ($revLy - (int) $prev->sum('cost_cents')) / $revLy * 100 : null;
        $unpaid = PreInvoice::where('status', 'sent')->get(['gross_cents', 'due_date']);
        $overdue = $unpaid->filter(fn ($x) => $x->due_date && $x->due_date->lt(today()));
        $fc = self::forecast($all);

        // Months of the period: this year against the same month last year.
        $months = $p->months();
        $sumIn = fn (Collection $c, Carbon $a, Carbon $b) => (int) $c->filter(fn ($x) => $x->invoice_date->between($a, $b))->sum('net_cents');
        $ty = array_map(fn ($m) => $sumIn($all, $m['from'], $m['to']), $months);
        $ly = array_map(fn ($m) => $sumIn($all, $m['from']->copy()->subYear(), $m['to']->copy()->subYear()), $months);
        $mPct = array_map(function ($m) use ($all) {
            $c = $all->filter(fn ($x) => $x->invoice_date->between($m['from'], $m['to']));
            $n = (int) $c->sum('net_cents');

            return $n > 0 ? round(($n - (int) $c->sum('cost_cents')) / $n * 100, 1) : null;
        }, $months);

        $mods = collect(self::MODULES)->map(fn ($m) => ['key' => $m, 'ty' => (int) $cur->where('module', $m)->sum('net_cents'), 'ly' => (int) $prev->where('module', $m)->sum('net_cents'),
            'cost' => (int) $cur->where('module', $m)->sum('cost_cents')])->filter(fn ($m) => $m['ty'] || $m['ly'])->sortByDesc('ty')->values();

        $key = fn ($x) => $x->company_id ? 'c'.$x->company_id : ($x->member_id ? 'm'.$x->member_id : null);
        $top = $cur->filter($key)->groupBy($key)->map(fn ($g, $k) => ['name' => $g->first()->customerName(), 'ty' => (int) $g->sum('net_cents'),
            'ly' => (int) $prev->filter(fn ($x) => $key($x) === $k)->sum('net_cents'), 'n' => $g->count()])->sortByDesc('ty')->take(10)->values();
        $customers = $cur->filter($key)->map($key)->unique()->count();
        $newCustomers = $cur->filter($key)->map($key)->unique()->reject(fn ($k) => $all->filter(fn ($x) => $key($x) === $k && $x->invoice_date->lt($p->from))->isNotEmpty())->count();

        $summary = [__('reports.business.s_revenue', ['amount' => self::eur($rev), 'period' => $p->label()]).' '.self::versus($rev, $revLy)];
        if ($margin !== null) {
            $summary[] = __('reports.business.s_margin', ['pct' => self::pct($margin)]).($marginLy !== null ? ' '.__('reports.vs_ly_points', ['diff' => self::signed($margin - $marginLy, 1)]) : '');
        }
        if ($mods->isNotEmpty()) {
            $best = $mods->first();
            $summary[] = __('reports.business.s_biggest', ['module' => __('reports.modules.'.$best['key']), 'pct' => self::pct($rev ? $best['ty'] / $rev * 100 : 0)]);
        }
        $summary[] = __('reports.business.s_forecast', ['year' => today()->year, 'amount' => self::eur($fc['total']), 'booked' => self::eur($fc['booked_total'])]).' '.self::versus($fc['total'], $fc['ly_total'], 'reports.vs_last_year_full');
        if ($overdue->isNotEmpty()) {
            $summary[] = __('reports.business.s_overdue', ['amount' => self::eur((int) $overdue->sum('gross_cents')), 'n' => $overdue->count()]);
        }

        return [
            'title' => __('reports.business.title'),
            'sections' => [
                ['title' => __('reports.summary'), 'blocks' => [
                    ['type' => 'kpis', 'items' => [
                        self::kpi(__('reports.business.k_revenue'), self::eur($rev), self::change($rev, $revLy)),
                        self::kpi(__('reports.business.k_margin'), $margin !== null ? self::pct($margin) : '—', $marginLy !== null && $margin !== null ? [self::signed($margin - $marginLy, 1).' pt', $margin >= $marginLy] : null),
                        self::kpi(__('reports.business.k_invoices'), (string) $cur->count(), null, __('reports.business.k_avg', ['amount' => self::eur($cur->count() ? intdiv($rev, $cur->count()) : 0)])),
                        self::kpi(__('reports.business.k_customers'), (string) $customers, null, trans_choice('reports.business.k_new', $newCustomers, ['n' => $newCustomers])),
                        self::kpi(__('reports.business.k_forecast', ['year' => today()->year]), self::eur($fc['total']), self::change($fc['total'], $fc['ly_total'])),
                        self::kpi(__('reports.business.k_unpaid'), self::eur((int) $unpaid->sum('gross_cents')), null, __('reports.business.k_overdue', ['amount' => self::eur((int) $overdue->sum('gross_cents'))])),
                    ]],
                    ['type' => 'text', 'lines' => $summary],
                ]],
                ['title' => __('reports.business.t_months'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::bars(array_column($months, 'label'), [
                        ['name' => __('reports.this_period'), 'values' => $ty],
                        ['name' => __('reports.last_year'), 'values' => $ly, 'color' => '#b9c0b9'],
                    ], ['money' => true])],
                    ['type' => 'chart', 'title' => __('reports.business.t_margin'), 'svg' => Charts::lines(array_column($months, 'label'), [['name' => __('reports.business.k_margin'), 'values' => $mPct]], ['height' => 170])],
                ]],
                ['title' => __('reports.business.t_forecast', ['year' => today()->year]), 'blocks' => [
                    ['type' => 'text', 'lines' => [__('reports.business.forecast_how', ['growth' => self::signed(($fc['growth'] - 1) * 100, 0)])]],
                    ['type' => 'chart', 'svg' => Charts::lines($fc['labels'], [
                        ['name' => __('reports.business.actual'), 'values' => $fc['actual_cum']],
                        ['name' => __('reports.business.forecast'), 'values' => $fc['forecast_cum'], 'dashed' => true],
                        ['name' => __('reports.last_year'), 'values' => $fc['ly_cum'], 'color' => '#b9c0b9', 'faint' => true],
                    ], ['money' => true])],
                    ['type' => 'table', 'head' => [__('reports.month'), __('reports.business.actual'), __('reports.business.booked'), __('reports.business.forecast'), __('reports.last_year')], 'num' => [1, 2, 3, 4],
                        'rows' => array_map(fn ($i) => [$fc['labels'][$i], $fc['actual'][$i] !== null ? self::eur($fc['actual'][$i]) : '', $fc['booked'][$i] ? self::eur($fc['booked'][$i]) : '', $fc['forecast'][$i] !== null ? self::eur($fc['forecast'][$i]) : '', self::eur($fc['ly'][$i])], range(0, 11)),
                        'foot' => [__('reports.total'), self::eur($fc['actual_total']), self::eur($fc['booked_total']), self::eur($fc['total']), self::eur($fc['ly_total'])]],
                ]],
                ['title' => __('reports.business.t_modules'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::share($mods->map(fn ($m) => ['label' => __('reports.modules.'.$m['key']), 'value' => $m['ty']])->all())],
                    ['type' => 'table', 'head' => [__('reports.business.module'), __('reports.this_period'), __('reports.last_year'), __('reports.change'), __('reports.business.k_margin')], 'num' => [1, 2, 3, 4],
                        'rows' => $mods->map(fn ($m) => [__('reports.modules.'.$m['key']), self::eur($m['ty']), self::eur($m['ly']), self::change($m['ty'], $m['ly'])[0] ?? '—', $m['ty'] ? self::pct(($m['ty'] - $m['cost']) / $m['ty'] * 100) : '—'])->all()],
                ]],
                ['title' => __('reports.business.t_customers'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::hbars($top->map(fn ($t) => ['label' => $t['name'], 'value' => $t['ty'], 'shown' => self::eur($t['ty'])])->all())],
                    ['type' => 'table', 'head' => [__('reports.customer'), __('reports.business.k_invoices'), __('reports.this_period'), __('reports.last_year'), __('reports.change')], 'num' => [1, 2, 3, 4],
                        'rows' => $top->map(fn ($t) => [$t['name'], $t['n'], self::eur($t['ty']), self::eur($t['ly']), self::change($t['ty'], $t['ly'])[0] ?? '—'])->all()],
                ]],
            ],
        ];
    }

    /**
     * This year month by month: what is invoiced, what is booked but not invoiced yet, and a
     * forecast for the months to come: last year's month × this year's growth so far, never
     * less than what is already booked for that month.
     */
    public static function forecast(Collection $invoices): array
    {
        $year = today()->year;
        $now = today()->month;
        $inMonth = fn (int $y, int $m) => (int) $invoices->filter(fn ($x) => $x->invoice_date->year === $y && $x->invoice_date->month === $m)->sum('net_cents');
        $actual = $ly = $booked = $forecast = [];
        foreach (range(1, 12) as $m) {
            $ly[] = $inMonth($year - 1, $m);
            $actual[] = $m <= $now ? $inMonth($year, $m) : null;
        }
        $tyYtd = array_sum(array_slice(array_map('intval', $actual), 0, $now - 1)) ?: array_sum(array_map('intval', $actual));
        $lyYtd = array_sum(array_slice($ly, 0, max(1, $now - 1)));
        $growth = $lyYtd > 0 ? max(0.5, min(2.0, $tyYtd / $lyYtd)) : 1.0;

        // Booked, not invoiced yet: approved rental orders, confirmed Factory dates, accepted
        // sales quotes not delivered, and the Afrit 6 desks running each month.
        $invoicedOrders = PreInvoice::where('source_type', 'order')->where('status', '!=', 'cancelled')->pluck('source_id')->all();
        $orders = Order::where('status', 'approved')->whereYear('out_from', $year)->whereNotIn('id', $invoicedOrders)->get(['out_from', 'net_cents']);
        $factory = Booking::with('quote')->whereIn('status', ['confirmed'])->whereYear('start_date', $year)->get();
        $salesOpen = SalesQuote::whereIn('status', ['accepted', 'confirmed'])->get(['net_cents', 'answered_at', 'confirmed_at']);
        foreach (range(1, 12) as $m) {
            $b = (int) $orders->filter(fn ($o) => $o->out_from->month === $m)->sum('net_cents')
                + (int) $factory->filter(fn ($f) => $f->start_date->month === $m)->sum(fn ($f) => (int) ($f->quote?->net_cents ?? 0));
            if ($m >= $now) {
                $day = Carbon::create($year, $m, 15);
                $b += (int) DeskRental::activeOn($day)->sum('monthly_price_cents');
            }
            if ($m === $now) {
                $b += (int) $salesOpen->sum('net_cents');
            }
            $booked[] = $m >= $now ? $b : 0;
        }
        foreach (range(1, 12) as $m) {
            $i = $m - 1;
            $forecast[] = match (true) {
                $m < $now => null,
                $m === $now => max((int) $actual[$i], (int) round(max($ly[$i] * $growth, $booked[$i]))),
                default => (int) round(max($ly[$i] * $growth, $booked[$i])),
            };
        }
        $cum = function (array $v) {
            $t = 0;

            return array_map(function ($x) use (&$t) {
                if ($x === null) {
                    return null;
                }
                $t += $x;

                return $t;
            }, $v);
        };
        $actualCum = $cum(array_map(fn ($v, $i) => $i < $now - 1 ? $v : ($i === $now - 1 ? $v : null), $actual, array_keys($actual)));
        // The forecast line starts where the actual line stops (end of last month).
        $start = $now > 1 ? (int) $actualCum[$now - 2] : 0;
        $fcCum = array_fill(0, 12, null);
        if ($now > 1) {
            $fcCum[$now - 2] = $start;
        }
        $t = $start;
        foreach (range($now, 12) as $m) {
            $t += $forecast[$m - 1];
            $fcCum[$m - 1] = $t;
        }
        $done = array_sum(array_map('intval', array_slice($actual, 0, $now - 1)));

        return [
            'labels' => array_map(fn ($m) => Carbon::create($year, $m, 1)->translatedFormat('M'), range(1, 12)),
            'actual' => $actual, 'ly' => $ly, 'booked' => $booked, 'forecast' => $forecast, 'growth' => $growth,
            'actual_cum' => $actualCum, 'forecast_cum' => $fcCum, 'ly_cum' => $cum($ly),
            'actual_total' => array_sum(array_map('intval', $actual)), 'booked_total' => array_sum($booked),
            'total' => $done + array_sum(array_map('intval', array_slice($forecast, $now - 1))), 'ly_total' => array_sum($ly),
        ];
    }

    // ================================================================ Sales

    public static function sales(Period $p): array
    {
        $closed = Deal::whereIn('stage', ['won', 'lost', 'disqualified'])->whereBetween('closed_at', [$p->from, $p->to])->get();
        $closedLy = Deal::whereIn('stage', ['won', 'lost', 'disqualified'])->whereBetween('closed_at', [$p->lyFrom(), $p->lyTo()])->get(['stage', 'value_cents']);
        $won = $closed->where('stage', 'won');
        $decided = $closed->whereIn('stage', ['won', 'lost']);
        $rate = $decided->count() ? $won->count() / $decided->count() * 100 : null;
        $rateLy = $closedLy->whereIn('stage', ['won', 'lost'])->count() ? $closedLy->where('stage', 'won')->count() / $closedLy->whereIn('stage', ['won', 'lost'])->count() * 100 : null;
        $created = Deal::whereBetween('created_at', [$p->from, $p->to])->get(['id', 'source', 'module', 'created_at']);
        $open = Deal::open()->get(['id', 'stage', 'value_cents', 'owner_id', 'event_start', 'module']);
        $days = $won->filter(fn ($d) => $d->closed_at && $d->created_at && $d->closed_at->gte($d->created_at))->map(fn ($d) => $d->created_at->diffInDays($d->closed_at));

        $quotes = Quote::where('status', '!=', 'replaced')->whereBetween('sent_at', [$p->from, $p->to])->get(['status', 'net_cents', 'sent_at', 'answered_at']);
        $squotes = SalesQuote::whereBetween('sent_at', [$p->from, $p->to])->get(['status', 'net_cents', 'sent_at']);
        $qAcc = $quotes->where('status', 'accepted');
        $sAcc = $squotes->whereIn('status', ['accepted', 'confirmed', 'delivered']);

        $months = $p->months();
        $inM = fn (Collection $c, string $field, array $m) => $c->filter(fn ($x) => $x->{$field} && $x->{$field}->between($m['from'], $m['to']));
        $wonPerM = array_map(fn ($m) => (int) $inM($won, 'closed_at', $m)->sum('value_cents'), $months);
        $lostPerM = array_map(fn ($m) => (int) $inM($closed->where('stage', 'lost'), 'closed_at', $m)->sum('value_cents'), $months);
        $sentPerM = array_map(fn ($m) => $inM($quotes, 'sent_at', $m)->count() + $inM($squotes, 'sent_at', $m)->count(), $months);
        $accPerM = array_map(fn ($m) => $inM($qAcc, 'sent_at', $m)->count() + $inM($sAcc, 'sent_at', $m)->count(), $months);

        $stages = collect(['new', 'qualified', 'proposal', 'negotiation'])->map(fn ($s) => ['stage' => $s, 'n' => $open->where('stage', $s)->count(),
            'cents' => (int) $open->where('stage', $s)->sum('value_cents'), 'weighted' => (int) round($open->where('stage', $s)->sum('value_cents') * Deal::PROBABILITY[$s] / 100)]);
        $lost = $closed->where('stage', 'lost')->groupBy(fn ($d) => $d->lost_reason ?: 'none')->map->count()->sortDesc();
        $sources = $created->groupBy(fn ($d) => $d->source ?: 'other')->map->count()->sortDesc();

        // The coming 6 months: weighted value of open deals by event month.
        $ahead = collect(range(0, 5))->map(fn ($i) => today()->copy()->startOfMonth()->addMonthsNoOverflow($i));
        $aheadSeries = collect(['new', 'qualified', 'proposal', 'negotiation'])->map(fn ($s, $k) => ['name' => __('deals.stages.'.$s),
            'values' => $ahead->map(fn ($m) => (int) round($open->where('stage', $s)->filter(fn ($d) => $d->event_start && $d->event_start->isSameMonth($m))->sum('value_cents') * Deal::PROBABILITY[$s] / 100))->all()])->values()->all();
        $noDate = (int) round($open->filter(fn ($d) => ! $d->event_start || $d->event_start->lt(today()->startOfMonth()))->sum(fn ($d) => $d->value_cents * Deal::PROBABILITY[$d->stage] / 100));

        $people = User::where('is_commercial', true)->orderBy('first_name')->get();
        $reps = $people->map(fn ($u) => [$u->name, $won->where('owner_id', $u->id)->count(), self::eur((int) $won->where('owner_id', $u->id)->sum('value_cents')),
            ($dec = $decided->where('owner_id', $u->id)->count()) ? self::pct($won->where('owner_id', $u->id)->count() / $dec * 100) : '—',
            self::eur((int) $open->where('owner_id', $u->id)->sum('value_cents'))])->all();

        $summary = [
            trans_choice('reports.sales.s_won', $won->count(), ['n' => $won->count(), 'amount' => self::eur((int) $won->sum('value_cents'))]).($rate !== null ? ' '.__('reports.sales.s_rate', ['pct' => self::pct($rate)]) : ''),
            trans_choice('reports.sales.s_pipeline', $open->count(), ['n' => $open->count(), 'amount' => self::eur((int) $open->sum('value_cents')), 'weighted' => self::eur($stages->sum('weighted'))]),
        ];
        if ($lost->isNotEmpty()) {
            $summary[] = __('reports.sales.s_lost', ['reason' => self::lostLabel($lost->keys()->first()), 'n' => $lost->first()]);
        }
        if ($days->isNotEmpty()) {
            $summary[] = __('reports.sales.s_days', ['n' => (int) round($days->avg())]);
        }

        return [
            'title' => __('reports.sales.title'),
            'sections' => [
                ['title' => __('reports.summary'), 'blocks' => [
                    ['type' => 'kpis', 'items' => [
                        self::kpi(__('reports.sales.k_won'), self::eur((int) $won->sum('value_cents')), self::change((int) $won->sum('value_cents'), (int) $closedLy->where('stage', 'won')->sum('value_cents')), trans_choice('reports.sales.k_deals', $won->count(), ['n' => $won->count()])),
                        self::kpi(__('reports.sales.k_rate'), $rate !== null ? self::pct($rate) : '—', $rate !== null && $rateLy !== null ? [self::signed($rate - $rateLy, 0).' pt', $rate >= $rateLy] : null),
                        self::kpi(__('reports.sales.k_new'), (string) $created->count(), null),
                        self::kpi(__('reports.sales.k_quotes'), (string) ($quotes->count() + $squotes->count()), null, __('reports.sales.k_accepted', ['n' => $qAcc->count() + $sAcc->count()])),
                        self::kpi(__('reports.sales.k_pipeline'), self::eur((int) $open->sum('value_cents')), null, __('reports.sales.k_weighted', ['amount' => self::eur($stages->sum('weighted'))])),
                        self::kpi(__('reports.sales.k_days'), $days->isNotEmpty() ? (string) (int) round($days->avg()) : '—', null, __('reports.sales.k_days_s')),
                    ]],
                    ['type' => 'text', 'lines' => $summary],
                ]],
                ['title' => __('reports.sales.t_won_lost'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::bars(array_column($months, 'label'), [
                        ['name' => __('reports.sales.won'), 'values' => $wonPerM],
                        ['name' => __('reports.sales.lost'), 'values' => $lostPerM, 'color' => '#c2555a'],
                    ], ['money' => true])],
                    ['type' => 'chart', 'title' => __('reports.sales.t_quotes'), 'svg' => Charts::bars(array_column($months, 'label'), [
                        ['name' => __('reports.sales.sent'), 'values' => $sentPerM, 'color' => '#2f6fb5'],
                        ['name' => __('reports.sales.accepted'), 'values' => $accPerM, 'color' => Charts::PALETTE[0]],
                    ], ['height' => 190])],
                ]],
                ['title' => __('reports.sales.t_pipeline'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::hbars($stages->map(fn ($s) => ['label' => __('deals.stages.'.$s['stage']).' ('.$s['n'].')', 'value' => $s['cents'], 'shown' => self::eur($s['cents']).' · '.Deal::PROBABILITY[$s['stage']].'%'])->all(), ['color' => '#2f6fb5'])],
                    ['type' => 'table', 'head' => [__('reports.sales.stage'), __('reports.sales.deals'), __('reports.sales.value'), __('reports.sales.chance'), __('reports.sales.weighted')], 'num' => [1, 2, 3, 4],
                        'rows' => $stages->map(fn ($s) => [__('deals.stages.'.$s['stage']), $s['n'], self::eur($s['cents']), Deal::PROBABILITY[$s['stage']].'%', self::eur($s['weighted'])])->all(),
                        'foot' => [__('reports.total'), $stages->sum('n'), self::eur($stages->sum('cents')), '', self::eur($stages->sum('weighted'))]],
                ]],
                ['title' => __('reports.sales.t_ahead'), 'blocks' => [
                    ['type' => 'text', 'lines' => [__('reports.sales.ahead_how').($noDate ? ' '.__('reports.sales.ahead_nodate', ['amount' => self::eur($noDate)]) : '')]],
                    ['type' => 'chart', 'svg' => Charts::bars($ahead->map(fn ($m) => $m->translatedFormat('M y'))->all(), $aheadSeries, ['money' => true, 'stacked' => true])],
                ]],
                ['title' => __('reports.sales.t_why'), 'blocks' => array_values(array_filter([
                    $lost->isNotEmpty() ? ['type' => 'chart', 'title' => __('reports.sales.t_lost'), 'svg' => Charts::hbars($lost->map(fn ($n, $r) => ['label' => self::lostLabel($r), 'value' => $n])->values()->all(), ['color' => '#c2555a'])] : null,
                    $sources->isNotEmpty() ? ['type' => 'chart', 'title' => __('reports.sales.t_sources'), 'svg' => Charts::share($sources->map(fn ($n, $s) => ['label' => __('deals.sources.'.$s), 'value' => $n])->values()->all())] : null,
                    $lost->isEmpty() && $sources->isEmpty() ? ['type' => 'text', 'lines' => [__('reports.no_data')]] : null,
                ]))],
                ['title' => __('reports.sales.t_people'), 'blocks' => [
                    ['type' => 'table', 'head' => [__('reports.sales.person'), __('reports.sales.won'), __('reports.sales.value'), __('reports.sales.k_rate'), __('reports.sales.k_pipeline')], 'num' => [1, 2, 3, 4], 'rows' => $reps],
                ]],
            ],
        ];
    }

    // ================================================================ Operations

    public static function operations(Period $p): array
    {
        $orders = Order::where('status', 'approved')->whereBetween('out_from', [$p->from, $p->to])->get(['id', 'out_from', 'out_until', 'net_cents']);
        $ordersLy = Order::where('status', 'approved')->whereBetween('out_from', [$p->lyFrom(), $p->lyTo()])->get(['id', 'net_cents']);
        $lines = OrderLine::whereIn('order_id', $orders->pluck('id'))->where('kind', 'item')->whereNotNull('item_id')->get(['order_id', 'item_id', 'name', 'qty', 'own_qty', 'amount_cents']);
        $byItem = $lines->groupBy('item_id')->map(fn ($g) => ['name' => $g->first()->name, 'cents' => (int) $g->sum('amount_cents'), 'qty' => (float) $g->sum('qty'), 'orders' => $g->pluck('order_id')->unique()->count()]);
        $topRevenue = $byItem->sortByDesc('cents')->take(10)->values();

        // Use of our own pieces: piece-days out against piece-days in the period (serial items).
        $items = Item::whereIn('id', $byItem->keys())->where('serial', true)->withCount(['assets' => fn ($q) => $q->where('status', '!=', 'retired')])->get(['id', 'number', 'name']);
        $periodDays = $p->days();
        $orderById = $orders->keyBy('id');
        $use = $items->filter(fn ($i) => $i->assets_count > 0)->map(function ($i) use ($lines, $orderById, $p, $periodDays) {
            $pieceDays = 0;
            foreach ($lines->where('item_id', $i->id) as $l) {
                $o = $orderById[$l->order_id];
                $a = $o->out_from->max($p->from);
                $b = ($o->out_until ?? $o->out_from)->min($p->to);
                $d = $a->lte($b) ? $a->copy()->startOfDay()->diffInDays($b->copy()->startOfDay()) + 1 : 0;
                $pieceDays += $d * (int) ($l->own_qty ?? $l->qty);
            }

            return ['name' => $i->number.' · '.$i->name, 'pct' => min(100, $pieceDays / max(1, $i->assets_count * $periodDays) * 100), 'pieces' => $i->assets_count];
        })->sortByDesc('pct')->take(10)->values();

        $subs = SubhireRequest::with('supplier')->where('status', 'accepted')->whereBetween('delivery_at', [$p->from, $p->to])->get(['id', 'supplier_id', 'delivery_at', 'total_cents']);
        $months = $p->months();
        $ordPerM = array_map(fn ($m) => (int) $orders->filter(fn ($o) => $o->out_from->between($m['from'], $m['to']))->sum('net_cents'), $months);
        $subPerM = array_map(fn ($m) => (int) $subs->filter(fn ($s) => $s->delivery_at->between($m['from'], $m['to']))->sum('total_cents'), $months);
        $partners = $subs->groupBy('supplier_id')->map(fn ($g) => ['name' => $g->first()->supplier?->name ?? '—', 'cents' => (int) $g->sum('total_cents'), 'n' => $g->count()])->sortByDesc('cents')->take(5)->values();

        $book = Booking::with('quote')->whereBetween('start_date', [$p->from, $p->to])->get();
        $bookDays = fn (Collection $c) => (int) $c->sum(fn ($b) => (int) $b->days + (int) $b->buildup_days + (int) $b->breakdown_days);
        $conf = $book->whereIn('status', ['confirmed', 'done']);
        $occ = $periodDays ? $bookDays($conf) / $periodDays * 100 : 0;
        $facPerM = array_map(fn ($m) => [$bookDays($conf->filter(fn ($b) => $b->start_date->between($m['from'], $m['to']))), $bookDays($book->where('status', 'option')->filter(fn ($b) => $b->start_date->between($m['from'], $m['to'])))], $months);

        $desks = Space::desks()->pluck('id');
        $deskPerM = array_map(fn ($m) => DeskRental::activeOn($m['to']->copy()->min(today()))->whereIn('space_id', $desks)->distinct('space_id')->count('space_id'), $months);
        $deskNow = DeskRental::activeOn(today())->whereIn('space_id', $desks)->distinct('space_id')->count('space_id');
        $mrr = (int) DeskRental::activeOn(today())->sum('monthly_price_cents');
        $contracts = StorageContract::where('status', 'active')->count();
        $stored = StoredPiece::where('status', 'in')->count();

        // The coming 3 months: what is already booked.
        $next = collect(range(0, 2))->map(fn ($i) => today()->copy()->startOfMonth()->addMonthsNoOverflow($i));
        $nextRows = $next->map(fn ($m) => [$m->translatedFormat('F Y'),
            Order::whereIn('status', ['allocation', 'approved'])->whereYear('out_from', $m->year)->whereMonth('out_from', $m->month)->count(),
            self::eur((int) Order::whereIn('status', ['allocation', 'approved'])->whereYear('out_from', $m->year)->whereMonth('out_from', $m->month)->sum('net_cents')),
            $bookDays(Booking::where('status', 'confirmed')->whereYear('start_date', $m->year)->whereMonth('start_date', $m->month)->get()),
            $bookDays(Booking::where('status', 'option')->whereYear('start_date', $m->year)->whereMonth('start_date', $m->month)->get()),
        ])->all();

        $summary = [trans_choice('reports.operations.s_orders', $orders->count(), ['n' => $orders->count(), 'amount' => self::eur((int) $orders->sum('net_cents'))]).' '.self::versus((int) $orders->sum('net_cents'), (int) $ordersLy->sum('net_cents'))];
        if ($subs->isNotEmpty()) {
            $summary[] = __('reports.operations.s_subhire', ['amount' => self::eur((int) $subs->sum('total_cents')), 'pct' => self::pct($orders->sum('net_cents') ? $subs->sum('total_cents') / $orders->sum('net_cents') * 100 : 0)]);
        }
        if ($use->isNotEmpty()) {
            $summary[] = __('reports.operations.s_use', ['item' => $use->first()['name'], 'pct' => self::pct($use->first()['pct'])]);
        }
        $summary[] = __('reports.operations.s_factory', ['n' => $conf->count(), 'days' => $bookDays($conf), 'pct' => self::pct($occ)]);
        $summary[] = __('reports.operations.s_afrit6', ['n' => $deskNow, 'total' => $desks->count(), 'amount' => self::eur($mrr)]);

        return [
            'title' => __('reports.operations.title'),
            'sections' => [
                ['title' => __('reports.summary'), 'blocks' => [
                    ['type' => 'kpis', 'items' => [
                        self::kpi(__('reports.operations.k_orders'), (string) $orders->count(), self::change($orders->count(), $ordersLy->count())),
                        self::kpi(__('reports.operations.k_order_value'), self::eur((int) $orders->sum('net_cents')), self::change((int) $orders->sum('net_cents'), (int) $ordersLy->sum('net_cents'))),
                        self::kpi(__('reports.operations.k_subhire'), self::eur((int) $subs->sum('total_cents')), null, trans_choice('reports.operations.k_sub_n', $subs->count(), ['n' => $subs->count()])),
                        self::kpi(__('reports.operations.k_factory'), self::pct($occ), null, __('reports.operations.k_factory_s', ['n' => $bookDays($conf)])),
                        self::kpi(__('reports.operations.k_desks'), $deskNow.' / '.$desks->count(), null, __('reports.operations.k_mrr', ['amount' => self::eur($mrr)])),
                        self::kpi(__('reports.operations.k_storage'), (string) $stored, null, trans_choice('reports.operations.k_contracts', $contracts, ['n' => $contracts])),
                    ]],
                    ['type' => 'text', 'lines' => $summary],
                ]],
                ['title' => __('reports.operations.t_dryhire'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::bars(array_column($months, 'label'), [
                        ['name' => __('reports.operations.k_order_value'), 'values' => $ordPerM],
                        ['name' => __('reports.operations.k_subhire'), 'values' => $subPerM, 'color' => '#e08a1e'],
                    ], ['money' => true])],
                    $topRevenue->isNotEmpty() ? ['type' => 'chart', 'title' => __('reports.operations.t_top'), 'svg' => Charts::hbars($topRevenue->map(fn ($t) => ['label' => $t['name'], 'value' => $t['cents'], 'shown' => self::eur($t['cents'])])->all())] : ['type' => 'text', 'lines' => [__('reports.no_data')]],
                ]],
                ['title' => __('reports.operations.t_use'), 'blocks' => $use->isNotEmpty() ? [
                    ['type' => 'text', 'lines' => [__('reports.operations.use_how')]],
                    ['type' => 'chart', 'svg' => Charts::hbars($use->map(fn ($u) => ['label' => $u['name'], 'value' => $u['pct'], 'shown' => self::pct($u['pct']).' · '.trans_choice('reports.operations.pieces', $u['pieces'], ['n' => $u['pieces']])])->all(), ['color' => '#1f8a8a'])],
                ] : [['type' => 'text', 'lines' => [__('reports.no_data')]]]],
                ['title' => __('reports.operations.t_partners'), 'blocks' => $partners->isNotEmpty() ? [
                    ['type' => 'table', 'head' => [__('reports.operations.partner'), __('reports.operations.requests'), __('reports.operations.amount')], 'num' => [1, 2],
                        'rows' => $partners->map(fn ($x) => [$x['name'], $x['n'], self::eur($x['cents'])])->all()],
                ] : [['type' => 'text', 'lines' => [__('reports.no_data')]]]],
                ['title' => __('reports.operations.t_factory'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::bars(array_column($months, 'label'), [
                        ['name' => __('reports.operations.confirmed_days'), 'values' => array_column($facPerM, 0)],
                        ['name' => __('reports.operations.option_days'), 'values' => array_column($facPerM, 1), 'color' => '#9fd18a'],
                    ], ['stacked' => true, 'height' => 200])],
                ]],
                ['title' => __('reports.operations.t_afrit6'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::lines(array_column($months, 'label'), [['name' => __('reports.operations.k_desks'), 'values' => $deskPerM]], ['height' => 180])],
                ]],
                ['title' => __('reports.operations.t_next'), 'blocks' => [
                    ['type' => 'table', 'head' => [__('reports.month'), __('reports.operations.k_orders'), __('reports.operations.k_order_value'), __('reports.operations.confirmed_days'), __('reports.operations.option_days')], 'num' => [1, 2, 3, 4], 'rows' => $nextRows],
                ]],
            ],
        ];
    }

    // ================================================================ Media

    public static function media(Period $p): array
    {
        $accounts = Account::whereIn('status', ['connected', 'error', 'expired'])->orderBy('platform')->get();
        $months = $p->months();
        $daily = Daily::whereIn('account_id', $accounts->pluck('id'))->whereBetween('date', [$p->from->copy()->subMonth(), $p->to])->orderBy('date')->get();
        // Followers on a day: the last count up to that day (or the first one we have, before the account was synced).
        $followersAt = fn ($accId, Carbon $day) => (int) optional($daily->where('account_id', $accId)->filter(fn ($d) => Carbon::parse($d->date)->lte($day))->last()
            ?? $daily->where('account_id', $accId)->first())->followers;
        $platformRows = [];
        $followSeries = [];
        $reachPerM = [];
        foreach ($accounts->values() as $k => $a) {
            $start = $followersAt($a->id, $p->from);
            $end = $followersAt($a->id, $p->to->copy()->min(today()));
            $d = $daily->where('account_id', $a->id)->filter(fn ($x) => Carbon::parse($x->date)->between($p->from, $p->to));
            $platformRows[] = [__('social.platforms.'.$a->platform), $a->name, number_format($end, 0, ',', '.'), self::signed($end - $start, 0), number_format((int) $d->sum('reach'), 0, ',', '.'), number_format((int) $d->sum('engagements'), 0, ',', '.')];
            $followSeries[] = ['name' => __('social.platforms.'.$a->platform), 'values' => array_map(fn ($m) => $m['from']->gt(today()) ? null : $followersAt($a->id, $m['to']->copy()->min(today())), $months)];
            $reachPerM[] = ['name' => __('social.platforms.'.$a->platform), 'values' => array_map(fn ($m) => (int) $daily->where('account_id', $a->id)->filter(fn ($x) => Carbon::parse($x->date)->between($m['from'], $m['to']))->sum('reach'), $months)];
        }
        $totalNow = array_sum(array_map(fn ($a) => $followersAt($a->id, today()), $accounts->all()));
        $totalStart = array_sum(array_map(fn ($a) => $followersAt($a->id, $p->from), $accounts->all()));

        // Followers forecast: the average growth per month in the period, for 3 more months.
        $tot = array_map(fn ($i) => array_sum(array_map(fn ($s) => (int) ($s['values'][$i] ?? 0), $followSeries)), array_keys($months));
        $reached = array_values(array_filter($tot, fn ($v, $i) => $months[$i]['from']->lte(today()), ARRAY_FILTER_USE_BOTH));
        $perMonth = count($reached) > 1 ? ($reached[count($reached) - 1] - $reached[0]) / (count($reached) - 1) : 0;
        $fLabels = array_merge(array_column($months, 'label'), array_map(fn ($i) => today()->copy()->startOfMonth()->addMonthsNoOverflow($i)->translatedFormat('M y'), [1, 2, 3]));
        $actualLine = array_merge($tot, [null, null, null]);
        $fcLine = array_fill(0, count($fLabels), null);
        $lastIdx = count($reached) - 1;
        if ($lastIdx >= 0) {
            $fcLine[$lastIdx] = $reached[$lastIdx];
            foreach ([1, 2, 3] as $j) {
                $fcLine[count($months) - 1 + $j] = (int) round($reached[$lastIdx] + $perMonth * ($j + (count($months) - 1 - $lastIdx)));
            }
        }

        $posts = Post::with('account')->whereBetween('published_at', [$p->from, $p->to])->get();
        $eng = fn ($x) => (int) $x->likes + (int) $x->comments + (int) $x->shares + (int) $x->saves;
        $topPosts = $posts->sortByDesc($eng)->take(5)->values();
        $postsPerM = array_map(fn ($m) => $posts->filter(fn ($x) => $x->published_at->between($m['from'], $m['to']))->count(), $months);

        $chats = Chat::whereBetween('created_at', [$p->from, $p->to])->get(['created_at']);
        $downloads = DownloadLog::whereBetween('created_at', [$p->from, $p->to])->get(['created_at']);
        $mails = MessageSend::with('message:id,kind')->where('status', 'sent')->whereBetween('sent_at', [$p->from, $p->to])->get(['message_id', 'sent_at']);
        $mailKinds = $mails->groupBy(fn ($m) => $m->message?->kind ?? 'newsletter')->map->count()->sortDesc();
        $webDays = min(90, max(7, $p->days()));
        $web = WebActivity::overview($webDays);

        $summary = [__('reports.media.s_followers', ['n' => number_format($totalNow, 0, ',', '.'), 'diff' => self::signed($totalNow - $totalStart, 0)])];
        if ($perMonth) {
            $summary[] = __('reports.media.s_forecast', ['n' => number_format((int) round($totalNow + 3 * $perMonth), 0, ',', '.'), 'per' => self::signed($perMonth, 0)]);
        }
        $summary[] = trans_choice('reports.media.s_posts', $posts->count(), ['n' => $posts->count(), 'eng' => number_format($posts->sum($eng), 0, ',', '.')]);
        $summary[] = __('reports.media.s_web', ['days' => $webDays, 'visitors' => number_format($web['visitors'], 0, ',', '.'), 'views' => number_format($web['views'], 0, ',', '.')]);
        $summary[] = __('reports.media.s_contact', ['chats' => $chats->count(), 'downloads' => $downloads->count(), 'mails' => $mails->count()]);

        return [
            'title' => __('reports.media.title'),
            'sections' => [
                ['title' => __('reports.summary'), 'blocks' => [
                    ['type' => 'kpis', 'items' => [
                        self::kpi(__('reports.media.k_followers'), number_format($totalNow, 0, ',', '.'), [self::signed($totalNow - $totalStart, 0), $totalNow >= $totalStart]),
                        self::kpi(__('reports.media.k_posts'), (string) $posts->count(), null, __('reports.media.k_eng', ['n' => number_format($posts->sum($eng), 0, ',', '.')])),
                        self::kpi(__('reports.media.k_visitors'), number_format($web['visitors'], 0, ',', '.'), null, __('reports.media.k_last_days', ['n' => $webDays])),
                        self::kpi(__('reports.media.k_chats'), (string) $chats->count(), null),
                        self::kpi(__('reports.media.k_downloads'), (string) $downloads->count(), null),
                        self::kpi(__('reports.media.k_mails'), number_format($mails->count(), 0, ',', '.'), null),
                    ]],
                    ['type' => 'text', 'lines' => $summary],
                ]],
                ['title' => __('reports.media.t_followers'), 'blocks' => $accounts->isNotEmpty() ? [
                    ['type' => 'chart', 'svg' => Charts::lines(array_column($months, 'label'), $followSeries)],
                    ['type' => 'table', 'head' => [__('reports.media.platform'), __('reports.media.account'), __('reports.media.k_followers'), __('reports.change'), __('reports.media.reach'), __('reports.media.engagements')], 'num' => [2, 3, 4, 5], 'rows' => $platformRows],
                ] : [['type' => 'text', 'lines' => [__('reports.media.no_accounts')]]]],
                ['title' => __('reports.media.t_forecast'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::lines($fLabels, [
                        ['name' => __('reports.media.k_followers'), 'values' => $actualLine],
                        ['name' => __('reports.business.forecast'), 'values' => $fcLine, 'dashed' => true],
                    ], ['height' => 200])],
                ]],
                ['title' => __('reports.media.t_reach'), 'blocks' => [
                    ['type' => 'chart', 'svg' => Charts::bars(array_column($months, 'label'), $reachPerM ?: [['name' => __('reports.media.reach'), 'values' => []]], ['stacked' => true])],
                    ['type' => 'chart', 'title' => __('reports.media.t_posts'), 'svg' => Charts::bars(array_column($months, 'label'), [['name' => __('reports.media.k_posts'), 'values' => $postsPerM, 'color' => '#7b5ea7']], ['height' => 170])],
                    $topPosts->isNotEmpty() ? ['type' => 'table', 'title' => __('reports.media.t_top_posts'), 'head' => [__('reports.media.date'), __('reports.media.platform'), __('reports.media.post'), __('reports.media.reach'), __('reports.media.engagements')], 'num' => [3, 4],
                        'rows' => $topPosts->map(fn ($x) => [$x->published_at->format('d/m/Y'), __('social.platforms.'.$x->account?->platform), mb_strimwidth(trim(preg_replace('/\s+/', ' ', (string) $x->text)), 0, 70, '…'), number_format((int) $x->reach, 0, ',', '.'), number_format($eng($x), 0, ',', '.')])->all()] : null,
                ]],
                ['title' => __('reports.media.t_web', ['n' => $webDays]), 'blocks' => array_values(array_filter([
                    ['type' => 'text', 'lines' => [__('reports.media.web_how')]],
                    ['type' => 'chart', 'svg' => Charts::lines(array_map(fn ($d) => Carbon::parse($d)->format('d/m'), array_keys($web['days'])), [['name' => __('reports.media.views'), 'values' => array_values($web['days'])]], ['height' => 180])],
                    $web['sources'] ? ['type' => 'chart', 'title' => __('reports.media.t_sources'), 'svg' => Charts::share(collect($web['sources'])->map(fn ($n, $s) => ['label' => (string) $s, 'value' => $n])->values()->all())] : null,
                    $web['searches'] ? ['type' => 'table', 'title' => __('reports.media.t_searches'), 'head' => [__('reports.media.search'), __('reports.media.times')], 'num' => [1], 'rows' => collect($web['searches'])->take(10)->map(fn ($n, $s) => [$s, $n])->values()->all()] : null,
                ]))],
                ['title' => __('reports.media.t_contact'), 'blocks' => array_values(array_filter([
                    ['type' => 'chart', 'svg' => Charts::bars(array_column($months, 'label'), [
                        ['name' => __('reports.media.k_chats'), 'values' => array_map(fn ($m) => $chats->filter(fn ($c) => $c->created_at->between($m['from'], $m['to']))->count(), $months), 'color' => '#2f6fb5'],
                        ['name' => __('reports.media.k_downloads'), 'values' => array_map(fn ($m) => $downloads->filter(fn ($d) => $d->created_at->between($m['from'], $m['to']))->count(), $months), 'color' => '#1f8a8a'],
                    ], ['height' => 190])],
                    $mailKinds->isNotEmpty() ? ['type' => 'chart', 'title' => __('reports.media.t_mails'), 'svg' => Charts::hbars($mailKinds->map(fn ($n, $k) => ['label' => __('messages.kinds.'.$k), 'value' => $n, 'shown' => number_format($n, 0, ',', '.')])->values()->all(), ['color' => '#7b5ea7'])] : null,
                ]))],
            ],
        ];
    }

    // ================================================================ helpers

    public static function eur(int|float $cents): string
    {
        return '€ '.number_format(round($cents / 100), 0, ',', '.');
    }

    public static function pct(float $v): string
    {
        return number_format($v, abs($v) < 10 ? 1 : 0, ',', '.').'%';
    }

    public static function signed(float $v, int $dec): string
    {
        return ($v > 0 ? '+' : ($v < 0 ? '−' : '±')).number_format(abs($v), $dec, ',', '.');
    }

    /** [text, up?] or null when there is nothing to compare with. */
    public static function change(int|float $now, int|float $before): ?array
    {
        if ($before <= 0) {
            return null;
        }
        $d = ($now - $before) / $before * 100;

        return [self::signed($d, 0).'%', $d >= 0];
    }

    private static function versus(int $now, int $before, string $key = 'reports.vs_last_year'): string
    {
        $c = self::change($now, $before);

        return $c ? __($key, ['diff' => $c[0]]) : '';
    }

    private static function kpi(string $label, string $value, ?array $change, ?string $sub = null): array
    {
        return ['label' => $label, 'value' => $value, 'change' => $change, 'sub' => $sub];
    }

    private static function lostLabel(string $r): string
    {
        return $r === 'none' ? __('reports.sales.no_reason') : __('deals.lost_reasons.'.$r);
    }
}
