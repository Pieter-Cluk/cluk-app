@php($eur = fn ($c) => \App\Services\Afrit6\Pricing::eur((int) $c))
@php($num = fn ($n, $d = 2) => rtrim(rtrim(number_format((float) $n, $d, '.', ''), '0'), '.'))
@php($def = $quote->defaultFactor())
<x-layouts.app :title="$quote->code()">
    <div class="pagehead">
        <div>
            <div class="kicker">
                <a href="{{ route('quotes.index') }}">{{ mb_strtoupper(__('quotes.title')) }}</a>
                @if ($quote->deal) · <a href="{{ route('deals.show', $quote->deal) }}">{{ $quote->deal->title }}</a>@endif
            </div>
            <h1>{{ $quote->title }}</h1>
            <p class="muted">{{ __('quotes.kind') }} · <b>{{ $quote->number }}</b> · {{ __('quotes.version', ['n' => $quote->version]) }} · {{ $quote->customerName() }}@if ($quote->contact) · {{ $quote->contact->name }}@endif · {{ __('quotes.vat_line', ['pct' => $quote->vatPercent()]) }} · {{ config('cluk.locales')[$quote->language] ?? $quote->language }}</p>
        </div>
        @include('sales.quotes._status', ['quote' => $quote, 'lg' => true])
    </div>
    @include('partials.flash')
    @if ($quote->deal?->company_id && $quote->deal->company_id !== $quote->company_id && $quote->isLatest() && ! in_array($quote->status, ['draft', 'replaced', 'cancelled'], true))
        <p class="flash flash-warn">{{ __($quote->status === 'accepted' ? 'quotes.bill_to.deal_moved_accepted' : 'quotes.bill_to.deal_moved', ['quote' => $quote->customerName(), 'deal' => $quote->deal->company?->name]) }}</p>
    @endif

    @if ($quote->status !== 'draft')
        <section @class(['card', 'answer-box', 'answer-'.$quote->displayStatus()])>
            @switch($quote->displayStatus())
                @case('sent')
                    <p>{{ __('quotes.state.sent', ['to' => $quote->sent_to, 'date' => $quote->sent_at?->format('d/m/Y H:i'), 'until' => $quote->reserved_until?->format('d/m/Y H:i'), 'valid' => $quote->valid_until?->format('d/m/Y')]) }}</p>
                    @break
                @case('expired')
                    <p>{{ __('quotes.state.expired', ['date' => $quote->valid_until?->format('d/m/Y')]) }}</p>
                    @break
                @case('accepted')
                    <p><b>{{ __('quotes.state.accepted', ['name' => $quote->answered_name, 'date' => $quote->answered_at?->format('d/m/Y H:i')]) }}</b>@if ($quote->po_number) · {{ __('quotes.po') }}: <b>{{ $quote->po_number }}</b>@endif</p>
                    @break
                @case('change')
                    <p><b>{{ __('quotes.state.change', ['name' => $quote->answered_name ?: '—', 'date' => $quote->answered_at?->format('d/m/Y H:i')]) }}</b></p>
                    <blockquote>{!! nl2br(e($quote->answer_note)) !!}</blockquote>
                    @break
                @case('declined')
                    <p><b>{{ __('quotes.state.declined', ['reason' => __('quotes.decline_reasons.'.$quote->decline_reason), 'date' => $quote->answered_at?->format('d/m/Y H:i')]) }}</b></p>
                    @if ($quote->answer_note)<blockquote>{{ $quote->answer_note }}</blockquote>@endif
                    @break
                @case('replaced')
                    <p>{{ __('quotes.state.replaced') }}</p>
                    @break
            @endswitch
            <div class="form-actions">
                @if ($quote->token)<a class="btn" href="{{ route('quote.public', $quote->token) }}" target="_blank" rel="noopener">{{ __('quotes.customer_page') }}</a>@endif
                <a class="btn" href="{{ route('quotes.print', $quote) }}" target="_blank" rel="noopener">{{ __('quotes.print') }}</a>
                @if ($canWork && $quote->isLatest() && in_array($quote->status, ['sent', 'change', 'declined'], true))
                    <form method="post" action="{{ route('quotes.revise', $quote) }}">@csrf<button class="primary" type="submit">{{ __('quotes.revise') }}</button></form>
                @endif
            </div>
            @if ($canWork && $quote->status === 'accepted' && $quote->isLatest())
                @php($reOrder = \App\Models\Rental\Order::where('quote_id', $quote->id)->whereIn('status', ['allocation', 'approved'])->first())
                @if ($reOrder)
                    <details class="mt" id="reopen" @if ($errors->has('reason')) open @endif>
                        <summary><b>{{ __('quotes.reopen.title') }}</b></summary>
                        @if ($reOrder->loaded_at)
                            <p class="muted small">{{ __('quotes.reopen.loaded', ['number' => $reOrder->number]) }}</p>
                        @else
                            <p class="muted small">{{ __('orders.change.reopen_hint') }}</p>
                            <form method="post" action="{{ route('quotes.reopen', $quote) }}" class="stack-sm">@csrf
                                <input name="reason" required maxlength="500" value="{{ old('reason') }}" placeholder="{{ __('orders.change.reopen_reason') }}" aria-label="{{ __('orders.change.reopen_reason') }}">
                                @error('reason')<small class="error">{{ $message }}</small>@enderror
                                <div><button class="btn" type="submit">{{ __('quotes.reopen.go') }}</button></div>
                            </form>
                        @endif
                    </details>
                @endif
            @endif
            @if ($canWork && $quote->status === 'accepted')
                @include('sales.quotes._bill_to', ['q' => $quote, 'action' => route('quotes.bill_to', $quote), 'resend' => ! \App\Services\Factory\Bookings::forQuote($quote)])
            @endif
            @if ($canWork && in_array($quote->status, ['sent', 'change'], true))
                <details class="mt">
                    <summary>{{ __('quotes.mark_accepted') }}</summary>
                    <p class="muted small">{{ __('quotes.mark_accepted_hint') }}</p>
                    <form method="post" action="{{ route('quotes.accepted', $quote) }}" class="inline-form">
                        @csrf
                        <input name="name" required maxlength="120" placeholder="{{ __('quotes.confirmed_by') }}" aria-label="{{ __('quotes.confirmed_by') }}" value="{{ $quote->contact?->name }}">
                        <input name="po_number" maxlength="80" placeholder="{{ __('quotes.po') }}" aria-label="{{ __('quotes.po') }}">
                        <button class="btn" type="submit">{{ __('quotes.mark_accepted_go') }}</button>
                    </form>
                </details>
                @include('sales.quotes._decline')
            @endif
        </section>
    @endif
    @if ($canWork && $quote->isDraft())
        <section class="card">@include('sales.quotes._decline')</section>
    @endif

    <div class="split split-wide">
        <div class="stack">
            @if ($canEdit)<form method="post" action="{{ route('quotes.update', $quote) }}" id="quote-form">@csrf @method('PUT')@endif
            <section class="card">
                <div class="period">
                    <div>
                        <div class="kicker">{{ __('quotes.out_label') }}</div>
                        @if ($canEdit)
                            <div class="inline-form">
                                <label class="field"><span>{{ __('quotes.out_from') }}</span><input type="datetime-local" name="out_from" required value="{{ old('out_from', $quote->out_from->format('Y-m-d\TH:i')) }}"></label>
                                <label class="field"><span>{{ __('quotes.out_until') }}</span><input type="datetime-local" name="out_until" required value="{{ old('out_until', $quote->out_until->format('Y-m-d\TH:i')) }}"></label>
                            </div>
                        @endif
                        <p class="muted small">{{ __('quotes.out_text', ['days' => $quote->outDays(), 'from' => $quote->out_from->format('d/m H:i'), 'until' => $quote->out_until->format('d/m H:i')]) }}</p>
                    </div>
                    <div>
                        <div class="kicker">{{ __('quotes.use_label') }}</div>
                        @if ($canEdit)
                            <div class="inline-form">
                                <label class="field"><span>{{ __('quotes.use_from') }}</span><input type="date" name="use_from" required value="{{ old('use_from', $quote->use_from->toDateString()) }}"></label>
                                <label class="field"><span>{{ __('quotes.use_until') }}</span><input type="date" name="use_until" required value="{{ old('use_until', $quote->use_until->toDateString()) }}"></label>
                            </div>
                        @endif
                        <p class="muted small">{{ trans_choice('quotes.used_days', $quote->usedDays(), ['n' => $quote->usedDays()]) }} → {{ __('quotes.factor') }} <b>{{ $num($def) }}</b></p>
                    </div>
                </div>

                @php($sections = $quote->heading_totals ? \App\Support\LineSections::totals($quote->lines) : [])
                @if ($canEdit)
                    <label class="check small"><input type="checkbox" name="heading_totals" value="1" @checked($quote->heading_totals) onchange="this.form.requestSubmit()"><span>{{ __('quotes.heading_totals') }}</span></label>
                @endif
                <div class="table-wrap">
                    <table class="table table-tight quote-lines">
                        <thead><tr>
                            <th>{{ __('quotes.cols.item') }}</th><th class="num">{{ __('quotes.cols.qty') }}</th>
                            <th class="num">{{ __('quotes.factor') }}</th><th class="num">{{ __('quotes.cols.price') }}</th><th class="num">{{ __('quotes.cols.discount') }}</th><th class="num">{{ __('quotes.cols.amount') }}</th>@if ($canEdit)<th><span class="sr-only">{{ __('quotes.remove') }}</span></th>@endif
                        </tr></thead>
                        <tbody>
                            @forelse ($quote->lines as $line)
                                @php($free = $line->item ? $avail->free($line->item) : null)
                                @php($short = $free !== null && (float) $line->qty > $free)
                                <tr id="line-{{ $line->id }}" @class(['line-text' => $line->kind === 'text', 'line-heading' => $line->heading])>
                                    <td>
                                        @if ($canEdit)
                                            <input type="hidden" name="lines[{{ $line->id }}][position]" value="{{ $line->position }}">
                                            <div class="line-name">
                                                <span class="line-move">
                                                    <button type="submit" name="move" value="{{ $line->id }}:up" class="iconbtn" title="{{ __('quotes.move_up') }}" aria-label="{{ __('quotes.move_up') }}: {{ $line->name }}" @disabled($loop->first)>▲</button>
                                                    <button type="submit" name="move" value="{{ $line->id }}:down" class="iconbtn" title="{{ __('quotes.move_down') }}" aria-label="{{ __('quotes.move_down') }}: {{ $line->name }}" @disabled($loop->last)>▼</button>
                                                </span>
                                                <input name="lines[{{ $line->id }}][name]" value="{{ $line->name }}" maxlength="200" required aria-label="{{ $line->heading ? __('quotes.subtitle') : __('quotes.cols.item') }}">
                                            </div>
                                            @if ($line->isRepair())
                                                @php($piece = $line->repairedAsset())
                                                <label class="line-serial"><span>{{ __('quotes.repair.serial') }}</span>
                                                    <input name="lines[{{ $line->id }}][serial]" value="{{ $line->serial }}" maxlength="80" placeholder="{{ __('quotes.repair.placeholder') }}">
                                                </label>
                                                @if ($piece)<small class="muted">{{ $piece->item?->name }} · {{ $piece->code }}</small>@elseif (! $line->serial)<span class="avail av-short">{{ __('quotes.repair.needed') }}</span>@endif
                                            @endif
                                            @if ($line->kind !== 'text')
                                                <details class="line-note" @if ($line->note) open @endif>
                                                    <summary>{{ $line->note ? __('quotes.note.label') : __('quotes.note.add') }}</summary>
                                                    <textarea name="lines[{{ $line->id }}][note]" rows="2" maxlength="2000" placeholder="{{ __('quotes.note.placeholder') }}" aria-label="{{ __('quotes.note.label') }}: {{ $line->name }}">{{ $line->note }}</textarea>
                                                </details>
                                            @endif
                                        @else
                                            <b>{{ $line->name }}</b>
                                            @if ($line->serial)<br><small class="muted">{{ __('quotes.repair.sn') }} {{ $line->serial }}</small>@endif
                                            @if ($line->note)<br><small class="muted">{!! nl2br(e($line->note)) !!}</small>@endif
                                        @endif
                                        @if ($line->number)<br><small class="muted">{{ $line->number }}@if ($line->item?->kind === 'package') · {{ $line->item->contents->map(fn ($c) => $c->pivot->qty.' × '.$c->name)->implode(' · ') }}@endif</small>@endif
                                        @if ($line->kind === 'item' && ! $line->unit_price_cents && $line->item && ! $line->item->day_price_cents)
                                            <span class="avail av-short">{{ __('quotes.note.price_needed') }}</span>
                                        @endif
                                        @if ($line->kind === 'item' && $free !== null)
                                            <span @class(['avail', 'av-ok' => ! $short, 'av-short' => $short])>{{ $short ? __('quotes.short', ['free' => max(0, $free), 'missing' => (int) ceil((float) $line->qty) - max(0, $free)]) : __('quotes.free', ['n' => $free]) }}</span>
                                        @endif
                                        @if ($canWork)
                                            @foreach ($subPrices[$line->id] ?? [] as $sp)
                                                <br><small class="sub-price">{{ __('quotes.sub.partner') }}: {{ $sp['line']->qty }} × {{ $sp['request']->supplier->name }} · @if ($sp['request']->status === 'not_available'){{ __('quotes.sub.na') }}@elseif ($sp['line']->price_cents !== null)<b>{{ __('orders.per_day', ['amount' => $eur($sp['line']->price_cents)]) }}</b>@elseif ($sp['request']->status === 'sent'){{ __('quotes.sub.waiting') }}@else{{ __('quotes.sub.not_sent') }}@endif</small>
                                            @endforeach
                                        @endif
                                    </td>
                                    @if ($line->kind === 'text')
                                        <td colspan="5"></td>
                                    @elseif ($canEdit)
                                        <td class="num"><input type="number" step="0.01" min="0" name="lines[{{ $line->id }}][qty]" value="{{ $line->qtyLabel() }}" class="in-num" aria-label="{{ __('quotes.cols.qty') }}"></td>
                                        <td class="num">@if ($line->usesFactor())<input type="number" step="0.01" min="0" name="lines[{{ $line->id }}][factor]" value="{{ $line->factor !== null ? $num($line->factor) : '' }}" placeholder="{{ $num($def) }}" class="in-num" aria-label="{{ __('quotes.factor') }}"><small class="muted">{{ $line->factor !== null ? __('quotes.manual') : __('quotes.auto') }}</small>@else<input type="hidden" name="lines[{{ $line->id }}][factor]" value="{{ $line->factor !== null ? $num($line->factor) : '' }}">—@endif</td>
                                        <td class="num"><input type="number" step="0.01" name="lines[{{ $line->id }}][price]" value="{{ number_format($line->unit_price_cents / 100, 2, '.', '') }}" class="in-num" aria-label="{{ __('quotes.cols.price') }}"></td>
                                        <td class="num">@if ($line->isNet())<small class="muted" title="{{ __('quotes.net_hint') }}">{{ __('quotes.net') }}</small>@else<input type="number" step="0.1" min="0" max="100" name="lines[{{ $line->id }}][discount]" value="{{ $line->discount_bp ? $num($line->discount_bp / 100) : '' }}" placeholder="0" class="in-num in-sm" aria-label="{{ __('quotes.cols.discount') }}">@endif</td>
                                        <td class="num nowrap"><b>{{ $eur($line->amount_cents) }}</b></td>
                                    @else
                                        <td class="num">{{ $line->qtyLabel() }}</td>
                                        <td class="num">{{ $line->usesFactor() ? $num($line->effectiveFactor($def)) : '—' }}</td>
                                        <td class="num nowrap">{{ $eur($line->unit_price_cents) }}</td>
                                        <td class="num">{{ $line->discount_bp ? $num($line->discount_bp / 100).'%' : '' }}</td>
                                        <td class="num nowrap"><b>{{ $eur($line->amount_cents) }}</b></td>
                                    @endif
                                    @if ($canEdit)
                                        @if ($line->kind === 'text')<input type="hidden" name="lines[{{ $line->id }}][qty]" value="0">@endif
                                        <td><button type="submit" form="rm-{{ $line->id }}" class="iconbtn" title="{{ __('quotes.remove') }}" aria-label="{{ __('quotes.remove') }}: {{ $line->name }}">✕</button></td>
                                    @endif
                                </tr>
                                @if (isset($sections[$line->id]))
                                    <tr class="line-subtotal"><td colspan="5">{{ __('quotes.subtotal_of', ['name' => $sections[$line->id]['name']]) }}</td><td class="num nowrap"><b>{{ $eur($sections[$line->id]['cents']) }}</b></td>@if ($canEdit)<td></td>@endif</tr>
                                @endif
                            @empty
                                <tr><td colspan="7" class="muted">{{ __('quotes.no_lines') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            @if ($canEdit)
                {{-- Right under the lines (also on a phone). The fields belong to their own small forms below the quote form. --}}
                <section class="card q-add" id="add-item">
                    <h2>{{ __('quotes.add_item') }}</h2>
                    <p class="muted small">{{ __('quotes.add_item_hint', ['period' => $quote->out_from->format('d/m').' – '.$quote->out_until->format('d/m')]) }}</p>
                    <div class="stack-sm q-search" data-search="{{ route('quotes.search', $quote) }}">
                        <input name="number" form="add-item-form" required autocomplete="off" placeholder="{{ __('quotes.search_hint') }}" aria-label="{{ __('quotes.search_hint') }}" class="js-item-search">
                        <ul class="suggest" hidden></ul>
                        <div class="inline-form"><input type="number" name="qty" form="add-item-form" value="1" min="0.01" step="0.01" class="in-num" aria-label="{{ __('quotes.cols.qty') }}"><button class="primary" type="submit" form="add-item-form">{{ __('quotes.add') }}</button></div>
                    </div>
                    <div class="q-add-more">
                        <details>
                            <summary>{{ __('quotes.add_charge') }}</summary>
                            <div class="stack-sm mt">
                                <input name="name" form="add-charge-form" required maxlength="200" placeholder="{{ __('quotes.charge_hint') }}" aria-label="{{ __('quotes.charge_name') }}">
                                <div class="inline-form">
                                    <input type="number" name="qty" form="add-charge-form" value="1" min="0.01" step="0.01" class="in-num" aria-label="{{ __('quotes.cols.qty') }}">
                                    <input type="number" name="price" form="add-charge-form" step="0.01" required placeholder="€" class="in-num" aria-label="{{ __('quotes.cols.price') }}">
                                    <button class="btn" type="submit" form="add-charge-form">{{ __('quotes.add') }}</button>
                                </div>
                            </div>
                        </details>
                        @php($labour = \App\Models\Sales\LabourType::for('rental')->get())
                        <details @if ($errors->hasAny(['labour_type_id', 'people', 'amount'])) open @endif>
                            <summary>{{ __('quotes.labour.add') }}</summary>
                            @if ($labour->isNotEmpty())
                                <div class="stack-sm mt">
                                    <select name="labour_type_id" form="add-labour-form" aria-label="{{ __('quotes.labour.type') }}" required>@foreach ($labour as $lt)<option value="{{ $lt->id }}">{{ $lt->name() }} · {{ \App\Services\Afrit6\Pricing::eur($lt->price_cents) }}/{{ __('quotes.labour.per.'.$lt->unit) }}</option>@endforeach</select>
                                    <div class="inline-form">
                                        <label class="field"><span>{{ __('quotes.labour.people_label') }}</span><input type="number" name="people" form="add-labour-form" value="1" min="1" max="200" step="1" class="in-num"></label>
                                        <label class="field"><span>{{ __('quotes.labour.amount_label') }}</span><input type="number" name="amount" form="add-labour-form" value="8" min="0.25" step="0.25" class="in-num"></label>
                                    </div>
                                    <input name="when" form="add-labour-form" maxlength="60" placeholder="{{ __('quotes.labour.when_hint') }}" aria-label="{{ __('quotes.labour.when_hint') }}">
                                    <button class="btn" type="submit" form="add-labour-form">{{ __('quotes.add') }}</button>
                                </div>
                            @else
                                <p class="muted small mt">{{ __('quotes.labour.none') }}@if (auth()->user()->canUseModule('settings', 2)) <a href="{{ route('settings.labour.index') }}">{{ __('nav.items.labour') }} →</a>@endif</p>
                            @endif
                        </details>
                        <details>
                            <summary>{{ __('quotes.add_subtitle') }}</summary>
                            <div class="stack-sm mt">
                                <input name="name" form="add-heading-form" required maxlength="200" placeholder="{{ __('quotes.subtitle_hint') }}" aria-label="{{ __('quotes.add_subtitle') }}">
                                <button class="btn" type="submit" form="add-heading-form">{{ __('quotes.add') }}</button>
                            </div>
                        </details>
                        <details>
                            <summary>{{ __('quotes.add_text') }}</summary>
                            <div class="stack-sm mt">
                                <input name="name" form="add-text-form" required maxlength="200" placeholder="{{ __('quotes.text_hint') }}" aria-label="{{ __('quotes.add_text') }}">
                                <button class="btn" type="submit" form="add-text-form">{{ __('quotes.add') }}</button>
                            </div>
                        </details>
                    </div>
                </section>
            @endif

            <section class="card" id="transport">
                <h2>{{ __('quotes.transport.title') }}</h2>
                @if ($canEdit)
                    <div class="lg-choice" role="radiogroup" aria-label="{{ __('quotes.transport.title') }}">
                        @foreach (\App\Models\Sales\Quote::logisticsOptions() as $opt)
                            <label class="lg-opt"><input type="radio" name="logistics" value="{{ $opt }}" @checked(old('logistics', $quote->logistics) === $opt)><span><b>{{ __('quotes.transport.options.'.$opt) }}</b><small class="muted">{{ __('quotes.transport.hints.'.$opt) }}</small></span></label>
                        @endforeach
                    </div>
                    <div class="form-grid mt lg-delivery">
                        <label class="field"><span>{{ __('quotes.transport.price') }}</span><input type="number" step="0.01" min="0" name="transport" value="{{ old('transport', $quote->transport_cents ? number_format($quote->transport_cents / 100, 2, '.', '') : '') }}" placeholder="{{ __('quotes.transport.price_ph') }}"></label>
                        <label class="field"><span>{{ __('quotes.transport.note') }}</span><input name="transport_note" maxlength="300" value="{{ old('transport_note', $quote->transport_note) }}" placeholder="{{ __('quotes.transport.note_ph') }}"></label>
                    </div>
                    <p class="muted small">{{ __('quotes.transport.later_hint') }}</p>
                @else
                    <p><b>{{ __('quotes.transport.options.'.$quote->logistics) }}</b>@if ($quote->logistics === 'delivery') · {{ $quote->transportToPrice() ? __('quotes.transport.price_follows') : $eur($quote->transport_cents) }}@endif @if ($quote->transport_note)<br><span class="muted">{{ $quote->transport_note }}</span>@endif</p>
                    @if ($quote->order && $quote->order->status !== 'cancelled')
                        <p class="muted small">{!! __('quotes.transport.on_order', ['order' => '<a href="'.e(route('orders.show', $quote->order).'#logistics').'">'.e($quote->order->number).'</a>']) !!}</p>
                    @endif
                @endif
            </section>

            <section class="card">
                <div class="totals">
                    <div class="tot"><span>{{ __('quotes.subtotal', ['n' => $quote->lines->where('kind', '!=', 'text')->count()]) }}</span><span>{{ $eur($quote->subtotal_cents) }}</span></div>
                    <div class="tot">
                        <span>{{ __('quotes.project_discount') }} @if ($canEdit)<input type="number" step="0.1" min="0" max="100" name="project_discount" value="{{ $quote->project_discount_bp ? $num($quote->project_discount_bp / 100) : '' }}" placeholder="0" class="in-num in-sm" aria-label="{{ __('quotes.project_discount') }}"> %@elseif ($quote->project_discount_bp) {{ $num($quote->project_discount_bp / 100) }}%@endif</span>
                        <span>− {{ $eur($quote->discount_cents) }}</span>
                    </div>
                    @if ($quote->project_discount_bp && $quote->lines->contains(fn ($l) => $l->isNet()))<small class="muted">{{ __('quotes.net_project') }}</small>@endif
                    @if ($quote->logistics === 'delivery')
                        <div class="tot"><span>{{ __('quotes.transport.transport_line') }}</span><span>{{ $quote->transportToPrice() ? __('quotes.transport.price_follows') : $eur($quote->transport_cents) }}</span></div>
                    @endif
                    <div class="tot tot-strong"><span>{{ __('quotes.total_excl') }}</span><span>{{ $eur($quote->net_cents) }}</span></div>
                    <div class="tot muted"><span>{{ __('quotes.vat', ['pct' => $quote->vatPercent()]) }}</span><span>{{ $eur($quote->vat_cents) }}</span></div>
                    <div class="tot tot-grand"><span>{{ __('quotes.total') }}</span><span>{{ $eur($quote->gross_cents) }}</span></div>
                </div>
            </section>

            <section class="card">
                <h2>{{ __('quotes.texts') }}</h2>
                @if ($canEdit)
                    <div class="form-grid">
                        <label class="field span-2"><span>{{ __('deals.fields.title') }}</span><input name="title" required maxlength="200" value="{{ old('title', $quote->title) }}"></label>
                        <label class="field"><span>{{ __('deals.fields.contact_id') }}</span><select name="contact_id"><option value="">—</option>@foreach ($contacts as $c)<option value="{{ $c->id }}" @selected($quote->contact_id === $c->id)>{{ $c->name }}@if ($c->email) · {{ $c->email }}@endif</option>@endforeach @if ($quote->contact && ! $contacts->contains('id', $quote->contact_id))<option value="{{ $quote->contact_id }}" selected>{{ $quote->contact->name }}</option>@endif</select></label>
                        <label class="field"><span>{{ __('quotes.language') }}</span><select name="language">@foreach (config('cluk.locales') as $code => $label)<option value="{{ $code }}" @selected($quote->language === $code)>{{ $label }}</option>@endforeach</select></label>
                        <label class="field span-2"><span>{{ __('quotes.location') }}</span><input name="location" maxlength="200" value="{{ old('location', $quote->location) }}" placeholder="{{ __('quotes.location_hint') }}"></label>
                        <label class="field span-2"><span>{{ __('quotes.intro_label') }}</span><textarea name="intro" rows="2" maxlength="2000" placeholder="{{ __('quotes.intro_hint') }}">{{ old('intro', $quote->intro) }}</textarea></label>
                        <label class="field span-2"><span>{{ __('quotes.notes_label') }}</span><textarea name="notes" rows="2" maxlength="2000" placeholder="{{ __('quotes.notes_hint') }}">{{ old('notes', $quote->notes) }}</textarea></label>
                    </div>
                    <div class="form-actions"><button class="primary" type="submit">{{ __('quotes.save') }}</button><a class="btn" href="{{ route('quotes.print', $quote) }}" target="_blank" rel="noopener">{{ __('quotes.print') }}</a></div>
                @else
                    <dl class="facts">
                        <dt>{{ __('quotes.location') }}</dt><dd>{{ $quote->location ?: '—' }}</dd>
                        @if ($quote->intro)<dt>{{ __('quotes.intro_label') }}</dt><dd>{!! nl2br(e($quote->intro)) !!}</dd>@endif
                        @if ($quote->notes)<dt>{{ __('quotes.notes_label') }}</dt><dd>{!! nl2br(e($quote->notes)) !!}</dd>@endif
                    </dl>
                @endif
            </section>
            @if ($canEdit)</form>@endif

            @if ($canEdit)
                <form method="post" action="{{ route('quotes.lines.add', $quote) }}" id="add-item-form" hidden>@csrf<input type="hidden" name="kind" value="item"></form>
                <form method="post" action="{{ route('quotes.lines.add', $quote) }}" id="add-charge-form" hidden>@csrf<input type="hidden" name="kind" value="charge"></form>
                <form method="post" action="{{ route('quotes.lines.add', $quote) }}" id="add-text-form" hidden>@csrf<input type="hidden" name="kind" value="text"></form>
                <form method="post" action="{{ route('quotes.lines.add', $quote) }}" id="add-heading-form" hidden>@csrf<input type="hidden" name="kind" value="text"><input type="hidden" name="heading" value="1"></form>
                <form method="post" action="{{ route('quotes.labour.add', $quote) }}" id="add-labour-form" hidden>@csrf</form>
            @endif
            @if ($canEdit)
                @foreach ($quote->lines as $line)
                    <form method="post" action="{{ route('quotes.lines.remove', [$quote, $line]) }}" id="rm-{{ $line->id }}" hidden>@csrf @method('DELETE')</form>
                @endforeach
            @endif
        </div>

        <aside class="stack">
            @if ($subOpen || $subRequests->isNotEmpty())
                @php($subDrafts = $subRequests->where('status', 'draft')->filter(fn ($r) => $r->lines->isNotEmpty()))
                @php($itemLines = $quote->lines->where('kind', 'item'))
                <section class="card" id="subhire">
                    <h2>{{ __('quotes.sub.title') }}</h2>
                    <p class="muted small">{{ __('quotes.sub.hint') }}</p>
                    @foreach ($subRequests as $r)
                        <div class="sub-req">
                            <div class="row-between"><a href="{{ route('subhire.show', $r) }}"><b>{{ $r->code() }}</b> · {{ $r->supplier->name }}</a>@include('rental.subhire._status', ['r' => $r])</div>
                            @foreach ($r->lines as $l)
                                <small class="muted">{{ $l->qty }} × {{ $l->name }} · {{ $l->price_cents !== null ? __('orders.per_day', ['amount' => $eur($l->price_cents)]) : ($l->last_price_cents ? __('orders.last_price', ['amount' => $eur($l->last_price_cents)]) : '—') }}</small><br>
                            @endforeach
                        </div>
                    @endforeach
                    @if ($subOpen && $itemLines->isNotEmpty())
                        <form method="post" action="{{ route('quotes.subhire.add', $quote) }}" class="stack-sm mt">
                            @csrf
                            <select name="line_id" required aria-label="{{ __('quotes.cols.item') }}">
                                <option value="">{{ __('quotes.sub.choose_line') }}</option>
                                @foreach ($itemLines as $line)
                                    @php($free = $line->item ? $avail->free($line->item) : null)
                                    @php($miss = $free !== null ? max(0, (int) ceil((float) $line->qty) - max(0, $free)) : 0)
                                    <option value="{{ $line->id }}" data-miss="{{ $miss ?: (int) ceil((float) $line->qty) }}" data-partners="{{ $line->item ? $line->item->partners->pluck('company_id')->implode(',') : '' }}" data-preferred="{{ $line->item?->partners->firstWhere('preferred', true)?->company_id }}">{{ $line->qtyLabel() }} × {{ $line->name }}{{ $miss ? ' · '.__('quotes.sub.missing', ['n' => $miss]) : '' }}</option>
                                @endforeach
                            </select>
                            <select data-pick name="supplier_id" required aria-label="{{ __('orders.partner') }}">
                                <option value="">{{ __('orders.choose_partner') }}</option>
                                @foreach ($suppliers->sortByDesc(fn ($s) => in_array('subhire', $s->supplies ?? [], true)) as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
                            </select>
                            <label class="field"><span>{{ __('orders.pieces') }}</span><input type="number" name="qty" min="1" value="1" class="in-num in-sm js-sub-qty"></label>
                            <fieldset class="tr-pick" aria-label="{{ __('orders.transport.title') }}">
                                @foreach (\App\Models\Rental\SubhireRequest::TRANSPORT as $opt)<label class="check"><input type="radio" name="transport" value="{{ $opt }}" required> {{ __('orders.transport.short.'.$opt) }}</label>@endforeach
                            </fieldset>
                            <button class="btn" type="submit">{{ __('quotes.sub.add') }}</button>
                            @if ($suppliers->isEmpty())<small class="muted">{{ __('orders.no_suppliers') }}</small>@endif
                        </form>
                        @if ($subDrafts->isNotEmpty())
                            <form method="post" action="{{ route('quotes.subhire.send', $quote) }}" class="mt">@csrf<button class="btn primary" type="submit">{{ __('orders.send_all', ['n' => $subDrafts->count()]) }}</button></form>
                        @endif
                        <script>
                        (() => {
                            // Pieces: what is missing on the chosen line (or its qty).
                            const box = document.getElementById('subhire');
                            const pick = box?.querySelector('select[name=line_id]'), qty = box?.querySelector('.js-sub-qty');
                            if (!pick || !qty) return;
                            const sup = box.querySelector('select[name=supplier_id]');
                            const base = sup ? [...sup.options].map(o => [o.value, o.textContent]) : [];
                            const star = @js(__('equipment.partners.star'));
                            const set = () => {
                                const o = pick.selectedOptions[0];
                                if (o && o.dataset.miss) qty.value = o.dataset.miss;
                                if (!sup) return;
                                // The item's sub-hire partners first, the preferred one chosen.
                                const ids = (o?.dataset.partners || '').split(',').filter(Boolean);
                                const keep = sup.value;
                                const rows = base.slice(1).map(([v, t]) => [v, t, ids.includes(v)]).sort((a, b) => (b[2] - a[2]) || ids.indexOf(a[0]) - ids.indexOf(b[0]));
                                sup.innerHTML = '';
                                sup.append(new Option(base[0][1], ''));
                                rows.forEach(([v, t, p]) => sup.append(new Option(p ? star + ' ' + t : t, v)));
                                sup.value = o?.dataset.preferred || (ids.includes(keep) ? keep : (ids[0] || keep));
                                sup.dispatchEvent(new Event('change'));
                            };
                            pick.addEventListener('change', set); set();
                        })();
                        </script>
                    @endif
                    <p class="muted small mt">{{ __('quotes.sub.after') }}</p>
                </section>
            @endif
            @if ($canEdit)
                <section class="card">
                    <h2>{{ __('quotes.send') }}</h2>
                    <p class="muted small">{{ __('quotes.send_hint') }}</p>
                    <form method="post" action="{{ route('quotes.send', $quote) }}" class="stack-sm">
                        @csrf
                        <label class="field"><span>{{ __('quotes.send_to') }}</span><input type="email" name="to" required maxlength="190" value="{{ old('to', $quote->contact?->email ?? $quote->company?->email) }}" list="quote-emails"></label>
                        <datalist id="quote-emails">@foreach ($contacts->whereNotNull('email') as $c)<option value="{{ $c->email }}">{{ $c->name }}</option>@endforeach</datalist>
                        <label class="field"><span>{{ __('quotes.message') }}</span><textarea name="message" rows="4" maxlength="3000" placeholder="{{ __('quotes.message_hint') }}">{{ old('message') }}</textarea></label>
                        <button class="primary" type="submit" @disabled($quote->lines->isEmpty())>{{ __('quotes.send_go', ['name' => $quote->contact?->first_name ?? __('quotes.customer')]) }}</button>
                        <small class="muted">{{ __('quotes.save_first') }}</small>
                    </form>
                </section>
            @endif

            <section class="card">
                <h2>{{ __('quotes.logistics') }}</h2>
                <dl class="facts">
                    <dt>{{ __('quotes.weight') }}</dt><dd>{{ number_format($logistics['kg'], 0, ',', '.') }} kg</dd>
                    <dt>{{ __('quotes.volume') }}</dt><dd>{{ number_format($logistics['m3'], 2, ',', '.') }} m³</dd>
                    <dt>{{ __('quotes.insured') }}</dt><dd>{{ $eur($logistics['insured_cents']) }}</dd>
                </dl>
                <p class="muted small">{{ __('quotes.logistics_hint') }}</p>
            </section>

            @if ($versions->count() > 1)
                <section class="card">
                    <h2>{{ __('quotes.versions') }}</h2>
                    <ul class="plain-list">
                        @foreach ($versions as $v)
                            <li>@if ($v->id === $quote->id)<b>v{{ $v->version }}</b>@else<a href="{{ route('quotes.show', $v->id) }}">v{{ $v->version }}</a>@endif · {{ __('quotes.statuses.'.$v->status) }} · {{ $eur($v->gross_cents) }}</li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </aside>
    </div>

    @if ($canEdit)
        <script>
        (() => {
            const form = document.querySelector('[data-search]');
            const input = form?.querySelector('.js-item-search');
            const list = form?.querySelector('.suggest');
            if (!input) return;
            let timer;
            input.addEventListener('input', () => {
                clearTimeout(timer);
                const q = input.value.trim();
                if (q.length < 2) { list.hidden = true; return; }
                timer = setTimeout(async () => {
                    const res = await fetch(form.dataset.search + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                    if (!res.ok) return;
                    const items = await res.json();
                    list.innerHTML = '';
                    items.forEach(i => {
                        const li = document.createElement('li');
                        const b = document.createElement('button');
                        b.type = 'button';
                        b.className = 'suggest-item';
                        const free = i.free === null ? '' : ' · ' + @json(__('quotes.free', ['n' => '__N__'])).replace('__N__', i.free);
                        b.innerHTML = '<b></b><small></small>';
                        b.querySelector('b').textContent = i.name;
                        b.querySelector('small').textContent = i.number + ' · ' + (i.chips && i.chips.length ? i.chips.join(' · ') + ' · ' : '') + i.price + ' ' + i.unit + free;
                        b.addEventListener('click', () => { input.value = i.number; list.hidden = true; form.querySelector('[name=qty]').focus(); });
                        li.appendChild(b);
                        list.appendChild(li);
                    });
                    list.hidden = items.length === 0;
                }, 200);
            });
        })();
        </script>
    @endif
</x-layouts.app>
