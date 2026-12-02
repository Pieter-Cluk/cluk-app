<x-layouts.app :title="$r['title']">
    <div class="pagehead">
        <div>
            <div class="kicker"><a href="{{ route('reports.index') }}">{{ mb_strtoupper(__('reports.title')) }}</a></div>
            <h1>{{ $r['title'] }}</h1>
            <p class="muted">{{ $p->label() }} · {{ __('reports.compared', ['from' => $p->lyFrom()->format('d/m/Y'), 'to' => $p->lyTo()->format('d/m/Y')]) }}</p>
        </div>
        <a class="btn primary" href="{{ route('reports.pdf', ['report' => $key] + $p->query()) }}"><x-icon name="download"/> {{ __('reports.pdf') }}</a>
    </div>

    <form method="get" action="{{ route('reports.show', $key) }}" class="rp-filter card" id="rp-filter">
        <label class="field"><span>{{ __('reports.period') }}</span>
            <select name="p" class="js-rp-preset">
                @foreach (\App\Services\Reports\Period::PRESETS as $pr)<option value="{{ $pr }}" @selected($p->preset === $pr)>{{ __('reports.presets.'.$pr) }}</option>@endforeach
            </select>
        </label>
        <label class="field js-rp-custom"><span>{{ __('reports.from') }}</span><input type="date" name="from" value="{{ $p->from->toDateString() }}"></label>
        <label class="field js-rp-custom"><span>{{ __('reports.to') }}</span><input type="date" name="to" value="{{ $p->to->toDateString() }}"></label>
        <button class="btn" type="submit">{{ __('reports.apply') }}</button>
    </form>

    <div class="rp">
        @include('reports._body', ['pdf' => false])
    </div>
    <p class="muted small">{{ __('reports.source_note') }}</p>

    <script>
    (() => {
        // Custom dates only for "custom"; picking a preset applies it straight away.
        const f = document.getElementById('rp-filter'), pick = f.querySelector('.js-rp-preset');
        const set = () => f.querySelectorAll('.js-rp-custom').forEach(el => { el.style.display = pick.value === 'custom' ? '' : 'none'; });
        pick.addEventListener('change', () => { set(); if (pick.value !== 'custom') f.submit(); });
        f.querySelectorAll('input[type=date]').forEach(i => i.addEventListener('change', () => { pick.value = 'custom'; }));
        set();
    })();
    </script>
</x-layouts.app>
