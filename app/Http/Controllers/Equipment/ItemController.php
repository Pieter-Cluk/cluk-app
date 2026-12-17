<?php

namespace App\Http\Controllers\Equipment;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Equipment\Asset;
use App\Models\Equipment\Item;
use App\Models\Product\AttributeOption;
use App\Models\Product\Category;
use App\Models\Product\Subcategory;
use App\Models\Product\Tag;
use App\Models\Warehouse\Position;
use App\Models\Warehouse\Zone;
use App\Services\Products\Classification;
use App\Services\Warehouse\Carriers;
use App\Services\Warehouse\Moves;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Dry-hire equipment: items, packages, cases and fixed-price services. */
class ItemController extends Controller
{
    public const FILTERS = ['all', 'item', 'package', 'case', 'service'];

    public function index(Request $request): View
    {
        $kind = in_array($request->query('kind'), self::FILTERS, true) ? $request->query('kind') : 'all';
        $cat = (int) $request->query('cat', 0);
        $sub = (int) $request->query('sub', 0);
        $tag = (int) $request->query('tag', 0);
        $opts = array_values(array_filter(array_map('intval', (array) $request->query('opt', []))));
        $subcategory = $sub ? Subcategory::with(['attrs.options'])->find($sub) : null;
        if ($subcategory) {
            $cat = $subcategory->category_id;
        }
        $q = trim((string) $request->query('q', ''));
        $showInactive = $request->boolean('inactive');
        $onlyWeb = $request->boolean('web');

        $base = Item::query()->when(! $showInactive, fn ($w) => $w->where('active', true))->when($onlyWeb, fn ($w) => $w->where('on_website', true));
        $counts = ['all' => (clone $base)->count()];
        foreach (array_slice(self::FILTERS, 1) as $k) {
            $counts[$k] = (clone $base)->where('kind', $k)->count();
        }

        $items = (clone $base)
            ->withCount(['assets as incomplete_count' => fn ($a) => $a->whereNotNull('missing_kit')->where('status', '!=', Asset::RETIRED)])
            ->when($kind !== 'all', fn ($w) => $w->where('kind', $kind))
            ->when($cat, fn ($w) => $w->where('category_id', $cat))
            ->when($subcategory, fn ($w) => $w->where('subcategory_id', $subcategory->id))
            ->when($tag, fn ($w) => $w->whereHas('tags', fn ($t) => $t->whereKey($tag)))
            ->when($opts, function ($w) use ($opts) {
                // Each chosen value must match (AND); values of the same attribute are alternatives (OR).
                foreach (AttributeOption::whereIn('id', $opts)->get()->groupBy('attribute_id') as $group) {
                    $w->whereHas('options', fn ($o) => $o->whereIn('product_attribute_options.id', $group->pluck('id')));
                }
            })
            ->when($q !== '', function ($w) use ($q) {
                $like = '%'.mb_strtolower($q).'%';
                $w->where(fn ($x) => $x->whereRaw('lower(number) like ?', [$like])->orWhereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(brand, \'\')) like ?', [$like])->orWhereRaw('lower(coalesce(type, \'\')) like ?', [$like])->orWhereRaw('lower(coalesce(search_words, \'\')) like ?', [$like])
                    ->orWhereHas('assets', fn ($a) => $a->whereRaw('lower(coalesce(serial_number, \'\')) like ?', [$like])->orWhereRaw('lower(code) like ?', [$like])));
            })
            ->with(['assets', 'contents.assets', 'productCategory', 'productSubcategory', 'options.attribute', 'tags'])
            ->orderBy('category')->orderBy('number')
            ->paginate(50)->withQueryString();

        return view('equipment.index', ['onlyWeb' => $onlyWeb,
            'items' => $items, 'kind' => $kind, 'cat' => $cat, 'sub' => $sub, 'tag' => $tag, 'opts' => $opts, 'subcategory' => $subcategory, 'q' => $q, 'counts' => $counts, 'showInactive' => $showInactive,
            'categories' => Category::of(Item::CATALOGUE)->with('subcategories')->where('active', true)->orderBy('sort')->get(),
            'tags' => Tag::of(Item::CATALOGUE)->where('active', true)->orderBy('sort')->get(),
            'canEdit' => $request->user()->canUseModule('dryhire', 2),
        ]);
    }

    public function show(Request $request, Item $item): View
    {
        $item->load(['assets', 'kit', 'contents.assets', 'photos', 'productCategory', 'productSubcategory', 'options.attribute', 'tags']);
        $user = $request->user();

        return view('equipment.show', [
            'item' => $item,
            'canEdit' => $user->canUseModule('dryhire', 2),
            'canMoney' => $user->hasRight('finance.see_margins'),
            'quickOrders' => $item->serial && $user->canUseModule('dryhire', 2) ? \App\Services\Warehouse\QuickMoves::targets($item->id) : collect(),
            'usedIn' => Item::whereHas('children', fn ($q) => $q->whereKey($item->id))->orderBy('number')->get(),
            'partners' => $item->partners()->with('company')->get(),
            'partnerChoices' => $user->canUseModule('dryhire', 2) ? \App\Models\Company::active()->where('is_supplier', true)->orderBy('name')->get(['id', 'name']) : collect(),
            'options' => Item::where('id', '!=', $item->id)->whereIn('kind', ['item', 'case'])->orderBy('number')->get(['id', 'number', 'name']),
            'activity' => AuditLog::with('actor')->where('subject_type', $item->getMorphClass())->where('subject_id', $item->id)->latest('id')->limit(20)->get(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('equipment.form', ['item' => new Item(['kind' => $request->query('kind', 'item'), 'serial' => true, 'unit' => 'pcs', 'in_search' => true, 'active' => true])] + $this->formLists());
    }

    public function edit(Item $item): View
    {
        return view('equipment.form', ['item' => $item->load(['options', 'tags'])] + $this->formLists());
    }

    /** Category lists, plus the sub-groups already used by services (suggestions). */
    private function formLists(): array
    {
        return Classification::forForm(Item::CATALOGUE) + [
            'serviceSubs' => Item::where('kind', 'service')->whereNotNull('subcategory')->distinct()->orderBy('subcategory')->pluck('subcategory'),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['photos' => ['nullable', 'array', 'max:12'], 'photos.*' => Images::rule()]);
        $item = new Item;
        [$data, $class] = $this->validated($request, $item);
        $item->fill($data)->save();
        $this->classify($request, $item, $class);
        foreach ($request->file('photos', []) as $i => $file) {
            try {
                $item->photos()->create(['path' => Images::store($file, 'equipment', 1600), 'position' => $i]);
            } catch (\Throwable) {
                // not a picture: skipped, the item itself is saved
            }
        }
        $item->syncMainPhoto();
        AuditLog::record('equipment.item_created', $item, ['number' => $item->number]);

        return redirect()->route('equipment.show', $item)->with('status', __('equipment.flash.created'));
    }

    public function update(Request $request, Item $item): RedirectResponse
    {
        [$data, $class] = $this->validated($request, $item);
        $item->fill($data);
        if ($item->isDirty('serial') && ! $item->serial && $item->assets()->where('status', '!=', Asset::RETIRED)->exists()) {
            throw ValidationException::withMessages(['serial' => __('equipment.errors.has_assets')]);
        }
        $changes = array_keys($item->getDirty());
        $before = $this->classSnapshot($item);
        $item->save();
        $this->classify($request, $item, $class);
        if ($before !== $this->classSnapshot($item->fresh())) {
            $changes[] = 'classification';
        }
        if ($changes) {
            AuditLog::record('equipment.item_updated', $item, ['changes' => array_fill_keys(array_diff($changes, ['updated_at']), true)]);
        }

        return redirect()->route('equipment.show', $item)->with('status', __('equipment.flash.saved'));
    }

    private function validated(Request $request, Item $item): array
    {
        $request->merge(['number' => strtoupper(trim((string) $request->input('number')))]);
        $d = $request->validate([
            'number' => ['required', 'string', 'max:40', 'regex:/^[A-Z0-9][A-Z0-9._\-\/]*$/', Rule::unique('equipment_items', 'number')->ignore($item->id)],
            'kind' => ['required', Rule::in(Item::KINDS)],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer'],
            'subcategory_id' => ['nullable', 'integer'],
            'attr' => ['nullable', 'array'],
            'attr.*' => ['nullable'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['integer'],
            'search_words' => ['nullable', 'string', 'max:1000'],
            'service_group' => ['nullable', Rule::in(array_keys(Item::SERVICE_GROUPS))],
            'service_sub' => ['nullable', 'string', 'max:80'],
            'brand' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:12'],
            'serial' => ['nullable', 'boolean'],
            'stock_qty' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'day_price' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'price_unit' => ['nullable', Rule::in(Item::PRICE_UNITS)],
            'catalog_price' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'width_m' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'length_m' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'height_m' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'origin' => ['nullable', 'string', 'size:2'],
            'hs_code' => ['nullable', 'string', 'max:20'],
            'desc' => ['nullable', 'array'],
            'desc.*' => ['nullable', 'string', 'max:2000'],
            'in_search' => ['nullable', 'boolean'],
            'on_website' => ['nullable', 'boolean'],
            'active' => ['nullable', 'boolean'],
        ]);
        $serial = in_array($d['kind'], ['item', 'case'], true) && ! empty($d['serial']);
        // Category, subcategory, attributes and tags follow the fixed lists (Settings › Product categories).
        // A service has a service group instead (Afrit 6, Warehouse, Cluk Factory).
        $service = $d['kind'] === 'service';
        $class = $service
            ? Classification::check(null, null, [], $d['tags'] ?? [])
            : Classification::check(isset($d['category_id']) ? (int) $d['category_id'] : null, isset($d['subcategory_id']) ? (int) $d['subcategory_id'] : null, $d['attr'] ?? [], $d['tags'] ?? []);
        $class['group'] = $service ? [Item::SERVICE_GROUPS[$d['service_group'] ?? ''] ?? null, trim((string) ($d['service_sub'] ?? '')) ?: null] : null;
        if (! $class['sub'] && $d['kind'] !== 'service') {
            throw ValidationException::withMessages(['subcategory_id' => __('products.errors.subcategory_required')]);
        }
        $class['search_words'] = $d['search_words'] ?? '';

        return [[
            'number' => $d['number'], 'kind' => $d['kind'], 'name' => $d['name'],
            'brand' => $d['brand'] ?? null, 'type' => $d['type'] ?? null, 'unit' => $d['unit'],
            'serial' => $serial, 'stock_qty' => $serial ? 0 : (int) ($d['stock_qty'] ?? 0),
            'day_price_cents' => (int) round(((float) ($d['day_price'] ?? 0)) * 100),
            'price_unit' => $d['kind'] === 'service' ? ($d['price_unit'] ?? 'event') : null,
            'catalog_price_cents' => isset($d['catalog_price']) ? (int) round($d['catalog_price'] * 100) : null,
            'weight_kg' => $d['weight_kg'] ?? null, 'width_m' => $d['width_m'] ?? null, 'length_m' => $d['length_m'] ?? null, 'height_m' => $d['height_m'] ?? null,
            'origin' => isset($d['origin']) ? strtoupper($d['origin']) : null, 'hs_code' => $d['hs_code'] ?? null,
            'descriptions' => array_filter(array_intersect_key($d['desc'] ?? [], config('cluk.locales'))) ?: null,
            'in_search' => (bool) ($d['in_search'] ?? false), 'active' => (bool) ($d['active'] ?? false),
        ] + (auth()->user()?->hasRight('equipment.website') ? ['on_website' => (bool) ($d['on_website'] ?? false)] : []), $class];
    }

    /** Save category, subcategory, attributes, tags and search words. The item number is never changed. */
    private function classify(Request $request, Item $item, array $class): void
    {
        if ($class['group'] ?? null) {
            $item->options()->detach();
            $item->forceFill(['category_id' => null, 'subcategory_id' => null, 'category' => $class['group'][0], 'subcategory' => $class['group'][1],
                'search_words' => trim($class['search_words']) ?: null])->save();
            $item->tags()->sync($class['tags']);

            return;
        }
        Classification::apply($item, $class, $class['search_words']);
    }

    private function classSnapshot(Item $item): array
    {
        return [$item->subcategory_id, $item->category, $item->subcategory, $item->search_words, $item->options()->pluck('product_attribute_options.id')->sort()->values()->all(), $item->tags()->pluck('product_tags.id')->sort()->values()->all()];
    }

    /** Dry-hire list: switch "Show on the website" with one click (extra right "equipment.website"). */
    public function website(Request $request, Item $item)
    {
        $on = $request->boolean('on');
        $item->update(['on_website' => $on]);
        AuditLog::record('equipment.website', $item, ['on' => $on], $request->user());

        return $request->expectsJson() ? response()->json(['on' => $on]) : back();
    }

    /** Add accessories (kit) or contents (package, case). */
    public function addComponent(Request $request, Item $item): RedirectResponse
    {
        $d = $request->validate([
            'child_id' => ['required', 'integer', 'exists:equipment_items,id', Rule::notIn([$item->id])],
            'qty' => ['required', 'integer', 'min:1', 'max:999'],
        ]);
        $role = in_array($item->kind, ['package', 'case'], true) ? 'content' : 'kit';
        $child = Item::findOrFail($d['child_id']);
        if ($child->kind === 'service' || $child->kind === 'package') {
            throw ValidationException::withMessages(['child_id' => __('equipment.errors.component_kind')]);
        }
        if ($this->contains($child, $item->id)) {
            throw ValidationException::withMessages(['child_id' => __('equipment.errors.loop')]);
        }
        $item->children()->syncWithoutDetaching([$child->id => ['qty' => $d['qty'], 'role' => $role]]);
        AuditLog::record('equipment.item_updated', $item, ['changes' => [$role => true]]);

        return back()->with('status', __('equipment.flash.saved'));
    }

    /** Would adding $child under $parentId create a loop (child already contains the parent)? */
    private function contains(Item $child, int $parentId, int $depth = 0): bool
    {
        if ($child->id === $parentId) {
            return true;
        }

        return $depth < 6 && $child->children->contains(fn ($c) => $this->contains($c, $parentId, $depth + 1));
    }

    public function removeComponent(Item $item, Item $child): RedirectResponse
    {
        $item->children()->detach($child->id);
        AuditLog::record('equipment.item_updated', $item, ['changes' => ['kit' => true]]);

        return back()->with('status', __('equipment.flash.saved'));
    }

    /** Add pieces: a number of new assets, optionally with serial numbers (one per line). */
    public function addAssets(Request $request, Item $item): RedirectResponse
    {
        abort_unless($item->serial, 404);
        $canMoney = $request->user()->hasRight('finance.see_margins');
        $d = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:200'],
            'serials' => ['nullable', 'string', 'max:20000'],
            'purchase_date' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'supplier' => ['nullable', 'string', 'max:160'],
            'location' => ['nullable', 'string', 'max:60'],
        ]);
        $serials = collect(preg_split('/\R/', (string) ($d['serials'] ?? '')))->map(fn ($s) => trim($s))->filter()->unique()->values();
        $count = max((int) ($d['count'] ?? 0), $serials->count());
        if ($count < 1) {
            throw ValidationException::withMessages(['count' => __('equipment.errors.count')]);
        }
        $dupes = $serials->filter(fn ($s) => $item->assets()->where('serial_number', $s)->exists());
        if ($dupes->isNotEmpty()) {
            throw ValidationException::withMessages(['serials' => __('equipment.errors.serial_exists', ['serials' => $dupes->implode(', ')])]);
        }

        $codes = DB::transaction(function () use ($item, $count, $serials, $d, $canMoney) {
            $codes = [];
            for ($i = 0; $i < $count; $i++) {
                $asset = $item->assets()->create([
                    'code' => Asset::nextCode($item), 'serial_number' => $serials[$i] ?? null, 'status' => Asset::AVAILABLE,
                    'location' => $d['location'] ?? null, 'purchase_date' => $d['purchase_date'] ?? null,
                    'purchase_price_cents' => $canMoney && isset($d['purchase_price']) ? (int) round($d['purchase_price'] * 100) : null,
                    'supplier' => $canMoney ? ($d['supplier'] ?? null) : null,
                ]);
                $codes[] = $asset->code;
            }

            return $codes;
        });
        AuditLog::record('equipment.assets_added', $item, ['count' => $count, 'codes' => $codes[0].($count > 1 ? ' – '.end($codes) : '')]);

        return redirect()->route('equipment.show', $item)->with('status', trans_choice('equipment.flash.assets_added', $count, ['count' => $count]))
            ->with('print', $codes);
    }

    /**
     * QR labels for pieces we still have to find (cables, safeties…): the pieces exist only
     * as a label and do not count. Scanning one on the phone puts that piece in stock.
     */
    public function reserveLabels(Request $request, Item $item): RedirectResponse
    {
        abort_unless($item->serial, 404);
        $count = (int) $request->validate(['labels' => ['required', 'integer', 'min:1', 'max:200']])['labels'];
        $codes = DB::transaction(function () use ($item, $count) {
            $codes = [];
            for ($i = 0; $i < $count; $i++) {
                $codes[] = $item->assets()->create(['code' => Asset::nextCode($item), 'status' => Asset::LABEL])->code;
            }

            return $codes;
        });
        AuditLog::record('equipment.labels_reserved', $item, ['count' => $count, 'codes' => $codes[0].($count > 1 ? ' – '.end($codes) : '')]);

        return redirect()->route('equipment.show', $item)->with('status', trans_choice('equipment.flash.labels_reserved', $count, ['count' => $count]))->with('print', $codes);
    }

    /** From the office: put the ticked pieces on a rack place or in a case (they follow the case). */
    public function placePieces(Request $request, Item $item): RedirectResponse
    {
        $d = $request->validate(['assets' => ['required', 'array', 'max:500'], 'assets.*' => ['integer'], 'place' => ['required', 'string', 'max:120']]);
        $done = [];
        $errors = [];
        foreach ($item->assets()->with('item')->whereIn('id', $d['assets'])->orderBy('code')->get() as $a) {
            try {
                $where = Carriers::place($a, $d['place'], $request->user());
                $done[] = $a->code;
            } catch (ValidationException $e) {
                $errors[] = $e->validator->errors()->first();
            }
        }
        if ($done) {
            AuditLog::record('equipment.placed', $item, ['codes' => implode(', ', $done), 'place' => $where]);
        }
        $back = redirect()->route('equipment.show', $item);
        if ($done) {
            $back->with('status', trans_choice('equipment.place.done', count($done), ['n' => count($done), 'place' => $where]));
        }

        return $errors ? $back->withErrors(['place' => implode(' ', array_unique($errors))]) : $back;
    }

    /**
     * Quick changes for the selected pieces (no scanning): back and rentable, handed over
     * to the next order (prolonged or re-rented), or to be checked first.
     */
    public function quickPieces(Request $request, Item $item): RedirectResponse
    {
        $d = $request->validate([
            'assets' => ['required', 'array', 'max:500'], 'assets.*' => ['integer'],
            'quick' => ['required', Rule::in(['available', 'handover', 'check'])],
            'order_id' => ['nullable', 'required_if:quick,handover', 'integer'],
        ], ['assets.required' => __('equipment.quick.errors.none'), 'order_id.required_if' => __('equipment.quick.errors.no_order')]);
        $to = $d['quick'] === 'handover' ? \App\Models\Rental\Order::findOrFail($d['order_id']) : null;
        $done = [];
        $errors = [];
        foreach ($item->assets()->whereIn('id', $d['assets'])->orderBy('code')->get() as $a) {
            try {
                match ($d['quick']) {
                    'available' => \App\Services\Warehouse\QuickMoves::setAvailable($a, $request->user()),
                    'handover' => \App\Services\Warehouse\QuickMoves::handOver($a, $to, $request->user()),
                    'check' => \App\Services\Warehouse\QuickMoves::toCheck($a, $request->user()),
                };
                $done[] = $a->code;
            } catch (ValidationException $e) {
                $errors[] = $e->validator->errors()->first();
            }
        }
        if ($done) {
            \App\Services\Warehouse\QuickMoves::audit($d['quick'], $item, $done, $request->user(), $to ? ['order' => $to->number] : []);
        }
        $back = redirect()->route('equipment.show', $item);
        if ($done) {
            $back->with('status', trans_choice('equipment.quick.done.'.$d['quick'], count($done), ['n' => count($done), 'order' => $to?->number]));
        }

        return $errors ? $back->withErrors(['quick' => implode(' ', array_unique($errors))]) : $back;
    }

    /** From the office: put a number of a counted item in a case (or take them out with a minus). */
    public function placeCounted(Request $request, Item $item): RedirectResponse
    {
        abort_if($item->serial, 404);
        $d = $request->validate(['qty' => ['required', 'integer', 'between:-10000,10000', 'not_in:0'], 'place' => ['required', 'string', 'max:120']]);
        $found = Moves::resolve($d['place']);
        $case = ($found['type'] ?? null) === 'asset' && $found['model']->isContainer() ? $found['model'] : null;
        if (! $case) {
            throw ValidationException::withMessages(['place' => __('warehouse.errors.office_not_a_case', ['code' => mb_strimwidth($d['place'], 0, 40, '…')])]);
        }
        try {
            $n = Carriers::packCount($item, $case, (int) $d['qty'], $request->user());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['place' => $e->validator->errors()->first()]);
        }
        AuditLog::record('equipment.placed', $item, ['codes' => $d['qty'].' × '.$item->number, 'place' => $case->code]);

        return redirect()->route('equipment.show', $item)->with('status', __('equipment.place.counted_done', ['n' => $n, 'case' => $case->code]));
    }

    /** Counted items: the rack place where they are kept (shown to the crew on the pick list). Empty = no fixed place. */
    public function keptAt(Request $request, Item $item): RedirectResponse
    {
        abort_if($item->serial || $item->kind !== 'item', 404);
        $d = $request->validate(['position' => ['required', 'string', 'max:30'], 'qty' => ['required', 'integer', 'min:0', 'max:100000']]);
        $code = strtoupper(trim((string) $d['position']));
        if (! Position::where('code', $code)->where('active', true)->exists() && ! Zone::where('code', $code)->where('active', true)->whereIn('type', ['storage', 'venue'])->exists()) {
            throw ValidationException::withMessages(['position' => __('equipment.kept.unknown', ['code' => mb_strimwidth($code, 0, 30, '…')])]);
        }
        \App\Services\Warehouse\CountedPlaces::set($item, $code, (int) $d['qty'], $request->user(), 'position');

        return redirect()->route('equipment.show', $item)->with('status', (int) $d['qty'] > 0 ? __('equipment.kept.done_n', ['n' => (int) $d['qty'], 'place' => $code]) : __('equipment.kept.removed', ['place' => $code]));
    }

    /**
     * Counted items: a delivery came in, add the pieces to the stock. The item keeps its one QR label for the type.
     */
    public function addStock(Request $request, Item $item): RedirectResponse
    {
        abort_if($item->serial || $item->kind !== 'item', 404);
        $d = $request->validate(['qty' => ['required', 'integer', 'min:1', 'max:10000'], 'note' => ['nullable', 'string', 'max:120']]);
        $before = (int) $item->stock_qty;
        $item->forceFill(['stock_qty' => $before + (int) $d['qty']])->save();
        AuditLog::record('equipment.stock_added', $item, ['added' => (int) $d['qty'], 'from' => $before, 'to' => $item->stock_qty, 'note' => $d['note'] ?? '—'], $request->user());

        return redirect()->route('equipment.show', $item)->with('status', __('equipment.stock_in.added', ['n' => (int) $d['qty'], 'total' => $item->stock_qty]));
    }

    /**
     * A serial item that should have been counted (one QR for the type): the pieces that never left the warehouse
     * are removed with their QR codes and added to the stock count. Refused when a piece is out, on an order, in a case,
     * in the check or in repair, or has a check or charge on record: those keep their history.
     */
    public function convertToCounted(Request $request, Item $item): RedirectResponse
    {
        abort_unless($item->serial && $item->kind === 'item', 404);
        $pieces = $item->assets()->where('status', '!=', Asset::RETIRED)->get();
        $ids = $pieces->pluck('id');
        $busy = $pieces->first(fn (Asset $a) => ! in_array($a->status, [Asset::AVAILABLE, Asset::LABEL], true) || $a->out_order_id || $a->case_id);
        $used = $busy ?? ($ids->isNotEmpty() ? $pieces->firstWhere('id', DB::table('order_assets')->whereIn('asset_id', $ids)->value('asset_id')
            ?? DB::table('warehouse_checks')->whereIn('asset_id', $ids)->value('asset_id')
            ?? DB::table('warehouse_charges')->whereIn('asset_id', $ids)->value('asset_id')) : null);
        if ($used) {
            return redirect()->route('equipment.show', $item)->with('error', __('equipment.stock_in.convert_busy', ['code' => $used->code]));
        }
        $found = $pieces->where('status', Asset::AVAILABLE);
        $places = $found->pluck('location')->filter()->unique();
        $place = $places->count() === 1 && (Position::where('code', $places->first())->where('active', true)->exists()
            || Zone::where('code', $places->first())->where('active', true)->where('type', 'storage')->exists()) ? $places->first() : $item->position_code;

        DB::transaction(function () use ($item, $ids, $found, $place) {
            Asset::whereIn('id', $ids)->delete();
            $item->forceFill(['serial' => false, 'stock_qty' => (int) $item->stock_qty + $found->count(), 'position_code' => $place])->save();
        });
        AuditLog::record('equipment.converted_counted', $item, [
            'pieces' => $found->count(), 'labels_removed' => $ids->count(), 'codes' => mb_strimwidth($pieces->pluck('code')->implode(', '), 0, 500, '…'),
        ], $request->user());

        return redirect()->route('equipment.show', $item)->with('status', __('equipment.stock_in.converted', ['n' => $found->count()]));
    }

    public function photo(Item $item): Response
    {
        abort_unless($item->photo_path && Storage::disk('local')->exists($item->photo_path), 404);

        return response()->file(Storage::disk('local')->path($item->photo_path), ['Cache-Control' => 'private, max-age=86400']);
    }
}
