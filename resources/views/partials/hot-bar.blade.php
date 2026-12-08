@if (($hot['total'] ?? 0) > 0)
    <div class="hot-bar" role="alert">
        <span class="hot-dot" aria-hidden="true"></span>
        <b class="hot-title">{{ __('dashboard.hot.title') }}</b>
        @if ($hot['waiting'])<a class="hot-item" href="{{ $hot['urls']['waiting'] }}"><x-icon name="message"/>{{ trans_choice('dashboard.hot.waiting', $hot['waiting'], ['n' => $hot['waiting']]) }} <span class="hot-go">{{ __('dashboard.hot.answer') }} →</span></a>@endif
        @if ($hot['live'])<a class="hot-item" href="{{ $hot['urls']['live'] }}"><x-icon name="globe"/>{{ trans_choice('dashboard.hot.live', $hot['live'], ['n' => $hot['live']]) }} <span class="hot-go">{{ __('dashboard.hot.look') }} →</span></a>@endif
        @if ($hot['incoming'])<a class="hot-item" href="{{ $hot['urls']['incoming'] }}"><x-icon name="bell"/>{{ trans_choice('dashboard.hot.incoming', $hot['incoming'], ['n' => $hot['incoming']]) }} <span class="hot-go">{{ __('dashboard.hot.open') }} →</span></a>@endif
    </div>
@endif
