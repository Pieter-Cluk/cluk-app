<x-layouts.app :title="__('psales.picking.title')">
    <div class="pagehead">
        <div>
            <h1>{{ __('psales.picking.title') }}</h1>
            <p class="muted">{{ __('psales.picking.intro') }}</p>
        </div>
    </div>
    @include('partials.flash')

    @foreach (['pick', 'waiting', 'ready'] as $group)
        <section class="card card-flush mt">
            <div class="bill-head"><b>{{ __('psales.picking.groups.'.$group) }}</b> <span class="muted">· {{ $$group->count() }}</span></div>
            @forelse ($$group as $q)
                @php($lines = \App\Services\ProductSales\SalesPicking::lines($q))
                @php($need = $lines->sum(fn ($l) => \App\Services\ProductSales\SalesPicking::need($l)))
                @php($done = $lines->sum(fn ($l) => min($l->picked_qty, \App\Services\ProductSales\SalesPicking::need($l))))
                <a class="inbox-row" href="{{ route('warehouse.salespick.show', $q) }}">
                    <span class="inbox-main"><b>{{ $q->docCode('S-PICK') }}</b> · {{ $q->customerName() }}<br><small class="muted">{{ $q->title }} · {{ trans_choice('psales.picking.products', $lines->count(), ['n' => $lines->count()]) }}</small></span>
                    <span class="inbox-side">
                        @if ($group === 'pick')<span @class(['pill', 'pill-warn' => $done < $need, 'pill-ok' => $done >= $need])>{{ __('psales.picking.progress', ['done' => $done, 'need' => $need]) }}</span>
                        @elseif ($group === 'ready')<span class="pill pill-ok">{{ __('psales.goods.handover.'.$q->handover) }}</span>
                        @else<span class="pill pill-off">{{ __('psales.goods.state_waiting') }}</span>@endif
                    </span>
                </a>
            @empty
                <p class="muted pad">{{ __('psales.picking.none') }}</p>
            @endforelse
        </section>
    @endforeach
</x-layouts.app>
