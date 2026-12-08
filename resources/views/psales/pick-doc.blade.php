{{-- S-PICK: what to take from the rack, by location. For the warehouse (no prices). --}}
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>{{ $code }} · {{ $q->title }}</title>
<link rel="stylesheet" href="{{ asset('css/cluk.css') }}?v={{ @filemtime(public_path('css/cluk.css')) }}"></head>
<body class="doc-body">
<div class="doc-bar no-print"><button type="button" class="primary" onclick="window.print()">{{ __('quotes.print_save') }}</button></div>
<article class="doc">
    @include('psales._doc-top', ['kind' => 'S-PICK'])
    <div class="doc-parties">
        <div><div class="doc-label">{{ mb_strtoupper(__('psales.doc.party_other')) }}</div><b>{{ $q->customerName() }}</b>@if ($q->contact)<br>{{ __('quotes.attn', ['name' => $q->contact->name]) }}@endif</div>
        <dl class="doc-meta">
            <dt>{{ __('psales.doc.number') }}</dt><dd>{{ $q->number }} · {{ $q->docCode('S-OC') }}</dd>
            @if ($q->po_number)<dt>{{ __('quotes.po') }}</dt><dd>{{ $q->po_number }}</dd>@endif
            <dt>{{ __('psales.goods.how') }}</dt><dd>{{ $q->handover ? __('psales.goods.handover.'.$q->handover) : '—' }}</dd>
            @if ($q->owner)<dt>{{ __('psales.doc.contact') }}</dt><dd>{{ $q->owner->name }}</dd>@endif
        </dl>
    </div>
    <table class="doc-table doc-check">
        <thead><tr><th class="box">✓</th><th>{{ __('psales.picking.location') }}</th><th class="num">{{ __('quotes.cols.qty') }}</th><th>{{ __('quotes.cols.description') }}</th><th>{{ __('psales.doc.item_no') }}</th><th>EAN</th><th class="num">{{ __('psales.picking.picked') }}</th></tr></thead>
        <tbody>
            @foreach ($lines as $l)
                <tr><td class="box">☐</td><td><b>{{ $l->item?->location ?? '—' }}</b></td><td class="num"><b>{{ \App\Services\ProductSales\SalesPicking::need($l) }}</b></td><td>{{ $l->name }}</td><td><small>{{ $l->item?->number }}</small></td><td><small>{{ $l->item?->ean }}</small></td><td class="num">______</td></tr>
            @endforeach
        </tbody>
    </table>
    <section class="doc-notes"><b>{{ __('psales.doc.pick_title') }}</b><p>{{ __('psales.picking.pick_doc_note') }}</p></section>
    <div class="doc-signs"><div class="sign"><span>{{ __('docs.signs.picked') }}</span></div><div class="sign"><span>{{ __('docs.signs.checked') }}</span></div></div>
</article>
</body>
</html>
