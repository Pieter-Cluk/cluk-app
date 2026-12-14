<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Equipment\Asset;
use App\Models\Equipment\Item;
use App\Models\Rental\Order;
use App\Models\Rental\OrderAsset;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse\Move;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Light dollies and storage boxes: fill, move as one, pick with an order, and piece-by-piece at the return. */
class WarehouseCarriersTest extends TestCase
{
    use RefreshDatabase;

    private User $crew;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        $this->crew = User::factory()->create(['role_id' => Role::where('slug', 'warehouse')->value('id'), 'locale' => 'en']);
        (require database_path('migrations/2026_10_23_001600_dollies_and_boxes_as_case_items.php'))->seed();
    }

    protected static function case(string $code): Asset
    {
        return Asset::where('code', $code)->firstOrFail();
    }

    private function scan(string $code)
    {
        return $this->actingAs($this->crew)->post('/w/scan', ['code' => $code]);
    }

    /** Three blinders on a rack; an order for two of them. */
    private function job(): array
    {
        $item = Item::create(['number' => 'LT-BLINDER', 'kind' => 'item', 'name' => 'Sol I Blinder', 'category' => 'Light', 'serial' => true, 'day_price_cents' => 1900]);
        $p = [];
        foreach ([1, 2, 3] as $i) {
            $p[$i] = Asset::create(['item_id' => $item->id, 'code' => 'LT-000'.$i, 'status' => Asset::AVAILABLE, 'location' => 'GA1B1']);
        }
        $company = Company::create(['name' => 'Demo Production BV', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $order = Order::create(['number' => 'R-OC-2026-0200', 'status' => 'approved', 'company_id' => $company->id, 'title' => 'Blinder show', 'language' => 'en',
            'out_from' => now()->addHours(3), 'out_until' => now()->addDays(2), 'use_from' => today(), 'use_until' => today()->addDay(), 'vat_rate_bp' => 2100, 'net_cents' => 1]);
        $line = $order->lines()->create(['kind' => 'item', 'item_id' => $item->id, 'name' => 'Sol I Blinder', 'qty' => 2, 'amount_cents' => 1, 'position' => 0]);
        foreach ([1, 2] as $i) {
            OrderAsset::create(['order_id' => $order->id, 'order_line_id' => $line->id, 'asset_id' => $p[$i]->id]);
        }

        return [$p, $order];
    }

    public function test_the_dollies_and_boxes_are_case_items_with_small_labels(): void
    {
        $dolly = Item::where('number', 'CASLIGHTDOLLY')->firstOrFail();
        $box = Item::where('number', 'CASSTORAGEBOX')->firstOrFail();
        $this->assertSame(['case', 0, false], [$dolly->kind, $dolly->day_price_cents, $dolly->in_search]);
        $this->assertSame(6, $dolly->assets()->count());
        $this->assertSame(22, $box->assets()->count());
        $this->assertTrue(self::case('DOLLY-06')->isContainer());
        // In the Cases tab; more pieces get the next code.
        $admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);
        $this->actingAs($admin)->get(route('equipment.index', ['kind' => 'case']))->assertOk()->assertSee('Light dolly (meat rack)')->assertSee('Storage box');
        $this->actingAs($admin)->post(route('equipment.assets.store', $dolly), ['count' => 2])->assertSessionHasNoErrors();
        $this->assertTrue(Asset::where('code', 'DOLLY-07')->exists() && Asset::where('code', 'DOLLY-08')->exists());
        // Small square labels like any piece.
        $this->actingAs($this->crew)->get('/warehouse/labels?tab=items&q=DOLLY')->assertOk()->assertSee('DOLLY-01');
        $r = $this->actingAs($this->crew)->post('/warehouse/labels/items', ['ids' => [self::case('BOX-12')->id]])->assertOk();
        $r->assertSee('BOX-12')->assertSee('size: 25mm 25mm', false);
    }

    public function test_fill_a_dolly_and_move_it_with_one_scan(): void
    {
        [$p] = $this->job();
        // Piece first, then the dolly: it goes in, and the dolly stays open.
        $this->scan('LT-0001');
        $this->scan('https://app.cluk.live/l/DOLLY-01')->assertSessionHasNoErrors();
        $dolly = self::case('DOLLY-01');
        $this->assertSame($dolly->id, $p[1]->fresh()->case_id);
        // More pieces go straight in.
        $this->scan('LT-0002')->assertSessionHasNoErrors();
        $this->scan('LT-0002')->assertSessionHasErrors('code'); // already in it
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('LT-0001')->assertSee('LT-0002')->assertSee('2 pieces');
        // A place moves the dolly with everything in it.
        $this->scan('GA2B1')->assertSessionHasNoErrors();
        $this->assertSame('GA2B1', $dolly->fresh()->location);
        $this->assertSame(['GA2B1', 'GA2B1', 'GA1B1'], [$p[1]->fresh()->location, $p[2]->fresh()->location, $p[3]->fresh()->location]);
        $this->assertSame(2, Move::where('case_id', $dolly->id)->where('kind', 'move')->count());
        // Scanning the place shows the dolly.
        $this->scan('GA2B1');
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('DOLLY-01')->assertSee('class="ph-home" href="'.route('dashboard').'"', false)->assertSee('Dashboard');
        // Moving one piece on its own takes it out of the dolly.
        $this->scan('LT-0002');
        $this->scan('GA3B1')->assertSessionHasNoErrors();
        $this->assertNull($p[2]->fresh()->case_id);
        // A dolly can be parked anywhere, e.g. in cleaning: its pieces go along and keep their status.
        $this->scan('DOLLY-01');
        $this->scan('CLEAN')->assertSessionHasNoErrors();
        $this->assertSame(['CLEAN', 'CLEAN'], [$dolly->fresh()->location, $p[1]->fresh()->location]);
        $this->assertSame(\App\Models\Equipment\Asset::AVAILABLE, $p[1]->fresh()->status);
        // From there a piece can go back to a rack on its own (it was parked with its dolly).
        $this->scan('LT-0001');
        $this->scan('GA2B1')->assertSessionHasNoErrors();
        $this->assertSame('GA2B1', $p[1]->fresh()->location);
        // And the dolly to the Factory, then back to a rack.
        $this->scan('DOLLY-01');
        $this->scan('FACTORY')->assertSessionHasNoErrors();
        $this->assertSame('FACTORY', $dolly->fresh()->location);
        $this->scan('DOLLY-01');
        $this->scan('FACTORY')->assertSessionHasErrors('code'); // already there
        $this->scan('GA2B2')->assertSessionHasNoErrors();
        $this->assertSame('GA2B2', $dolly->fresh()->location);
    }

    public function test_a_dolly_can_go_to_every_zone(): void
    {
        [$p] = $this->job();
        $this->scan('LT-0001');
        $this->scan('DOLLY-01')->assertSessionHasNoErrors();
        $dolly = self::case('DOLLY-01');
        foreach (\App\Models\Warehouse\Zone::where('active', true)->where('type', '!=', 'storage')->orderBy('sort')->pluck('code') as $code) {
            $this->scan('DOLLY-01');
            $r = $this->scan($code);
            $this->assertSame($code, $dolly->fresh()->location, $code.': '.json_encode(session('errors')?->all()));
        }
    }

    public function test_the_office_places_a_dolly_in_any_zone_and_suggests_them(): void
    {
        [$p] = $this->job();
        $dolly = self::case('DOLLY-01');
        $this->actingAs($this->crew)->get(route('equipment.assets.show', $dolly))->assertOk()->assertSee('<option value="PRE-LIGHT">', false)->assertSee('<option value="FACTORY">', false);
        $this->actingAs($this->crew)->post(route('equipment.assets.place_one', $dolly), ['place' => 'LIGHT-ST'])->assertSessionHasNoErrors();
        $this->assertSame('LIGHT-ST', $dolly->fresh()->location);
        // A loose piece from the office: racks, storage or the Factory only.
        $this->actingAs($this->crew)->post(route('equipment.assets.place_one', $p[3]), ['place' => 'FACTORY'])->assertSessionHasNoErrors();
        $this->actingAs($this->crew)->post(route('equipment.assets.place_one', $p[3]), ['place' => 'CLEAN'])->assertSessionHasErrors('place');
        $this->actingAs($this->crew)->get(route('equipment.assets.show', $p[3]))->assertDontSee('<option value="PRE-LIGHT">', false)->assertSee('<option value="FACTORY">', false);
    }

    public function test_a_piece_in_stock_can_hang_in_the_factory_and_come_back(): void
    {
        [$p] = $this->job();
        $this->scan('LT-0003');
        $this->scan('FACTORY')->assertSessionHasNoErrors();
        $this->assertSame('FACTORY', $p[3]->fresh()->location);
        $this->scan('LT-0003');
        $this->scan('GA1B1')->assertSessionHasNoErrors();
        $this->assertSame('GA1B1', $p[3]->fresh()->location);
        $this->assertSame('Cluk Factory (hung in the venue)', \App\Services\Warehouse\Moves::label('FACTORY'));
    }

    public function test_pick_a_dolly_load_it_and_return_piece_by_piece(): void
    {
        [$p, $order] = $this->job();
        $dolly = self::case('DOLLY-02');
        // A dolly holding a piece that is not on the order cannot be picked.
        foreach (['LT-0001', 'LT-0002', 'LT-0003'] as $c) {
            $this->scan('DOLLY-02');
            $this->scan($c);
        }
        $this->actingAs($this->crew)->post('/w/scan/cancel');
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => 'DOLLY-02'])->assertSessionHasErrors('code');
        $this->scan('DOLLY-02');
        $this->actingAs($this->crew)->post('/w/carrier/out/'.$p[3]->id)->assertRedirect('/w/scan');
        $this->actingAs($this->crew)->post('/w/scan/cancel');
        // Now one scan picks both, and the dolly goes with the order.
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => 'DOLLY-02'])->assertSessionHasNoErrors();
        $this->assertSame(['DISPATCH', 'DISPATCH'], [$p[1]->fresh()->location, $p[2]->fresh()->location]);
        $this->assertSame($order->id, $dolly->fresh()->out_order_id);
        $this->actingAs($this->crew)->get('/w/pick/'.$order->id)->assertSee('Light dolly (meat rack) DOLLY-02');
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/load')->assertRedirect('/w');
        $this->assertSame('OUT', $dolly->fresh()->location);
        $this->actingAs(User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']))->get(route('orders.doc', [$order, 'dn']))->assertOk()->assertSee('DOLLY-02');

        // Return: the dolly comes back empty; only scanned pieces count, and they go in the dolly scanned before.
        $this->actingAs($this->crew)->post('/w/return/'.$order->id.'/scan', ['code' => 'DOLLY-02'])->assertSessionHasNoErrors();
        $this->assertSame(['INBOUND', null], [$dolly->fresh()->location, $dolly->fresh()->out_order_id]);
        $this->assertSame(0, $dolly->packed()->count());
        $this->assertSame(Asset::OUT, $p[1]->fresh()->status);
        $box = self::case('BOX-05');
        $box->update(['out_order_id' => $order->id, 'location' => 'OUT', 'status' => Asset::OUT]);
        $this->actingAs($this->crew)->post('/w/return/'.$order->id.'/scan', ['code' => 'LT-0001'])->assertSessionHasNoErrors();
        $this->actingAs($this->crew)->post('/w/return/'.$order->id.'/scan', ['code' => 'BOX-05']);
        $this->actingAs($this->crew)->post('/w/return/'.$order->id.'/scan', ['code' => 'LT-0002'])->assertSessionHasNoErrors();
        $this->assertSame($dolly->id, $p[1]->fresh()->case_id);
        $this->assertSame($box->id, $p[2]->fresh()->case_id); // pieces may change dolly
        $this->assertSame([Asset::CHECK, 'INBOUND'], [$p[2]->fresh()->status, $p[2]->fresh()->location]);
        $this->assertNotNull($order->fresh()->returned_at);
        // Moving a piece on to cleaning takes it out of its box.
        $this->scan('LT-0002');
        $this->scan('CLEAN');
        $this->assertNull($p[2]->fresh()->case_id);
    }

    public function test_a_piece_checked_while_parked_in_its_dolly_is_ready_to_pick(): void
    {
        [$p, $order] = $this->job();
        $dolly = self::case('DOLLY-01');
        // Came back and went in the dolly unchecked; the dolly was parked on Outbound.
        $p[1]->update(['status' => Asset::CHECK, 'location' => 'DISPATCH', 'case_id' => $dolly->id]);
        $p[2]->update(['status' => Asset::CHECK, 'location' => 'LIGHT-ST', 'case_id' => null]);
        \App\Models\Warehouse\Check::create(['asset_id' => $p[1]->id, 'cleaned_at' => now(), 'dirt' => 1, 'started_at' => now()]);
        \App\Models\Warehouse\Check::create(['asset_id' => $p[2]->id, 'cleaned_at' => now(), 'dirt' => 1, 'started_at' => now()]);

        \App\Services\Warehouse\Checks::finish($p[1]->fresh(), array_fill_keys(\App\Services\Warehouse\Checks::tests($p[1]), 'ok'), [], [], true, $this->crew);
        $this->assertSame(Asset::AVAILABLE, $p[1]->fresh()->status); // parked: ready now
        \App\Services\Warehouse\Checks::finish($p[2]->fresh(), array_fill_keys(\App\Services\Warehouse\Checks::tests($p[2]), 'ok'), [], [], true, $this->crew);
        $this->assertSame(Asset::CHECK, $p[2]->fresh()->status); // on the bench: released when it goes to a rack
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => 'LT-0001'])->assertSessionHasNoErrors();
    }

    public function test_only_stored_pieces_go_in_a_dolly(): void
    {
        [$p] = $this->job();
        $p[1]->update(['status' => Asset::CHECK, 'location' => 'INBOUND']);
        $this->scan('BOX-01');
        $this->scan('LT-0001')->assertSessionHasErrors('code');
        $this->assertNull($p[1]->fresh()->case_id);
    }

    public function test_labels_for_pieces_still_to_find_count_only_once_scanned(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);
        $cable = Item::create(['number' => 'POWCABTRUECONCEE', 'kind' => 'item', 'name' => 'Power cable Truecon – CEE 3-pole 1.5 m', 'serial' => true]);
        $this->actingAs($admin)->get(route('equipment.show', $cable))->assertOk()->assertSee('Labels for pieces still to find');
        $this->actingAs($admin)->post(route('equipment.assets.reserve', $cable), ['labels' => 5])->assertSessionHas('print');
        $this->assertSame(5, $cable->assets()->where('status', Asset::LABEL)->count());
        $this->assertSame(0, $cable->fresh()->totalQty());
        $this->assertSame(0, $cable->fresh()->availableQty());

        // Found one: scan its label, it is in stock and waits for its place.
        $code = $cable->assets()->orderBy('code')->value('code');
        $this->scan($code)->assertSessionHasNoErrors();
        $this->assertSame(1, $cable->fresh()->totalQty());
        $this->scan('GA1B1')->assertSessionHasNoErrors();
        $this->assertSame([Asset::AVAILABLE, 'GA1B1'], [self::case($code)->status, self::case($code)->location]);
        // Scanning it again does not add another one.
        $this->scan($code);
        $this->actingAs($this->crew)->post('/w/scan/cancel');
        $this->assertSame(1, $cable->fresh()->totalQty());

        // Found straight into an open box.
        $second = $cable->assets()->where('status', Asset::LABEL)->orderBy('code')->value('code');
        $this->scan('BOX-03');
        $this->scan($second)->assertSessionHasNoErrors();
        $this->assertSame(self::case('BOX-03')->id, self::case($second)->case_id);
        $this->assertSame(2, $cable->fresh()->totalQty());
    }

    public function test_add_and_take_out_buttons(): void
    {
        [$p] = $this->job();
        $this->scan('BOX-07');
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('Add pieces')->assertSee('Take out pieces')->assertSee('Scan the pieces that go in');
        $this->scan('LT-0001');
        $this->scan('LT-0002');
        $this->assertSame(2, self::case('BOX-07')->packed()->count());
        // Switch to taking out: a scan removes the piece; one that is not in the box is refused.
        $this->actingAs($this->crew)->post('/w/carrier/mode', ['mode' => 'remove'])->assertRedirect('/w/scan');
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('Scan the pieces you take out');
        $this->scan('LT-0001')->assertSessionHasNoErrors();
        $this->assertNull($p[1]->fresh()->case_id);
        $this->scan('LT-0003')->assertSessionHasErrors('code');
        $this->assertSame(1, self::case('BOX-07')->packed()->count());
        // A place still moves the whole box.
        $this->scan('GA2B1')->assertSessionHasNoErrors();
        $this->assertSame('GA2B1', $p[2]->fresh()->location);
    }

    public function test_scan_a_dolly_in_order_allocation_books_its_contents_and_kit_goes_along(): void
    {
        [$p, $order] = $this->job();
        $order->assets()->delete();
        $order->update(['status' => 'allocation']);
        $blinder = $p[1]->item;
        $barndoor = Item::create(['number' => 'LIGACCELASOLIBARNDOOR', 'kind' => 'item', 'name' => 'Elation Sol I Barndoor', 'type' => 'Sol I Barndoor', 'serial' => false, 'stock_qty' => 10, 'catalog_price_cents' => 10450]);
        $blinder->children()->attach($barndoor->id, ['qty' => 1, 'role' => 'kit']);
        $am = User::factory()->create(['role_id' => Role::where('slug', 'asset-manager')->value('id'), 'locale' => 'en']);
        $dolly = self::case('DOLLY-05');
        foreach ([1, 2] as $i) {
            $p[$i]->update(['case_id' => $dolly->id, 'location' => $dolly->location]);
        }
        \App\Models\Equipment\CaseItem::create(['case_id' => $dolly->id, 'item_id' => $barndoor->id, 'qty' => 2]);

        $this->actingAs($am)->get('/order-allocation/'.$order->id)->assertOk()->assertSee('Scan a dolly or box');
        $this->actingAs($am)->post('/order-allocation/'.$order->id.'/case', ['code' => 'LT-0003'])->assertSessionHasErrors('code');
        $this->actingAs($am)->post('/order-allocation/'.$order->id.'/case', ['code' => 'DOLLY-05'])->assertSessionHasNoErrors()->assertSessionHas('status', '2 pieces from DOLLY-05 booked.');
        $this->assertEqualsCanonicalizing([$p[1]->id, $p[2]->id], $order->assets()->pluck('asset_id')->all());
        $this->assertSame(0, $order->lines()->where('item_id', $barndoor->id)->count()); // no charge: not on the order

        // Scanned in a line's code field it works too; a full order refuses more.
        $order->assets()->delete();
        $line = $order->lines()->first();
        $this->actingAs($am)->post('/order-allocation/'.$order->id.'/lines/'.$line->id.'/allocate', ['code' => 'DOLLY-05'])->assertSessionHasNoErrors();
        $this->assertSame(2, $order->assets()->count());
        $p[3]->update(['case_id' => $dolly->id]);
        $order->assets()->delete();
        $this->actingAs($am)->post('/order-allocation/'.$order->id.'/case', ['code' => 'DOLLY-05'])->assertSessionHasErrors('code'); // 3 blinders, 2 needed
        $this->assertSame(0, $order->assets()->count());
        $p[3]->update(['case_id' => null]);

        // Picking the dolly: the barndoors go along with the blinders.
        $this->actingAs($am)->post('/order-allocation/'.$order->id.'/case', ['code' => 'DOLLY-05']);
        $order->update(['status' => 'approved']);
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => 'DOLLY-05'])->assertSessionHasNoErrors();
        $this->assertSame('DISPATCH', $p[1]->fresh()->location);
        // More accessories than the blinders come with: refused.
        \App\Models\Equipment\CaseItem::where('case_id', $dolly->id)->update(['qty' => 3]);
        $this->assertSame(['LIGACCELASOLIBARNDOOR' => 2], collect(\App\Services\Warehouse\Carriers::kitAllowance($order))->mapWithKeys(fn ($n, $id) => [Item::find($id)->number => $n])->all());
    }

    public function test_pieces_back_from_a_job_are_free_again_before_its_end_date(): void
    {
        [$p, $order] = $this->job();
        foreach ([1, 2] as $i) {
            $p[$i]->update(['status' => Asset::OUT, 'location' => 'OUT', 'out_order_id' => $order->id]);
        }
        $order->update(['loaded_at' => now()]);
        $next = Order::create(['number' => 'R-OC-2026-0201', 'status' => 'allocation', 'company_id' => $order->company_id, 'title' => 'Next show', 'language' => 'en',
            'out_from' => now()->addDay(), 'out_until' => now()->addDays(3), 'use_from' => today()->addDay(), 'use_until' => today()->addDays(2), 'vat_rate_bp' => 2100, 'net_cents' => 1]);
        $free = fn () => \App\Services\Rental\Orders::availability($next)->freeAssets($p[1]->item)->pluck('code')->all();
        $this->assertSame(['LT-0003'], $free());

        // One blinder is back (early): it is free for the next job; the other is still out.
        $p[1]->update(['status' => Asset::AVAILABLE, 'location' => 'INBOUND', 'out_order_id' => null]);
        $this->assertSame(['LT-0001', 'LT-0003'], $free());
        $this->assertSame(2, \App\Services\Rental\Orders::availability($next)->free($p[1]->item));

        // The return is closed: nothing of the first job is held any more.
        $p[2]->update(['status' => Asset::AVAILABLE, 'location' => 'INBOUND', 'out_order_id' => null]);
        $order->update(['returned_at' => now()]);
        $this->assertSame(['LT-0001', 'LT-0002', 'LT-0003'], $free());
    }

    public function test_the_wall_shows_what_is_physically_out_against_the_real_stock(): void
    {
        [$p, $order] = $this->job();
        $p[1]->item->update(['category' => 'Light']);
        Item::create(['number' => 'LT-CLAMP', 'kind' => 'item', 'name' => 'Clamp', 'category' => 'Rigging', 'serial' => false, 'stock_qty' => 200]);
        Item::create(['number' => 'LT-NOSTOCK', 'kind' => 'item', 'name' => 'Not in stock', 'category' => 'Light', 'serial' => false, 'stock_qty' => 0]);
        // Booked for now but still on the rack: nothing is out yet.
        $order->update(['out_from' => now()->subHour()]);
        $this->assertSame([], \App\Services\WallData::fleetOut()->all());

        // Loaded: 2 of the 3 blinders we own are out (the dollies and the empty item do not count).
        foreach ([1, 2] as $i) {
            $p[$i]->update(['status' => Asset::OUT, 'location' => 'OUT', 'out_order_id' => $order->id]);
        }
        self::case('DOLLY-01')->update(['status' => Asset::OUT, 'out_order_id' => $order->id]);
        $order->update(['loaded_at' => now()]);
        $this->assertSame(['Light' => 67], \App\Services\WallData::fleetOut()->all());

        // One comes back early: the wall goes down at once.
        $p[1]->update(['status' => Asset::AVAILABLE, 'location' => 'INBOUND', 'out_order_id' => null]);
        $this->assertSame(['Light' => 33], \App\Services\WallData::fleetOut()->all());
    }

    public function test_equipment_in_the_factory_is_in_use(): void
    {
        [$p, $order] = $this->job();
        $order->assets()->delete();
        $order->update(['status' => 'allocation']);
        $item = $p[1]->item;
        $item->update(['category' => 'Light']);
        $avail = fn () => \App\Services\Rental\Orders::availability($order->fresh());
        $this->assertSame(3, $avail()->free($item));

        // One blinder hung in the Factory: not free for a job, shown as in use, counted as out on the wall.
        $p[1]->update(['location' => 'FACTORY']);
        $this->assertSame(2, $avail()->free($item));
        $this->assertNotContains($p[1]->code, $avail()->freeAssets($item)->pluck('code')->all());
        $this->assertSame('venue', $p[1]->fresh()->statusKey());
        $this->assertSame(['Light' => 33], \App\Services\WallData::fleetOut()->all());
        $this->actingAs($this->crew)->post('/order-allocation/'.$order->id.'/lines/'.$order->lines()->first()->id.'/allocate', ['code' => $p[1]->code])->assertSessionHasErrors();

        // Counted pieces in a box standing in the Factory.
        $clamp = Item::create(['number' => 'RIG-CLAMP', 'kind' => 'item', 'name' => 'Clamp', 'category' => 'Rigging', 'serial' => false, 'stock_qty' => 10]);
        $box = self::case('BOX-07');
        \App\Models\Equipment\CaseItem::create(['case_id' => $box->id, 'item_id' => $clamp->id, 'qty' => 4]);
        $this->assertSame(10, $avail()->free($clamp));
        $box->update(['location' => 'FACTORY']);
        $this->assertSame(6, $avail()->free($clamp));
        $this->assertSame(40, \App\Services\WallData::fleetOut()->get('Rigging'));
    }

    public function test_the_planning_wall_remembers_equipment_that_stood_in_the_factory(): void
    {
        [$p, $order] = $this->job();
        $order->update(['status' => 'cancelled']); // only the Factory counts here
        $p[1]->item->update(['category' => 'Light']);
        $start = today()->subDays(3);
        $row = fn () => collect(\App\Services\WallData::heat($start, 5))->firstWhere('label', 'Light')['cells'];
        $this->assertSame([0, 0, 0, 0, 0], $row());

        // Hung in the Factory 2 days ago, taken down yesterday; another one still hangs there since yesterday.
        \Illuminate\Support\Carbon::setTestNow(now()->subDays(2));
        $p[1]->update(['location' => 'FACTORY']);
        Move::create(['asset_id' => $p[1]->id, 'item_id' => $p[1]->item_id, 'from_code' => 'GA2B3', 'to_code' => 'FACTORY', 'kind' => 'move']);
        \Illuminate\Support\Carbon::setTestNow(now()->addDay());
        $p[1]->update(['location' => 'GA2B3']);
        Move::create(['asset_id' => $p[1]->id, 'item_id' => $p[1]->item_id, 'from_code' => 'FACTORY', 'to_code' => 'GA2B3', 'kind' => 'move']);
        $p[2]->update(['location' => 'FACTORY']);
        Move::create(['asset_id' => $p[2]->id, 'item_id' => $p[2]->item_id, 'from_code' => 'GA2B3', 'to_code' => 'FACTORY', 'kind' => 'move']);
        \Illuminate\Support\Carbon::setTestNow();

        // 3 blinders owned: 2 days ago 1 (33%), yesterday 2 (67%), today and tomorrow 1 still hangs (33%).
        $this->assertSame([0, 33, 67, 33, 33], $row());
    }

    public function test_a_loose_counted_item_is_scanned_onto_a_shelf_with_a_count(): void
    {
        $steel = Item::create(['number' => 'RIGSOFT1M', 'kind' => 'item', 'name' => 'Softsteel 1m', 'type' => 'Softsteel 2T 1m', 'serial' => false, 'stock_qty' => 20, 'position_code' => 'GA2B3']);
        \App\Models\Equipment\ItemPlace::create(['item_id' => $steel->id, 'position_code' => 'GA2B3', 'qty' => 20]);
        foreach (['GA1B1', 'GA2C1', 'GA2B3'] as $c) {
            \App\Models\Warehouse\Position::firstOrCreate(['code' => $c], ['floor' => 'G', 'row' => 'A', 'rack' => substr($c, 2, 1), 'layer' => substr($c, 3, 1), 'spot' => '1', 'kind' => 'rack', 'use' => 'store', 'active' => true]);
        }
        // All 20 were on GA2B3; actually only 10 lie there, 10 on GA2C1.
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'RIGSOFT1M'])->assertSessionHasNoErrors();
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('RIGSOFT1M')->assertSee('Scan the rack place where they lie.');
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'INBOUND'])->assertSessionHasErrors('code'); // not a rack place
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'GA2B3']);
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('How many lie on GA2B3?')->assertSee('value="20"', false);
        $this->actingAs($this->crew)->post('/w/scan/counted', ['qty' => 10])->assertSessionHas('status', '10 × Softsteel 2T 1m now on GA2B3. 10 still not placed.');
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'RIGSOFT1M']);
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'GA2C1']);
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('value="10"', false); // proposes what is not placed yet
        $this->actingAs($this->crew)->post('/w/scan/counted', ['qty' => 11])->assertSessionHasErrors('qty');
        $this->actingAs($this->crew)->post('/w/scan/counted', ['qty' => 10])->assertSessionHasNoErrors();
        $steel->refresh();
        $this->assertSame('GA2B3 (10) · GA2C1 (10)', $steel->placesLabel());
        $this->assertSame(20, $steel->stock_qty);
        // The shelf shows what lies there.
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'GA2C1']);
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('10 ×')->assertSee('Softsteel 2T 1m');
    }

    /** Counted items hung loose in the Factory: scanned there with a count, in use (not free, on the wall, remembered). */
    public function test_loose_counted_items_can_hang_in_the_factory(): void
    {
        $steel = Item::create(['number' => 'RIGSOFT1M', 'kind' => 'item', 'name' => 'Softsteel 1m', 'type' => 'Softsteel 2T 1m', 'category' => 'Rigging', 'serial' => false, 'stock_qty' => 20, 'position_code' => 'GA2C1']);
        \App\Models\Equipment\ItemPlace::create(['item_id' => $steel->id, 'position_code' => 'GA2C1', 'qty' => 10]);
        \App\Models\Warehouse\Position::firstOrCreate(['code' => 'GA2C1'], ['floor' => 'G', 'row' => 'A', 'rack' => '2', 'layer' => 'C', 'spot' => '1', 'kind' => 'rack', 'use' => 'store', 'active' => true]);
        $free = fn () => (new \App\Services\Rental\Availability(today(), today()->addDay()))->free($steel);
        $this->assertSame(20, $free());

        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'RIGSOFT1M'])->assertSessionHasNoErrors();
        $this->actingAs($this->crew)->post('/w/scan', ['code' => 'FACTORY'])->assertSessionHasNoErrors();
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('How many lie on Cluk Factory')->assertSee('value="10"', false);
        $this->actingAs($this->crew)->post('/w/scan/counted', ['qty' => 10])->assertSessionHas('status', '10 × Softsteel 2T 1m now on Cluk Factory (hung in the venue).');
        $steel->refresh();
        $this->assertSame('FACTORY (10) · GA2C1 (10)', $steel->placesLabel());
        $this->assertSame('GA2C1', $steel->position_code); // picked from the shelf, not from the venue
        $this->assertSame(0, $steel->unplacedQty());

        // In use: not free for a job, counted as out on the wall, and on the planning wall today.
        $this->assertSame(10, $free());
        $this->assertSame(50, \App\Services\WallData::fleetOut()->get('Rigging'));
        $this->assertSame(10, \App\Services\WallData::venueUse(today(), 1)['Rigging'][0]);

        // Taken down tomorrow: free again; the planning wall still shows today and tomorrow, and nothing after.
        \Illuminate\Support\Carbon::setTestNow(now()->addDay());
        \App\Services\Warehouse\CountedPlaces::set($steel, 'FACTORY', 0, $this->crew);
        $this->assertSame(20, (new \App\Services\Rental\Availability(today(), today()->addDay()))->free($steel->fresh()));
        $this->assertSame([10, 10, 0], array_replace([0, 0, 0], \App\Services\WallData::venueUse(today()->subDay(), 3)['Rigging'] ?? []));
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_counted_items_in_a_box_on_the_pick_list_and_back(): void
    {
        [$p, $order] = $this->job();
        $barndoor = Item::create(['number' => 'LIGACCELASOLIBARNDOOR', 'kind' => 'item', 'name' => 'Elation Sol I Barndoor', 'type' => 'Sol I Barndoor', 'serial' => false, 'stock_qty' => 3]);
        $label = 'HTTPS://APP.CLUK.LIVE/I/LIGACCELASOLIBARNDOOR'; // labels write the link in capitals
        $this->actingAs($this->crew)->get('/I/LIGACCELASOLIBARNDOOR')->assertRedirect(route('equipment.show', $barndoor));
        // Without an open box: it is recognised and explained.
        $this->scan($label)->assertSessionHasNoErrors()->assertSessionHas('status');
        // Into a box: +1 per scan, never more than in stock.
        $this->scan('BOX-01');
        foreach ([1, 2, 3] as $i) {
            $this->scan($label)->assertSessionHasNoErrors();
        }
        $this->scan($label)->assertSessionHasErrors('code');
        $this->actingAs($this->crew)->get('/w/scan')->assertSee('3 ×')->assertSee('Sol I Barndoor');
        $this->actingAs($this->crew)->post('/w/carrier/mode', ['mode' => 'remove']);
        $this->scan($label)->assertSessionHasNoErrors();
        $this->assertSame(2, self::case('BOX-01')->counted()->value('qty'));
        $this->actingAs($this->crew)->post('/w/scan/cancel');

        // The order also has 2 barndoors: picking the box picks them.
        $line = $order->lines()->create(['kind' => 'item', 'item_id' => $barndoor->id, 'name' => 'Sol I Barndoor', 'qty' => 2, 'own_qty' => 2, 'amount_cents' => 1, 'position' => 1]);
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => 'BOX-01'])->assertSessionHasNoErrors();
        $this->assertSame(2, $line->fresh()->picked_qty);
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => $label])->assertSessionHasErrors('code'); // all picked

        // Scanning the label on the pick list of another job counts +1; at the return, +1 back.
        foreach (['LT-0001', 'LT-0002'] as $c) {
            $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/scan', ['code' => $c]);
        }
        $this->actingAs($this->crew)->post('/w/pick/'.$order->id.'/load')->assertRedirect('/w');
        $this->actingAs($this->crew)->post('/w/return/'.$order->id.'/scan', ['code' => 'BOX-01'])->assertSessionHasNoErrors();
        $this->assertSame(0, self::case('BOX-01')->counted()->count());
        $this->actingAs($this->crew)->post('/w/return/'.$order->id.'/scan', ['code' => $label])->assertSessionHasNoErrors();
        $this->assertSame(1, $line->fresh()->returned_qty);
        $this->assertSame(1, self::case('BOX-01')->counted()->value('qty'));
    }

    public function test_prep_from_the_office_without_scanning(): void
    {
        [$p] = $this->job();
        $admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);
        $item = $p[1]->item;
        $this->actingAs($admin)->get(route('equipment.show', $item))->assertOk()->assertSee('Put it there')->assertSee('<option value="BOX-02">', false)->assertSee('<option value="GA1B1">', false);
        // Tick two pieces and put them in a box; then put the box on a rack: they follow.
        $this->actingAs($admin)->post(route('equipment.assets.place', $item), ['assets' => [$p[1]->id, $p[2]->id], 'place' => 'BOX-02'])->assertSessionHasNoErrors();
        $this->assertSame([self::case('BOX-02')->id, self::case('BOX-02')->id], [$p[1]->fresh()->case_id, $p[2]->fresh()->case_id]);
        // The box card suggests rack places, not other boxes.
        $card = $this->actingAs($admin)->get(route('equipment.assets.show', self::case('BOX-02')))->assertOk();
        $card->assertSee('<option value="GA3B2">', false)->assertDontSee('<option value="BOX-03">', false);
        $this->actingAs($admin)->post(route('equipment.assets.place_one', self::case('BOX-02')), ['place' => 'GA3B2'])->assertSessionHasNoErrors();
        $this->assertSame(['GA3B2', 'GA3B2'], [$p[1]->fresh()->location, $p[2]->fresh()->location]);
        // A piece straight onto a rack place (out of its box); not to cleaning.
        $this->actingAs($admin)->post(route('equipment.assets.place_one', $p[2]), ['place' => 'GA1B2'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('equipment.assets.place_one', $p[3]), ['place' => 'PRE-LIGHT'])->assertSessionHasErrors('place');
        $this->assertSame(['GA1B2', null], [$p[2]->fresh()->location, $p[2]->fresh()->case_id]);
        $this->actingAs($admin)->post(route('equipment.assets.place', $item), ['assets' => [$p[3]->id], 'place' => 'CLEAN'])->assertSessionHasErrors('place');
        $this->actingAs($admin)->post(route('equipment.assets.place', $item), ['assets' => [$p[3]->id], 'place' => 'LT-0002'])->assertSessionHasErrors('place');

        // Counted: put 12 in a box from the office, never more than in stock.
        $barndoor = Item::create(['number' => 'LIGACCELASOLIBARNDOOR', 'kind' => 'item', 'name' => 'Elation Sol I Barndoor', 'type' => 'Sol I Barndoor', 'serial' => false, 'stock_qty' => 20]);
        $this->actingAs($admin)->get(route('equipment.show', $barndoor))->assertOk()->assertSee('In boxes and cases');
        $this->actingAs($admin)->post(route('equipment.counted.place', $barndoor), ['qty' => 12, 'place' => 'BOX-04'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('equipment.counted.place', $barndoor), ['qty' => 9, 'place' => 'BOX-05'])->assertSessionHasErrors('place');
        $this->actingAs($admin)->post(route('equipment.counted.place', $barndoor), ['qty' => -2, 'place' => 'BOX-04'])->assertSessionHasNoErrors();
        // Counted: how many lie on which rack place (any case of typing); never more than in stock; 0 takes a place away.
        $this->actingAs($admin)->get(route('equipment.show', $barndoor))->assertSee('Rack places and counts')->assertSee('id="rack-codes"', false)->assertSee('Not placed yet: 10 of 20');
        $this->actingAs($admin)->post(route('equipment.counted.kept', $barndoor), ['position' => 'ga3b2', 'qty' => 6])->assertSessionHasNoErrors();
        $this->assertSame('GA3B2', $barndoor->fresh()->position_code);
        $this->actingAs($admin)->post(route('equipment.counted.kept', $barndoor), ['position' => 'NOPE-9', 'qty' => 1])->assertSessionHasErrors('position');
        $this->actingAs($admin)->post(route('equipment.counted.kept', $barndoor), ['position' => 'GA2B3', 'qty' => 5])->assertSessionHasErrors('position'); // only 4 left
        $this->actingAs($admin)->post(route('equipment.counted.kept', $barndoor), ['position' => 'GA2B3', 'qty' => 4])->assertSessionHasNoErrors();
        $this->assertSame('GA3B2 (6) · GA2B3 (4)', $barndoor->fresh()->placesLabel());
        $this->assertSame(0, $barndoor->fresh()->unplacedQty());
        $this->assertSame(2, AuditLog::where('action', 'equipment.place_count')->count());
        $this->actingAs($admin)->post(route('equipment.counted.kept', $barndoor), ['position' => 'GA3B2', 'qty' => 0])->assertSessionHasNoErrors();
        $this->assertSame('GA2B3', $barndoor->fresh()->position_code);
        $this->actingAs($admin)->post(route('equipment.counted.kept', $item), ['position' => 'GA3B2', 'qty' => 1])->assertNotFound(); // serial items: per piece
        $this->assertSame(10, self::case('BOX-04')->counted()->value('qty'));
        $this->actingAs($admin)->get(route('equipment.show', $barndoor))->assertSee('10 × in BOX-04');
    }
}
