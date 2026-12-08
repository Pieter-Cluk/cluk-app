<x-layouts.app :title="$q->docCode('S-PICK')">
    @php($need = fn ($l) => \App\Services\ProductSales\SalesPicking::need($l))
    <div class="pagehead">
        <div>
            <div class="kicker"><a href="{{ route('warehouse.salespick.index') }}">{{ mb_strtoupper(__('psales.picking.title')) }}</a></div>
            <h1>{{ $q->docCode('S-PICK') }} · {{ $q->customerName() }}</h1>
            <p class="muted">{{ $q->title }} · {{ $q->number }}@if ($q->po_number) · {{ __('quotes.po') }} {{ $q->po_number }}@endif @if ($q->owner) · {{ $q->owner->name }}@endif</p>
        </div>
        <div class="inline-form">
            <a class="btn" href="{{ route('warehouse.salespick.doc', [$q, 'pick']) }}" target="_blank" rel="noopener">{{ __('psales.picking.print_pick') }}</a>
            @if ($q->prepared_at)
                <a class="btn primary" href="{{ route('warehouse.salespick.doc', [$q, 'dn']) }}" target="_blank" rel="noopener">{{ __('psales.picking.print_dn') }}</a>
                <a class="btn" href="{{ route('warehouse.salespick.doc', [$q, 'lbl']) }}" target="_blank" rel="noopener">{{ __('psales.picking.print_labels') }}</a>
            @endif
        </div>
    </div>
    @include('partials.flash')

    @if ($q->prepared_at)
        <p class="flash flash-ok">{{ __('psales.goods.prepared_by', ['name' => $q->preparedBy?->name ?? '—', 'date' => $q->prepared_at->format('d/m/Y H:i')]) }} {{ __('psales.goods.handover.'.$q->handover) }}.</p>
    @elseif (! $allIn)
        <p class="flash">{{ __('psales.picking.not_all_in') }}</p>
    @endif

    @if ($canWork)
        <form method="post" action="{{ route('warehouse.salespick.scan', $q) }}" class="card pick-scan" id="scan">@csrf
            <label class="field"><span>{{ __('psales.picking.scan') }}</span><input name="code" autofocus autocomplete="off" inputmode="text" placeholder="{{ __('psales.picking.scan_ph') }}"></label>
            <button class="btn" type="submit">{{ __('psales.picking.scan_go') }}</button>
            @error('scan')<p class="flash flash-err">{{ $message }}</p>@enderror
        </form>
    @endif

    <form method="post" action="{{ route('warehouse.salespick.picked', $q) }}" class="card card-flush mt" id="pick">@csrf
        <div class="bill-head"><b>{{ __('psales.picking.to_pick') }}</b> @if ($allPicked)<span class="pill pill-ok">{{ __('psales.picking.all_picked') }}</span>@endif</div>
        <div class="table-wrap"><table class="table pick-table">
            <thead><tr><th>{{ __('psales.picking.location') }}</th><th>{{ __('psales.cols.item') }}</th><th class="hide-sm">{{ __('psales.doc.item_no') }}</th><th class="num">{{ __('psales.cols.qty') }}</th><th class="num">{{ __('psales.picking.picked') }}</th></tr></thead>
            <tbody>
                @foreach ($lines as $l)
                    <tr @class(['row-done' => $l->picked_qty >= $need($l)])>
                        <td><b>{{ $l->item?->location ?? '—' }}</b></td>
                        <td>{{ $l->name }}</td>
                        <td class="hide-sm"><small>{{ $l->item?->number }}@if ($l->item?->ean)<br>{{ $l->item->ean }}@endif</small></td>
                        <td class="num"><b>{{ $need($l) }}</b></td>
                        <td class="num">@if ($canWork)<input type="number" min="0" max="{{ $need($l) }}" name="picked[{{ $l->id }}]" value="{{ $l->picked_qty }}" class="w-xs" aria-label="{{ __('psales.picking.picked') }}: {{ $l->name }}">@else{{ $l->picked_qty }}@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        @if ($canWork)
            <div class="pad inline-form"><button class="btn" type="submit">{{ __('psales.picking.save') }}</button><button class="btn" type="submit" name="all" value="1">{{ __('psales.picking.mark_all') }}</button></div>
        @endif
    </form>

    <section class="card mt" id="packages">
        <h2>{{ __('psales.picking.packages') }}</h2>
        <p class="muted small">{{ __('psales.picking.packages_hint') }}</p>
        @error('pack')<p class="flash flash-err">{{ $message }}</p>@enderror
        @if ($q->packages->isNotEmpty())
            <form method="post" action="{{ route('warehouse.salespick.pack', $q) }}">@csrf
                <div class="table-wrap"><table class="table">
                    <thead><tr><th>{{ __('psales.cols.item') }}</th>@foreach ($q->packages as $p)<th class="num">#{{ $p->number }}</th>@endforeach</tr></thead>
                    <tbody>
                        <tr><td class="muted small">{{ __('psales.picking.kind') }} / kg</td>
                            @foreach ($q->packages as $p)<td class="num">
                                @if ($canWork)
                                    <select name="meta[{{ $p->id }}][kind]" aria-label="{{ __('psales.picking.kind') }} #{{ $p->number }}">@foreach (\App\Models\ProductSales\SalesPackage::KINDS as $k)<option value="{{ $k }}" @selected($p->kind === $k)>{{ __('psales.picking.kinds.'.$k) }}</option>@endforeach</select>
                                    <input type="number" step="0.1" min="0" name="meta[{{ $p->id }}][weight]" value="{{ $p->weight_kg }}" class="w-xs" placeholder="kg" aria-label="kg #{{ $p->number }}">
                                @else{{ __('psales.picking.kinds.'.$p->kind) }}@if ($p->weight_kg) · {{ $p->weight_kg }} kg @endif @endif
                            </td>@endforeach
                        </tr>
                        @foreach ($lines as $l)
                            <tr><td>{{ $l->name }} <small class="muted">× {{ $need($l) }}</small></td>
                                @foreach ($q->packages as $p)
                                    @php($in = (int) optional($p->contents->firstWhere('sales_quote_line_id', $l->id))->qty)
                                    <td class="num">@if ($canWork)<input type="number" min="0" name="contents[{{ $p->id }}][{{ $l->id }}]" value="{{ $in ?: '' }}" class="w-xs" aria-label="#{{ $p->number }}: {{ $l->name }}">@else{{ $in ?: '' }}@endif</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
                @if ($canWork)<div class="mt"><button class="btn" type="submit">{{ __('psales.picking.save_packing') }}</button></div>@endif
            </form>
            @if ($canWork)
                <div class="inline-form mt">@foreach ($q->packages as $p)<form method="post" action="{{ route('warehouse.salespick.package.remove', [$q, $p]) }}">@csrf @method('DELETE')<button class="btn btn-sm" type="submit">{{ __('psales.picking.remove_package', ['n' => $p->number]) }}</button></form>@endforeach</div>
            @endif
        @endif
        @if ($canWork)
            <form method="post" action="{{ route('warehouse.salespick.package.add', $q) }}" class="inline-form mt">@csrf
                <select name="kind" aria-label="{{ __('psales.picking.kind') }}">@foreach (\App\Models\ProductSales\SalesPackage::KINDS as $k)<option value="{{ $k }}">{{ __('psales.picking.kinds.'.$k) }}</option>@endforeach</select>
                <input type="number" step="0.1" min="0" name="weight" class="w-sm" placeholder="kg" aria-label="kg">
                <button class="btn" type="submit">{{ __('psales.picking.add_package') }}</button>
            </form>
        @endif
    </section>

    @if ($canWork)
        <form method="post" action="{{ route('warehouse.salespick.finish', $q) }}" class="card mt pick-finish" id="finish">@csrf
            <h2>{{ __('psales.picking.finish_title') }}</h2>
            @error('finish')<p class="flash flash-err">{{ $message }}</p>@enderror
            <fieldset class="tr-pick" aria-label="{{ __('psales.goods.how') }}">
                @foreach (['pickup', 'delivery'] as $h)<label class="check"><input type="radio" name="handover" value="{{ $h }}" class="js-handover" @checked(old('handover') === $h) required> {{ __('psales.goods.handover.'.$h) }}</label>@endforeach
            </fieldset>
            @error('handover')<small class="error">{{ $message }}</small>@enderror
            <div class="js-address" @if (old('handover') !== 'delivery') hidden @endif>
                @if (count($addresses) > 1)
                    <label class="field"><span>{{ __('psales.picking.choose_address') }}</span><select class="js-address-pick">@foreach ($addresses as $label => $text)<option value="{{ $text }}">{{ $label }} · {{ str_replace("\n", ', ', $text) }}</option>@endforeach</select></label>
                @endif
                <label class="field"><span>{{ __('psales.picking.address') }}</span><textarea name="address" rows="3" maxlength="500">{{ old('address', $q->delivery_address ?? (array_values($addresses)[0] ?? '')) }}</textarea></label>
                @error('address')<small class="error">{{ $message }}</small>@enderror
            </div>
            <div><button class="primary" type="submit" @disabled(! $allPicked)>{{ __('psales.goods.prepare_go') }}</button> @unless ($allPicked)<small class="muted">{{ __('psales.picking.pick_first') }}</small>@endunless</div>
        </form>
        <script>
        (() => {
            const box = document.querySelector('.js-address'), pick = document.querySelector('.js-address-pick'), text = box?.querySelector('textarea');
            document.querySelectorAll('.js-handover').forEach(r => r.addEventListener('change', () => { box.hidden = r.value !== 'delivery' || !r.checked; }));
            pick?.addEventListener('change', () => { text.value = pick.value; });
        })();
        </script>
    @endif
</x-layouts.app>
