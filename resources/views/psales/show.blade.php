@php($eur = fn ($c) => \App\Services\Afrit6\Pricing::eur((int) $c))
@php($pct = fn ($bp) => number_format($bp / 100, 1, ',', '.').'%')
@php($edit = $q->isEditable() && $canWork)
@php($low = $q->lowLines())
@php($day = fn ($d) => $d->locale(app()->getLocale())->translatedFormat('j M'))
<x-layouts.app :title="$q->code()">
    <div class="pagehead">
        <div>
            <div class="kicker"><a href="{{ route('psales.index') }}">{{ mb_strtoupper(__('quotes.kinds.sales')) }}</a>@if ($q->deal) · <a href="{{ route('deals.show', $q->deal) }}">{{ $q->deal->title }}</a>@endif · {{ $q->code() }}</div>
            <h1>{{ $q->title }} · {{ $q->customerName() }}</h1>
            <p class="muted">{{ __('psales.head', ['contact' => $q->contact?->name ?? '—', 'owner' => $q->owner?->name ?? '—', 'valid' => $q->valid_until?->format('d/m/Y') ?? '—']) }}</p>
        </div>
        @include('psales._status')
    </div>
    @include('partials.flash')
    @include('sales._tabs', ['section' => 'quotes'])

    @php($steps = ['draft', 'approval', 'sent', 'accepted', 'ready', 'confirmed', 'goods_in', 'prepared', 'delivered'])
    @php($goods = in_array($q->status, ['accepted', 'confirmed'], true) ? $q->goods() : collect())
    @php($allIn = $goods->isNotEmpty() && $goods->every(fn ($g) => $g->in))
    @php($now = $q->status === 'draft' ? ($low->isNotEmpty() && $q->needsApproval() ? 'approval' : 'draft') : ($q->status === 'accepted' && $q->datesIn() ? 'ready' : ($q->status === 'confirmed' ? ($q->prepared_at ? 'prepared' : ($allIn ? 'goods_in' : 'confirmed')) : $q->status)))
    <ol class="ps-flow mt">@foreach ($steps as $i => $s)<li @class(['on' => $s === $now, 'done' => array_search($now, $steps, true) > $i])>{{ __('psales.flow.'.$s) }}</li>@endforeach</ol>

    <form method="post" action="{{ route('psales.update', $q) }}" class="card card-flush mt" id="lines">@csrf @method('PUT')
        @php($sections = $q->heading_totals ? \App\Support\LineSections::totals($q->lines) : [])
        @if ($edit)<label class="check small pad"><input type="checkbox" name="heading_totals" value="1" @checked($q->heading_totals) onchange="this.form.requestSubmit()"><span>{{ __('quotes.heading_totals') }}</span></label>@endif
        <table class="table ps-lines">
            <thead><tr><th>{{ __('psales.cols.item') }}</th><th class="num">{{ __('psales.cols.qty') }}</th><th class="num">{{ __('psales.cols.list') }}</th><th class="num">{{ __('psales.cols.disc') }}</th><th class="num">{{ __('psales.cols.unit') }}</th>
                @if ($seeCost)<th class="num">{{ __('psales.cols.cost') }}</th><th class="num">{{ __('psales.cols.margin') }}</th>@endif<th>{{ __('psales.cols.delivery') }}</th><th class="num">{{ __('psales.cols.total') }}</th><th></th></tr></thead>
            <tbody>
                @forelse ($q->lines as $l)
                    @php($m = $l->marginBp())
                    <tr id="line-{{ $l->id }}" @class(['ps-low' => $l->kind === 'item' && $m < \App\Models\ProductSales\SalesQuote::MIN_MARGIN_BP && $seeCost, 'line-heading' => $l->heading])>
                        <td>@if ($edit)<div class="line-name"><span class="line-move"><button type="submit" name="move" value="{{ $l->id }}:up" class="iconbtn" title="{{ __('quotes.move_up') }}" aria-label="{{ __('quotes.move_up') }}: {{ $l->name }}" @disabled($loop->first)>▲</button><button type="submit" name="move" value="{{ $l->id }}:down" class="iconbtn" title="{{ __('quotes.move_down') }}" aria-label="{{ __('quotes.move_down') }}: {{ $l->name }}" @disabled($loop->last)>▼</button></span><div>@endif
                        @if ($l->heading && ! $edit)<b>{{ $l->name }}</b>@elseif ($l->kind === 'item')<b>{{ $l->name }}</b><br><small class="muted">{{ $l->item?->number }} · {{ $l->description }}</small>@elseif ($edit)<input name="lines[{{ $l->id }}][name]" value="{{ $l->name }}" maxlength="200" aria-label="{{ __('psales.cols.item') }}">@else<i>{{ $l->name }}</i>@endif
                        @if ($edit)</div></div>@endif</td>
                        <td class="num">@if ($edit && $l->kind !== 'text')<input type="number" min="1" name="lines[{{ $l->id }}][qty]" value="{{ $l->qty }}" class="w-xs" aria-label="{{ __('psales.cols.qty') }}">@else<input type="hidden" name="lines[{{ $l->id }}][qty]" value="{{ $l->qty }}">{{ $l->kind === 'text' ? '' : $l->qty }}@endif</td>
                        <td class="num nowrap">@if ($l->kind === 'charge' && $edit)<input type="number" step="0.01" min="0" name="lines[{{ $l->id }}][price]" value="{{ number_format($l->list_cents / 100, 2, '.', '') }}" class="w-sm" aria-label="{{ __('psales.cols.list') }}">@elseif ($l->kind !== 'text'){{ $eur($l->list_cents) }}@endif</td>
                        <td class="num">@if ($edit && $l->kind === 'item')<input type="number" step="0.5" min="0" max="100" name="lines[{{ $l->id }}][discount]" value="{{ rtrim(rtrim(number_format($l->discount_bp / 100, 2, '.', ''), '0'), '.') }}" class="w-xs" aria-label="{{ __('psales.cols.disc') }}">@elseif ($l->discount_bp){{ $pct($l->discount_bp) }}@endif</td>
                        <td class="num nowrap">{{ $l->kind === 'text' ? '' : $eur($l->unit_cents) }}</td>
                        @php($showCost = $l->kind === 'item' || ($l->kind === 'charge' && $l->cost_cents))@if ($seeCost)<td class="num nowrap">{{ $showCost ? $eur($l->cost_cents) : '' }}</td><td class="num"><b>{{ $showCost ? $pct($m) : '' }}</b></td>@endif
                        <td>@if ($l->kind === 'item' && $l->item)
                            @if ($l->delivery_date)<b>{{ $day($l->delivery_date) }}</b><br><small class="muted">{{ __('psales.del.confirmed') }}</small>
                            @elseif (in_array($q->status, ['accepted', 'confirmed', 'delivered'], true))<small>{{ $l->from_stock ? __('psales.del.stock_n', ['n' => $l->from_stock]) : '' }}@if ($l->toBuy()) {{ __('psales.del.to_buy', ['n' => $l->toBuy()]) }}@endif</small>
                            @else @php($free = $l->item->freeStock())<small>{{ $free >= $l->qty ? __('psales.del.from_stock') : '± '.$day(\App\Services\Purchasing\Purchasing::workdays(today(), $l->item->leadDays() + 1)) }}</small><br><small class="muted">{{ $free >= $l->qty ? __('psales.del.ready', ['date' => $day(\App\Services\Purchasing\Purchasing::workdays(today(), 1))]) : ($free ? __('psales.del.partly', ['n' => $free, 'buy' => $l->qty - $free]) : __('psales.del.order')).' · '.trans_choice('psales.del.days', $l->item->leadDays(), ['n' => $l->item->leadDays()]) }}</small>
                            @endif
                        @endif</td>
                        <td class="num nowrap"><b>{{ $l->kind === 'text' ? '' : $eur($l->amount_cents) }}</b></td>
                        <td>@if ($edit)<button class="btn btn-sm btn-ghost" type="submit" form="rm-{{ $l->id }}" aria-label="{{ __('psales.remove') }}">×</button>@endif</td>
                    </tr>
                    @if (isset($sections[$l->id]))
                        <tr class="line-subtotal"><td colspan="{{ $seeCost ? 8 : 6 }}">{{ __('quotes.subtotal_of', ['name' => $sections[$l->id]['name']]) }}</td><td class="num nowrap"><b>{{ $eur($sections[$l->id]['cents']) }}</b></td><td></td></tr>
                    @endif
                @empty
                    <tr><td colspan="10" class="muted">{{ __('psales.no_lines') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="pad card-foot">
            <div class="ps-totals">
                <span>{{ __('psales.total_excl') }} <b>{{ $eur($q->net_cents) }}</b></span>
                @if ($seeCost)<span>{{ __('psales.cost_total') }} <b>{{ $eur($q->cost_cents) }}</b></span><span>{{ __('psales.margin') }} <b @class(['txt-danger' => $q->marginBp() < \App\Models\ProductSales\SalesQuote::MIN_MARGIN_BP])>{{ $pct($q->marginBp()) }}</b></span>@endif
            </div>
            @if ($edit)<button class="primary" type="submit">{{ __('psales.save') }}</button>@endif
        </div>
        @if ($edit)
            <div class="pad stack-sm">
                <div class="inline-form">
                    <label class="field"><span>{{ __('quotes.language') }}</span><select name="language">@foreach (config('cluk.locales') as $c => $n)<option value="{{ $c }}" @selected($q->language === $c)>{{ $n }}</option>@endforeach</select></label>
                    <label class="field"><span>{{ __('psales.contact') }}</span><select name="contact_id"><option value="">—</option>@foreach ($q->company?->contacts ?? [] as $c)<option value="{{ $c->id }}" @selected($q->contact_id === $c->id)>{{ $c->name }}</option>@endforeach</select></label>
                    <label class="field"><span>{{ __('psales.valid_until') }}</span><input type="date" name="valid_until" value="{{ $q->valid_until?->toDateString() }}"></label>
                    <label class="field"><span>{{ __('psales.delivery') }}</span><select name="delivery_mode">@foreach (['together', 'asap'] as $m)<option value="{{ $m }}" @selected($q->delivery_mode === $m)>{{ __('psales.delivery_modes.'.$m) }}</option>@endforeach</select></label>
                </div>
                <input type="hidden" name="title" value="{{ $q->title }}">
                <label class="field"><span>{{ __('psales.intro_label') }}</span><textarea name="intro" rows="2" maxlength="2000">{{ $q->intro }}</textarea></label>
                <label class="field"><span>{{ __('psales.notes_label') }}</span><textarea name="notes" rows="2" maxlength="2000">{{ $q->notes }}</textarea></label>
            </div>
        @endif
    </form>
    @if ($edit)
        @foreach ($q->lines as $l)<form id="rm-{{ $l->id }}" method="post" action="{{ route('psales.lines.remove', [$q, $l]) }}">@csrf @method('DELETE')</form>@endforeach
        <section class="card mt">
            <form method="post" action="{{ route('psales.lines.add', $q) }}" class="inline-form">@csrf<input type="hidden" name="kind" value="item">
                <select name="item_id" required aria-label="{{ __('psales.add_item') }}" class="ps-pick"><option value="">{{ __('psales.add_item') }}</option>@foreach ($items as $it)<option value="{{ $it->id }}">{{ $it->number }} · {{ $it->brand }} {{ $it->type }}@if ($it->manufacturer_code) ({{ $it->manufacturer_code }})@endif · {{ $eur($it->list_price_cents) }}@if ($it->stock_qty) · {{ __('psales.items.in_stock', ['n' => $it->stock_qty]) }}@endif</option>@endforeach</select>
                <input type="number" name="qty" min="1" value="1" class="w-xs" aria-label="{{ __('psales.cols.qty') }}"><button class="btn" type="submit">{{ __('psales.add') }}</button>
            </form>
            <form method="post" action="{{ route('psales.lines.add', $q) }}" class="inline-form mt">@csrf
                <select name="kind" aria-label="{{ __('psales.add_other') }}"><option value="charge">{{ __('psales.kinds.charge') }}</option><option value="text">{{ __('psales.kinds.text') }}</option><option value="heading">{{ __('quotes.subtitle') }}</option></select>
                <input name="name" maxlength="200" required placeholder="{{ __('psales.other_hint') }}" aria-label="{{ __('psales.add_other') }}"><button class="btn" type="submit">{{ __('psales.add') }}</button>
            </form>
            @php($labour = \App\Models\Sales\LabourType::for('sales')->get())
            <details class="mt" @if ($errors->hasAny(['labour_type_id', 'amount'])) open @endif>
                <summary>{{ __('psales.labour') }}</summary>
                @if ($labour->isNotEmpty())
                    <form method="post" action="{{ route('psales.labour', $q) }}" class="inline-form">@csrf
                        <select name="labour_type_id" required aria-label="{{ __('quotes.labour.type') }}">@foreach ($labour as $lt)<option value="{{ $lt->id }}">{{ $lt->name() }} · {{ $eur($lt->price_cents) }}/{{ __('quotes.labour.per.'.$lt->unit) }}</option>@endforeach</select>
                        <label class="field"><span>{{ __('psales.labour_amount') }}</span><input type="number" name="amount" value="1" min="0.25" step="0.25" class="w-xs" required></label>
                        <input name="note" maxlength="80" placeholder="{{ __('psales.labour_note') }}" aria-label="{{ __('psales.labour_note') }}">
                        <button class="btn" type="submit">{{ __('psales.add') }}</button>
                    </form>
                    @error('labour_type_id')<p class="flash flash-err">{{ $message }}</p>@enderror
                @else
                    <p class="muted small">{{ __('quotes.labour.none') }}@if (auth()->user()->canUseModule('settings', 2)) <a href="{{ route('settings.labour.index') }}">{{ __('nav.items.labour') }} →</a>@endif</p>
                @endif
            </details>
        </section>
    @endif

    @if ($goods->isNotEmpty())
        @php($canGoods = auth()->user()->canUseModule('sales', 2) || auth()->user()->canUseModule('purchasing', 2) || auth()->user()->canUseModule('warehouse', 2))
        <section class="card mt" id="goods">
            <h2>{{ __('psales.goods.title') }} @if ($q->prepared_at)<span class="pill pill-ok">{{ __('psales.goods.handover.'.$q->handover) }}</span>@elseif ($allIn)<span class="pill pill-ok">{{ __('psales.goods.state_in') }}</span>@else<span class="pill pill-warn">{{ __('psales.goods.state_waiting') }}</span>@endif</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>{{ __('psales.cols.item') }}</th><th class="num">{{ __('psales.cols.qty') }}</th><th class="num">{{ __('psales.goods.from_stock') }}</th><th class="num">{{ __('psales.goods.ordered') }}</th><th class="num">{{ __('psales.goods.received') }}</th><th>{{ __('psales.goods.po') }}</th><th></th></tr></thead>
                <tbody>
                    @foreach ($goods as $g)
                        <tr>
                            <td><b>{{ $g->line->name }}</b>@if ($g->line->delivery_date && ! $g->in)<br><small class="muted">{{ __('psales.goods.expected', ['date' => $g->line->delivery_date->format('d/m')]) }}</small>@endif</td>
                            <td class="num">{{ $g->qty }}</td>
                            <td class="num">{{ $g->stock ?: '—' }}</td>
                            <td class="num">{{ $g->ordered ?: '—' }}</td>
                            <td class="num">{{ $g->ordered ? $g->received : '—' }}</td>
                            <td>@foreach ($g->pos as $po)<a href="{{ route('purchasing.po', $po) }}">{{ $po->number }}</a><br>@endforeach</td>
                            <td>@if ($g->in)<span class="pill pill-ok">{{ __('psales.goods.in') }}</span>@elseif ($g->received)<span class="pill pill-warn">{{ __('psales.goods.partly') }}</span>@else<span class="pill pill-off">{{ $g->ordered || $g->stock ? __('psales.goods.waiting') : __('psales.goods.not_ordered') }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
            @php($openPos = $goods->flatMap(fn ($g) => $g->pos)->unique('id')->filter(fn ($po) => in_array($po->status, ['sent', 'confirmed'], true)))
            @if ($canGoods && $openPos->isNotEmpty())
                <div class="goods-actions">
                    <span class="muted small">{{ __('psales.goods.came_in') }}</span>
                    @foreach ($openPos as $po)
                        <form method="post" action="{{ route('psales.received', [$q, $po]) }}">@csrf<button class="btn btn-sm" type="submit">{{ __('psales.goods.receive_all', ['number' => $po->number, 'supplier' => $po->supplier?->name]) }}</button></form>
                    @endforeach
                    <small class="muted">{{ __('psales.goods.partial_hint') }}</small>
                </div>
            @endif
            @if ($q->status === 'confirmed' && $allIn && ! $q->prepared_at && $canGoods)
                <div class="goods-prepare">
                    <p><b>{{ __('psales.goods.ready_to_prepare') }}</b></p>
                    <div class="inline-form"><a class="btn primary" href="{{ route('warehouse.salespick.show', $q) }}">{{ __('psales.picking.open') }}</a><a class="btn" href="{{ route('psales.print', [$q, 'pick']) }}" target="_blank" rel="noopener">{{ __('psales.goods.print_pick', ['number' => $q->docCode('S-PICK')]) }}</a></div>
                </div>
                <details class="mt"><summary class="small">{{ __('psales.picking.quick') }}</summary>
                <form method="post" action="{{ route('psales.prepare', $q) }}" class="goods-prepare">@csrf
                    <fieldset class="tr-pick" aria-label="{{ __('psales.goods.how') }}">
                        @foreach (['pickup', 'delivery'] as $h)<label class="check"><input type="radio" name="handover" value="{{ $h }}" required> {{ __('psales.goods.handover.'.$h) }}</label>@endforeach
                    </fieldset>
                    @error('handover')<small class="error">{{ $message }}</small>@enderror
                    <div><button class="btn" type="submit">{{ __('psales.goods.prepare_go') }}</button></div>
                </form>
                </details>
            @elseif ($q->status === 'accepted' && $allIn)
                <p class="muted small">{{ __('psales.goods.confirm_first', ['number' => $q->docCode('S-OC')]) }}</p>
            @elseif ($q->prepared_at)
                <p class="small">{{ __('psales.goods.prepared_by', ['name' => $q->preparedBy?->name ?? '—', 'date' => $q->prepared_at->format('d/m/Y H:i')]) }} <a href="{{ route('psales.print', [$q, 'dn']) }}" target="_blank" rel="noopener">{{ $q->docCode('S-DN') }}</a> · <a href="{{ route('psales.print', [$q, 'lbl']) }}" target="_blank" rel="noopener">{{ __('psales.picking.print_labels') }}</a> · <a href="{{ route('warehouse.salespick.show', $q) }}">{{ __('psales.picking.title') }}</a></p>
            @endif
        </section>
    @endif

    @if ($canBuy && $buyable->isNotEmpty())
        @php($noCost = $buyable->contains(fn ($l) => ! $l->cost_cents))
        <details class="card mt" id="purchases" @if ($noCost || $errors->has('lines') || $errors->has('buy') || $errors->has('supplier_id')) open @endif>
            <summary><b>{{ __('purchasing.register.title_quote') }}</b> <span class="muted">· {{ trans_choice('purchasing.register.to_buy', $buyable->count(), ['n' => $buyable->count()]) }}</span></summary>
            <p class="muted small">{{ __('purchasing.register.hint_quote') }}</p>
            <form method="post" action="{{ route('psales.purchase', $q) }}" class="stack-sm">@csrf
                <div class="form-grid">
                    <label class="field"><span>{{ __('purchasing.cols.supplier') }}</span>
                        <select name="supplier_id" data-pick required><option value="">{{ __('purchasing.register.choose') }}</option>@foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected((int) old('supplier_id') === $s->id)>{{ $s->name }}</option>@endforeach</select>
                        @error('supplier_id')<small class="error">{{ $message }}</small>@enderror
                    </label>
                    <label class="field"><span>{{ __('purchasing.register.ref') }}</span><input name="their_ref" maxlength="60" value="{{ old('their_ref') }}" placeholder="{{ __('purchasing.register.ref_ph') }}"></label>
                    <label class="field"><span>{{ __('purchasing.delivery') }}</span><select name="delivery" required><option value="">{{ __('purchasing.delivery_pick') }}</option>@foreach (\App\Models\Purchasing\PurchaseRequest::DELIVERY as $o)<option value="{{ $o }}" @selected(old('delivery') === $o)>{{ __('purchasing.delivery_by.'.$o) }}</option>@endforeach</select>@error('delivery')<small class="error">{{ $message }}</small>@enderror</label>
                </div>
                <div class="table-wrap"><table class="table">
                    <thead><tr><th class="w-check"></th><th>{{ __('psales.cols.item') }}</th><th class="num">{{ __('psales.cols.qty') }}</th><th class="num">{{ __('purchasing.register.price') }}</th>@if ($seeCost)<th class="num">{{ __('purchasing.register.sell') }}</th>@endif<th>{{ __('purchasing.delivery_us') }}</th></tr></thead>
                    <tbody>
                        @foreach ($buyable as $l)
                            <tr>
                                <td><input type="checkbox" name="buy[]" value="{{ $l->id }}" @checked(in_array((string) $l->id, (array) old('buy', []), true)) aria-label="{{ $l->name }}"></td>
                                <td><b>{{ $l->name }}</b>@if ($l->item)<br><small class="muted">{{ $l->item->number }}</small>@else<br><small class="muted">{{ __('purchasing.register.free_line') }}</small>@endif</td>
                                <td class="num"><input type="number" min="1" name="lines[{{ $l->id }}][qty]" value="{{ old('lines.'.$l->id.'.qty', $l->kind === 'item' ? max(1, $l->toBuy() ?: $l->qty) : $l->qty) }}" class="w-xs" aria-label="{{ __('psales.cols.qty') }}: {{ $l->name }}"></td>
                                <td class="num"><input type="number" step="0.01" min="0" name="lines[{{ $l->id }}][price]" value="{{ old('lines.'.$l->id.'.price', $l->cost_cents ? number_format($l->cost_cents / 100, 2, '.', '') : '') }}" class="w-sm" aria-label="{{ __('purchasing.register.price') }}: {{ $l->name }}"></td>
                                @if ($seeCost)<td class="num nowrap">{{ $eur($l->unit_cents) }}</td>@endif
                                <td><input type="date" name="lines[{{ $l->id }}][date]" value="{{ old('lines.'.$l->id.'.date') }}" aria-label="{{ __('purchasing.delivery_us') }}: {{ $l->name }}"></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
                @error('lines')<p class="flash flash-err">{{ $message }}</p>@enderror
                @error('buy')<p class="flash flash-err">{{ $message }}</p>@enderror
                <label class="check"><input type="checkbox" name="link" value="1" checked><span>{{ __('purchasing.register.link') }}</span></label>
                <label class="check"><input type="checkbox" name="mail" value="1"><span>{{ __('purchasing.register.mail') }}</span></label>
                <div><button class="primary" type="submit">{{ __('purchasing.register.go') }}</button></div>
                <p class="muted small">{{ __('purchasing.register.more') }}</p>
            </form>
        </details>
    @endif

    <div class="split-2 mt">
        <div class="stack">
            @if ($q->status === 'draft' && $low->isNotEmpty())
                <section @class(['card', 'ps-ap', 'ps-ap-ok' => ! $q->needsApproval()])>
                    <h2>{{ $q->needsApproval() ? __('psales.ap.title') : __('psales.ap.ok', ['name' => $q->approvedBy?->name]) }}</h2>
                    <p>{{ __('psales.ap.text', ['lines' => $low->pluck('name')->implode(', ')]) }}</p>
                    @if ($q->approval_note && ! $q->needsApproval())<p class="muted">“{{ $q->approval_note }}”</p>@endif
                    @if ($q->needsApproval() && $canApprove)
                        <form method="post" action="{{ route('psales.approve', $q) }}" class="stack-sm">@csrf<input name="note" maxlength="500" placeholder="{{ __('psales.ap.note') }}" aria-label="{{ __('psales.ap.note') }}"><div><button class="primary" type="submit">{{ __('psales.ap.approve') }}</button></div></form>
                    @elseif ($q->needsApproval())
                        <p class="muted small">{{ __('psales.ap.wait') }}</p>
                    @endif
                    <p class="muted small">{{ __('psales.ap.rule') }}</p>
                </section>
            @endif

            @if ($canWork && in_array($q->status, ['draft', 'sent'], true) && $q->requests->whereNotIn('status', ['cancelled'])->isEmpty() && $q->lines->where('kind', 'item')->isNotEmpty())
                <section class="card">
                    <h2>{{ __('psales.early_title') }}</h2>
                    <p class="muted small">{{ __('psales.early_hint') }}</p>
                    <form method="post" action="{{ route('psales.prices', $q) }}" class="stack-sm" onsubmit="return confirm(@js(__('psales.early_confirm')))">@csrf
                        @include('purchasing._delivery', ['value' => null])
                        <div><button class="btn" type="submit">{{ __('psales.early_button') }}</button></div></form>
                </section>
            @endif

            @if ($q->requests->isNotEmpty())
                <section class="card">
                    <h2>{{ __('psales.purchasing') }}</h2>
                    @foreach ($q->requests as $r)
                        <div class="p-line"><a href="{{ route('purchasing.pq', $r) }}"><b>{{ $r->number }}</b></a><span class="muted">{{ __('purchasing.pq_status.'.$r->status) }}</span></div>
                        @if (in_array($r->status, ['draft', 'sent'], true))<div class="p-line"><a class="small" href="{{ route('purchasing.pq', $r) }}#register">{{ __('purchasing.register.from_quote') }}</a></div>@endif
                        @foreach ($r->orders as $o)<div class="p-line"><a href="{{ route('purchasing.po', $o) }}">{{ $o->number }}</a><span class="muted">{{ __('purchasing.po_status.'.$o->status) }}@if ($o->lines->max('delivery_date')) · {{ __('purchasing.register.expected', ['date' => $o->lines->max('delivery_date')->format('d/m')]) }}@endif</span></div>@endforeach
                    @endforeach
                    <p class="muted small">{{ __('psales.purchasing_hint') }}</p>
                </section>
            @endif
        </div>
        <div class="stack">
            @if ($canWork)
                <section class="card">
                    <h2>{{ __('psales.next') }}</h2>
                    @if (in_array($q->status, ['draft', 'sent'], true))
                        <form method="post" action="{{ route('psales.send', $q) }}" class="stack-sm">@csrf
                            <label class="field"><span>{{ __('psales.send_to') }}</span><input type="email" name="to" required value="{{ $q->sent_to ?? $q->contact?->email }}"></label>
                            <label class="field"><span>{{ __('psales.message') }}</span><textarea name="message" rows="3" maxlength="3000"></textarea></label>
                            <div><button class="primary" type="submit" @disabled($q->needsApproval() || $q->lines->whereIn('kind', ['item', 'charge'])->isEmpty())>{{ $q->needsApproval() ? __('psales.send_blocked') : ($q->status === 'sent' ? __('psales.resend') : __('psales.send')) }}</button></div>
                        </form>
                    @endif
                    @if ($q->status === 'sent')
                        <details class="mt"><summary>{{ __('psales.accept_staff') }}</summary>
                            <form method="post" action="{{ route('psales.accept', $q) }}" class="stack-sm mt">@csrf<input name="name" required maxlength="120" placeholder="{{ __('psales.accepted_by') }}" aria-label="{{ __('psales.accepted_by') }}"><input name="po_number" maxlength="80" placeholder="{{ __('quotes.po') }}" aria-label="{{ __('quotes.po') }}"><div><button class="btn" type="submit">{{ __('psales.mark_accepted') }}</button></div></form>
                        </details>
                    @endif
                    @if ($q->status === 'accepted')
                        <form method="post" action="{{ route('psales.confirm', $q) }}">@csrf<button class="primary" type="submit" @disabled(! $q->datesIn())>{{ __('psales.send_oc', ['number' => $q->docCode('S-OC')]) }}</button></form>
                        @unless ($q->datesIn())<small class="muted">{{ __('psales.oc_wait') }}</small>@endunless
                    @endif
                    @if ($q->status === 'confirmed')
                        <form method="post" action="{{ route('psales.deliver', $q) }}">@csrf<button @class(['primary' => $q->prepared_at, 'btn' => ! $q->prepared_at]) type="submit">{{ __('psales.mark_delivered') }}</button></form>
                        <small class="muted">{{ __('psales.deliver_hint') }}</small>
                    @endif
                    @if (in_array($q->status, ['draft', 'sent'], true))
                        <details class="mt"><summary>{{ __('psales.mark_declined') }}</summary><form method="post" action="{{ route('psales.declined', $q) }}" class="stack-sm mt">@csrf<input name="reason" maxlength="400" placeholder="{{ __('psales.declined_reason') }}" aria-label="{{ __('psales.declined_reason') }}"><div><button class="btn btn-danger" type="submit">{{ __('psales.mark_declined_go') }}</button></div></form></details>
                    @endif
                    @if (in_array($q->status, ['accepted', 'confirmed', 'delivered'], true))
                        @include('sales.quotes._bill_to', ['q' => $q, 'action' => route('psales.bill_to', $q)])
                    @endif
                    @if (in_array($q->status, ['draft', 'sent', 'accepted'], true))
                        <details class="mt"><summary>{{ __('psales.cancel') }}</summary><form method="post" action="{{ route('psales.cancel', $q) }}" class="mt">@csrf<button class="btn btn-danger" type="submit">{{ __('psales.cancel_go') }}</button></form></details>
                    @endif
                </section>
            @endif
            @if ($q->status === 'delivered')
                <section class="card"><h2>{{ __('nav.items.preinvoice') }}</h2>@include('finance._send', ['type' => 'sales', 'id' => $q->id])</section>
            @endif
            <section class="card">
                <h2>{{ __('psales.docs') }}</h2>
                <ul class="plain-list">
                    <li><a href="{{ route('psales.print', [$q, 'quo']) }}" target="_blank" rel="noopener">{{ $q->number }} · {{ __('documents.types.S-QUO') }}</a></li>
                    @if (in_array($q->status, ['confirmed', 'delivered'], true))
                        <li><a href="{{ route('psales.print', [$q, 'oc']) }}" target="_blank" rel="noopener">{{ $q->docCode('S-OC') }} · {{ __('documents.types.S-OC') }}</a></li>
                    @endif
                    @if (in_array($q->status, ['accepted', 'confirmed', 'delivered'], true))
                        <li><a href="{{ route('psales.print', [$q, 'pick']) }}" target="_blank" rel="noopener">{{ $q->docCode('S-PICK') }} · {{ __('documents.types.S-PICK') }}</a></li>
                        <li><a href="{{ route('psales.print', [$q, 'dn']) }}" target="_blank" rel="noopener">{{ $q->docCode('S-DN') }} · {{ __('documents.types.S-DN') }}</a></li>
                        <li><a href="{{ route('psales.print', [$q, 'lbl']) }}" target="_blank" rel="noopener">{{ __('psales.picking.print_labels') }}</a></li>
                        <li><a href="{{ route('psales.print', [$q, 'pf']) }}" target="_blank" rel="noopener">{{ $q->docCode('S-PF') }} · {{ __('documents.types.S-PF') }}</a></li>
                    @endif
                </ul>
                @if ($q->token)<p class="muted small">{{ __('psales.public_link') }} <a href="{{ route('psales.public', $q->token) }}" target="_blank" rel="noopener">{{ __('psales.open') }}</a></p>@endif
            </section>
            <section class="card">
                <h2>{{ __('users.edit.activity') }}</h2>
                @forelse ($activity as $log)
                    <div class="log-line"><small class="muted">{{ $log->created_at->format('d/m H:i') }} · {{ $log->actor?->name ?? __('users.audit.system') }}</small><div>{{ \App\Support\AuditText::action($log) }}@if ($d = \App\Support\AuditText::details($log)) <span class="muted">· {{ $d }}</span>@endif</div></div>
                @empty
                    <p class="muted">{{ __('users.edit.no_activity') }}</p>
                @endforelse
            </section>
        </div>
    </div>
</x-layouts.app>
