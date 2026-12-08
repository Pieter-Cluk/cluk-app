{{-- Shared top of the warehouse documents (picking list, delivery note). --}}
<header class="doc-head">
    <img src="{{ asset('images/cluk-logo.png') }}" alt="CLUK" height="34">
    <div class="doc-me"><b>{{ trim($me->legal_name.' '.$me->legal_form) }}</b><br>{{ $me->street }}, {{ $me->postcode }} {{ $me->city }}<br>{{ \App\Support\VatNumber::format($me->vat_number) }}@if ($me->phone) · {{ $me->phone }}@endif</div>
</header>
<div class="doc-title">
    <div>
        <div class="doc-kind">{{ mb_strtoupper(__('documents.types.'.$kind)) }} · <span class="doc-flag">{{ mb_strtoupper(__('psales.doc.no_prices')) }}</span></div>
        <h1>{{ $q->title }}</h1>
    </div>
    <div class="doc-code"><b>{{ $code }}</b><br>{{ now()->format('d/m/Y') }}</div>
</div>
