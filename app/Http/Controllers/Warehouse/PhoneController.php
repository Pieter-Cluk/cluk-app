<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Equipment\Asset;
use App\Models\Equipment\CaseItem;
use App\Models\Equipment\Item;
use App\Models\Rental\Order;
use App\Models\Rental\OrderLine;
use App\Models\Warehouse\Check;
use App\Models\Warehouse\Move;
use App\Models\Warehouse\Position;
use App\Models\Warehouse\Zone;
use App\Services\Warehouse\Carriers;
use App\Services\Warehouse\CountedPlaces;
use App\Services\Warehouse\Checks;
use App\Services\Warehouse\Moves;
use App\Support\Images;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The warehouse app on the crew's phone (or the PC at the test bench):
 * scan the piece, then where it goes. Picking, returns, cleaning and the check.
 */
class PhoneController extends Controller
{
    public function home(Request $request): View
    {
        $until = today()->addDays((int) config('warehouse.pick_days'))->endOfDay();

        return view('warehouse.phone.home', [
            'picks' => Order::with('company')->where('status', 'approved')->whereNull('loaded_at')->where('out_from', '<=', $until)->orderBy('out_from')->get(),
            // Later jobs, to pick ahead when there is time: what is picked stays held for the job on Outbound.
            'ahead' => Order::with('company')->where('status', 'approved')->whereNull('loaded_at')->where('out_from', '>', $until)->where('out_from', '<=', today()->addDays(60))->orderBy('out_from')->limit(40)->get(),
            'returns' => Order::with('company')->where('status', 'approved')->whereNotNull('loaded_at')->whereNull('returned_at')->orderBy('out_until')->get(),
            'route' => Asset::with('item')->whereIn('status', [Asset::CHECK, Asset::REPAIR])->get()->groupBy('location'),
            'zones' => Zone::where('active', true)->orderBy('sort')->get()->keyBy('code'),
        ]);
    }

    // ------------------------------------------------------------------ scan and move

    private function pending(Request $request): ?Asset
    {
        $id = $request->session()->get('w.pending');

        return $id ? Asset::with('item')->find($id) : null;
    }

    /** The case (dolly, box…) that is "open": scanned pieces go in it, a scanned place moves it. */
    private function openCarrier(Request $request): ?Asset
    {
        $id = $request->session()->get('w.carrier');

        return $id ? Asset::with(['item', 'packed.item', 'counted.item', 'outOrder'])->find($id) : null;
    }

    /** A case that is stored (not on its way through cleaning or the check) works as a dolly or box. */
    private static function asCase(?array $found): ?Asset
    {
        $a = ($found['type'] ?? null) === 'asset' ? $found['model'] : null;

        return $a && $a->isContainer() && ($a->status === Asset::AVAILABLE || $a->status === Asset::OUT) ? $a : null;
    }

    public function scan(Request $request): View
    {
        $pending = $this->pending($request);
        $here = null;
        if ($code = $request->session()->get('w.here')) {
            // Boxes and cases: their loose pieces and their counted items (cables, softsteels…) both count as contents.
            $all = Asset::with(['item', 'packed.item', 'counted.item'])->where('location', $code)->whereNull('case_id')->orderBy('code')->limit(80)->get();
            // Counted items kept on this place (loose: what is not in a dolly, box or case).
            $counted = \App\Models\Equipment\ItemPlace::with('item')->where('position_code', $code)->get()->sortBy('item.number')->values()
                ->map(fn ($p) => ['item' => $p->item, 'loose' => $p->qty]);
            $here = ['code' => $code, 'label' => Moves::label($code), 'carriers' => $all->filter->isContainer()->values(), 'assets' => $all->reject->isContainer()->values(), 'counted' => $counted];
        }
        $next = [];
        if ($pending) {
            $zone = Moves::zoneOf($pending->location);
            $next = $pending->status === Asset::OUT ? ['INBOUND'] : ($zone?->next ?? []);
            $next = collect($next)->map(fn ($c) => $c === Zone::RACKS ? __('warehouse.zone_names.RACKS') : Moves::label($c))->all();
        }

        $pendingItem = ($id = $request->session()->get('w.pending_item')) ? Item::with('places')->find($id) : null;
        $pendingPlace = $pendingItem ? $request->session()->get('w.pending_place') : null;

        return view('warehouse.phone.scan', ['pending' => $pending, 'pendingItem' => $pendingItem, 'pendingPlace' => $pendingPlace, 'next' => $next, 'here' => $here, 'scanned' => $request->query('scanned'),
            'carrier' => $this->openCarrier($request), 'mode' => $request->session()->get('w.carrier_mode', 'add')]);
    }

    /** A task code from the truck or packing sheet (scanned with the phone camera or in the scan screen). */
    public function task(Request $request, string $task): RedirectResponse
    {
        $task = strtolower($task);
        abort_unless(in_array($task, \App\Services\Warehouse\QrSheets::TASKS, true), 404);
        $work = fn () => abort_unless($request->user()->canUseModule('warehouse', 2), 403);

        if (in_array($task, ['add', 'remove', 'done'], true)) {
            $work();
            $task === 'done'
                ? $request->session()->forget(['w.pending', 'w.here', 'w.carrier', 'w.carrier_mode'])
                : $request->session()->put('w.carrier_mode', $task);

            return redirect()->route('w.scan')->with('status', __('warehouse.sheets.mode_set.'.$task));
        }

        return redirect()->route(['home' => 'w.home', 'scan' => 'w.scan', 'delivery' => 'w.delivery', 'afrit6' => 'w.a6'][$task]);
    }

    public function scanPost(Request $request): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:200']])['code'];
        if (preg_match('#/w/do/([a-z0-9]+)/?$#i', trim($code), $m)) {
            return $this->task($request, $m[1]);
        }
        // A storage customer's piece (ST- label): its Tech Check.
        if ($piece = \App\Models\Storage\StoredPiece::where('code', strtoupper(trim($code)))->first()) {
            return redirect()->route('w.stored', $piece);
        }
        $found = Moves::resolve($code);
        if (! $found) {
            return redirect()->route('w.scan')->withErrors(['code' => __('warehouse.errors.unknown', ['code' => mb_strimwidth($code, 0, 40, '…')])]);
        }
        $request->session()->forget('w.here');
        if ($found['type'] !== 'position' && $found['type'] !== 'zone') {
            $request->session()->forget(['w.pending_item', 'w.pending_place']);
        }
        $request->session()->forget('w.pending_place');
        // A label printed in advance, scanned for the first time: the piece is found and now in stock.
        if ($found['type'] === 'asset' && $found['model']->status === Asset::LABEL) {
            $asset = $found['model'];
            $asset->update(['status' => Asset::AVAILABLE]);
            Move::create(['asset_id' => $asset->id, 'item_id' => $asset->item_id, 'kind' => 'register', 'user_id' => $request->user()->id]);
            if ($open = $this->openCarrier($request)) {
                Carriers::pack($asset->fresh('item'), $open, $request->user());

                return redirect()->route('w.scan')->with('status', __('warehouse.scan.registered_in', ['code' => $asset->code, 'name' => $asset->item->name, 'carrier' => $open->code]));
            }
            $request->session()->put('w.pending', $asset->id);

            return redirect()->route('w.scan')->with('status', __('warehouse.scan.registered', ['code' => $asset->code, 'name' => $asset->item->name]));
        }
        $open = $this->openCarrier($request);
        // A counted item (its label has no piece code): one more or one less in the open case.
        if ($found['type'] === 'item') {
            $item = $found['model'];
            $name = $item->type ?: $item->name;
            if (! $open) {
                // Loose on a shelf: the next scanned rack place is where this item is kept.
                $request->session()->forget('w.pending');
                $request->session()->put('w.pending_item', $item->id);

                return redirect()->route('w.scan')->with('status', __('warehouse.carriers.counted_info', ['name' => $name, 'n' => $item->stock_qty]));
            }
            $remove = $request->session()->get('w.carrier_mode') === 'remove';
            $n = Carriers::packCount($item, $open, $remove ? -1 : 1, $request->user());

            return redirect()->route('w.scan')->with('status', __($remove ? 'warehouse.carriers.counted_out' : 'warehouse.carriers.counted_in', ['name' => $name, 'carrier' => $open->code, 'n' => $n]));
        }
        // A dolly or box: put the waiting piece in it, or open it (scan pieces to fill it, a place to move it).
        if ($carrier = self::asCase($found)) {
            if ($pending = $this->pending($request)) {
                Carriers::pack($pending, $carrier, $request->user());
                $request->session()->forget('w.pending');
                $request->session()->put('w.carrier', $carrier->id);
                $request->session()->put('w.carrier_mode', 'add');

                return redirect()->route('w.scan')->with('status', __('warehouse.carriers.packed', ['code' => $pending->code, 'carrier' => $carrier->code]));
            }
            $request->session()->put('w.carrier', $carrier->id);
            $request->session()->put('w.carrier_mode', 'add');

            return redirect()->route('w.scan');
        }
        if ($found['type'] === 'asset' && $open && $open->id !== $found['model']->id && $request->session()->get('w.carrier_mode') === 'remove') {
            $piece = $found['model'];
            if ($piece->case_id !== $open->id) {
                return redirect()->route('w.scan')->withErrors(['code' => __('warehouse.errors.carrier_not_in', ['code' => $piece->code, 'carrier' => $open->code])]);
            }
            Carriers::unpack($piece, $request->user());

            return redirect()->route('w.scan')->with('status', __('warehouse.carriers.taken_out', ['code' => $piece->code]));
        }
        if ($found['type'] === 'asset' && $open && $open->id !== $found['model']->id) {
            Carriers::pack($found['model'], $open, $request->user());

            return redirect()->route('w.scan')->with('status', __('warehouse.carriers.packed', ['code' => $found['model']->code, 'carrier' => $open->code]));
        }
        if ($found['type'] !== 'asset' && $open) {
            $n = Carriers::move($open, $found['model'], $request->user());
            $request->session()->forget('w.carrier');

            return redirect()->route('w.scan')->with('status', trans_choice('warehouse.carriers.moved', $n, ['n' => $n, 'carrier' => $open->code, 'place' => Moves::label($found['model']->code)]));
        }
        if ($found['type'] === 'asset') {
            $asset = $found['model'];
            // Scanned the piece that waits for its next step: open that step.
            // (Not for a piece parked there in its dolly or box: it never started cleaning or a check.)
            if ($asset->location && ! $asset->case_id && ($z = Moves::zoneOf($asset->location))) {
                $open = Check::where('asset_id', $asset->id)->whereNull('finished_at')->latest('id')->first();
                if ($z->type === 'cleaning' && ! $open?->cleaned_at) {
                    return redirect()->route('w.clean', $asset);
                }
                if ($z->type === 'bench' && ! Check::where('asset_id', $asset->id)->latest('id')->first()?->finished_at) {
                    return redirect()->route('w.check', $asset);
                }
            }
            $request->session()->put('w.pending', $asset->id);

            return redirect()->route('w.scan')->with('status', __('warehouse.scan.picked_up', ['code' => $asset->code, 'name' => $asset->item->name, 'place' => Moves::label($asset->location)]));
        }
        $place = $found['model'];
        // A counted item scanned before (loose, not in a box): it is kept on this rack place from now on.
        if (($itemId = $request->session()->pull('w.pending_item')) && ($item = Item::find($itemId))) {
            // A rack place, a storage zone, or our own venue (hung in the Factory: in use there).
            if (! $place instanceof Position && ! ($place instanceof Zone && in_array($place->type, ['storage', 'venue'], true))) {
                $request->session()->put('w.pending_item', $item->id);

                return redirect()->route('w.scan')->withErrors(['code' => __('warehouse.errors.counted_to_rack', ['place' => Moves::label($place->code)])]);
            }
            // Next: how many lie here.
            $request->session()->put('w.pending_item', $item->id);
            $request->session()->put('w.pending_place', $place->code);

            return redirect()->route('w.scan');
        }
        $pending = $this->pending($request);
        if (! $pending) {
            $request->session()->put('w.here', $place->code);

            return redirect()->route('w.scan');
        }
        $next = Moves::move($pending, $place, $request->user());
        $request->session()->forget('w.pending');
        $msg = __('warehouse.scan.moved', ['code' => $pending->code, 'place' => Moves::label($place->code)]);
        if ($pending->fresh()->status === Asset::AVAILABLE && $place instanceof Position) {
            $msg = __('warehouse.scan.stored', ['code' => $pending->code, 'place' => $place->code]);
        }

        return match ($next) {
            'clean' => redirect()->route('w.clean', $pending)->with('status', $msg),
            'check' => redirect()->route('w.check', $pending)->with('status', $msg),
            default => redirect()->route('w.scan')->with('status', $msg),
        };
    }

    /** A counted item on a rack place: how many lie there (replaces the count of that place; 0 = none there). */
    public function countedQty(Request $request): RedirectResponse
    {
        $qty = (int) $request->validate(['qty' => ['required', 'integer', 'min:0', 'max:100000']])['qty'];
        $item = Item::find($request->session()->get('w.pending_item'));
        $code = $request->session()->get('w.pending_place');
        if (! $item || ! $code) {
            return redirect()->route('w.scan');
        }
        CountedPlaces::set($item, $code, $qty, $request->user());
        $request->session()->forget(['w.pending_item', 'w.pending_place']);
        $request->session()->put('w.here', $code);
        $left = $item->fresh()->unplacedQty();

        return redirect()->route('w.scan')->with('status', __('warehouse.carriers.counted_kept', ['n' => $qty, 'name' => $item->type ?: $item->name, 'place' => Moves::label($code)])
            .($left > 0 ? ' '.__('warehouse.carriers.counted_left', ['n' => $left]) : ''));
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(['w.pending', 'w.pending_item', 'w.pending_place', 'w.here', 'w.carrier', 'w.carrier_mode']);

        return redirect()->route('w.scan');
    }

    /** Stop filling the dolly or box at the return: next pieces come in loose (or scan another dolly). */
    public function returnCarrierDone(Request $request, Order $order): RedirectResponse
    {
        $request->session()->forget('w.ret_carrier');

        return back();
    }

    /** Add or take out: what scanning a piece does while a case is open. */
    public function carrierMode(Request $request): RedirectResponse
    {
        $request->session()->put('w.carrier_mode', $request->validate(['mode' => ['required', 'in:add,remove']])['mode']);

        return redirect()->route('w.scan');
    }

    /** Take a piece out of the open dolly or box. */
    public function carrierOut(Request $request, Asset $asset): RedirectResponse
    {
        Carriers::unpack($asset, $request->user());

        return redirect()->route('w.scan')->with('status', __('warehouse.carriers.taken_out', ['code' => $asset->code]));
    }

    // ------------------------------------------------------------------ picking

    public function pick(Order $order): View
    {
        abort_unless($order->status === 'approved', 404);

        return view('warehouse.phone.pick', ['order' => $order->load('company'), 'lines' => Moves::pickLines($order), 'picked' => Moves::isPicked($order)]);
    }

    public function pickScan(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->status === 'approved' && ! $order->loaded_at, 409);
        $found = Moves::resolve((string) $request->validate(['code' => ['required', 'string', 'max:200']])['code']);
        if ($case = self::asCase($found)) {
            $n = Carriers::pick($order, $case, $request->user());

            return back()->with('status', trans_choice('warehouse.carriers.picked', $n, ['n' => $n, 'carrier' => $found['model']->code]));
        }
        if (($found['type'] ?? null) === 'item') {
            $line = Moves::countedLine($order, $found['model']);
            if (! $line) {
                throw ValidationException::withMessages(['code' => __('warehouse.errors.not_on_order', ['code' => $found['model']->type ?: $found['model']->name, 'order' => $order->number])]);
            }
            if ($line->picked_qty >= $line->ownAllocated()) {
                throw ValidationException::withMessages(['code' => __('warehouse.errors.picked_already', ['code' => $found['model']->type ?: $found['model']->name])]);
            }
            Moves::count($line, 'picked_qty', 1, $request->user());

            return back()->with('status', __('warehouse.carriers.counted_picked', ['name' => $line->name, 'n' => $line->fresh()->picked_qty, 'of' => $line->ownAllocated()]));
        }
        if (($found['type'] ?? null) !== 'asset') {
            throw ValidationException::withMessages(['code' => __('warehouse.errors.scan_a_piece')]);
        }
        Moves::pick($order, $found['model'], $request->user());

        return back()->with('status', __('warehouse.pick.picked', ['code' => $found['model']->code]));
    }

    public function pickCount(Request $request, Order $order, OrderLine $line): RedirectResponse
    {
        abort_unless($line->order_id === $order->id && ! $line->bySerial() && $order->status === 'approved', 404);
        $d = $request->validate(['delta' => ['required', 'integer', 'between:-1000,1000'], 'field' => ['required', Rule::in(['picked_qty', 'returned_qty'])]]);
        abort_if($d['field'] === 'picked_qty' && $order->loaded_at, 409);
        abort_if($d['field'] === 'returned_qty' && ! $order->loaded_at, 409);
        $changed = Moves::count($line, $d['field'], $d['delta'], $request->user());
        if ($d['field'] === 'returned_qty') {
            Moves::maybeReturned($order->fresh());
        }
        if (! $changed && $d['delta'] !== 0) {
            // Say why nothing moved instead of doing nothing: e.g. the rest comes from a partner.
            $line->loadMissing('subhireLines.request.supplier');
            $partner = $line->subhireLines->first(fn ($s) => $s->request->status === 'accepted')?->request->supplier->name;
            $max = $d['field'] === 'picked_qty' ? $line->ownAllocated() : $line->picked_qty;
            $msg = $d['delta'] < 0 ? __('warehouse.pick.at_zero') : ($partner && $d['field'] === 'picked_qty'
                ? __('warehouse.pick.rest_partner', ['n' => $max, 'partner' => $partner]) : __('warehouse.pick.at_max', ['n' => $max]));

            return back()->with('warning', $msg);
        }

        return back();
    }

    /** Where the picked kit stands on Outbound (lane, spot, pallet place), so the driver finds it. */
    public function spot(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->status === 'approved' && ! $order->loaded_at, 409);
        $spot = trim((string) $request->validate(['outbound_spot' => ['nullable', 'string', 'max:60']])['outbound_spot']);
        $order->update(['outbound_spot' => $spot !== '' ? $spot : null]);

        return back()->with('status', __('warehouse.pick.spot_saved'));
    }

    public function load(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->status === 'approved' && ! $order->loaded_at, 409);
        Moves::load($order, $request->user());

        return redirect()->route('w.home')->with('status', __('warehouse.pick.loaded', ['order' => $order->number]));
    }

    // ------------------------------------------------------------------ returns

    public function returns(Order $order): View
    {
        abort_unless($order->loaded_at, 404);

        [$forOrder, $carrierId] = session('w.ret_carrier', [null, null]);

        return view('warehouse.phone.return', ['order' => $order->load('company'), 'lines' => Moves::pickLines($order),
            'retCarrier' => $forOrder === $order->id ? Asset::with(['item', 'counted'])->withCount('packed')->find($carrierId) : null]);
    }

    public function returnScan(Request $request, Order $order): RedirectResponse
    {
        $found = Moves::resolve((string) $request->validate(['code' => ['required', 'string', 'max:200']])['code']);
        if (($case = self::asCase($found)) && $case->out_order_id === $order->id && $case->status === Asset::OUT) {
            Carriers::returnIn($order, $case, $request->user());
            $request->session()->put('w.ret_carrier', [$order->id, $found['model']->id]);

            return back()->with('status', __('warehouse.carriers.returned', ['carrier' => $found['model']->code]));
        }
        if (($found['type'] ?? null) === 'item') {
            $line = Moves::countedLine($order, $found['model']);
            if (! $line || $line->returned_qty >= $line->picked_qty) {
                throw ValidationException::withMessages(['code' => __('warehouse.errors.not_out_with', ['code' => $found['model']->type ?: $found['model']->name, 'order' => $order->number])]);
            }
            Moves::count($line, 'returned_qty', 1, $request->user());
            [$forOrder, $carrierId] = $request->session()->get('w.ret_carrier', [null, null]);
            if ($forOrder === $order->id && ($into = Asset::find($carrierId))) {
                $row = CaseItem::firstOrNew(['case_id' => $into->id, 'item_id' => $found['model']->id]);
                $row->fill(['qty' => (int) $row->qty + 1])->save();
            }
            Moves::maybeReturned($order->fresh());

            return back()->with('status', __('warehouse.carriers.counted_back', ['name' => $line->name, 'n' => $line->fresh()->returned_qty, 'of' => $line->picked_qty]));
        }
        if (($found['type'] ?? null) !== 'asset') {
            throw ValidationException::withMessages(['code' => __('warehouse.errors.scan_a_piece')]);
        }
        $asset = $found['model'];
        if ($asset->out_order_id !== $order->id || $asset->status !== Asset::OUT) {
            throw ValidationException::withMessages(['code' => __('warehouse.errors.not_out_with', ['code' => $asset->code, 'order' => $order->number])]);
        }
        $inbound = Zone::where('type', 'inbound')->where('active', true)->orderBy('sort')->firstOrFail();
        // The dolly or box scanned last for this return gets the piece.
        [$forOrder, $carrierId] = $request->session()->get('w.ret_carrier', [null, null]);
        $into = $forOrder === $order->id ? Asset::find($carrierId) : null;
        Moves::move($asset, $inbound, $request->user(), $into);

        return back()->with('status', __('warehouse.ret.in', ['code' => $asset->code, 'place' => $inbound->label()]).($into ? ' '.__('warehouse.carriers.in_it', ['carrier' => $into->code]) : ''));
    }

    public function returnClose(Request $request, Order $order): RedirectResponse
    {
        abort_unless($order->loaded_at, 409);
        $n = Moves::closeReturn($order, $request->user());

        return redirect()->route('w.home')->with('status', trans_choice('warehouse.ret.closed', $n, ['n' => $n, 'order' => $order->number]));
    }

    // ------------------------------------------------------------------ cleaning and the check

    public function clean(Asset $asset): View
    {
        $check = Check::openFor($asset->load('item'));

        return view('warehouse.phone.clean', ['asset' => $asset, 'check' => $check]);
    }

    public function cleanSave(Request $request, Asset $asset): RedirectResponse
    {
        $d = $request->validate(['dirt' => ['required', 'integer', 'between:1,3'], 'photos' => ['array', 'max:6'], 'photos.*' => Images::rule()]);
        $check = Check::openFor($asset);
        Checks::addPhotos($check, $request->file('photos', []), 'clean');
        if ($request->boolean('photo_only')) {
            return back()->withInput();
        }
        Checks::clean($asset, (int) $d['dirt'], $request->user());
        $request->session()->put('w.pending', $asset->id);

        return redirect()->route('w.scan')->with('status', __('warehouse.clean.done', ['code' => $asset->code]));
    }

    public function check(Asset $asset): View
    {
        $asset->load('item.kit', 'item.checkProcedure.current.procedure');
        $check = Check::openFor($asset);
        // Tech Check: the item has a procedure from the Check Builder → one step at a time.
        if ($v = \App\Services\Warehouse\TechCheck::version($asset, $check)) {
            $check = $check->fresh();

            return view('warehouse.phone.tech', ['asset' => $asset, 'check' => $check, 'v' => $v, 'kit' => \App\Services\Warehouse\TechCheck::kit($check),
                'onKit' => \App\Services\Warehouse\TechCheck::proceduresDone($check, $v), 'onView' => ! \App\Services\Warehouse\TechCheck::viewDone($check), 'done' => \App\Services\Warehouse\TechCheck::complete($check, $v)]);
        }

        return view('warehouse.phone.check', [
            'asset' => $asset, 'check' => $check, 'tests' => Checks::tests($asset),
            'stockItems' => Item::where('serial', false)->where('active', true)->where('kind', 'item')->orderBy('name')->limit(500)->get(['id', 'number', 'name', 'stock_qty']),
        ]);
    }

    public function checkSave(Request $request, Asset $asset): RedirectResponse
    {
        $d = $request->validate([
            'tests' => ['array'], 'tests.*' => [Rule::in(['ok', 'fail'])],
            'missing' => ['array'], 'missing.*' => ['nullable', 'integer', 'min:0', 'max:999'], 'dirt' => ['nullable', 'integer'], 'broken' => ['nullable', 'in:no,yes'],
            'extra_item' => ['nullable', 'string', 'max:60'], 'extra_qty' => ['nullable', 'integer', 'min:1', 'max:999'],
            'damage_type' => ['array'], 'damage_type.*' => ['nullable', Rule::in(config('warehouse.damage_types'))],
            'damage_note' => ['array'], 'damage_note.*' => ['nullable', 'string', 'max:200'],
            'photos' => ['array', 'max:8'], 'photos.*' => Images::rule(),
        ]);
        $check = Check::openFor($asset);
        Checks::addPhotos($check, $request->file('photos', []), 'check');
        if ($request->boolean('photo_only')) {
            return back()->withInput();
        }
        $missing = array_map('intval', array_filter($d['missing'] ?? []));
        if ($d['extra_item'] ?? null) {
            $extra = Item::where('number', strtoupper(trim(explode(' ', $d['extra_item'])[0])))->first();
            if (! $extra) {
                throw ValidationException::withMessages(['extra_item' => __('warehouse.errors.no_item', ['code' => $d['extra_item']])]);
            }
            $missing[$extra->id] = ($missing[$extra->id] ?? 0) + (int) ($d['extra_qty'] ?? 1);
        }
        $damages = [];
        foreach ($d['damage_type'] ?? [] as $i => $type) {
            if ($type) {
                $damages[] = ['type' => $type, 'note' => $d['damage_note'][$i] ?? null];
            }
        }
        $check = Checks::finish($asset, $d['tests'] ?? [], $missing, $damages, $request->boolean('reset'), $request->user());
        \App\Services\Warehouse\CostNotices::refresh($check->order);
        $request->session()->put('w.pending', $asset->id);

        return redirect()->route('w.scan')->with('status', __($check->result === 'ok' ? 'warehouse.check.ok' : 'warehouse.check.repair', ['code' => $asset->code]));
    }

    /** Tech Check on the phone: scan the fixture, its check opens (the unfinished one first, to work further on it). */
    public function tech(): View
    {
        $open = Check::with(['asset.item', 'order', 'procedureVersion'])->whereNull('finished_at')->latest('updated_at')->limit(40)->get()->filter(fn ($c) => $c->asset);
        $stored = \App\Models\Storage\StorageCheck::with(['piece.item.contract.company', 'procedureVersion'])->whereNull('finished_at')->latest('updated_at')->get();

        return view('warehouse.phone.tech-scan', ['open' => $open, 'stored' => $stored]);
    }

    public function techScan(Request $request): RedirectResponse
    {
        $code = strtoupper(trim((string) $request->validate(['code' => ['required', 'string', 'max:200']])['code']));
        if (preg_match('#/(ST-\d+|[A-Z]{2,4}-\d+)/?$#', $code, $m)) {
            $code = $m[1]; // a label QR with a link
        }
        if ($piece = \App\Models\Storage\StoredPiece::where('code', $code)->first()) {
            return redirect()->route('w.stored', $piece);
        }
        $found = Moves::resolve($code);
        if ($found && $found['type'] === 'asset' && ! $found['model']->isContainer()) {
            return redirect()->route('w.check', $found['model']);
        }

        return redirect()->route('w.tech')->withErrors(['code' => __('checks.run.not_a_fixture', ['code' => mb_strimwidth($code, 0, 40, '…')])]);
    }

    /** Tech Check: answer the step on screen; the next one shows only when this one is answered. */
    public function techStep(Request $request, Asset $asset): RedirectResponse
    {
        $d = $request->validate([
            'answer' => ['nullable', 'string', 'max:10'], 'value' => ['nullable', 'string', 'max:120'], 'note' => ['nullable', 'string', 'max:500'],
            'costs' => ['array'], 'costs.*' => ['integer'], 'missing' => ['array'], 'missing.*' => ['nullable', 'integer', 'min:0', 'max:999'], 'extra_label' => ['nullable', 'string', 'max:120'], 'extra_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'photos' => ['array', 'max:6'], 'photos.*' => Images::rule(),
        ]);
        $check = Check::openFor($asset->load('item'));
        $v = \App\Services\Warehouse\TechCheck::version($asset, $check);
        abort_unless($v, 404);
        $onView = ! \App\Services\Warehouse\TechCheck::viewDone($check);
        $onKit = \App\Services\Warehouse\TechCheck::proceduresDone($check, $v);
        if ($request->boolean('photo_only')) {
            Checks::addPhotos($check, $request->file('photos', []), $onView ? 'view' : ($onKit ? 'kit' : 'step:'.($v->steps[$check->step]['key'] ?? 'x')));

            return back()->withInput();
        }
        if ($onView) {
            \App\Services\Warehouse\TechCheck::answerView($check, $request->only(['dirt', 'broken', 'note', 'extra_label', 'extra_amount']), $request->file('photos', []));
            if ($request->boolean('stop')) {
                return redirect()->route('w.tech')->with('status', __('checks.run.view_saved', ['code' => $check->asset?->code ?? $check->piece?->code]));
            }
        } elseif ($onKit) {
            Checks::addPhotos($check, $request->file('photos', []), 'kit');
            \App\Services\Warehouse\TechCheck::answerKit($check, (array) $request->input('missing', []));
        } else {
            \App\Services\Warehouse\TechCheck::answer($check, $v, $d, $request->file('photos', []));
        }

        return redirect()->route('w.check', $asset);
    }

    public function techBack(Asset $asset): RedirectResponse
    {
        \App\Services\Warehouse\TechCheck::back(Check::openFor($asset));

        return redirect()->route('w.check', $asset);
    }

    public function techFinish(Request $request, Asset $asset): RedirectResponse
    {
        $check = Checks::finishSteps($asset, [], $request->user());
        \App\Services\Warehouse\CostNotices::refresh($check->order);
        $request->session()->put('w.pending', $asset->id);

        return redirect()->route('w.tech')->with('status', __($check->result === 'ok' ? 'warehouse.check.ok' : 'warehouse.check.repair', ['code' => $asset->code]));
    }

    /** A photo of a check, for staff. */
    public function photo(Check $check, int $i)
    {
        $path = $check->photos[$i]['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, max-age=86400']);
    }
}
