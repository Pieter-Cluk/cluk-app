<?php

namespace App\Http\Controllers\Equipment;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Equipment\Item;
use App\Models\Equipment\ItemPartner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Item card › Sub-hire partners: who we can rent this item from when ours are not enough. */
class ItemPartnerController extends Controller
{
    public function store(Request $request, Item $item): RedirectResponse
    {
        $d = $request->validate([
            'company_id' => ['required', 'integer', Rule::exists('companies', 'id')->where('is_supplier', true)],
            'their_ref' => ['nullable', 'string', 'max:80'],
            'their_day' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'note' => ['nullable', 'string', 'max:255'],
            'preferred' => ['nullable', 'boolean'],
        ]);
        $preferred = (bool) ($d['preferred'] ?? false);
        if ($preferred) {
            ItemPartner::where('item_id', $item->id)->update(['preferred' => false]);
        }
        $p = ItemPartner::updateOrCreate(['item_id' => $item->id, 'company_id' => (int) $d['company_id']], [
            'their_ref' => $d['their_ref'] ?? null, 'note' => $d['note'] ?? null, 'preferred' => $preferred,
            'their_day_cents' => isset($d['their_day']) && $d['their_day'] !== '' ? (int) round((float) $d['their_day'] * 100) : null,
        ]);
        AuditLog::record('equipment.partner_set', $item, ['partner' => Company::find($p->company_id)?->name, 'day' => $p->their_day_cents !== null ? number_format($p->their_day_cents / 100, 2, ',', '.') : '—'], $request->user());

        return redirect()->to(route('equipment.show', $item).'#partners')->with('status', __('equipment.partners.saved'));
    }

    public function destroy(Request $request, Item $item, ItemPartner $partner): RedirectResponse
    {
        abort_unless($partner->item_id === $item->id, 404);
        $name = $partner->company?->name;
        $partner->delete();
        AuditLog::record('equipment.partner_removed', $item, ['partner' => $name], $request->user());

        return redirect()->to(route('equipment.show', $item).'#partners')->with('status', __('equipment.partners.removed'));
    }
}
