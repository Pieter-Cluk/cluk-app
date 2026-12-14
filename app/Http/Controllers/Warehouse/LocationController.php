<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Equipment\Asset;
use App\Models\Equipment\Item;
use App\Models\Warehouse\Position;
use App\Models\Warehouse\Zone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Settings › Warehouse locations: the zones and their route, the storage positions and their QR labels. */
class LocationController extends Controller
{
    public function index(Request $request): View
    {
        $zones = Zone::orderBy('sort')->get();
        $sel = $request->query('zone') === 'new' ? new Zone(['type' => 'storage', 'next' => [], 'active' => true]) : $zones->firstWhere('code', strtoupper((string) $request->query('zone')));

        return view('warehouse.settings.zones', [
            'zones' => $zones, 'sel' => $sel,
            'counts' => Asset::whereNotNull('location')->selectRaw('location, count(*) as n')->groupBy('location')->pluck('n', 'location'),
            'positions' => Position::where('active', true)->count(),
        ]);
    }

    private function rules(?Zone $zone): array
    {
        return [
            'code' => [$zone ? 'nullable' : 'required', 'string', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/', Rule::unique('warehouse_zones', 'code')->ignore($zone?->id),
                Rule::notIn(['OUT', 'RACKS'])],
            'name' => ['nullable', 'string', 'max:80'],
            'type' => ['required', Rule::in(Zone::TYPES)],
            'categories' => ['nullable', 'string', 'max:200'],
            'next' => ['array'], 'next.*' => ['string', 'max:30'],
            'note' => ['nullable', 'string', 'max:200'],
            'active' => ['boolean'],
        ];
    }

    private function fill(Zone $zone, array $d): Zone
    {
        $cats = collect(explode(',', (string) ($d['categories'] ?? '')))->map(fn ($c) => trim($c))->filter()->values()->all();
        $zone->fill(['name' => $d['name'] ?? null, 'type' => $d['type'], 'categories' => $cats ?: null, 'next' => array_values(array_diff($d['next'] ?? [], [$zone->code])),
            'note' => $d['note'] ?? null, 'active' => (bool) ($d['active'] ?? false)]);

        return $zone;
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate($this->rules(null));
        $zone = $this->fill(new Zone(['code' => strtoupper($d['code']), 'sort' => (int) Zone::max('sort') + 10]), $d);
        $zone->save();
        AuditLog::record('warehouse.zone_saved', $zone, ['code' => $zone->code], $request->user());

        return redirect()->route('locations.index', ['zone' => $zone->code])->with('status', __('warehouse.settings.saved'));
    }

    public function update(Request $request, Zone $zone): RedirectResponse
    {
        $d = $request->validate($this->rules($zone));
        $this->fill($zone, $d)->save();
        AuditLog::record('warehouse.zone_saved', $zone, ['code' => $zone->code], $request->user());

        return redirect()->route('locations.index', ['zone' => $zone->code])->with('status', __('warehouse.settings.saved'));
    }

    // ------------------------------------------------------------------ positions

    public function positions(Request $request): View
    {
        $floor = $request->query('floor') === 'M' ? 'M' : 'G';
        $rows = Position::where('floor', $floor)->distinct()->orderBy('row')->pluck('row');
        $row = $rows->contains($request->query('row')) ? $request->query('row') : $rows->first();
        $list = Position::where('floor', $floor)->where('row', $row)->orderBy('rack')->orderByDesc('layer')->orderBy('spot')->get();
        $codes = $list->pluck('code');
        $sel = Position::byCode((string) $request->query('p')) ?? $list->first();

        return view('warehouse.settings.positions', [
            'floor' => $floor, 'rows' => $rows, 'row' => $row, 'racks' => $list->groupBy('rack')->map(fn ($r) => $r->groupBy('layer')),
            'fill' => self::fillOf($list), 'contents' => $sel ? self::contents($sel) : null,
            'sel' => $sel, 'here' => $sel ? Asset::with('item')->where('location', $sel->code)->orderBy('code')->get() : collect(),
            'holder' => $sel ? \App\Services\Afrit6\StoragePlaces::holder($sel) : null,
            'totals' => Position::where('active', true)->selectRaw('floor, kind, count(*) as n')->groupBy('floor', 'kind')->get(),
        ]);
    }

    /** What fills each place: dry hire, sales stock, Afrit 6 member, customer storage (in that order). */
    public const FILLS = ['rental', 'sales', 'afrit6', 'customer'];

    /**
     * @param  \Illuminate\Support\Collection<int, Position>  $list
     * @return array<string, list<string>> position code => what is in it
     */
    public static function fillOf($list): array
    {
        $codes = $list->pluck('code');
        $ids = $list->pluck('code', 'id');
        $sets = [
            'rental' => Asset::whereIn('location', $codes)->where('status', '!=', Asset::RETIRED)->distinct()->pluck('location')
                ->merge(Item::whereIn('position_code', $codes)->pluck('position_code'))
                ->merge(\App\Models\Equipment\ItemPlace::whereIn('position_code', $codes)->where('qty', '>', 0)->pluck('position_code')),
            'sales' => \App\Models\ProductSales\SalesItem::where('active', true)->whereIn('location', $codes)->pluck('location'),
            'afrit6' => \App\Models\Afrit6\StoragePlace::whereNull('until_on')->whereIn('position_id', $ids->keys())
                ->whereHas('request', fn ($q) => $q->runningStorage())->pluck('position_id')->map(fn ($id) => $ids[$id]),
            'customer' => \App\Models\Storage\StoredPiece::whereIn('position_code', $codes)->where('status', '!=', 'out')->pluck('position_code')
                ->merge(\App\Models\Storage\StoragePlace::whereIn('position_id', $ids->keys())->where(fn ($q) => $q->whereNull('until')->orWhereDate('until', '>=', today()))
                    ->whereHas('contract', fn ($q) => $q->where('status', 'active'))->pluck('position_id')->map(fn ($id) => $ids[$id])),
        ];
        $out = [];
        foreach (self::FILLS as $k) {
            foreach ($sets[$k]->unique() as $code) {
                $out[$code][] = $k;
            }
        }

        return $out;
    }

    /** Everything in one place, per kind, for the side card. */
    public static function contents(Position $p): array
    {
        return [
            'rental_items' => Item::where('position_code', $p->code)->orderBy('number')->get(['id', 'number', 'name'])
                ->merge(Item::whereIn('id', \App\Models\Equipment\ItemPlace::where('position_code', $p->code)->where('qty', '>', 0)->pluck('item_id'))->get(['id', 'number', 'name']))->unique('id'),
            'sales' => \App\Models\ProductSales\SalesItem::where('active', true)->where('location', $p->code)->orderBy('number')->get(),
            'customer' => \App\Models\Storage\StoredPiece::with('item')->where('position_code', $p->code)->where('status', '!=', 'out')->orderBy('code')->get(),
        ];
    }

    public function updatePosition(Request $request, Position $position): RedirectResponse
    {
        $d = $request->validate(['use' => ['required', Rule::in(Position::USES)]]);
        $position->update($d);

        return redirect()->route('locations.positions', ['floor' => $position->floor, 'row' => $position->row, 'p' => $position->code])->with('status', __('warehouse.settings.saved'));
    }

    /**
     * Switch a place on or off: just this place, its whole layer or its whole rack. A place that is off can't be scanned
     * into, chosen as "kept at" or printed; it stays in the list (greyed) so it can be switched on again.
     * Switching off is refused while pieces lie there or counted items are kept there.
     */
    public function activate(Request $request, Position $position): RedirectResponse
    {
        $d = $request->validate(['scope' => ['required', Rule::in(['spot', 'layer', 'rack'])], 'active' => ['required', 'boolean']]);
        $on = (bool) $d['active'];
        $places = Position::where('floor', $position->floor)->where('row', $position->row)->where('rack', $position->rack)
            ->when($d['scope'] !== 'rack', fn ($q) => $q->where('layer', $position->layer))
            ->when($d['scope'] === 'spot', fn ($q) => $q->whereKey($position->id))
            ->get();
        $codes = $places->pluck('code');
        if (! $on) {
            $busy = Asset::whereIn('location', $codes)->where('status', '!=', Asset::RETIRED)->orderBy('location')->first(['location']);
            $kept = Item::whereIn('position_code', $codes)->orderBy('number')->first(['number', 'position_code']);
            if ($busy || $kept) {
                return back()->withErrors(['active' => $busy
                    ? __('warehouse.settings.off_not_empty', ['code' => $busy->location])
                    : __('warehouse.settings.off_kept', ['code' => $kept->position_code, 'item' => $kept->number])]);
            }
        }
        Position::whereIn('id', $places->pluck('id'))->update(['active' => $on]);
        $what = match ($d['scope']) { 'spot' => $position->code, 'layer' => $position->layerCode(), default => $position->floor.$position->row.$position->rack };
        AuditLog::record($on ? 'warehouse.places_on' : 'warehouse.places_off', $position, ['places' => $what, 'count' => $places->count()], $request->user());

        return redirect()->route('locations.positions', ['floor' => $position->floor, 'row' => $position->row, 'p' => $position->code])
            ->with('status', trans_choice($on ? 'warehouse.settings.places_on' : 'warehouse.settings.places_off', $places->count(), ['n' => $places->count(), 'what' => $what]));
    }

    /** Switch a layer between 3 shelf places and 2 pallet places, only when it is empty. */
    public function switchLayer(Request $request, Position $position): RedirectResponse
    {
        abort_if($position->isGroundLayer() || $position->floor !== 'G', 409);
        $layer = Position::where('floor', $position->floor)->where('row', $position->row)->where('rack', $position->rack)->where('layer', $position->layer)->get();
        if (Asset::whereIn('location', $layer->pluck('code'))->exists()) {
            return back()->withErrors(['layer' => __('warehouse.settings.layer_not_empty')]);
        }
        $toPallet = $position->kind === 'shelf';
        DB::transaction(function () use ($layer, $position, $toPallet) {
            Position::whereIn('id', $layer->pluck('id'))->update(['kind' => $toPallet ? 'pallet' : 'shelf']);
            if ($toPallet) {
                Position::whereIn('id', $layer->where('spot', '>', 2)->pluck('id'))->delete();
            } elseif (! $layer->contains('spot', 3)) {
                Position::create(['code' => $position->layerCode().'3', 'floor' => $position->floor, 'row' => $position->row, 'rack' => $position->rack,
                    'layer' => $position->layer, 'spot' => 3, 'kind' => 'shelf', 'use' => $position->use]);
            }
        });
        AuditLog::record('warehouse.layer_switched', $position, ['layer' => $position->layerCode(), 'to' => $toPallet ? 'pallet' : 'shelf'], $request->user());

        return redirect()->route('locations.positions', ['floor' => $position->floor, 'row' => $position->row, 'p' => $position->layerCode().'1'])->with('status', __('warehouse.settings.saved'));
    }

    /**
     * Location labels on Dymo 2112290 (59 × 102 mm): ?zone=CLEAN, ?p=GA1A1, ?rack=GA1, ?row=GA;
     * ?layout=large prints shelf and pallet places full size instead of the smaller beam layout.
     */
    public function labels(Request $request): View
    {
        $codes = [];
        if ($z = Zone::byCode((string) $request->query('zone'))) {
            $codes[] = $z->code;
        }
        $prefix = strtoupper((string) ($request->query('p') ?? $request->query('rack') ?? $request->query('row') ?? ''));
        if ($prefix !== '' && preg_match('/^[GM][A-Z]([0-9]([A-Z]([0-9])?)?)?$/', $prefix)) {
            $codes = array_merge($codes, Position::where('active', true)->where('code', 'like', $prefix.'%')->orderBy('code')->pluck('code')->all());
        }
        abort_if(! $codes, 404);
        $labels = LabelController::locationLabels($codes);

        $layout = in_array($request->query('layout'), LabelController::LAYOUTS, true) ? $request->query('layout') : 'beam';

        return view('warehouse.settings.labels', ['labels' => $labels, 'layout' => $layout, 'back' => url()->previous(route('locations.positions'))]);
    }
}
