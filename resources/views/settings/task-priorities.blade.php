<x-layouts.app :title="__('nav.items.priorities')">
    <div class="pagehead">
        <div>
            <div class="kicker">{{ mb_strtoupper(__('users.kicker')) }}</div>
            <h1>{{ __('nav.items.priorities') }}</h1>
            <p class="muted">{{ __('settings.priorities.intro') }}</p>
        </div>
    </div>
    @include('partials.flash')

    <form method="post" action="{{ route('settings.priorities.save') }}">@csrf @method('PUT')
        <section class="card card-flush">
            <div class="table-wrap">
                <table class="table pr-table">
                    <thead><tr><th class="num">{{ __('settings.priorities.number') }}</th><th>{{ __('settings.priorities.level') }}</th><th>{{ __('settings.priorities.task') }}</th></tr></thead>
                    <tbody>
                        @foreach ($list as $key => $p)
                            <tr>
                                <td class="num"><input type="number" name="rank[{{ $key }}]" value="{{ $p['rank'] }}" min="1" max="999" required aria-label="{{ __('settings.priorities.number') }} · {{ __('dashboard.tasks.'.$key) }}"></td>
                                <td><span class="pr-dot pr-dot-{{ $p['level'] }}" aria-hidden="true"></span>
                                    <select name="level[{{ $key }}]" aria-label="{{ __('settings.priorities.level') }} · {{ __('dashboard.tasks.'.$key) }}">
                                        @foreach (\App\Support\TaskPriorities::LEVELS as $lv)<option value="{{ $lv }}" @selected($p['level'] === $lv)>{{ __('settings.priorities.levels.'.$lv) }}</option>@endforeach
                                    </select></td>
                                <td><b>{{ __('dashboard.tasks.'.$key) }}</b><br><small class="muted">{{ __('dashboard.tasks.'.$key.'_s') }}</small></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
        <div class="form-actions mt">
            <button class="primary" type="submit">{{ __('settings.priorities.save') }}</button>
            <button class="btn btn-ghost" type="submit" name="reset" value="1" formnovalidate onclick="return confirm(@js(__('settings.priorities.reset_confirm')))">{{ __('settings.priorities.reset') }}</button>
        </div>
    </form>
</x-layouts.app>
