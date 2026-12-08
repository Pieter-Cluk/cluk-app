@php($fmt = fn ($d, $f = 'D j M · H:i') => $d->locale(app()->getLocale())->translatedFormat($f))
<x-layouts.phone :title="__('warehouse.app')">
    <p class="ph-hello">{{ __('warehouse.hello', ['name' => auth()->user()->first_name, 'date' => $fmt(now(), 'D j M')]) }}</p>
    <a class="primary ph-big" href="{{ route('w.scan') }}">▣ {{ __('warehouse.tabs.scan') }}</a>
    <a class="btn ph-big" href="{{ route('w.delivery') }}">📦 {{ __('warehouse.delivery.title') }}</a>
    <a class="btn ph-big" href="{{ route('w.tech') }}">✓ {{ __('nav.items.techcheck') }}</a>
    @if (auth()->user()->canUseModule('afrit6'))
        @php($a6 = \App\Models\Afrit6\ServiceRequest::whereIn('kind', \App\Http\Controllers\Warehouse\PhoneAfrit6Controller::KINDS)->whereIn('status', ['pending', 'confirmed', 'waiting'])->whereDate('date', '<=', today()->addDays(2))->count())
        <a class="ph-task" href="{{ route('w.a6') }}"><span class="tag tag-a6">AFRIT 6</span><b>{{ __('warehouse.a6.title') }}</b><small>{{ __('warehouse.a6.sub') }}</small><small class="ph-prog">{{ trans_choice('warehouse.a6.open_n', $a6, ['n' => $a6]) }}</small></a>
    @endif

    <h2 class="ph-h">{{ __('warehouse.home.picks') }}</h2>
    @forelse ($picks as $o)
        <a class="ph-task" href="{{ route('w.pick', $o) }}">
            <span class="tag tag-b">{{ __('warehouse.home.tag_pick') }}</span>
            <b>{{ $o->title }}</b>
            <small>{{ $o->customerName() }} · {{ __('warehouse.home.leaves', ['when' => $fmt($o->out_from)]) }}</small>
            <small class="ph-prog">{{ \App\Services\Warehouse\Moves::isPicked($o) ? __('warehouse.home.ready_to_load') : $o->number }}@if ($o->outbound_spot) · {{ $o->outbound_spot }}@endif</small>
        </a>
    @empty
        <p class="muted">{{ __('warehouse.home.no_picks') }}</p>
    @endforelse
    @if ($ahead->isNotEmpty())
        <details class="ph-ahead">
            <summary>{{ __('warehouse.home.ahead', ['n' => $ahead->count()]) }}</summary>
            <p class="muted small">{{ __('warehouse.home.ahead_hint') }}</p>
            @foreach ($ahead as $o)
                @php($pickedAhead = \App\Services\Warehouse\Moves::isPicked($o))
                <a class="ph-task" href="{{ route('w.pick', $o) }}">
                    <span class="tag tag-b">{{ __('warehouse.home.tag_pick') }}</span>
                    <b>{{ $o->title }}</b>
                    <small>{{ $o->customerName() }} · {{ __('warehouse.home.leaves', ['when' => $fmt($o->out_from)]) }}</small>
                    <small class="ph-prog">{{ $pickedAhead ? __('warehouse.home.ready_to_load') : $o->number }}@if ($o->outbound_spot) · {{ $o->outbound_spot }}@endif</small>
                </a>
            @endforeach
        </details>
    @endif

    @php($sub = \App\Http\Controllers\Warehouse\PhoneSubhireController::openTasks((int) config('warehouse.pick_days')))
    @if ($sub['in']->isNotEmpty() || $sub['back']->isNotEmpty())
        <h2 class="ph-h">{{ __('warehouse.sub.home') }}</h2>
        @foreach ($sub['in'] as $r)
            <a class="ph-task" href="{{ route('w.sub', [$r, 'in']) }}"><span @class(['tag', 'tag-sub', 'tag-late' => $r->delivery_at?->isPast()])>{{ __('warehouse.sub.tag_in') }}</span><b>{{ $r->supplier->name }}</b>
                <small>{{ $r->order->title }} · {{ __('warehouse.sub.expected', ['when' => $r->delivery_at ? $fmt($r->delivery_at) : '—']) }}</small><small class="ph-prog">{{ trans_choice('warehouse.sub.pieces', $r->lines->sum('qty'), ['n' => $r->lines->sum('qty')]) }}</small></a>
        @endforeach
        @foreach ($sub['back'] as $r)
            <a class="ph-task" href="{{ route('w.sub', [$r, 'back']) }}"><span @class(['tag', 'tag-sub', 'tag-late' => $r->return_at?->isPast()])>{{ __('warehouse.sub.tag_back') }}</span><b>{{ $r->supplier->name }}</b>
                <small>{{ $r->order->title }} · {{ __('warehouse.sub.back_by', ['when' => $r->return_at ? $fmt($r->return_at) : '—']) }}</small><small class="ph-prog">{{ trans_choice('warehouse.sub.pieces', $r->lines->sum('received_qty'), ['n' => $r->lines->sum('received_qty')]) }}</small></a>
        @endforeach
    @endif

    <h2 class="ph-h">{{ __('warehouse.home.returns') }}</h2>
    @forelse ($returns as $o)
        @php($left = \App\Models\Equipment\Asset::where('out_order_id', $o->id)->where('status', 'out')->count())
        <a class="ph-task" href="{{ route('w.return', $o) }}">
            <span @class(['tag', 'tag-late' => $o->out_until->isPast()])>{{ __('warehouse.home.tag_return') }}</span>
            <b>{{ $o->title }}</b>
            <small>{{ $o->customerName() }} · {{ __('warehouse.home.due', ['when' => $fmt($o->out_until)]) }}</small>
            <small class="ph-prog">{{ trans_choice('warehouse.home.still_out', $left, ['n' => $left]) }}</small>
        </a>
    @empty
        <p class="muted">{{ __('warehouse.home.no_returns') }}</p>
    @endforelse

    <h2 class="ph-h">{{ __('warehouse.home.route') }}</h2>
    @php($order = $zones->keys()->flip())
    @forelse ($route->sortBy(fn ($v, $k) => $order[$k] ?? 999) as $code => $pieces)
        <details class="ph-zone">
            <summary><b>{{ \App\Services\Warehouse\Moves::label($code) }}</b><span class="pill">{{ $pieces->count() }}</span></summary>
            <ul>@foreach ($pieces->sortBy('code') as $a)<li><b>{{ $a->code }}</b> {{ $a->item->name }}@if ($a->status === 'repair') · <span class="txt-danger">{{ __('equipment.statuses.repair') }}</span>@endif</li>@endforeach</ul>
        </details>
    @empty
        <p class="muted">{{ __('warehouse.home.route_empty') }}</p>
    @endforelse
    <p class="muted small ph-foot">{{ __('warehouse.home.route_hint') }}</p>
</x-layouts.phone>
