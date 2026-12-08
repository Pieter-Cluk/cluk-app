@php($st = $q->status === 'draft' && $q->needsApproval() ? 'approval' : ($q->status === 'accepted' && $q->datesIn() ? 'ready' : $q->status))
<span @class(['pill', 'pill-warn' => in_array($st, ['approval', 'accepted'], true), 'pill-info' => in_array($st, ['sent', 'ready'], true), 'pill-ok' => in_array($st, ['confirmed', 'delivered'], true), 'pill-off' => in_array($st, ['declined', 'cancelled', 'draft'], true)])>{{ __('psales.statuses.'.$st) }}</span>
@if ($q->status === 'confirmed' && $q->relationLoaded('lines'))
    @if ($q->prepared_at)<span class="pill pill-ok">{{ __('psales.goods.handover.'.$q->handover) }}</span>
    @elseif ($q->allIn())<span class="pill pill-warn">{{ __('psales.goods.state_in') }}</span>
    @else<span class="pill pill-off">{{ __('psales.goods.state_waiting') }}</span>@endif
@endif
