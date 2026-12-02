{{-- A report as PDF (dompdf), in the CLUK house style: green accents, Arial-like type, logo on top, page numbers below. --}}
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
<meta charset="utf-8">
<title>{{ $r['title'] }}</title>
<style>
    @page { margin: 16mm 14mm 18mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #222624; }
    .head { width: 100%; border-collapse: collapse; border-bottom: 2px solid #52ae32; margin-bottom: 10px; }
    .head td { vertical-align: bottom; padding-bottom: 8px; }
    .logo { height: 30px; }
    .meta { text-align: right; font-size: 8pt; color: #676e69; line-height: 1.5; }
    h1 { font-size: 19pt; margin: 4px 0 0; color: #222624; }
    .kicker { font-size: 7.5pt; letter-spacing: 1.5px; color: #52ae32; font-weight: bold; text-transform: uppercase; }
    .rp-section { margin-top: 12px; }
    .rp-kpis, .ch, .rp-text, .rp-table tr, .rp-h { page-break-inside: avoid; }
    .rp-h { page-break-after: avoid; }
    .rp-h { font-size: 12pt; margin: 0 0 6px; padding-bottom: 4px; border-bottom: 1px solid #e5e9e4; color: #327b1d; }
    .rp-sub { font-size: 9.5pt; margin: 12px 0 4px; color: #222624; }
    .rp-kpis { width: 100%; border-collapse: separate; border-spacing: 6px; margin: 0 -6px; }
    .rp-kpis td { width: 33%; background: #f4f6f3; border-left: 3px solid #52ae32; padding: 7px 9px; vertical-align: top; }
    .rp-k { font-size: 7pt; letter-spacing: .8px; text-transform: uppercase; color: #676e69; font-weight: bold; }
    .rp-v { font-size: 14pt; font-weight: bold; margin: 2px 0; }
    .rp-s { font-size: 7.5pt; color: #676e69; }
    .rp-chg { font-size: 7.5pt; font-weight: bold; }
    .rp-up { color: #327b1d; } .rp-down { color: #b03a2e; }
    .rp-text { background: #edf6e8; padding: 7px 10px; margin: 6px 0; }
    .rp-text p { margin: 3px 0; line-height: 1.45; }
    .ch { margin: 4px 0; }
    .ch-legend { font-size: 7.5pt; color: #676e69; margin: 2px 0 6px; }
    .ch-key { margin-right: 12px; white-space: nowrap; }
    .ch-key i { display: inline-block; width: 10px; height: 10px; margin-right: 4px; vertical-align: -1px; }
    .rp-table { width: 100%; border-collapse: collapse; margin: 4px 0 8px; }
    .rp-table th { font-size: 7pt; text-transform: uppercase; letter-spacing: .5px; color: #676e69; text-align: left; border-bottom: 1.5px solid #222624; padding: 4px; }
    .rp-table td { padding: 4px; border-bottom: 1px solid #e5e9e4; font-size: 8.5pt; }
    .rp-table tfoot td { font-weight: bold; border-top: 1.5px solid #222624; border-bottom: 0; }
    .num, .rp-table th.num, .rp-table td.num { text-align: right; white-space: nowrap; }
    .foot { position: fixed; bottom: -11mm; left: 0; right: 0; font-size: 7pt; color: #676e69; }
    .foot .pg:after { content: counter(page); }
</style>
</head>
<body>
<table class="foot" style="width:100%"><tr><td>CLUK · {{ $r['title'] }} · {{ $p->label() }}</td><td style="text-align:right"><span class="pg"></span></td></tr></table>
<table class="head"><tr>
    <td>@if ($logo)<img class="logo" src="{{ $logo }}" alt="CLUK">@else<b>CLUK</b>@endif
        <div class="kicker" style="margin-top:8px">{{ __('reports.title') }}</div>
        <h1>{{ $r['title'] }}</h1></td>
    <td class="meta">{{ __('reports.period') }}: <b>{{ $p->label() }}</b><br>{{ __('reports.compared', ['from' => $p->lyFrom()->format('d/m/Y'), 'to' => $p->lyTo()->format('d/m/Y')]) }}<br>{{ __('reports.made', ['date' => now()->format('d/m/Y H:i'), 'name' => $by->name]) }}</td>
</tr></table>
@include('reports._body', ['pdf' => true])
<p class="rp-s" style="margin-top:14px">{{ __('reports.source_note') }}</p>
</body>
</html>
