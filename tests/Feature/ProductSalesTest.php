<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\ProductSales\SalesItem;
use App\Models\ProductSales\SalesQuote;
use App\Models\Purchasing\PurchaseOrder;
use App\Models\Purchasing\PurchaseRequest;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Confirmation;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductSalesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
        Storage::fake('local');
    }

    private function as(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id'), 'locale' => 'en']);
    }

    private function supplier(string $name, string $email): Company
    {
        return Company::create(['name' => $name, 'is_customer' => false, 'is_supplier' => true, 'vat_regime' => 'auto', 'language' => 'en', 'email' => $email]);
    }

    /** Shure SM58 (list 119, 6 in stock) with two suppliers: 35% and 32% discount. */
    private function catalogue(User $admin): array
    {
        $a = $this->supplier('Demo Audio Distribution BV', 'orders@dad.example');
        $b = $this->supplier('Demo Pro Supply GmbH', 'sales@dps.example');
        $this->actingAs($admin)->post('/sales-products', ['brand' => 'Shure', 'type' => 'SM58-LCE', 'description' => 'Dynamic vocal microphone', 'category' => 'Audio', 'unit' => 'piece', 'list_price' => '119', 'stock_qty' => 6])->assertRedirect();
        $item = SalesItem::firstOrFail();
        $this->assertSame('S-100001', $item->number);
        $this->actingAs($admin)->post('/sales-products/'.$item->id.'/suppliers', ['company_id' => $a->id, 'discount' => '35', 'lead_days' => 3, 'preferred' => '1']);
        $this->actingAs($admin)->post('/sales-products/'.$item->id.'/suppliers', ['company_id' => $b->id, 'discount' => '32', 'lead_days' => 5]);

        return [$item->fresh('suppliers'), $a, $b];
    }

    public function test_items_suppliers_documents_and_rights(): void
    {
        $admin = $this->as('admin');
        [$item, $a] = $this->catalogue($admin);
        $this->assertSame(7735, $item->costCents()); // 119 − 35%
        $this->actingAs($this->as('sales'))->post('/sales-products', ['type' => 'X', 'unit' => 'piece', 'list_price' => 1])->assertForbidden();

        $this->actingAs($admin)->post('/sales-products/'.$item->id.'/documents', ['kind' => 'manual', 'files' => [UploadedFile::fake()->create('SM58 user guide.pdf', 200, 'application/pdf')]])->assertRedirect();
        $doc = $item->documents()->firstOrFail();
        $this->actingAs($admin)->get('/sales-products/'.$item->id.'/documents/'.$doc->id)->assertOk();

        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'nl']);
        $jo = Contact::create(['first_name' => 'Jo', 'last_name' => 'Peeters', 'email' => 'jo@theatre.example', 'language' => 'nl']);
        $customer->contacts()->attach($jo->id);
        $this->actingAs($this->as('sales'))->post('/sales-products/'.$item->id.'/send', ['docs' => [$doc->id], 'contact_id' => $jo->id])->assertSessionHasNoErrors()->assertRedirect();
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n, $c, $to) => $to->routes['mail'] === 'jo@theatre.example' && count($n->attachFiles) === 1);
    }

    public function test_from_quote_with_low_margin_to_purchase_order_and_delivery(): void
    {
        $admin = $this->as('admin');
        [$item, $a, $b] = $this->catalogue($admin);
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $elke = $this->as('sales');

        $this->actingAs($elke)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Wireless & stage kit'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $item->id, 'qty' => 10]);
        $line = $q->lines()->firstOrFail();
        // 40% discount: 71.40 a piece against a purchase price of 77.35 → under 10% margin.
        $this->actingAs($elke)->put('/sales/sales-quotes/'.$q->id, ['title' => $q->title, 'language' => 'en', 'delivery_mode' => 'together', 'lines' => [$line->id => ['qty' => 10, 'discount' => 40]]]);
        $q->refresh()->load('lines');
        $this->assertTrue($q->needsApproval());
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example'])->assertSessionHasErrors('lines');
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/approve')->assertForbidden();
        $this->actingAs($this->as('manager'))->post('/sales/sales-quotes/'.$q->id.'/approve', ['note' => 'Big season customer']);
        $this->assertFalse($q->fresh('lines')->needsApproval());
        // A change after the approval needs a new approval.
        $this->actingAs($elke)->put('/sales/sales-quotes/'.$q->id, ['title' => $q->title, 'language' => 'en', 'delivery_mode' => 'together', 'lines' => [$line->id => ['qty' => 10, 'discount' => 45]]]);
        $this->assertTrue($q->fresh('lines')->needsApproval());
        $this->actingAs($elke)->put('/sales/sales-quotes/'.$q->id, ['title' => $q->title, 'language' => 'en', 'delivery_mode' => 'together', 'lines' => [$line->id => ['qty' => 10, 'discount' => 15]]]);
        $this->assertFalse($q->fresh('lines')->needsApproval()); // 101.15 vs 77.35: 23.5% margin

        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example'])->assertSessionHasNoErrors();
        $q->refresh();
        $this->assertSame('sent', $q->status);
        $this->assertSame(101150, $q->net_cents);
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n, $c, $to) => $to->routes['mail'] === 'jo@theatre.example' && str_contains($n->subject, 'Wireless & stage kit'));

        // The customer accepts online.
        auth('web')->logout();
        $this->get('/sq/'.$q->token)->assertOk()->assertSee('Accept and order');
        $this->post('/sq/'.$q->token.'/accept', ['name' => 'Jo Peeters', 'po_number' => '2026-118'])->assertSessionHasErrors('terms');
        $this->post('/sq/'.$q->token.'/accept', ['name' => 'Jo Peeters', 'po_number' => '2026-118', 'terms' => '1'])->assertRedirect();
        $q->refresh();
        $this->assertSame(['accepted', '2026-118'], [$q->status, $q->po_number]);
        $this->assertSame(6, $line->fresh()->from_stock);

        // A price request for the 4 missing pieces waits as a draft until someone chooses who arranges the transport.
        $pq = PurchaseRequest::firstOrFail();
        $this->assertSame(['draft', 4, null], [$pq->status, $pq->lines()->value('qty'), $pq->delivery]);
        Notification::assertNotSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n, $c, $to) => $to->routes['mail'] === 'sales@dps.example');
        $pqLine = $pq->lines()->firstOrFail();

        $buyer = $this->as('asset-manager');
        $buyer->forceFill(['role_id' => Role::where('slug', 'admin')->value('id')])->save();
        $this->actingAs($buyer)->get('/dashboard')->assertOk()->assertSee('Purchase requests: choose transport');
        $this->actingAs($buyer)->get('/purchasing?f=transport')->assertOk()->assertSee($pq->number);
        $this->actingAs($buyer)->get('/purchasing/requests/'.$pq->id)->assertOk()->assertSee('Who arranges the transport?');
        $this->actingAs($buyer)->post('/purchasing/requests/'.$pq->id.'/send')->assertSessionHasErrors('delivery');
        $this->assertSame('draft', $pq->fresh()->status);
        $this->actingAs($buyer)->post('/purchasing/requests/'.$pq->id.'/send', ['delivery' => 'supplier'])->assertSessionHasNoErrors();
        $pq->refresh();
        $this->assertSame(['sent', 'supplier'], [$pq->status, $pq->delivery]);
        // Both suppliers got it, worded clearly: they arrange the transport and deliver to us.
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, function ($n, $c, $to) use ($pq) {
            if ($to->routes['mail'] !== 'sales@dps.example' || ! str_contains($n->subject, $pq->number)) {
                return false;
            }
            $text = implode(' ', $n->intro).' '.implode(' ', $n->details);

            return str_contains($text, 'You arrange the transport') && str_contains($text, 'please deliver to our warehouse');
        });
        // The sent request opens (sent dates on the suppliers), and the task lists show the work.
        $this->actingAs($buyer)->get('/purchasing/requests/'.$pq->id)->assertOk();
        $this->actingAs($elke)->get('/dashboard')->assertOk()->assertSee('Sales orders to buy in and confirm');
        // Supplier A: 35% (77.35), on the 29th; supplier B: net 80.00, on the 27th.
        $this->actingAs($buyer)->post('/purchasing/requests/'.$pq->id.'/replies', ['r' => [$pqLine->id => [
            $a->id => ['disc' => '35', 'date' => today()->addDays(8)->toDateString()],
            $b->id => ['net' => '80.00', 'date' => today()->addDays(6)->toDateString()],
        ]]])->assertSessionHasNoErrors();
        $this->assertSame($a->id, $pqLine->fresh()->chosen_company_id); // cheapest
        $this->actingAs($buyer)->get('/purchasing/requests/'.$pq->id)->assertOk();
        $this->actingAs($buyer)->get('/dashboard?who=all')->assertOk()->assertSee('Supplier replies to compare');
        $this->actingAs($buyer)->post('/purchasing/requests/'.$pq->id.'/replies', ['order' => '1'])->assertSessionHasNoErrors();
        $po = PurchaseOrder::firstOrFail();
        $this->assertSame([$a->id, 30940, 'sent'], [$po->company_id, $po->total_cents, $po->status]);
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n, $c, $to) => $to->routes['mail'] === 'orders@dad.example' && str_contains($n->subject, $po->number));

        // Not confirmed yet: no order confirmation possible.
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/confirm')->assertSessionHasErrors('confirm');
        $poLine = $po->lines()->firstOrFail();
        $this->actingAs($buyer)->post('/purchasing/orders/'.$po->id.'/confirm', ['their_ref' => 'SO-77120', 'dates' => [$poLine->id => today()->addDays(7)->toDateString()]])->assertRedirect();
        $this->assertNotNull($line->fresh()->delivery_date);
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/confirm')->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $q->fresh()->status);
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n) => str_contains($n->subject, 'S-OC-'));

        // Waiting for goods; then goods in from the sales order itself: stock 6 + 4.
        $this->actingAs($elke)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertSee(__('psales.goods.title'))->assertSee(__('psales.goods.state_waiting'))
            ->assertSee(__('psales.goods.receive_all', ['number' => $po->number, 'supplier' => $a->name]));
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/prepare', ['handover' => 'pickup'])->assertSessionHasErrors('prepare');
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/received/'.$po->id)->assertSessionHasNoErrors()->assertSessionHas('status', __('psales.goods.all_in'));
        $this->assertSame([10, 'received'], [$item->fresh()->stock_qty, $po->fresh()->status]);
        $this->actingAs($elke)->get('/dashboard?who=all')->assertSee(__('dashboard.tasks.sales_prepare'));

        // Prepared for pick-up: ready for the customer.
        $this->actingAs($elke)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertSee(__('psales.goods.ready_to_prepare'));
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/prepare', [])->assertSessionHasErrors('handover');
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/prepare', ['handover' => 'pickup'])->assertSessionHasNoErrors();
        $this->assertSame(['pickup', $elke->id], [$q->fresh()->handover, $q->fresh()->prepared_by_id]);
        $this->actingAs($elke)->get('/sales/sales-quotes?tab=confirmed')->assertOk()->assertSee(__('psales.goods.handover.pickup'));
        $this->actingAs($elke)->get('/dashboard?who=all')->assertSee(__('dashboard.tasks.sales_deliver'));
        $this->actingAs($buyer)->post('/purchasing/orders/'.$po->id.'/invoice', ['amount' => '314.00']);
        $this->assertTrue($po->fresh()->invoiceDiffers());
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/deliver');
        $this->assertSame([0, 'delivered'], [$item->fresh()->stock_qty, $q->fresh()->status]);
    }

    public function test_picking_packing_delivery_note_and_labels(): void
    {
        $admin = $this->as('admin');
        $this->actingAs($admin)->post('/sales-products', ['brand' => 'Demo', 'type' => 'CABLE-10', 'description' => 'XLR cable 10 m', 'category' => 'Cables', 'unit' => 'piece', 'list_price' => '20', 'stock_qty' => 10, 'ean' => '5412345000017', 'location' => 'ga1b2'])->assertRedirect();
        $this->actingAs($admin)->post('/sales-products', ['brand' => 'Demo', 'type' => 'CLAMP', 'description' => 'Half coupler', 'category' => 'Rigging', 'unit' => 'piece', 'list_price' => '9', 'stock_qty' => 10, 'location' => 'GA1A1'])->assertRedirect();
        [$cable, $clamp] = [SalesItem::where('type', 'CABLE-10')->first(), SalesItem::where('type', 'CLAMP')->first()];
        $this->assertSame('GA1B2', $cable->location);
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'street' => 'Kerkstraat 1', 'postcode' => '9870', 'city' => 'Zulte', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $this->actingAs($admin)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Cables'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $cable->id, 'qty' => 3]);
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $clamp->id, 'qty' => 2]);
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example'])->assertSessionHasNoErrors();
        auth('web')->logout();
        $this->post('/sq/'.$q->fresh()->token.'/accept', ['name' => 'Jo Peeters', 'po_number' => 'PO-9', 'terms' => '1'])->assertRedirect();
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/confirm')->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $q->fresh()->status);

        // On the picking list, by location; the sales order links to it.
        $this->actingAs($admin)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertSee(__('psales.picking.open'));
        $this->actingAs($admin)->get('/warehouse/sales-picking')->assertOk()->assertSee($q->docCode('S-PICK'))->assertSee(__('psales.picking.progress', ['done' => 0, 'need' => 5]));
        $this->actingAs($admin)->get('/warehouse/sales-picking/'.$q->id.'/print/pick')->assertOk()->assertSeeInOrder(['GA1A1', 'GA1B2'])->assertDontSee('€');
        $base = '/warehouse/sales-picking/'.$q->id;

        // Scan twice, a wrong code, then tick the rest.
        $this->actingAs($admin)->post($base.'/scan', ['code' => '5412345000017'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post($base.'/scan', ['code' => '5412345000017']);
        $this->actingAs($admin)->post($base.'/scan', ['code' => '999'])->assertSessionHasErrors('scan');
        $lineCable = $q->lines()->where('sales_item_id', $cable->id)->first();
        $lineClamp = $q->lines()->where('sales_item_id', $clamp->id)->first();
        $this->assertSame(2, $lineCable->fresh()->picked_qty);
        $this->actingAs($admin)->post($base.'/finish', ['handover' => 'pickup'])->assertSessionHasErrors('finish');
        $this->actingAs($admin)->post($base.'/picked', ['picked' => [$lineCable->id => 3, $lineClamp->id => 2]])->assertSessionHasNoErrors();

        // Two packages: cables in a box, clamps on a pallet.
        $this->actingAs($admin)->post($base.'/packages', ['kind' => 'box', 'weight' => '4.5']);
        $this->actingAs($admin)->post($base.'/packages', ['kind' => 'pallet']);
        [$p1, $p2] = $q->packages()->get()->all();
        $this->actingAs($admin)->post($base.'/pack', ['contents' => [$p1->id => [$lineCable->id => 4]], 'meta' => []])->assertSessionHasErrors('pack');
        $this->actingAs($admin)->post($base.'/pack', ['contents' => [$p1->id => [$lineCable->id => 3], $p2->id => [$lineClamp->id => 2]], 'meta' => [$p1->id => ['kind' => 'box', 'weight' => '4,5'], $p2->id => ['kind' => 'pallet', 'weight' => '12']]])->assertSessionHasNoErrors();

        // Delivered by us: address needed.
        $this->actingAs($admin)->post($base.'/finish', ['handover' => 'delivery'])->assertSessionHasErrors('address');
        $this->actingAs($admin)->post($base.'/finish', ['handover' => 'delivery', 'address' => "Stage door\nKerkstraat 1\n9870 Zulte"])->assertSessionHasNoErrors();
        $q->refresh();
        $this->assertSame(['delivery', "Stage door\nKerkstraat 1\n9870 Zulte"], [$q->handover, $q->delivery_address]);
        $this->assertNotNull($q->prepared_at);
        $this->actingAs($admin)->post($base.'/scan', ['code' => '5412345000017'])->assertSessionHasErrors('pick');

        // Delivery note per package, labels per package.
        $this->actingAs($admin)->get($base.'/print/dn')->assertOk()->assertSee('Stage door')->assertSee(__('psales.picking.package_of', ['n' => 1, 'total' => 2]))
            ->assertSee(__('psales.picking.package_of', ['n' => 2, 'total' => 2]))->assertSee('16,5 kg')->assertSee('PO-9')->assertDontSee('€');
        $this->actingAs($admin)->get('/sales/sales-quotes/'.$q->id.'/print/lbl')->assertOk()->assertSee('1 / 2')->assertSee('2 / 2')->assertSee('Demo Theatre vzw');
        $this->actingAs($admin)->get('/warehouse/sales-picking')->assertOk()->assertSee(__('psales.goods.handover.delivery'));
    }

    public function test_an_order_placed_outside_the_app_is_registered_at_any_supplier(): void
    {
        $admin = $this->as('admin');
        // An item without any standard supplier, none in stock.
        $this->actingAs($admin)->post('/sales-products', ['brand' => 'Demo', 'type' => 'TRUSS-3M', 'description' => 'Truss 3 m', 'category' => 'Rigging', 'unit' => 'piece', 'list_price' => '150', 'stock_qty' => 0])->assertRedirect();
        $item = SalesItem::firstOrFail();
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $this->actingAs($admin)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Truss'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $item->id, 'qty' => 4]);
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example'])->assertSessionHasNoErrors();
        auth('web')->logout();
        $this->post('/sq/'.$q->fresh()->token.'/accept', ['name' => 'Jo Peeters', 'po_number' => 'PO-7', 'terms' => '1'])->assertRedirect();
        $pq = PurchaseRequest::firstOrFail();
        $pqLine = $pq->lines()->firstOrFail();
        $this->assertSame(0, $pq->suppliers()->count(), 'nobody to ask');

        $shop = $this->supplier('Demo Rigging Shop', 'shop@rigging.example');
        $this->actingAs($admin)->get('/purchasing/requests/'.$pq->id)->assertOk()->assertSee(__('purchasing.register.no_suppliers'))->assertSee(__('purchasing.register.title'))->assertSee('Demo Rigging Shop');
        $this->actingAs($admin)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertSee(__('purchasing.register.from_quote'));
        $this->actingAs($admin)->post('/purchasing/requests/'.$pq->id.'/register', ['supplier_id' => $shop->id, 'delivery' => 'supplier', 'lines' => [$pqLine->id => ['price' => '']]])->assertSessionHasErrors();

        $this->actingAs($admin)->post('/purchasing/requests/'.$pq->id.'/register', [
            'supplier_id' => $shop->id, 'their_ref' => 'AB-2026-1187', 'delivery' => 'supplier', 'link' => '1',
            'lines' => [$pqLine->id => ['price' => '96.50', 'date' => '2026-12-08']],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $po = PurchaseOrder::firstOrFail();
        $this->assertSame([$shop->id, 'confirmed', 'AB-2026-1187', 38600], [$po->company_id, $po->status, $po->their_ref, $po->total_cents]);
        $this->assertSame('ordered', $pq->fresh()->status);
        $line = $q->lines()->firstOrFail();
        $this->assertSame(9650, $line->cost_cents, 'the sale knows the purchase price');
        $this->assertSame('2026-12-09', $line->delivery_date->toDateString(), 'and when it comes in (+1 working day)');
        $this->assertTrue($item->fresh()->suppliers->contains('id', $shop->id), 'linked for next time');
        Notification::assertNotSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n, $c, $to) => $to->routes['mail'] === 'shop@rigging.example');

        // Ordered but not in yet: still active, not closed.
        $this->actingAs($admin)->get('/purchasing')->assertOk()->assertSee($pq->number)->assertSee(__('purchasing.pq_states.ordered'));
        $this->actingAs($admin)->get('/purchasing?f=closed')->assertOk()->assertDontSee($pq->number);

        // Goods in as usual: then the whole process is done.
        $this->actingAs($admin)->post('/purchasing/orders/'.$po->id.'/receive', ['qty' => [$po->lines()->value('id') => 4]])->assertSessionHasNoErrors();
        $this->assertSame('received', $po->fresh()->status);
        $this->actingAs($admin)->get('/purchasing')->assertOk()->assertDontSee($pq->number);
        $this->actingAs($admin)->get('/purchasing?f=closed')->assertOk()->assertSee($pq->number);
    }

    public function test_a_purchase_is_registered_from_the_sales_quote_for_typed_products(): void
    {
        $admin = $this->as('admin');
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $this->actingAs($admin)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Rack build'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        // Products typed as free lines, not in the catalogue.
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'charge', 'name' => 'Thon Rack Drawer 2U']);
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'charge', 'name' => 'Cordial CFU 1,5FC']);
        $drawer = $q->lines()->where('name', 'Thon Rack Drawer 2U')->firstOrFail();
        $cable = $q->lines()->where('name', 'Cordial CFU 1,5FC')->firstOrFail();
        $drawer->update(['list_cents' => 5880]);
        $cable->update(['qty' => 3, 'list_cents' => 1596]);
        $q->recalculate();
        $this->actingAs($admin)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertDontSee(__('purchasing.register.title_quote'), false);
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example'])->assertSessionHasNoErrors();

        $shop = $this->supplier('Demo Music Store', 'orders@store.example');
        $this->actingAs($admin)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertSee(__('purchasing.register.title_quote'))->assertSee(__('purchasing.register.free_line'));
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/purchase', ['supplier_id' => $shop->id, 'delivery' => 'supplier'])->assertSessionHasErrors('buy');
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/purchase', ['supplier_id' => $shop->id, 'delivery' => 'supplier', 'buy' => [$drawer->id], 'lines' => [$drawer->id => ['qty' => 1, 'price' => '']]])->assertSessionHasErrors('lines');

        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/purchase', [
            'supplier_id' => $shop->id, 'delivery' => 'cluk', 'their_ref' => 'WEB-55102', 'buy' => [$drawer->id, $cable->id],
            'lines' => [$drawer->id => ['qty' => 1, 'price' => '41.20', 'date' => '2026-12-03'], $cable->id => ['qty' => 3, 'price' => '9.10']],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $po = PurchaseOrder::firstOrFail();
        $this->assertSame(['confirmed', 'WEB-55102', 'cluk', 4120 + 2730], [$po->status, $po->their_ref, $po->delivery, $po->total_cents]);
        $this->assertSame([4120, 910], [$drawer->fresh()->cost_cents, $cable->fresh()->cost_cents]);
        $this->assertSame(4120 + 3 * 910, $q->fresh()->cost_cents, 'the quote knows its real cost');
        $this->actingAs($admin)->get('/sales/sales-quotes/'.$q->id)->assertOk()->assertSee($po->number)->assertDontSee(__('purchasing.register.title_quote'), false);

        // Goods in: no catalogue item, so no stock change, but the order is received.
        $this->actingAs($admin)->post('/purchasing/orders/'.$po->id.'/receive', ['qty' => $po->lines->pluck('qty', 'id')->all()])->assertSessionHasNoErrors();
        $this->assertSame('received', $po->fresh()->status);
    }

    public function test_supplier_prices_before_the_customer_accepts(): void
    {
        $admin = $this->as('admin');
        [$item] = $this->catalogue($admin);
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $elke = $this->as('sales');
        $this->actingAs($elke)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Early prices'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $item->id, 'qty' => 10]);
        $this->actingAs($elke)->get(route('psales.show', $q))->assertOk()->assertSee('Request prices from suppliers');

        $this->actingAs($elke)->post(route('psales.prices', $q))->assertSessionHasErrors('delivery');
        $this->assertSame(0, PurchaseRequest::count());
        $this->actingAs($elke)->post(route('psales.prices', $q), ['delivery' => 'supplier'])->assertRedirect();
        $pq = PurchaseRequest::firstOrFail();
        $this->assertSame(['sent', $q->id, 4], [$pq->status, $pq->sales_quote_id, $pq->lines()->value('qty')]); // 6 in stock
        $this->actingAs($elke)->get(route('psales.show', $q))->assertDontSee('Request prices from suppliers')->assertSee($pq->number);

        // The customer accepts: the early request is used, no second one.
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example']);
        $this->post('/sq/'.$q->fresh()->token.'/accept', ['name' => 'Jo Peeters', 'terms' => '1'])->assertRedirect();
        $this->assertSame('accepted', $q->fresh()->status);
        $this->assertSame(1, PurchaseRequest::count());
    }

    public function test_staff_can_record_a_declined_sales_quote(): void
    {
        $admin = $this->as('admin');
        [$item] = $this->catalogue($admin);
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $elke = $this->as('sales');
        $this->actingAs($elke)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'No thanks'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $item->id, 'qty' => 1]);
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example']);
        $this->actingAs($elke)->get(route('psales.show', $q))->assertSee('Mark as declined');

        $this->actingAs($elke)->post(route('psales.declined', $q), ['reason' => 'Too expensive'])->assertRedirect();
        $q->refresh();
        $this->assertSame('declined', $q->status);
        $this->assertStringContainsString('Too expensive', $q->decline_reason);
        $this->assertStringContainsString($elke->name, $q->decline_reason);
        $this->actingAs($elke)->post(route('psales.declined', $q), ['reason' => 'again'])->assertStatus(409);
    }

    /** Repair or maintenance: labour lines at the technician rate (€60/h); a quote with only labour can be sent. */
    public function test_labour_lines_on_a_sales_quote(): void
    {
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'nl']);
        $elke = $this->as('sales');
        $this->actingAs($elke)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Repair mixer'])->assertRedirect();
        $q = SalesQuote::firstOrFail();
        $tech = \App\Models\Sales\LabourType::where('used_for', 'sales')->firstOrFail();
        $this->assertSame(6000, $tech->price_cents);

        $this->actingAs($elke)->get(route('psales.show', $q))->assertSee('Add labour (repair, maintenance)')->assertSee('Technician · repair &amp; maintenance · € 60,00/h', false);
        $this->actingAs($elke)->post(route('psales.labour', $q), ['labour_type_id' => $tech->id, 'amount' => 2, 'note' => 'ventilator vervangen'])->assertSessionHasNoErrors();
        $this->actingAs($elke)->post(route('psales.labour', $q), ['labour_type_id' => $tech->id, 'amount' => 1.5])->assertSessionHasNoErrors();
        $lines = $q->lines()->orderBy('position')->get();
        $this->assertSame(['Technieker · herstelling & onderhoud · ventilator vervangen', 2, 6000, 12000], [$lines[0]->name, $lines[0]->qty, $lines[0]->unit_cents, $lines[0]->amount_cents]);
        $this->assertSame(['Technieker · herstelling & onderhoud · 1,5 u × € 60,00/u', 1, 9000], [$lines[1]->name, $lines[1]->qty, $lines[1]->amount_cents]);
        $this->assertSame(21000, $q->fresh()->net_cents);

        // Only labour: it can still be sent.
        $this->actingAs($elke)->post('/sales/sales-quotes/'.$q->id.'/send', ['to' => 'jo@theatre.example'])->assertSessionHasNoErrors();
        $this->assertSame('sent', $q->fresh()->status);
    }

    public function test_sales_quote_subtitles_subtotals_and_moving_lines(): void
    {
        $admin = $this->as('admin');
        [$item] = $this->catalogue($admin);
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
        $elke = $this->as('sales');
        $this->actingAs($elke)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Parts']);
        $q = SalesQuote::firstOrFail();
        $base = '/sales/sales-quotes/'.$q->id;
        $this->actingAs($elke)->post($base.'/lines', ['kind' => 'heading', 'name' => 'Audio']);
        $this->actingAs($elke)->post($base.'/lines', ['kind' => 'item', 'item_id' => $item->id, 'qty' => 1]);
        $this->actingAs($elke)->post($base.'/lines', ['kind' => 'heading', 'name' => 'Light']);
        $this->actingAs($elke)->post($base.'/lines', ['kind' => 'charge', 'name' => 'Install']);
        $q->refresh();
        [$audio, $mic, $light, $install] = $q->lines->all();
        $this->assertSame(['text', true], [$audio->kind, $audio->heading]);

        $form = fn (array $extra) => $extra + ['title' => $q->title, 'language' => 'en', 'delivery_mode' => 'together',
            'lines' => $q->fresh()->lines->mapWithKeys(fn ($l) => [$l->id => ['qty' => $l->qty, 'name' => $l->name] + ($l->kind === 'charge' ? ['price' => '120'] : [])])->all()];
        $this->actingAs($elke)->put($base, $form(['move' => $install->id.':up']))->assertSessionHasNoErrors();
        $this->assertSame(['Audio', $mic->name, 'Install', 'Light'], $q->fresh()->lines->pluck('name')->all());
        $this->actingAs($elke)->put($base, $form(['heading_totals' => '1']))->assertSessionHasNoErrors();
        $q->refresh();
        $this->assertTrue($q->heading_totals);
        $this->actingAs($elke)->get(route('psales.show', $q))->assertSee('Subtotal Audio');
        $totals = collect(\App\Support\LineSections::totals($q->lines))->mapWithKeys(fn ($t) => [$t['name'] => $t['cents']])->all();
        $this->assertSame(['Audio' => $mic->fresh()->amount_cents + 12000], $totals); // Light has no lines under it
    }

    public function test_pages_in_every_language(): void
    {
        $admin = $this->as('admin');
        [$item, $a] = $this->catalogue($admin);
        $customer = Company::create(['name' => 'Demo Theatre vzw', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'nl']);
        $this->actingAs($admin)->post('/sales/sales-quotes', ['company_id' => $customer->id, 'title' => 'Kit']);
        $q = SalesQuote::firstOrFail();
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'item', 'item_id' => $item->id, 'qty' => 2]);
        $this->actingAs($admin)->post('/sales/sales-quotes/'.$q->id.'/lines', ['kind' => 'charge', 'name' => 'Delivery']);
        $this->actingAs($admin)->post('/purchasing/requests', ['qty' => [$item->id => 5], 'purpose' => [$item->id => 'rental'], 'delivery' => 'supplier', 'send' => '0'])->assertRedirect();
        $pq = PurchaseRequest::firstOrFail();
        foreach (array_keys(config('cluk.locales')) as $locale) {
            $admin->forceFill(['locale' => $locale])->save();
            $urls = ['/sales/sales-quotes', '/sales/sales-quotes?tab=approval', '/sales-products', '/sales-products?new=1', '/sales/sales-quotes/'.$q->id,
                '/sales/sales-quotes/'.$q->id.'/print/quo', '/sales/sales-quotes/'.$q->id.'/print/pick', '/sales/sales-quotes/'.$q->id.'/print/pf',
                '/purchasing', '/purchasing?tab=po', '/purchasing/requests/new', '/purchasing/requests/'.$pq->id, '/purchasing/requests/'.$pq->id.'/print', '/dashboard', '/settings/documents?doc=S-QUO'];
            foreach ($urls as $url) {
                $html = $this->actingAs($admin->fresh())->get($url)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression('/\b(psales|purchasing|documents)\.[a-z_]+(\.[-A-Za-z_0-9]+)*\b/', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)), "{$url} ({$locale})");
            }
        }
    }
}
