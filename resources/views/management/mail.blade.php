{{-- Mail health: the DMARC reports of the last 30 days (who sends mail as cluk.live, and does it pass SPF/DKIM). --}}
<x-layouts.app :title="__('dmarc.title')">
    <div class="pagehead">
        <div>
            <div class="kicker"><a href="{{ route('management') }}">{{ mb_strtoupper(__('nav.items.management')) }}</a> / {{ mb_strtoupper(__('dmarc.title')) }}</div>
            <h1>{{ __('dmarc.title') }}</h1>
            <p class="muted">{{ __('dmarc.intro', ['domain' => $s['domain']]) }}</p>
        </div>
    </div>

    <div class="tiles mg-kpis">
        <div class="tile"><span class="tile-k">{{ mb_strtoupper(__('dmarc.kpi.mails')) }}</span><b class="tile-v">{{ number_format($s['total'], 0, ',', '.') }}</b><small class="muted">{{ trans_choice('dmarc.kpi.reports', $s['reports'], ['n' => $s['reports']]) }}</small></div>
        <div class="tile"><span class="tile-k">{{ mb_strtoupper(__('dmarc.kpi.passed')) }}</span><b class="tile-v">{{ $s['rate'] === null ? '—' : number_format($s['rate'], 1, ',', '.').' %' }}</b><small class="muted">{{ __('dmarc.kpi.passed_hint') }}</small></div>
        <div class="tile"><span class="tile-k">{{ mb_strtoupper(__('dmarc.kpi.failing')) }}</span><b class="tile-v">{{ count($s['failing']) }}</b><small class="muted">{{ __('dmarc.kpi.failing_hint') }}</small></div>
    </div>

    <section class="card stack-sm mt">
        <h2>{{ __('dmarc.setting.title') }}</h2>
        @if ($s['record'])<code style="word-break: break-all">{{ $s['record'] }}</code>@else<p class="muted">{{ __('dmarc.setting.none') }}</p>@endif
        @if ($s['rua_ok'] === false)
            <p class="flash flash-warn">{{ __('dmarc.setting.change', ['mailbox' => $s['mailbox']]) }}</p>
            <code>v=DMARC1; p=none; rua=mailto:{{ $s['mailbox'] }}</code>
        @elseif ($s['rua_ok'])
            <p class="small">✓ {{ __('dmarc.setting.ok', ['mailbox' => $s['mailbox']]) }}</p>
        @endif
        <small class="muted">{{ $s['last'] ? __('dmarc.last', ['when' => \Illuminate\Support\Carbon::parse($s['last'])->timezone('Europe/Brussels')->format('d/m/Y H:i')]) : __('dmarc.none_yet') }}</small>
    </section>

    <section class="card stack-sm mt">
        <h2>{{ __('dmarc.failing.title') }}</h2>
        @if ($s['failing'])
            <p class="small">{{ __('dmarc.failing.hint') }}</p>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>{{ __('dmarc.failing.server') }}</th><th class="num">{{ __('dmarc.failing.mails') }}</th><th>{{ __('dmarc.failing.reported_by') }}</th></tr></thead>
                <tbody>@foreach ($s['failing'] as $f)<tr><td><b>{{ $f['host'] ?: $f['ip'] }}</b><br><small class="muted">{{ $f['ip'] }}</small></td><td class="num">{{ $f['count'] }}</td><td><small>{{ $f['orgs'] }}</small></td></tr>@endforeach</tbody>
            </table></div>
        @else
            <p class="muted">✓ {{ __('dmarc.failing.none') }}</p>
        @endif
    </section>

    @if ($s['by_org']->isNotEmpty())
        <section class="card stack-sm mt">
            <h2>{{ __('dmarc.by_org') }}</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>{{ __('dmarc.failing.reported_by') }}</th><th class="num">{{ __('dmarc.kpi.mails') }}</th><th class="num">{{ __('dmarc.kpi.passed') }}</th></tr></thead>
                <tbody>@foreach ($s['by_org'] as $o)<tr><td>{{ $o->org }}</td><td class="num">{{ $o->total }}</td><td class="num">{{ $o->total ? number_format(100 * $o->passed / $o->total, 1, ',', '.').' %' : '—' }}</td></tr>@endforeach</tbody>
            </table></div>
        </section>
    @endif
</x-layouts.app>
