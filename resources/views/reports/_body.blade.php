{{-- One report: sections of key figures, a written summary, charts and tables. Same markup on screen and in the PDF (dompdf: tables, no flex/grid). --}}
@foreach ($r['sections'] as $si => $section)
    <section @class(['rp-section', 'rp-break' => $pdf && $si > 1])>
        <h2 class="rp-h">{{ $section['title'] }}</h2>
        @foreach ($section['blocks'] as $b)
            @if (! $b)
                @continue
            @endif
            @if (! empty($b['title']))<h3 class="rp-sub">{{ $b['title'] }}</h3>@endif
            @switch($b['type'])
                @case('kpis')
                    <table class="rp-kpis">
                        @foreach (array_chunk($b['items'], 3) as $row)
                            <tr>
                                @foreach ($row as $k)
                                    <td>
                                        <div class="rp-k">{{ $k['label'] }}</div>
                                        <div class="rp-v">{{ $k['value'] }}</div>
                                        @if ($k['change'])<span @class(['rp-chg', 'rp-up' => $k['change'][1], 'rp-down' => ! $k['change'][1]])>{{ $k['change'][1] ? '▲' : '▼' }} {{ $k['change'][0] }}</span> <span class="rp-s">{{ __('reports.vs_ly_short') }}</span>@endif
                                        @if ($k['sub'])<div class="rp-s">{{ $k['sub'] }}</div>@endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </table>
                    @break
                @case('text')
                    <div class="rp-text">@foreach ($b['lines'] as $line)<p>{{ $line }}</p>@endforeach</div>
                    @break
                @case('chart')
                    {!! \App\Support\Charts::embed($b['svg'], $pdf) !!}
                    @break
                @case('table')
                    <div class="rp-table-wrap"><table class="rp-table">
                        <thead><tr>@foreach ($b['head'] as $i => $h)<th @class(['num' => in_array($i, $b['num'] ?? [], true)])>{{ $h }}</th>@endforeach</tr></thead>
                        <tbody>
                            @forelse ($b['rows'] as $row)
                                <tr>@foreach ($row as $i => $cell)<td @class(['num' => in_array($i, $b['num'] ?? [], true)])>{{ $cell }}</td>@endforeach</tr>
                            @empty
                                <tr><td colspan="{{ count($b['head']) }}" class="rp-s">{{ __('reports.no_data') }}</td></tr>
                            @endforelse
                        </tbody>
                        @if (! empty($b['foot']))<tfoot><tr>@foreach ($b['foot'] as $i => $cell)<td @class(['num' => in_array($i, $b['num'] ?? [], true)])>{{ $cell }}</td>@endforeach</tr></tfoot>@endif
                    </table></div>
                    @break
            @endswitch
        @endforeach
    </section>
@endforeach
