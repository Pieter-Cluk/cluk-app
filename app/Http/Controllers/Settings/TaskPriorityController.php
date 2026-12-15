<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TaskPriority;
use App\Support\TaskPriorities;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Settings › Task priorities: a number and a level per kind of dashboard task. */
class TaskPriorityController extends Controller
{
    public function index(): View
    {
        return view('settings.task-priorities', ['list' => TaskPriorities::all()]);
    }

    public function save(Request $request): RedirectResponse
    {
        if ($request->boolean('reset')) {
            TaskPriority::query()->delete();
            AuditLog::record('settings.priorities_reset', null, [], $request->user());
            TaskPriorities::forget();

            return redirect()->route('settings.priorities.index')->with('status', __('settings.priorities.reset_done'));
        }
        $keys = array_keys(TaskPriorities::DEFAULTS);
        $d = $request->validate([
            'rank' => ['required', 'array'], 'rank.*' => ['required', 'integer', 'min:1', 'max:999'],
            'level' => ['required', 'array'], 'level.*' => ['required', Rule::in(TaskPriorities::LEVELS)],
        ]);
        $before = TaskPriorities::all();
        $changes = [];
        foreach ($keys as $key) {
            if (! isset($d['rank'][$key], $d['level'][$key])) {
                continue;
            }
            $new = ['rank' => (int) $d['rank'][$key], 'level' => $d['level'][$key]];
            if ($new !== $before[$key]) {
                $changes[$key] = $before[$key]['rank'].' '.$before[$key]['level'].' → '.$new['rank'].' '.$new['level'];
            }
            TaskPriority::updateOrCreate(['key' => $key], $new + ['updated_by_id' => $request->user()->id]);
        }
        TaskPriorities::forget();
        if ($changes) {
            AuditLog::record('settings.priorities_changed', null, ['changes' => implode(' · ', array_map(fn ($k, $v) => __('dashboard.tasks.'.$k).': '.$v, array_keys($changes), $changes))], $request->user());
        }

        return redirect()->route('settings.priorities.index')->with('status', __('settings.priorities.saved'));
    }
}
