@php($eur = fn ($c) => \App\Services\Afrit6\Pricing::eur($c))
<section class="card">
    <h2>{{ __('workspace.staff.desks_card') }}</h2>
    @forelse ($rentals as $r)
        <div class="p-line">
            <span><b>{{ $r->space->code }}</b> <small class="muted">{{ $r->starts_on->format('d/m/Y') }} → {{ $r->ends_on?->format('d/m/Y') ?? __('workspace.desks.open_ended') }} · {{ __('workspace.desks.per_month', ['amount' => $eur($r->monthly_price_cents)]) }}</small></span>
            @if ($canManage ?? false)
                <details><summary class="linkbtn">{{ __('afrit6.manage.change') }}</summary>
                    <form method="post" action="{{ route('afrit6.staff.manage.rental', [$member, $r]) }}" class="inline-form mt">
                        @csrf @method('PUT')
                        <input type="date" name="starts_on" value="{{ $r->starts_on->toDateString() }}" required aria-label="{{ __('workspace.staff.starts_on') }}">
                        <input type="date" name="ends_on" value="{{ $r->ends_on?->toDateString() }}" aria-label="{{ __('workspace.staff.ends_on') }}">
                        <input type="number" step="0.01" min="0" name="price" value="{{ number_format($r->monthly_price_cents / 100, 2, '.', '') }}" required aria-label="{{ __('workspace.staff.price_month') }}">
                        <button class="btn" type="submit">{{ __('afrit6.manage.save') }}</button>
                    </form>
                    <form method="post" action="{{ route('afrit6.staff.manage.rental_delete', [$member, $r]) }}" class="mt" onsubmit="return confirm(@js(__('afrit6.manage.rental_delete_confirm')))">@csrf @method('DELETE')<button class="linkbtn txt-danger" type="submit">{{ __('afrit6.manage.rental_delete') }}</button></form>
                </details>
            @elseif ($canDesks && (! $r->ends_on || $r->ends_on->gte(today())))
                <form method="post" action="{{ route('afrit6.staff.desks.end', [$member, $r]) }}" class="inline-form">
                    @csrf
                    <input type="date" name="ends_on" min="{{ $r->starts_on->toDateString() }}" value="{{ ($r->ends_on ?? today())->toDateString() }}" aria-label="{{ __('workspace.staff.end') }}">
                    <button class="btn" type="submit">{{ __('workspace.staff.end') }}</button>
                </form>
            @endif
        </div>
    @empty
        <p class="muted">{{ __('workspace.staff.no_rentals') }}</p>
    @endforelse
    @if ($canDesks && $member->isActive())
        <h3 class="h3">{{ __('workspace.staff.add_desk') }}</h3>
        <form method="post" action="{{ route('afrit6.staff.desks.store', $member) }}" class="form-grid">
            @csrf
            <label class="field"><span>{{ __('workspace.staff.tabs.desks') }}</span>
                <select name="space_id" required>@foreach ($desks as $d)<option value="{{ $d->id }}" @selected(old('space_id') == $d->id)>{{ $d->code }} · {{ __('workspace.desks.zones.'.$d->zone) }}</option>@endforeach</select>
            </label>
            <label class="field"><span>{{ __('workspace.staff.price_month') }}</span><input type="number" step="0.01" min="0" name="price" value="{{ old('price', number_format(config('afrit6.prices.desk_month') / 100, 2, '.', '')) }}" required></label>
            <label class="field"><span>{{ __('workspace.staff.starts_on') }}</span><input type="date" name="starts_on" value="{{ old('starts_on', today()->toDateString()) }}" required></label>
            <label class="field"><span>{{ __('workspace.staff.ends_on') }}</span><input type="date" name="ends_on" value="{{ old('ends_on') }}"><small>{{ __('workspace.staff.ends_hint') }}</small></label>
            <div class="span-2"><button class="btn" type="submit">{{ __('workspace.staff.add') }}</button></div>
        </form>
    @endif
</section>

<section class="card" id="storage">
    <h2>{{ __('workspace.places.title') }}</h2>
    @forelse ($storage as $r)
        <div class="p-line">
            <span><b>{{ __('workspace.kinds.'.$r->kind) }} · {{ $r->qty }} ×</b>
                <small class="muted">{{ __('workspace.services.since', ['date' => $r->date->format('d/m/Y')]) }}@if ($r->ends_on) · {{ __('workspace.services.last_day', ['date' => $r->ends_on->format('d/m/Y')]) }}@endif</small></span>
            <a class="linkbtn" href="{{ route('afrit6.staff.tasks.show', $r) }}">{{ __('workspace.places.request') }} →</a>
        </div>
        <div class="inline-form" style="flex-wrap:wrap;margin:4px 0 12px">
            @forelse ($r->places as $p)
                @php($since = $p->pivot->from_on ? \Illuminate\Support\Carbon::parse($p->pivot->from_on) : null)
                @if ($canDesks)
                    <details class="place-pill">
                        <summary class="pill">{{ $p->code }} <small class="muted">{{ __('warehouse.settings.'.$p->kind) }}@if ($since) · {{ __('workspace.places.since', ['date' => $since->format('d/m')]) }}@endif</small> ▾</summary>
                        <div class="place-pop">
                            <form method="post" action="{{ route('afrit6.staff.places.from', [$r, $p]) }}" class="inline-form">@csrf @method('PATCH')
                                <label class="field"><span>{{ __('workspace.places.from_on') }}</span><input type="date" name="from_on" value="{{ $since?->toDateString() }}" min="{{ $r->date->toDateString() }}" required></label>
                                <button class="btn btn-sm" type="submit">{{ __('workspace.places.save_from') }}</button>
                            </form>
                            <form method="post" action="{{ route('afrit6.staff.places.remove', [$r, $p]) }}" class="inline-form" onsubmit="return confirm(@js(__('workspace.places.free_confirm', ['place' => $p->code])))">@csrf @method('DELETE')
                                <label class="field"><span>{{ __('workspace.places.until_on') }}</span><input type="date" name="until_on" value="{{ today()->toDateString() }}" min="{{ $since?->toDateString() }}"></label>
                                <button class="btn btn-sm btn-danger" type="submit">{{ __('workspace.places.free') }}</button>
                            </form>
                            <small class="muted">{{ __('workspace.places.billed_hint') }}</small>
                        </div>
                    </details>
                @else
                    <span class="pill">{{ $p->code }} <small class="muted">{{ __('warehouse.settings.'.$p->kind) }}@if ($since) · {{ __('workspace.places.since', ['date' => $since->format('d/m')]) }}@endif</small></span>
                @endif
            @empty
                <span class="txt-warn small">{{ __('workspace.places.none_yet') }}</span>
            @endforelse
            @if ($r->places->count() > $r->qty)<span class="txt-warn small">{{ __('workspace.places.more_than', ['n' => $r->places->count(), 'qty' => $r->qty]) }}</span>@endif
        </div>
        @php($freed = $r->placeUses->filter(fn ($u) => $u->until_on && $u->until_on->gte(today()->subDays(62))))
        @if ($freed->isNotEmpty())
            <p class="muted small">{{ __('workspace.places.freed_list') }}
                @foreach ($freed as $u){{ $u->position?->code }} ({{ $u->from_on?->format('d/m') }} – {{ $u->until_on->format('d/m') }})@if (! $loop->last), @endif @endforeach
            </p>
        @endif
        @if ($canDesks)
            @if ($placeChoices[$r->id]->isNotEmpty())
                <form method="post" action="{{ route('afrit6.staff.places.add', $r) }}" class="inline-form">
                    @csrf
                    <select name="position_id" aria-label="{{ __('workspace.places.pick') }}">@foreach ($placeChoices[$r->id] as $p)<option value="{{ $p->id }}">{{ $p->code }} · {{ __('warehouse.settings.'.$p->kind) }}</option>@endforeach</select>
                    <input type="date" name="from_on" value="{{ today()->max($r->date)->toDateString() }}" min="{{ $r->date->toDateString() }}" aria-label="{{ __('workspace.places.from_on') }}" title="{{ __('workspace.places.from_on') }}">
                    <button class="btn" type="submit">{{ __('workspace.places.set') }}</button>
                </form>
            @else
                <p class="muted small">{{ __('workspace.places.no_free') }}@if (Route::has('locations.positions')) <a href="{{ route('locations.positions') }}">{{ __('workspace.places.to_places') }} →</a>@endif</p>
            @endif
        @endif
    @empty
        <p class="muted">{{ __('workspace.places.no_storage') }}</p>
    @endforelse
    @error('place')<p class="txt-danger small">{{ $message }}</p>@enderror
    <p class="muted small">{{ __('workspace.places.hint') }}</p>
</section>

<section class="card">
    <h2>{{ __('workspace.staff.door') }}</h2>
    @if ($member->door_requested_at)<p class="flash flash-err">{{ __('workspace.staff.door_requested', ['date' => $member->door_requested_at->format('d/m/Y H:i')]) }}@if ($member->door_request_note) · “{{ $member->door_request_note }}”@endif</p>@endif
    @if ($canDoor)
        <form method="post" action="{{ route('afrit6.staff.door', $member) }}" class="inline-form">
            @csrf @method('PUT')
            <input name="door_code" inputmode="numeric" pattern="[0-9 ]{4,12}" value="{{ $member->door_code }}" aria-label="{{ __('workspace.staff.door') }}">
            <button class="btn" type="submit">{{ __('workspace.tasks.save') }}</button>
        </form>
        <p class="muted small">{{ __('workspace.staff.door_hint') }}</p>
    @else
        <p>{{ $member->door_code ? __('workspace.staff.door_set') : __('workspace.staff.door_none') }}</p>
        <p class="muted small">{{ __('workspace.staff.door_no_right') }}</p>
    @endif
</section>

@if ($openTasks->isNotEmpty())
    <section class="card">
        <h2>{{ __('workspace.staff.open_tasks') }}</h2>
        @foreach ($openTasks as $t)
            <div class="p-line"><a href="{{ route('afrit6.staff.tasks.show', $t) }}"><b>{{ __('workspace.kinds.'.$t->kind) }}</b></a><span class="muted">{{ $t->date->format('d/m') }} · {{ __('workspace.tasks.status.'.$t->taskStatus()) }}</span></div>
        @endforeach
    </section>
@endif

@if ($bill)
    @foreach ([['workspace.staff.bill_title', $bill], ['workspace.staff.last_bill', $lastBill]] as [$label, $b])
        <h2 class="h2">{{ __($label) }}</h2>
        @include('afrit6._bill', ['bill' => $b])
        @php($saved = $statements->first(fn ($s) => $s->period_start->isSameDay($b['start'])))
        @if ($saved)
            <p class="muted small">{{ __('workspace.statement.saved_already') }} <a href="#statements">{{ __('workspace.staff.statements') }} ↓</a></p>
        @elseif ($canStatement && $b['lines'])
            <form method="post" action="{{ route('afrit6.staff.statements.store', $member) }}">
                @csrf <input type="hidden" name="day" value="{{ $b['start']->toDateString() }}">
                <button class="btn" type="submit">{{ __('workspace.staff.save_statement') }}</button>
            </form>
        @endif
    @endforeach
@endif

@if ($statements->isNotEmpty())
    <section class="card" id="statements">
        <h2>{{ __('workspace.staff.statements') }}</h2>
        @foreach ($statements as $s)
            @php($pf = \App\Services\Afrit6\Statements::proforma($s))
            @php($pfState = ! $pf ? 'none' : ($pf->status === 'cancelled' ? ($pf->no_invoice_reason ? 'not_invoiced' : 'none') : (in_array($pf->status, ['check', 'back'], true) ? 'to_check' : 'sent')))
            <div class="p-line">
                <span>{{ __('workspace.bill.period', ['from' => $s->period_start->format('d/m/Y'), 'to' => $s->period_end->format('d/m/Y')]) }}
                    <span @class(['pill', 'pill-warn' => $pfState === 'to_check', 'pill-ok' => $pfState === 'sent', 'pill-off' => in_array($pfState, ['not_invoiced', 'none'], true)])>{{ __('workspace.statement.states.'.$pfState) }}</span>
                    <small class="muted">{{ __('workspace.staff.by', ['name' => $s->createdBy?->name ?? '—']) }}@if ($pfState === 'not_invoiced') · “{{ $pf->no_invoice_reason }}”@endif</small></span>
                <b @class(['muted' => $pfState === 'not_invoiced'])>{{ $eur($s->total_cents) }}</b>
            </div>
            @if ($canStatement && $pfState !== 'sent')
                <div class="inline-form" style="margin:0 0 12px;flex-wrap:wrap">
                    <form method="post" action="{{ route('afrit6.staff.statements.recalc', [$member, $s]) }}">@csrf<button class="btn btn-sm" type="submit" title="{{ __('workspace.statement.recalc_hint') }}">{{ __($pfState === 'not_invoiced' ? 'workspace.statement.recalc_again' : 'workspace.statement.recalc') }}</button></form>
                    @if ($pfState !== 'not_invoiced')
                        <details><summary class="btn btn-sm btn-danger">{{ __('workspace.statement.void') }}</summary>
                            <form method="post" action="{{ route('afrit6.staff.statements.void', [$member, $s]) }}" class="inline-form mt-sm">@csrf
                                <input name="reason" maxlength="500" required placeholder="{{ __('workspace.statement.void_reason') }}" aria-label="{{ __('workspace.statement.void_reason') }}">
                                <button class="btn btn-sm btn-danger" type="submit">{{ __('workspace.statement.void_go') }}</button>
                            </form>
                        </details>
                    @endif
                </div>
            @endif
        @endforeach
        @if ($canStatement)<p class="muted small">{{ __('workspace.statement.hint') }}</p>@endif
    </section>
@endif
