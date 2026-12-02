<x-layouts.app :title="__('reports.title')">
    <div class="pagehead">
        <div>
            <h1>{{ __('reports.title') }}</h1>
            <p class="muted">{{ __('reports.intro') }}</p>
        </div>
    </div>
    <div class="rp-cards">
        @foreach ($keys as $k)
            <a class="card rp-card" href="{{ route('reports.show', $k) }}">
                <span class="rp-card-icon"><x-icon :name="['business' => 'chart', 'sales' => 'doc', 'operations' => 'box', 'media' => 'share'][$k]"/></span>
                <b>{{ __('reports.'.$k.'.title') }}</b>
                <span class="muted">{{ __('reports.'.$k.'.intro') }}</span>
                <span class="rp-card-go">{{ __('reports.open') }} →</span>
            </a>
        @endforeach
    </div>
</x-layouts.app>
