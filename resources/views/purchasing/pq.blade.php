@php($eur = fn ($c) => \App\Services\Afrit6\Pricing::eur((int) $c))
@php($open = in_array($pq->status, ['draft', 'sent'], true) && $canWork)
<x-layouts.app :title="$pq->number">
    <div class="pagehead">
        <div>
            <div class="kicker"><a href="{{ route('purchasing.index') }}">{{ mb_strtoupper(__('nav.items.purchasing')) }}</a> · {{ $pq->number }}</div>
            <h1>{{ __('purchasing.pq_title', ['number' => $pq->number]) }}</h1>
            <p class="muted">@if ($pq->salesQuote){!! __('purchasing.for_sale', ['customer' => e($pq->salesQuote->customerName()), 'quote' => '<a href="'.route('psales.show', $pq->salesQuote).'">'.e($pq->salesQuote->number).'</a>']) !!}@else{{ __('purchasing.for_stock') }}@endif @if ($pq->needed_by) · {{ __('purchasing.needed', ['date' => $pq->needed_by->format('d/m/Y')]) }}@endif · {{ $pq->delivery ? __('purchasing.delivery_by.'.$pq->delivery) : __('purchasing.delivery_missing_short') }}</p>
        </div>
        <span @class(['pill', 'pill-ok' => $pq->status === 'ordered', 'pill-warn' => $pq->status === 'sent', 'pill-off' => in_array($pq->status, ['draft', 'cancelled'], true)])>{{ __('purchasing.pq_status.'.$pq->status) }} · {{ __('purchasing.replied', ['n' => $pq->repliedCount(), 'of' => $pq->suppliers->count()]) }}</span>
    </div>
    @include('partials.flash')

    <section class="card">
        <h2>{{ __('purchasing.suppliers') }}</h2>
        @if ($pq->suppliers->isEmpty())<p class="flash">{{ __('purchasing.register.no_suppliers') }} @if ($open)<a href="#register">{{ __('purchasing.register.title') }}</a>@endif</p>@endif
        @foreach ($pq->suppliers as $s)
            <div class="p-line"><span><b>{{ $s->name }}</b><br><small class="muted">{{ $pq->lines->filter(fn ($l) => ! $l->item || $l->item->suppliers->contains('id', $s->id))->map(fn ($l) => $l->qty.' × '.$l->name)->implode(' · ') }}</small></span>
                <span class="muted">{{ $s->pivot->replied_at ? __('purchasing.replied_on', ['date' => \Illuminate\Support\Carbon::parse($s->pivot->replied_at)->format('d/m H:i')]) : ($s->pivot->sent_at ? __('purchasing.sent_on', ['date' => \Illuminate\Support\Carbon::parse($s->pivot->sent_at)->format('d/m H:i')]) : __('purchasing.not_sent')) }}</span></div>
        @endforeach
        @if ($pq->status === 'draft' && $canWork)<form method="post" action="{{ route('purchasing.send', $pq) }}" class="mt stack-sm">@csrf
            @unless ($pq->delivery)<p class="flash flash-err">{{ __('purchasing.delivery_missing') }}</p>@endunless
            <div class="field"><span>{{ __('purchasing.delivery_choose') }}</span>@include('purchasing._delivery', ['value' => $pq->delivery])</div>
            <div><button class="primary" type="submit">{{ __('purchasing.send_all') }}</button></div></form>@endif
        <p class="mt"><a href="{{ route('purchasing.pq.print', $pq) }}" target="_blank" rel="noopener">{{ __('purchasing.print_pq') }}</a></p>
    </section>

    <form method="post" action="{{ route('purchasing.replies', $pq) }}" class="card">@csrf
        <h2>{{ __('purchasing.compare') }}</h2>
        <p class="muted small">{{ __('purchasing.compare_hint') }}</p>
        @foreach ($pq->lines as $l)
            @php($lastCur ??= $pq->lines->flatMap->replies->where('currency', '!=', 'EUR')->pluck('currency', 'company_id')->all())
            @php($cheap = $l->cheapest())
            @php($fast = $l->fastest())
            @php($sell = $l->quoteLine?->unit_cents)
            <div class="pq-item">
                <b>{{ $l->qty }} × {{ $l->name }}</b>
                <small class="muted">{{ $l->item?->number }} · {{ __('psales.items.list_price') }} {{ $eur($l->item?->list_price_cents) }}@if ($sell && $seeMargin) · {{ __('purchasing.we_sell', ['price' => $eur($sell)]) }}@endif · {{ __('purchasing.purposes.'.$l->purpose) }}</small>
                <div class="pq-row muted small"><span></span><span>{{ __('purchasing.cols.supplier') }}</span><span>{{ __('purchasing.their_disc') }}</span><span>{{ __('purchasing.net') }}</span><span>{{ __($pq->delivery === 'cluk' ? 'purchasing.ready_at' : 'purchasing.delivery_us') }}</span><span>@if ($seeMargin){{ __('psales.cols.margin') }}@endif</span><span></span></div>
                @foreach ($l->item?->suppliers ?? [] as $s)
                    @php($r = $l->replies->firstWhere('company_id', $s->id))
                    @php($disc = $r?->net_cents !== null && $l->item->list_price_cents ? round((1 - $r->net_cents / $l->item->list_price_cents) * 100, 1) : null)
                    <label @class(['pq-row', 'pq-wait' => ! $r])>
                        <input type="radio" name="choose[{{ $l->id }}]" value="{{ $s->id }}" @checked($l->chosen_company_id === $s->id) @disabled(! $open) aria-label="{{ __('purchasing.use', ['name' => $s->name]) }}">
                        <span><b>{{ $s->name }}</b><br><small class="muted">{{ $r ? __('purchasing.replied_usual', ['n' => $s->pivot->discount_bp / 100]) : __('purchasing.waiting_usual', ['n' => $s->pivot->discount_bp / 100]) }}</small></span>
                        <input type="number" step="0.1" min="0" max="100" name="r[{{ $l->id }}][{{ $s->id }}][disc]" value="{{ $disc }}" @disabled(! $open) aria-label="{{ __('purchasing.their_disc') }}">
                        @php($cur = $r?->currency ?: ($lastCur[$s->id] ?? 'EUR'))
                        <span class="pq-net">
                            <select name="r[{{ $l->id }}][{{ $s->id }}][cur]" @disabled(! $open) aria-label="{{ __('purchasing.currency') }}">@foreach (\App\Services\Finance\ExchangeRates::CURRENCIES as $c)<option @selected($cur === $c)>{{ $c }}</option>@endforeach</select>
                            <input type="number" step="0.01" min="0" name="r[{{ $l->id }}][{{ $s->id }}][net]" value="{{ $r?->foreign_cents !== null && $r->currency !== 'EUR' ? number_format($r->foreign_cents / 100, 2, '.', '') : ($r?->net_cents !== null ? number_format($r->net_cents / 100, 2, '.', '') : '') }}" @disabled(! $open) aria-label="{{ __('purchasing.net') }}">
                            @if ($r && $r->currency !== 'EUR' && $r->rate)<small class="muted">{{ __('purchasing.fx_note', ['eur' => $eur($r->net_cents), 'rate' => rtrim(rtrim(number_format($r->rate, 4, ',', '.'), '0'), ','), 'currency' => $r->currency, 'date' => $r->rate_date?->format('d/m')]) }}</small>@endif
                        </span>
                        <input type="date" name="r[{{ $l->id }}][{{ $s->id }}][date]" value="{{ $r?->delivery_date?->toDateString() }}" @disabled(! $open) aria-label="{{ __($pq->delivery === 'cluk' ? 'purchasing.ready_at' : 'purchasing.delivery_us') }}">
                        <span>@if ($seeMargin && $sell && $r?->net_cents !== null)<b @class(['txt-danger' => ($sell - $r->net_cents) / $sell < 0.1])>{{ number_format(($sell - $r->net_cents) / $sell * 100, 1, ',', '') }}%</b>@endif</span>
                        <span class="pq-tag">{{ collect([$cheap && $cheap->company_id === $s->id && $l->replies->whereNotNull('net_cents')->count() > 1 ? __('purchasing.cheapest') : null, $fast && $fast->company_id === $s->id && $l->replies->whereNotNull('delivery_date')->count() > 1 ? __('purchasing.fastest') : null])->filter()->implode(' · ') }}</span>
                    </label>
                @endforeach
            </div>
        @endforeach
        @if ($open)
            <div class="inline-form mt">
                <label class="field"><span>{{ __('purchasing.delivery') }}</span><select name="delivery" required>@unless ($pq->delivery)<option value="">{{ __('purchasing.delivery_pick') }}</option>@endunless @foreach (\App\Models\Purchasing\PurchaseRequest::DELIVERY as $o)<option value="{{ $o }}" @selected($pq->delivery === $o)>{{ __('purchasing.delivery_by.'.$o) }}</option>@endforeach</select></label>
                <button class="btn" type="submit">{{ __('purchasing.save_replies') }}</button>
                <button class="primary" type="submit" name="order" value="1">{{ __('purchasing.order') }}</button>
            </div>
            <p class="muted small">{{ __('purchasing.order_hint') }}</p>
        @endif
    </form>

    @if ($open)
        @php($regSupplier = old('supplier_id', $pq->lines->first()?->item?->suppliers->first()?->id))
        <form method="post" action="{{ route('purchasing.register', $pq) }}" class="card" id="register">@csrf
            <h2>{{ __('purchasing.register.title') }}</h2>
            <p class="muted small">{{ __('purchasing.register.hint') }}</p>
            <div class="form-grid">
                <label class="field"><span>{{ __('purchasing.cols.supplier') }}</span>
                    <select name="supplier_id" data-pick required><option value="">{{ __('purchasing.register.choose') }}</option>@foreach ($allSuppliers as $s)<option value="{{ $s->id }}" @selected((int) $regSupplier === $s->id)>{{ $s->name }}</option>@endforeach</select>
                    @error('supplier_id')<small class="error">{{ $message }}</small>@enderror
                </label>
                <label class="field"><span>{{ __('purchasing.register.ref') }}</span><input name="their_ref" maxlength="60" value="{{ old('their_ref') }}" placeholder="{{ __('purchasing.register.ref_ph') }}"></label>
                <label class="field"><span>{{ __('purchasing.delivery') }}</span><select name="delivery" required>@unless ($pq->delivery)<option value="">{{ __('purchasing.delivery_pick') }}</option>@endunless @foreach (\App\Models\Purchasing\PurchaseRequest::DELIVERY as $o)<option value="{{ $o }}" @selected(old('delivery', $pq->delivery) === $o)>{{ __('purchasing.delivery_by.'.$o) }}</option>@endforeach</select>@error('delivery')<small class="error">{{ $message }}</small>@enderror</label>
            </div>
            <div class="table-wrap mt"><table class="table">
                <thead><tr><th>{{ __('psales.cols.item') }}</th><th class="num">{{ __('psales.cols.qty') }}</th><th class="num">{{ __('purchasing.register.price') }}</th>@if ($seeMargin)<th class="num">{{ __('purchasing.register.sell') }}</th>@endif<th>{{ __($pq->delivery === 'cluk' ? 'purchasing.ready_at' : 'purchasing.delivery_us') }}</th></tr></thead>
                <tbody>
                    @foreach ($pq->lines as $l)
                        @php($known = $l->replies->firstWhere('company_id', (int) $regSupplier))
                        <tr>
                            <td><b>{{ $l->name }}</b><br><small class="muted">{{ $l->item?->number }}</small></td>
                            <td class="num">{{ $l->qty }}</td>
                            <td class="num"><input type="number" step="0.01" min="0" name="lines[{{ $l->id }}][price]" value="{{ old('lines.'.$l->id.'.price', $known?->net_cents !== null ? number_format($known->net_cents / 100, 2, '.', '') : '') }}" class="w-sm" required aria-label="{{ __('purchasing.register.price') }}: {{ $l->name }}"></td>
                            @if ($seeMargin)<td class="num nowrap">{{ $l->quoteLine ? $eur($l->quoteLine->unit_cents) : '—' }}</td>@endif
                            <td><input type="date" name="lines[{{ $l->id }}][date]" value="{{ old('lines.'.$l->id.'.date', $known?->delivery_date?->toDateString()) }}" aria-label="{{ __('purchasing.delivery_us') }}: {{ $l->name }}"></td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
            @error('lines')<p class="flash flash-err">{{ $message }}</p>@enderror
            <label class="check mt"><input type="checkbox" name="link" value="1" checked><span>{{ __('purchasing.register.link') }}</span></label>
            <label class="check"><input type="checkbox" name="mail" value="1"><span>{{ __('purchasing.register.mail') }}</span></label>
            <div class="mt"><button class="primary" type="submit">{{ __('purchasing.register.go') }}</button></div>
        </form>
    @endif

    @if ($pq->orders->isNotEmpty())
        <section class="card">
            <h2>{{ __('purchasing.orders_sent') }}</h2>
            @foreach ($pq->orders as $o)<div class="p-line"><a href="{{ route('purchasing.po', $o) }}"><b>{{ $o->number }}</b> · {{ $o->supplier->name }}</a><span>{{ $eur($o->total_cents) }} · {{ __('purchasing.po_status.'.$o->status) }}</span></div>@endforeach
        </section>
    @endif
    @if ($open)
        <details class="card"><summary>{{ __('purchasing.cancel') }}</summary><form method="post" action="{{ route('purchasing.cancel', $pq) }}" class="mt">@csrf<button class="btn btn-danger" type="submit">{{ __('purchasing.cancel_go') }}</button></form></details>
    @endif
</x-layouts.app>
