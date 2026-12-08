{{-- S-DN: delivery note to go with the package(s). What is in each package, no prices; signed at handover. --}}
@php($packages = $q->packages)
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $code }} · {{ $q->title }}</title>
<link rel="stylesheet" href="{{ asset('css/cluk.css') }}?v={{ @filemtime(public_path('css/cluk.css')) }}"></head>
<body class="doc-body">
<div class="doc-bar no-print"><button type="button" class="primary" onclick="window.print()">{{ __('quotes.print_save') }}</button></div>
<article class="doc">
    @include('psales._doc-top', ['kind' => 'S-DN'])
    <div class="doc-parties">
        <div>
            <div class="doc-label">{{ mb_strtoupper(__($q->handover === 'delivery' ? 'psales.picking.deliver_to' : 'psales.doc.party_other')) }}</div>
            <b>{{ $q->customerName() }}</b>@if ($q->contact)<br>{{ __('quotes.attn', ['name' => $q->contact->name]) }}@endif
            @if ($address)<br>{!! nl2br(e($address)) !!}@endif
        </div>
        <dl class="doc-meta">
            <dt>{{ __('psales.doc.number') }}</dt><dd>{{ $q->number }}</dd>
            <dt>{{ __('documents.types.S-OC') }}</dt><dd>{{ $q->docCode('S-OC') }}</dd>
            @if ($q->po_number)<dt>{{ __('quotes.po') }}</dt><dd>{{ $q->po_number }}</dd>@endif
            <dt>{{ __('psales.goods.how') }}</dt><dd>{{ $q->handover ? __('psales.goods.handover.'.$q->handover) : '—' }}</dd>
            <dt>{{ __('psales.picking.packages') }}</dt><dd>{{ max(1, $packages->count()) }}@if ($packages->sum('weight_kg') > 0) · {{ rtrim(rtrim(number_format((float) $packages->sum('weight_kg'), 2, ',', ''), '0'), ',') }} kg @endif</dd>
        </dl>
    </div>
    @if ($packages->isEmpty())
        <table class="doc-table doc-check">
            <thead><tr><th class="num">{{ __('quotes.cols.qty') }}</th><th>{{ __('quotes.cols.description') }}</th><th>{{ __('psales.doc.item_no') }}</th><th class="box">{{ __('psales.doc.check') }}</th></tr></thead>
            <tbody>@foreach ($lines as $l)<tr><td class="num"><b>{{ \App\Services\ProductSales\SalesPicking::need($l) }}</b></td><td>{{ $l->name }}</td><td><small>{{ $l->item?->number }}</small></td><td class="box">☐</td></tr>@endforeach</tbody>
        </table>
    @else
        @foreach ($packages as $p)
            <h3 class="dn-pkg">{{ __('psales.picking.package_of', ['n' => $p->number, 'total' => $packages->count()]) }} · {{ __('psales.picking.kinds.'.$p->kind) }}@if ($p->weight_kg) · {{ rtrim(rtrim(number_format((float) $p->weight_kg, 2, ',', ''), '0'), ',') }} kg @endif</h3>
            <table class="doc-table doc-check">
                <thead><tr><th class="num">{{ __('quotes.cols.qty') }}</th><th>{{ __('quotes.cols.description') }}</th><th>{{ __('psales.doc.item_no') }}</th><th class="box">{{ __('psales.doc.check') }}</th></tr></thead>
                <tbody>@foreach ($p->contents as $c)<tr><td class="num"><b>{{ $c->qty }}</b></td><td>{{ $c->line?->name }}</td><td><small>{{ $c->line?->item?->number }}</small></td><td class="box">☐</td></tr>@endforeach</tbody>
            </table>
        @endforeach
    @endif
    <section class="doc-notes"><b>{{ __('psales.doc.dn_title') }}</b><p>{{ __('psales.doc.dn_note', ['order' => $q->docCode('S-OC')]) }}</p></section>
    @include('partials.doc-extras', ['type' => 'S-DN'])
    <div class="doc-signs"><div class="sign"><span>{{ __('docs.signs.released') }}</span></div><div class="sign"><span>{{ __('docs.signs.received') }}</span></div></div>
</article>
</body>
</html>
