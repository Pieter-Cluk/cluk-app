<?php

namespace App\Support;

/**
 * Charts for the reports, drawn as SVG on the server so the same picture works on the
 * screen (inline, themed by CSS classes) and in the PDF (dompdf, literal colours).
 * Thin marks, rounded bar ends, recessive grid, a legend for 2+ series, labels in text ink.
 */
class Charts
{
    /** CLUK categorical order (green first). Assigned by position of the series, never cycled past 7. */
    public const PALETTE = ['#45a02a', '#2f6fb5', '#e08a1e', '#7b5ea7', '#1f8a8a', '#c2555a', '#8c948d'];

    public const INK = '#222624';

    public const MUTED = '#676e69';

    public const GRID = '#e5e9e4';

    /**
     * Vertical bars, grouped per label. $series: [['name' => …, 'values' => [...], 'color' => ?], …]
     * Options: height, money (bool), stacked (bool).
     */
    public static function bars(array $labels, array $series, array $o = []): string
    {
        $w = 720;
        $h = $o['height'] ?? 240;
        [$l, $r, $t, $b] = [56, 12, 14, 28];
        $stacked = $o['stacked'] ?? false;
        $max = 0;
        foreach ($labels as $i => $_) {
            $vals = array_map(fn ($s) => max(0, (float) ($s['values'][$i] ?? 0)), $series);
            $max = max($max, $stacked ? array_sum($vals) : (count($vals) ? max($vals) : 0));
        }
        if ($max <= 0) {
            return self::empty();
        }
        [$top, $ticks] = self::scale($max);
        $pw = $w - $l - $r;
        $ph = $h - $t - $b;
        $n = max(1, count($labels));
        $slot = $pw / $n;
        $groups = $stacked ? 1 : max(1, count($series));
        $bw = max(3, min(28, ($slot * 0.72) / $groups - 2));
        $svg = self::open($w, $h).self::grid($ticks, $top, $l, $t, $pw, $ph, $o['money'] ?? false);
        foreach ($labels as $i => $label) {
            $x0 = $l + $slot * $i + ($slot - ($bw + 2) * $groups + 2) / 2;
            $base = $t + $ph;
            foreach ($series as $k => $s) {
                $v = max(0, (float) ($s['values'][$i] ?? 0));
                if ($v <= 0) {
                    continue;
                }
                $bh = $ph * $v / $top;
                $x = $stacked ? $x0 : $x0 + $k * ($bw + 2);
                $y = $base - $bh;
                $color = $s['color'] ?? self::PALETTE[$k] ?? self::PALETTE[6];
                $svg .= self::bar($x, $y, $bw, $bh, $color, $stacked && $k > 0);
                if ($stacked) {
                    $base = $y - 2; // 2px surface gap between segments
                }
            }
            if (self::showLabel($i, $n)) {
                $svg .= self::text($l + $slot * $i + $slot / 2, $h - 9, (string) $label, 'middle', 'ch-muted');
            }
        }

        return $svg.'</svg>'.self::legend($series);
    }

    /**
     * Lines over the labels. A series may be 'dashed' (forecast) or 'faint' (last year).
     * Null values break the line (months not reached yet).
     */
    public static function lines(array $labels, array $series, array $o = []): string
    {
        $w = 720;
        $h = $o['height'] ?? 240;
        [$l, $r, $t, $b] = [56, 28, 14, 28];
        $max = 0;
        foreach ($series as $s) {
            foreach ($s['values'] as $v) {
                $max = max($max, (float) $v);
            }
        }
        if ($max <= 0) {
            return self::empty();
        }
        [$top, $ticks] = self::scale($max);
        $pw = $w - $l - $r;
        $ph = $h - $t - $b;
        $n = max(2, count($labels));
        $x = fn (int $i) => $l + $pw * $i / ($n - 1);
        $y = fn (float $v) => $t + $ph - $ph * $v / $top;
        $svg = self::open($w, $h).self::grid($ticks, $top, $l, $t, $pw, $ph, $o['money'] ?? false);
        foreach ($series as $k => $s) {
            $color = $s['color'] ?? self::PALETTE[$k] ?? self::PALETTE[6];
            $dash = ! empty($s['dashed']) ? ' stroke-dasharray="6 5"' : '';
            $width = ! empty($s['faint']) ? 1.5 : 2;
            $pts = [];
            $flush = function () use (&$pts, &$svg, $color, $dash, $width) {
                if (count($pts) > 1) {
                    $svg .= '<polyline fill="none" stroke="'.$color.'" stroke-width="'.$width.'" stroke-linejoin="round" stroke-linecap="round"'.$dash.' points="'.implode(' ', $pts).'"/>';
                } elseif (count($pts) === 1) {
                    [$px, $py] = explode(',', $pts[0]); // a value on its own: a marker, so it is not lost
                    $svg .= '<circle cx="'.$px.'" cy="'.$py.'" r="4" fill="'.$color.'"/>';
                }
                $pts = [];
            };
            foreach (array_values($s['values']) as $i => $v) {
                if ($v === null) {
                    $flush();

                    continue;
                }
                $pts[] = round($x($i), 1).','.round($y((float) $v), 1);
            }
            $last = end($pts);
            $flush();
            if ($last && empty($s['faint'])) {
                [$lx, $ly] = explode(',', $last);
                $svg .= '<circle cx="'.$lx.'" cy="'.$ly.'" r="4" fill="'.$color.'" stroke="#ffffff" stroke-width="2" class="ch-ring"/>';
            }
        }
        foreach ($labels as $i => $label) {
            if (self::showLabel($i, count($labels))) {
                $svg .= self::text($x($i), $h - 9, (string) $label, 'middle', 'ch-muted');
            }
        }

        return $svg.'</svg>'.self::legend($series);
    }

    /** Horizontal bars, biggest first: [['label' => …, 'value' => …, 'note' => ?], …]. One colour. */
    public static function hbars(array $rows, array $o = []): string
    {
        $rows = array_values($rows);
        $w = 720;
        $rowH = 26;
        $h = max(40, count($rows) * $rowH + 8);
        $labelW = $o['label_width'] ?? 230;
        $valW = 110;
        $pw = $w - $labelW - $valW - 8;
        $max = max(1, ...array_map(fn ($r) => (float) $r['value'], $rows ?: [['value' => 1]]));
        $color = $o['color'] ?? self::PALETTE[0];
        $svg = self::open($w, $h);
        foreach ($rows as $i => $r) {
            $y = 4 + $i * $rowH;
            $bw = max(2, $pw * (float) $r['value'] / $max);
            $svg .= self::text($labelW - 8, $y + 16, self::cut((string) $r['label'], 34), 'end', 'ch-ink');
            $svg .= self::bar($labelW, $y + 5, $bw, 14, $r['color'] ?? $color, false, true);
            $svg .= self::text($labelW + $bw + 6, $y + 16, (string) ($r['shown'] ?? $r['value']), 'start', 'ch-ink');
        }

        return $svg.'</svg>';
    }

    /** One 100% bar split in shares, with a legend under it: [['label' => …, 'value' => …], …]. */
    public static function share(array $parts): string
    {
        $parts = array_values(array_filter($parts, fn ($p) => (float) $p['value'] > 0));
        $total = array_sum(array_map(fn ($p) => (float) $p['value'], $parts));
        $w = 720;
        $svg = self::open($w, 30);
        if ($total <= 0) {
            return $svg.'<rect x="0" y="6" width="'.$w.'" height="18" rx="4" fill="'.self::GRID.'" class="ch-grid-fill"/></svg>';
        }
        $x = 0;
        $legend = [];
        foreach ($parts as $k => $p) {
            $pw = $w * (float) $p['value'] / $total;
            $color = $p['color'] ?? self::PALETTE[$k] ?? self::PALETTE[6];
            $svg .= '<rect x="'.round($x, 1).'" y="6" width="'.round(max(1, $pw - 2), 1).'" height="18" rx="4" fill="'.$color.'"/>';
            $x += $pw;
            $legend[] = ['name' => $p['label'].' · '.round((float) $p['value'] / $total * 100).'%', 'color' => $color];
        }

        return $svg.'</svg>'.self::legend($legend, true);
    }

    /** Embed for the screen (inline) or the PDF (dompdf reads SVG from an image). */
    public static function embed(string $svgAndLegend, bool $pdf): string
    {
        if (! $pdf) {
            return '<div class="ch">'.$svgAndLegend.'</div>';
        }
        $end = strpos($svgAndLegend, '</svg>') + 6;
        $svg = substr($svgAndLegend, 0, $end);
        $rest = substr($svgAndLegend, $end);
        preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $m);
        $svg = str_replace('<svg ', '<svg xmlns="http://www.w3.org/2000/svg" width="'.$m[1].'" height="'.$m[2].'" ', $svg);

        return '<div class="ch"><img src="data:image/svg+xml;base64,'.base64_encode($svg).'" style="width:100%" alt=""></div>'.$rest;
    }

    public static function money(float $cents): string
    {
        $e = $cents / 100;

        return match (true) {
            abs($e) >= 1_000_000 => '€'.number_format($e / 1_000_000, 1, ',', '.').'M',
            abs($e) >= 10_000 => '€'.number_format($e / 1000, 0, ',', '.').'k',
            abs($e) >= 1000 => '€'.number_format($e / 1000, 1, ',', '.').'k',
            default => '€'.number_format($e, 0, ',', '.'),
        };
    }

    // ---------------------------------------------------------------- drawing

    /** Nothing to draw in this period: a quiet line instead of an empty frame. */
    private static function empty(): string
    {
        return self::open(720, 34).self::text(0, 22, __('reports.no_data'), 'start', 'ch-muted').'</svg>';
    }

    private static function open(int $w, int $h): string
    {
        return '<svg viewBox="0 0 '.$w.' '.$h.'" preserveAspectRatio="xMidYMid meet" role="img" font-family="DejaVu Sans, Arial, sans-serif" font-size="11">';
    }

    /** Rounded at the data end only, square at the baseline. */
    private static function bar(float $x, float $y, float $w, float $h, string $color, bool $flatBottomOnly = false, bool $horizontal = false): string
    {
        $r = min(4, $horizontal ? $h / 2 : $w / 2, $horizontal ? $w : $h);
        $x = round($x, 1);
        $y = round($y, 1);
        $w = round($w, 1);
        $h = round($h, 1);
        if ($horizontal) {
            $d = "M$x,$y h".($w - $r)." q$r,0 $r,$r v".($h - 2 * $r)." q0,$r -$r,$r h-".($w - $r).' z';
        } else {
            $d = "M$x,".($y + $h)." v-".($h - $r)." q0,-$r $r,-$r h".($w - 2 * $r)." q$r,0 $r,$r v".($h - $r).' z';
        }

        return '<path d="'.$d.'" fill="'.$color.'"/>';
    }

    private static function grid(array $ticks, float $top, int $l, int $t, float $pw, float $ph, bool $money): string
    {
        $svg = '';
        foreach ($ticks as $v) {
            $y = round($t + $ph - $ph * $v / $top, 1);
            $svg .= '<line x1="'.$l.'" x2="'.round($l + $pw, 1).'" y1="'.$y.'" y2="'.$y.'" stroke="'.self::GRID.'" stroke-width="1" class="ch-grid"/>';
            $svg .= self::text($l - 8, $y + 4, $money ? self::money($v) : self::num($v), 'end', 'ch-muted');
        }

        return $svg;
    }

    /** A round top and 4–5 ticks. */
    private static function scale(float $max): array
    {
        if ($max <= 0) {
            return [1, [0]];
        }
        $raw = $max / 4;
        $mag = 10 ** floor(log10($raw));
        $step = collect([1, 2, 2.5, 5, 10])->map(fn ($m) => $m * $mag)->first(fn ($s) => $s >= $raw) ?? 10 * $mag;
        $top = ceil($max / $step) * $step;

        return [$top, range(0, $top, $step)];
    }

    private static function text(float $x, float $y, string $s, string $anchor, string $class): string
    {
        $fill = $class === 'ch-ink' ? self::INK : self::MUTED;

        return '<text x="'.round($x, 1).'" y="'.round($y, 1).'" text-anchor="'.$anchor.'" fill="'.$fill.'" class="'.$class.'">'.e($s).'</text>';
    }

    private static function legend(array $series, bool $always = false): string
    {
        if (! $always && count($series) < 2) {
            return '';
        }
        $out = '<div class="ch-legend">';
        foreach ($series as $k => $s) {
            $color = $s['color'] ?? self::PALETTE[$k] ?? self::PALETTE[6];
            $style = ! empty($s['dashed']) ? 'border-top:2px dashed '.$color.';height:0;width:14px;' : 'background:'.$color.';';
            $out .= '<span class="ch-key"><i style="'.$style.'"></i>'.e($s['name']).'</span>';
        }

        return $out.'</div>';
    }

    private static function showLabel(int $i, int $n): bool
    {
        $every = $n > 24 ? (int) ceil($n / 12) : ($n > 14 ? 2 : 1);

        return $i % $every === 0;
    }

    private static function num(float $v): string
    {
        return $v >= 10000 ? number_format($v / 1000, 0, ',', '.').'k' : number_format($v, $v == (int) $v ? 0 : 1, ',', '.');
    }

    private static function cut(string $s, int $n): string
    {
        return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1).'…' : $s;
    }
}
