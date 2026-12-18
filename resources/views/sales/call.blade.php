{{-- Call sheet for a mail that bounced: what to say (in the customer's language) and fields that go onto the cards. --}}
@php
    $say = fn (string $key, array $p = []) => __('callsheet.say.'.$key, $p, $lang);
    $mine = fn (string $key, array $p = []) => $lang !== app()->getLocale() ? __('callsheet.say.'.$key, $p) : null;
    $me = auth()->user()->first_name ?: auth()->user()->name;
    $cname = $c?->name;
    $address = $co ? trim(collect([$co->street, trim($co->postcode.' '.$co->city)])->filter()->implode(', ')) : '';
    $tel = fn (?string $n) => $n ? '<a href="tel:'.e(preg_replace('/[^0-9+]/', '', $n)).'">'.e($n).'</a>' : null;
    $bad = fn ($o) => mb_strtolower((string) $o->email) === mb_strtolower($email);
@endphp
<x-layouts.app :title="__('callsheet.title')">
    <div class="pagehead">
        <div>
            <div class="kicker"><a href="{{ route('salestasks.index', ['kind' => 'mail']) }}">{{ mb_strtoupper(__('salestasks.kinds.mail')) }}</a>@if ($co) · <a href="{{ route('companies.show', $co) }}">{{ $co->name }}</a>@endif</div>
            <h1>📞 {{ __('callsheet.title') }}: {{ $co?->name ?? $cname ?? $email }}</h1>
            <p class="muted">{{ __('callsheet.help') }}</p>
        </div>
    </div>
    @include('partials.flash')

    <section class="card stack-sm">
        <h2>{{ __('callsheet.who') }}</h2>
        @if ($co && $contacts->isNotEmpty())
            <form method="get" action="{{ route('salestasks.call', $task) }}" class="inline-form">
                <label class="field"><span>{{ __('callsheet.pick.label') }}</span>
                    <select name="contact" onchange="this.form.submit()">
                        @foreach ($contacts as $o)<option value="{{ $o->id }}" @selected($o->id === $c?->id)>{{ $bad($o) ? '⚠ ' : '' }}{{ $o->name }}@if ($o->pivot?->job_title) · {{ $o->pivot->job_title }}@endif{{ $o->email ? ' · '.$o->email : '' }}</option>@endforeach
                        <option value="0" @selected(! $c)>{{ __('callsheet.pick.company_only', ['company' => $co->name]) }}</option>
                    </select></label>
                <noscript><button class="btn" type="submit">{{ __('callsheet.pick.go') }}</button></noscript>
            </form>
            @if ($contacts->filter($bad)->count() > 1)<small class="muted">{{ __('callsheet.pick.several', ['n' => $contacts->filter($bad)->count(), 'email' => $email]) }}</small>@endif
        @endif
        <div class="form-grid">
            @if ($c)<div><small class="muted">{{ __('callsheet.contact') }}</small><br><b>{{ $cname }}</b>@if ($co) <a class="small" href="{{ route('companies.contacts.edit', [$co, $c]) }}" target="_blank" rel="noopener">{{ __('callsheet.pick.card') }} ↗</a>@endif @if ($pivot?->job_title) <span class="muted">· {{ $pivot->job_title }}</span>@endif<br>{!! collect([$tel($c->mobile), $tel($c->phone)])->filter()->implode(' · ') ?: '<span class="muted">'.e(__('callsheet.no_phone')).'</span>' !!}</div>@endif
            @if ($co)<div><small class="muted">{{ __('callsheet.company') }}</small><br><b>{{ $co->name }}</b> <a class="small" href="{{ route('companies.show', $co) }}" target="_blank" rel="noopener">{{ __('callsheet.pick.card') }} ↗</a><br>{!! $tel($co->phone) ?? '<span class="muted">'.e(__('callsheet.no_phone')).'</span>' !!}@if ($co->website) · <a href="{{ str_starts_with($co->website, 'http') ? $co->website : 'https://'.$co->website }}" target="_blank" rel="noopener">{{ $co->website }}</a>@endif</div>@endif
            <div><small class="muted">{{ __('callsheet.problem') }}</small><br><b>{{ $email }}</b><br>{{ __('mailproblems.causes.'.$cause) }}
                @if (($bounced['kind'] ?? null) === 'document')<br><small>{{ __('callsheet.resend.document', ['what' => $bounced['label'], 'date' => $bounced['at']?->timezone('Europe/Brussels')->format('d/m/Y')]) }} @if ($bounced['url'])<a href="{{ $bounced['url'] }}" target="_blank" rel="noopener">{{ __('callsheet.resend.open') }} ↗</a>@endif</small>
                @elseif ($bounced['subject'] ?? null)<br><small class="muted">“{{ \Illuminate\Support\Str::limit($bounced['subject'], 70) }}”@if ($bounced['at'] ?? null) · {{ $bounced['at']->timezone('Europe/Brussels')->format('d/m/Y') }}@endif</small>
                @endif</div>
        </div>
        @if ($others->isNotEmpty())<small class="muted">{{ __('callsheet.others') }}: @foreach ($others as $o){{ $o->name }}@if ($o->mobile || $o->phone) ({!! $tel($o->mobile ?: $o->phone) !!})@endif{{ $loop->last ? '' : ', ' }}@endforeach</small>@endif
        <small class="muted">{{ __('callsheet.language', ['lang' => config('cluk.locales')[$lang] ?? $lang]) }}</small>
    </section>

    <form method="post" action="{{ route('salestasks.call.save', $task) }}" class="stack-sm mt" id="callsheet">
        @csrf
        <input type="hidden" name="contact" value="{{ $c?->id ?? 0 }}">
        @if ($co)
            <section class="card stack-sm">
                <h2>{{ __('callsheet.outcome.title') }}</h2>
                <div class="inline-form">
                    <label class="check"><input type="radio" name="outcome" value="reached" @checked(old('outcome', 'reached') === 'reached') data-outcome><span>{{ __('callsheet.outcome.reached') }}</span></label>
                    <label class="check"><input type="radio" name="outcome" value="closed" @checked(old('outcome') === 'closed') data-outcome><span>{{ __('callsheet.outcome.closed', ['company' => $co->name]) }}</span></label>
                </div>
                <div class="stack-sm" data-outcome-when="closed" hidden>
                    <p class="small">{{ __('callsheet.closed.hint', ['company' => $co->name]) }}</p>
                    <label class="field"><span>{{ __('callsheet.closed.how') }}</span><textarea name="closed_note" rows="2" maxlength="2000" placeholder="{{ __('callsheet.closed.placeholder') }}">{{ old('closed_note') }}</textarea></label>
                    <div class="form-actions"><button class="primary" type="submit">{{ __('callsheet.closed.save', ['company' => $co->name]) }}</button></div>
                </div>
            </section>
        @endif
        <div class="stack-sm" data-outcome-when="reached">
        <section class="card stack-sm">
            <h2>1 · {{ __('callsheet.steps.intro') }}</h2>
            <blockquote class="cs-say">{{ $say('intro', ['me' => $me, 'email' => $email]) }}@if ($m = $mine('intro', ['me' => $me, 'email' => $email]))<small class="muted">{{ $m }}</small>@endif</blockquote>
        </section>

        @if ($c)
            <section class="card stack-sm">
                <h2>2 · {{ __('callsheet.steps.person', ['name' => $cname]) }}</h2>
                <blockquote class="cs-say">{{ $say('still_there', ['name' => $cname, 'company' => $co?->name ?? '']) }}@if ($m = $mine('still_there', ['name' => $cname, 'company' => $co?->name ?? '']))<small class="muted">{{ $m }}</small>@endif</blockquote>
                <div class="inline-form">
                    @foreach (['yes', 'no', 'unknown'] as $v)<label class="check"><input type="radio" name="still" value="{{ $v }}" @checked(old('still', 'yes') === $v) data-still><span>{{ __('callsheet.still.'.$v, ['name' => $cname]) }}</span></label>@endforeach
                </div>
                <div class="stack-sm" data-when="yes">
                    <blockquote class="cs-say">{{ $say('check_contact', ['name' => $cname, 'email' => $email]) }}@if ($m = $mine('check_contact', ['name' => $cname, 'email' => $email]))<small class="muted">{{ $m }}</small>@endif</blockquote>
                    <div class="form-grid">
                        <label class="field"><span>{{ __('companies.contacts.email') }}</span><input type="email" name="email" value="{{ old('email', $c->email) }}" maxlength="190"></label>
                        <label class="field"><span>{{ __('companies.contacts.mobile') }}</span><input name="mobile" value="{{ old('mobile', $c->mobile) }}" maxlength="40" inputmode="tel"></label>
                        <label class="field"><span>{{ __('companies.contacts.phone') }}</span><input name="phone" value="{{ old('phone', $c->phone) }}" maxlength="40" inputmode="tel"></label>
                        <label class="field"><span>{{ __('companies.contacts.job_title') }}</span><input name="job_title" value="{{ old('job_title', $pivot?->job_title) }}" maxlength="120"></label>
                    </div>
                </div>
                <div class="stack-sm" data-when="no" hidden>
                    <blockquote class="cs-say">{{ $say('successor', ['name' => $cname]) }}@if ($m = $mine('successor', ['name' => $cname]))<small class="muted">{{ $m }}</small>@endif</blockquote>
                    <div class="form-grid">
                        <label class="field"><span>{{ __('companies.contacts.first_name') }}</span><input name="new_first_name" value="{{ old('new_first_name') }}" maxlength="80"></label>
                        <label class="field"><span>{{ __('companies.contacts.last_name') }}</span><input name="new_last_name" value="{{ old('new_last_name') }}" maxlength="80"></label>
                        <label class="field"><span>{{ __('companies.contacts.job_title') }}</span><input name="new_job_title" value="{{ old('new_job_title', $pivot?->job_title) }}" maxlength="120"></label>
                        <label class="field"><span>{{ __('companies.contacts.email') }}</span><input type="email" name="new_email" value="{{ old('new_email') }}" maxlength="190"></label>
                        <label class="field"><span>{{ __('companies.contacts.mobile') }}</span><input name="new_mobile" value="{{ old('new_mobile') }}" maxlength="40" inputmode="tel"></label>
                        <label class="field"><span>{{ __('companies.contacts.phone') }}</span><input name="new_phone" value="{{ old('new_phone') }}" maxlength="40" inputmode="tel"></label>
                    </div>
                    @if ($co)<label class="check"><input type="checkbox" name="remove_old" value="1" @checked(old('remove_old', true))><span>{{ __('callsheet.remove_old', ['name' => $cname, 'company' => $co->name]) }}</span></label>@endif
                </div>
                <p class="small muted" data-when="unknown" hidden>{{ __('callsheet.unknown_hint') }}</p>
            </section>
        @endif

        @if ($co)
            <section class="card stack-sm">
                <h2>{{ $c ? 3 : 2 }} · {{ __('callsheet.steps.company') }}</h2>
                <blockquote class="cs-say">{{ $say('general_email', ['email' => $co->email ?: '—']) }}@if ($m = $mine('general_email', ['email' => $co->email ?: '—']))<small class="muted">{{ $m }}</small>@endif</blockquote>
                <blockquote class="cs-say">{{ $address !== '' ? $say('address', ['address' => $address]) : $say('address_none') }}@if ($m = $address !== '' ? $mine('address', ['address' => $address]) : $mine('address_none'))<small class="muted">{{ $m }}</small>@endif</blockquote>
                <blockquote class="cs-say">{{ $say('language') }}@if ($m = $mine('language'))<small class="muted">{{ $m }}</small>@endif</blockquote>
                <div class="form-grid">
                    <label class="field"><span>{{ __('companies.fields.email') }}</span><input type="email" name="co_email" value="{{ old('co_email', $co->email) }}" maxlength="190"></label>
                    <label class="field"><span>{{ __('companies.fields.phone') }}</span><input name="co_phone" value="{{ old('co_phone', $co->phone) }}" maxlength="40" inputmode="tel"></label>
                    <label class="field"><span>{{ __('companies.fields.street') }}</span><input name="street" value="{{ old('street', $co->street) }}" maxlength="190"></label>
                    <label class="field"><span>{{ __('companies.fields.postcode') }}</span><input name="postcode" value="{{ old('postcode', $co->postcode) }}" maxlength="20"></label>
                    <label class="field"><span>{{ __('companies.fields.city') }}</span><input name="city" value="{{ old('city', $co->city) }}" maxlength="120"></label>
                    <label class="field"><span>{{ __('companies.fields.language') }}</span><select name="language">@foreach (config('cluk.locales') as $code => $name)<option value="{{ $code }}" @selected(old('language', $co->language) === $code)>{{ $name }}</option>@endforeach</select></label>
                </div>
            </section>
        @endif

        @if (in_array($cause, ['mailbox_full', 'refused', 'too_big'], true))
            <section class="card stack-sm">
                <h2>{{ ($c ? 3 : 2) + ($co ? 1 : 0) }} · {{ __('callsheet.steps.cause') }}</h2>
                <blockquote class="cs-say">{{ $say('cause_'.$cause) }}@if ($m = $mine('cause_'.$cause))<small class="muted">{{ $m }}</small>@endif</blockquote>
                @if ($blocked)<label class="check"><input type="checkbox" name="fixed" value="1" @checked(old('fixed'))><span>{{ __('callsheet.fixed', ['email' => $email]) }}</span></label>@endif
            </section>
        @endif

        <section class="card stack-sm">
            <h2>{{ __('callsheet.steps.end') }}</h2>
            <blockquote class="cs-say">{{ $say('thanks') }}@if ($m = $mine('thanks'))<small class="muted">{{ $m }}</small>@endif</blockquote>
            @if (($bounced['kind'] ?? null) === 'mailing')
                <label class="check"><input type="checkbox" name="resend" value="1" @checked(old('resend', true))><span>{{ __('callsheet.resend.mailing', ['subject' => \Illuminate\Support\Str::limit((string) $bounced['subject'], 70)]) }}</span></label>
                <small class="muted">{{ __('callsheet.resend.mailing_hint') }}</small>
            @elseif (($bounced['kind'] ?? null) === 'document')
                <p class="small"><b>{{ __('callsheet.resend.document', ['what' => $bounced['label'], 'date' => $bounced['at']?->timezone('Europe/Brussels')->format('d/m/Y')]) }}</b> {{ __('callsheet.resend.document_hint') }} @if ($bounced['url'])<a href="{{ $bounced['url'] }}" target="_blank" rel="noopener">{{ __('callsheet.resend.open') }} ↗</a>@endif</p>
            @endif
            <label class="field"><span>{{ __('callsheet.notes') }}</span><textarea name="notes" rows="3" maxlength="2000" placeholder="{{ __('callsheet.notes_placeholder') }}">{{ old('notes') }}</textarea></label>
            <div class="form-actions">
                <button class="primary" type="submit">✓ {{ __('callsheet.save') }}</button>
                <button class="btn" type="submit" form="noanswer">{{ __('callsheet.no_answer') }}</button>
                <a class="btn" href="{{ route('salestasks.index', ['kind' => 'mail']) }}">{{ __('settings.cancel') }}</a>
            </div>
            <small class="muted">{{ __('callsheet.save_hint') }}</small>
        </section>
        </div>
    </form>
    <form method="post" action="{{ route('salestasks.snooze', $task) }}" id="noanswer" hidden>@csrf<input type="hidden" name="days" value="1"></form>

    <style>
        .cs-say { margin: 0; padding: .6rem .9rem; border-left: 3px solid var(--accent, #7bc043); background: var(--surface-2, rgba(123, 192, 67, .08)); border-radius: 6px; font-size: 1.02rem; }
        .cs-say small { display: block; margin-top: .3rem; font-size: .85rem; }
    </style>
    <script>
        (() => {
            const f = document.getElementById('callsheet');
            const show = () => {
                const v = (f.querySelector('[data-still]:checked') || {}).value || 'yes';
                f.querySelectorAll('[data-when]').forEach(el => { el.hidden = el.dataset.when !== v; });
            };
            f.querySelectorAll('[data-still]').forEach(r => r.addEventListener('change', show));
            show();
            const outcome = () => {
                const v = (f.querySelector('[data-outcome]:checked') || {}).value || 'reached';
                f.querySelectorAll('[data-outcome-when]').forEach(el => {
                    el.hidden = el.dataset.outcomeWhen !== v;
                    el.querySelectorAll('input, select, textarea, button').forEach(x => { x.disabled = el.hidden; });
                });
            };
            f.querySelectorAll('[data-outcome]').forEach(r => r.addEventListener('change', outcome));
            outcome();
        })();
    </script>
</x-layouts.app>
