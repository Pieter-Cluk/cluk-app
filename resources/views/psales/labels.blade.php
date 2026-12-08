{{-- A label per package: stick it on the box or pallet. Big and readable; one per page (A6 or A4). --}}
@php($packages = $q->packages->isNotEmpty() ? $q->packages : collect([new \App\Models\ProductSales\SalesPackage(['number' => 1, 'kind' => 'box'])]))
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $code }} · {{ __('psales.picking.labels') }}</title>
<link rel="stylesheet" href="{{ asset('css/cluk.css') }}?v={{ @filemtime(public_path('css/cluk.css')) }}">
<style>
    .pkg-labels{display:flex;flex-direction:column;gap:16px;align-items:center;padding:16px}
    .pkg-label{width:148mm;min-height:100mm;border:2px solid #222624;border-radius:6px;padding:8mm;background:#fff;color:#222624;display:flex;flex-direction:column;gap:4mm;box-sizing:border-box}
    .pkg-label .top{display:flex;justify-content:space-between;align-items:center;border-bottom:3px solid #52ae32;padding-bottom:3mm}
    .pkg-label .n{font-size:28pt;font-weight:800}
    .pkg-label .to{font-size:9pt;letter-spacing:1px;text-transform:uppercase;color:#676e69}
    .pkg-label .name{font-size:20pt;font-weight:800;line-height:1.15}
    .pkg-label .addr{font-size:13pt;line-height:1.35}
    .pkg-label .refs{margin-top:auto;display:flex;justify-content:space-between;font-size:10pt;border-top:1px solid #e5e9e4;padding-top:3mm}
    @media print{.pkg-labels{padding:0;gap:0}.pkg-label{border:0;page-break-after:always;width:auto;min-height:auto;height:100vh}@page{size:A6 landscape;margin:6mm}}
</style></head>
<body class="doc-body">
<div class="doc-bar no-print"><button type="button" class="primary" onclick="window.print()">{{ __('quotes.print_save') }}</button></div>
<div class="pkg-labels">
    @foreach ($packages as $p)
        <div class="pkg-label">
            <div class="top"><img src="{{ asset('images/cluk-logo.png') }}" alt="CLUK" height="30"><span class="n">{{ $p->number }} / {{ $packages->count() }}</span></div>
            <div class="to">{{ __($q->handover === 'pickup' ? 'psales.picking.pickup_by' : 'psales.picking.deliver_to') }}</div>
            <div class="name">{{ $q->customerName() }}</div>
            @if ($address && $q->handover !== 'pickup')<div class="addr">{!! nl2br(e($address)) !!}</div>@endif
            @if ($q->contact)<div>{{ __('quotes.attn', ['name' => $q->contact->name]) }}</div>@endif
            <div class="refs"><span><b>{{ $q->docCode('S-DN') }}</b>@if ($q->po_number) · {{ __('quotes.po') }} {{ $q->po_number }}@endif</span><span>{{ __('psales.picking.kinds.'.$p->kind) }}@if ($p->weight_kg) · {{ rtrim(rtrim(number_format((float) $p->weight_kg, 2, ',', ''), '0'), ',') }} kg @endif</span></div>
        </div>
    @endforeach
</div>
</body>
</html>
