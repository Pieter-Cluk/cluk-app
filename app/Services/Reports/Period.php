<?php

namespace App\Services\Reports;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The period a report covers (from the filter), and the same period one year earlier. */
class Period
{
    public const PRESETS = ['ytd', 'month', 'last_month', 'quarter', '12m', 'last_year', 'custom'];

    public function __construct(public Carbon $from, public Carbon $to, public string $preset) {}

    public static function fromRequest(Request $request): self
    {
        $preset = in_array($request->query('p'), self::PRESETS, true) ? $request->query('p') : 'ytd';
        if ($preset === 'custom') {
            try {
                $from = Carbon::parse((string) $request->query('from'))->startOfDay();
                $to = Carbon::parse((string) $request->query('to'))->endOfDay();
                if ($to->lt($from)) {
                    [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
                }
                if ($from->diffInDays($to) > 3 * 366) {
                    $from = $to->copy()->subYears(3)->startOfDay();
                }

                return new self($from, $to, 'custom');
            } catch (\Throwable) {
                $preset = 'ytd';
            }
        }
        $today = today();
        [$from, $to] = match ($preset) {
            'month' => [$today->copy()->startOfMonth(), $today->copy()->endOfDay()],
            'last_month' => [$today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [$today->copy()->firstOfQuarter(), $today->copy()->endOfDay()],
            '12m' => [$today->copy()->subMonths(12)->addDay()->startOfDay(), $today->copy()->endOfDay()],
            'last_year' => [$today->copy()->subYear()->startOfYear(), $today->copy()->subYear()->endOfYear()],
            default => [$today->copy()->startOfYear(), $today->copy()->endOfDay()],
        };

        return new self($from, $to, $preset);
    }

    public function lyFrom(): Carbon
    {
        return $this->from->copy()->subYear();
    }

    public function lyTo(): Carbon
    {
        return $this->to->copy()->subYear();
    }

    public function days(): int
    {
        return (int) $this->from->copy()->startOfDay()->diffInDays($this->to->copy()->startOfDay()) + 1;
    }

    /** Months in the period: [['key' => '2026-03', 'label' => 'Mar 26', 'from' => Carbon, 'to' => Carbon], …] */
    public function months(): array
    {
        $out = [];
        $m = $this->from->copy()->startOfMonth();
        while ($m->lte($this->to)) {
            $out[] = ['key' => $m->format('Y-m'), 'label' => $m->translatedFormat('M y'), 'from' => $m->copy(), 'to' => $m->copy()->endOfMonth()];
            $m->addMonthNoOverflow();
        }

        return $out;
    }

    public function label(): string
    {
        return $this->from->format('d/m/Y').' – '.$this->to->format('d/m/Y');
    }

    public function query(): array
    {
        return $this->preset === 'custom' ? ['p' => 'custom', 'from' => $this->from->toDateString(), 'to' => $this->to->toDateString()] : ['p' => $this->preset];
    }
}
