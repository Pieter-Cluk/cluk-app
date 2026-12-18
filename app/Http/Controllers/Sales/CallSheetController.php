<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmailBlock;
use App\Models\Sales\SalesTask;
use App\Services\Mail\Bounces;
use App\Services\Sales\CommercialTasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Call sheet for a mail that bounced (Pieter, 17/12/2026): the account owner calls the company or contact and
 * follows the questions; the answers go straight onto the cards. What to say is shown in the customer's language.
 */
class CallSheetController extends Controller
{
    private function check(Request $request, SalesTask $task): void
    {
        abort_unless(SalesTaskController::allowed($request->user()) && $request->user()->canUseModule('companies', 2), 403);
        abort_unless($task->kind === 'mail', 404);
    }

    private function block(SalesTask $task): ?EmailBlock
    {
        return EmailBlock::active()->whereRaw('lower(email) = ?', [mb_strtolower((string) ($task->data['email'] ?? ''))])->first();
    }

    /**
     * The contact the call is about: the one picked in the call sheet (?contact=), else the task's contact, else
     * the contact at this company that uses the address that bounced.
     */
    private function contact(Request $request, SalesTask $task, $contacts): ?Contact
    {
        $pick = $request->input('contact', $request->query('contact'));
        if ($pick === '0') {
            return null;
        }
        if ($pick && ($c = $contacts->firstWhere('id', (int) $pick))) {
            return $c;
        }
        if ($task->contact_id && ($c = $contacts->firstWhere('id', $task->contact_id))) {
            return $c;
        }
        $bad = mb_strtolower((string) ($task->data['email'] ?? ''));

        return $contacts->first(fn ($c) => mb_strtolower((string) $c->email) === $bad) ?? ($contacts->isEmpty() ? $task->contact : null);
    }

    private function contacts(SalesTask $task)
    {
        $bad = mb_strtolower((string) ($task->data['email'] ?? ''));

        return $task->company
            ? $task->company->contacts()->get()->sortBy(fn ($c) => [mb_strtolower((string) $c->email) === $bad ? 0 : 1, $c->pivot->is_main ? 0 : 1, $c->name])->values()
            : collect($task->contact ? [$task->contact] : []);
    }

    public function show(Request $request, SalesTask $task): View
    {
        $this->check($request, $task);
        $co = $task->company;
        $contacts = $this->contacts($task);
        $c = $this->contact($request, $task, $contacts);

        return view('sales.call', [
            'task' => $task, 'co' => $co, 'c' => $c, 'pivot' => $c?->pivot, 'contacts' => $contacts,
            'others' => $contacts->reject(fn ($o) => $o->id === $c?->id)->values(),
            'email' => (string) ($task->data['email'] ?? ''), 'cause' => (string) ($task->data['cause'] ?? 'other'),
            'lang' => $co?->language ?: ($c?->language ?: 'en'), 'blocked' => $this->block($task),
            'bounced' => \App\Services\Mail\MailProblems::bouncedMail((string) ($task->data['email'] ?? '')),
        ]);
    }

    public function save(Request $request, SalesTask $task): RedirectResponse
    {
        $this->check($request, $task);
        $co = $task->company;
        $c = $this->contact($request, $task, $this->contacts($task));
        foreach (['email', 'co_email', 'new_email'] as $f) {
            if ($request->filled($f)) {
                $request->merge([$f => mb_strtolower(trim((string) $request->input($f)))]);
            }
        }
        if ($request->input('outcome') === 'closed' && $co) {
            return $this->closed($request, $task, $co);
        }
        $locales = array_keys(config('cluk.locales'));
        $data = $request->validate([
            'still' => ['nullable', 'in:yes,no,unknown'],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('contacts', 'email')->ignore($c?->id)],
            'phone' => ['nullable', 'string', 'max:40'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:120'],
            'remove_old' => ['nullable', 'boolean'],
            'new_first_name' => ['nullable', 'string', 'max:80', 'required_with:new_last_name,new_email,new_phone,new_mobile'],
            'new_last_name' => ['nullable', 'string', 'max:80'],
            'new_email' => ['nullable', 'email', 'max:190'],
            'new_phone' => ['nullable', 'string', 'max:40'],
            'new_mobile' => ['nullable', 'string', 'max:40'],
            'new_job_title' => ['nullable', 'string', 'max:120'],
            'co_email' => ['nullable', 'email', 'max:190'],
            'co_phone' => ['nullable', 'string', 'max:40'],
            'street' => ['nullable', 'string', 'max:190'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:120'],
            'language' => ['nullable', Rule::in($locales)],
            'fixed' => ['nullable', 'boolean'],
            'resend' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $changes = [];
        $set = function ($model, string $field, $value, string $label) use (&$changes) {
            $value = is_string($value) ? trim($value) : $value;
            if ($value !== null && $value !== '' && (string) $model->{$field} !== (string) $value) {
                $changes[$label] = ['from' => $model->{$field}, 'to' => $value];
                $model->{$field} = $value;
            }
        };
        $newContact = null;
        DB::transaction(function () use ($data, $co, $c, $set, &$changes, $request, $task, &$newContact) {
            if ($c) {
                if (($data['still'] ?? null) === 'no') {
                    if (! empty($data['new_first_name']) && $co) {
                        $new = ! empty($data['new_email']) ? Contact::where('email', $data['new_email'])->first() : null;
                        $new ??= Contact::create(['first_name' => $data['new_first_name'], 'last_name' => $data['new_last_name'] ?? null, 'email' => $data['new_email'] ?? null,
                            'phone' => $data['new_phone'] ?? null, 'mobile' => $data['new_mobile'] ?? null]);
                        $co->contacts()->syncWithoutDetaching([$new->id => ['job_title' => $data['new_job_title'] ?? null]]);
                        $changes['new_contact'] = ['to' => $new->name.($new->email ? ' <'.$new->email.'>' : '')];
                        $newContact = $new;
                    }
                    if (! empty($data['remove_old']) && $co) {
                        $co->contacts()->detach($c->id);
                        $changes['removed_contact'] = ['from' => $c->name];
                        if (! $c->companies()->exists()) {
                            $c->delete(); // same as removing someone on the company card
                        }
                    }
                } else {
                    $set($c, 'email', $data['email'] ?? null, 'contact_email');
                    $set($c, 'phone', $data['phone'] ?? null, 'contact_phone');
                    $set($c, 'mobile', $data['mobile'] ?? null, 'contact_mobile');
                    $c->isDirty() && $c->save();
                    if ($co && ($data['job_title'] ?? null) !== null) {
                        $old = $co->contacts()->whereKey($c->id)->first()?->pivot?->job_title;
                        if ((string) $old !== trim((string) $data['job_title']) && trim((string) $data['job_title']) !== '') {
                            $co->contacts()->updateExistingPivot($c->id, ['job_title' => trim($data['job_title'])]);
                            $changes['job_title'] = ['from' => $old, 'to' => trim($data['job_title'])];
                        }
                    }
                }
            }
            if ($co) {
                $set($co, 'email', $data['co_email'] ?? null, 'company_email');
                $set($co, 'phone', $data['co_phone'] ?? null, 'company_phone');
                $set($co, 'street', $data['street'] ?? null, 'street');
                $set($co, 'postcode', $data['postcode'] ?? null, 'postcode');
                $set($co, 'city', $data['city'] ?? null, 'city');
                $set($co, 'language', $data['language'] ?? null, 'language');
                if (! empty($data['notes'])) {
                    $line = now()->timezone('Europe/Brussels')->format('d/m/Y').' · '.__('callsheet.note_prefix', ['name' => $request->user()->name]).': '.trim($data['notes']);
                    $co->notes = mb_substr($line.($co->notes ? "\n".$co->notes : ''), 0, 5000);
                    $changes['notes'] = ['to' => trim($data['notes'])];
                }
                $co->isDirty() && $co->save();
            }
            if (! empty($data['fixed']) && ($b = $this->block($task))) {
                Bounces::clear($b, $request->user());
                $changes['unblocked'] = ['to' => $b->email];
            }
        });
        // The mailing that bounced goes out again to the corrected address (once).
        $resent = null;
        $bounced = ! empty($data['resend']) ? \App\Services\Mail\MailProblems::bouncedMail((string) ($task->data['email'] ?? '')) : null;
        if (($bounced['kind'] ?? null) === 'mailing') {
            $to = match (true) {
                $newContact !== null => $newContact,
                $c !== null && ($data['still'] ?? 'yes') !== 'no' => Contact::find($c->id),
                default => null,
            };
            $address = $to?->email ?? $co?->fresh()?->email;
            $bad = mb_strtolower((string) ($task->data['email'] ?? ''));
            $sameButFixed = $address && mb_strtolower($address) === $bad && ! empty($data['fixed']);
            if ($address && (mb_strtolower($address) !== $bad || $sameButFixed)
                && \App\Services\Media\Messages::resend($bounced['message'], $address, ['contact_id' => $to?->id, 'company_id' => $to ? null : $co?->id], $to?->language ?: $co?->language)) {
                $resent = $address;
                $changes['resent'] = ['to' => $address];
            }
        }
        AuditLog::record('sales.call_sheet', $co ?? $c, ['email' => $task->data['email'] ?? null, 'still' => $data['still'] ?? null, 'changes' => $changes], $request->user());
        CommercialTasks::refresh();
        $task = SalesTask::find($task->id); // gone when the contact was removed
        if ($task && $changes && in_array($task->status, ['open', 'snoozed'], true)) {
            $task->update(['status' => 'done', 'handled_by_id' => $request->user()->id, 'handled_at' => now()]);
        }

        return redirect()->route('salestasks.index', ['kind' => 'mail'])
            ->with('status', ($changes ? __('callsheet.flash.saved', ['n' => count($changes)]) : __('callsheet.flash.nothing'))
                .($resent ? ' '.__('callsheet.resend.done', ['email' => $resent]) : (! empty($data['resend']) && ($bounced['kind'] ?? null) === 'mailing' ? ' '.__('callsheet.resend.not_sent') : '')));
    }

    /**
     * The company has closed for good: archived (no more tasks, mailings or greetings; it can be restored on the
     * card), with a dated note of what was learned.
     */
    private function closed(Request $request, SalesTask $task, Company $co): RedirectResponse
    {
        $note = trim((string) $request->validate(['closed_note' => ['nullable', 'string', 'max:2000']])['closed_note'] ?? '');
        $line = now()->timezone('Europe/Brussels')->format('d/m/Y').' · '.__('callsheet.note_prefix', ['name' => $request->user()->name]).': '
            .__('callsheet.closed.note').($note !== '' ? ' '.$note : '');
        $co->forceFill(['archived_at' => now(), 'notes' => mb_substr($line.($co->notes ? "\n".$co->notes : ''), 0, 5000)])->save();
        AuditLog::record('crm.company_archived', $co, ['name' => $co->name, 'reason' => 'closed', 'via' => 'call sheet', 'email' => $task->data['email'] ?? null, 'note' => $note], $request->user());
        CommercialTasks::refresh();
        if (($t = SalesTask::find($task->id)) && in_array($t->status, ['open', 'snoozed'], true)) {
            $t->update(['status' => 'done', 'handled_by_id' => $request->user()->id, 'handled_at' => now()]);
        }

        return redirect()->route('salestasks.index', ['kind' => 'mail'])->with('status', __('callsheet.closed.flash', ['name' => $co->name]));
    }
}
