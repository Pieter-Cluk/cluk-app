<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Equipment\Item;
use App\Models\Role;
use App\Models\Sales\Deal;
use App\Models\Sales\Quote;
use App\Models\User;
use App\Notifications\Confirmation;
use App\Notifications\QuoteAnswered;
use App\Services\Rental\Availability;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QuotesTest extends TestCase
{
    use RefreshDatabase;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->sales = $this->as('sales');
    }

    private function as(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id'), 'locale' => 'en']);
    }

    private function company(array $attrs = []): Company
    {
        return Company::create($attrs + ['name' => 'Demo Agency BV', 'country' => 'BE', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en']);
    }

    private function spiider(int $stock = 10): Item
    {
        return Item::create(['number' => 'LT-SPIIDER', 'kind' => 'item', 'name' => 'Robe Spiider', 'category' => 'Light', 'serial' => false, 'stock_qty' => $stock, 'day_price_cents' => 6500, 'price_unit' => 'day', 'catalog_price_cents' => 985000, 'weight_kg' => 13.5]);
    }

    /** A deal with a Belgian company and a contact, used 14–15 Nov (2 days). */
    private function deal(?Company $company = null): Deal
    {
        $company ??= $this->company();
        $contact = Contact::create(['first_name' => 'Sarah', 'last_name' => 'Peeters', 'email' => 'sarah@demo.be', 'language' => 'en']);
        $company->contacts()->attach($contact->id);

        return Deal::create(['number' => Deal::nextNumber(), 'title' => 'Company evening', 'module' => 'dryhire', 'stage' => 'qualified', 'company_id' => $company->id, 'contact_id' => $contact->id, 'owner_id' => $this->sales->id, 'event_start' => '2026-11-14', 'event_end' => '2026-11-15', 'check_date' => true, 'check_budget' => true, 'check_decider' => true]);
    }

    private function quote(?Deal $deal = null): Quote
    {
        $deal ??= $this->deal();
        $this->actingAs($this->sales)->post('/sales/deals/'.$deal->id.'/quotes')->assertRedirect();

        return Quote::latest('id')->firstOrFail();
    }

    private function sendIt(Quote $quote): Quote
    {
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/send', ['to' => 'sarah@demo.be'])->assertRedirect();

        return $quote->fresh();
    }

    public function test_factor_follows_the_days_used(): void
    {
        $this->assertSame(1.0, Quote::factorFor(1));
        $this->assertSame(1.5, Quote::factorFor(2));
        $this->assertSame(1.5, Quote::factorFor(7));
        $this->assertSame(2.5, Quote::factorFor(8));
        $this->assertSame(2.5, Quote::factorFor(14));
        $this->assertSame(3.0, Quote::factorFor(21));
        $this->assertSame(3.5, Quote::factorFor(22));
        $this->assertSame(4.0, Quote::factorFor(35));
    }

    public function test_new_quote_from_a_deal_takes_customer_and_dates(): void
    {
        $quote = $this->quote();
        $this->assertSame('R-QUO-'.now()->year.'-0001', $quote->number);
        $this->assertSame(1, $quote->version);
        $this->assertSame('draft', $quote->status);
        $this->assertSame('2026-11-13 14:00', $quote->out_from->format('Y-m-d H:i'));
        $this->assertSame('2026-11-16 10:00', $quote->out_until->format('Y-m-d H:i'));
        $this->assertSame(2, $quote->usedDays());
        $this->assertSame('en', $quote->language);
        $this->assertSame(1, $quote->deal->activities()->count());
    }

    public function test_the_quote_list_shows_active_quotes_first_and_all_last(): void
    {
        $open = $this->quote();
        $old = $this->quote();
        $old->forceFill(['status' => 'declined', 'title' => 'Old declined job'])->save();
        $open->forceFill(['title' => 'Running draft job'])->save();
        $page = $this->actingAs($this->sales)->get('/sales/quotes')->assertOk();
        $page->assertSee('Running draft job')->assertDontSee('Old declined job')->assertSeeInOrder([__('quotes.active'), __('quotes.statuses.declined'), __('deals.all_modules')]);
        $this->actingAs($this->sales)->get('/sales/quotes?status=all')->assertOk()->assertSee('Old declined job')->assertSee('Running draft job');
        $this->actingAs($this->sales)->get('/sales/quotes?status=declined')->assertOk()->assertSee('Old declined job')->assertDontSee('Running draft job');
    }

    public function test_service_items_are_net_prices(): void
    {
        $this->spiider();
        Item::create(['number' => 'WH-LOAD-PALLET', 'kind' => 'service', 'name' => 'Loading truck', 'category' => 'Warehouse', 'serial' => false, 'stock_qty' => 0, 'day_price_cents' => 200, 'price_unit' => 'pallet']);
        $quote = $this->quote();
        $quote->company->forceFill(['rental_discount_bp' => 1000])->save();
        $add = fn (array $l) => $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', $l)->assertSessionHasNoErrors();
        $add(['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $add(['kind' => 'item', 'number' => 'WH-LOAD-PALLET', 'qty' => 10]);
        $service = $quote->lines()->where('number', 'WH-LOAD-PALLET')->first();
        $this->assertSame(0, $service->discount_bp, 'no customer discount on a service');
        $this->assertSame(1000, $quote->lines()->where('number', 'LT-SPIIDER')->value('discount_bp'));

        $service->update(['discount_bp' => 2500]);
        $this->assertSame(0, $service->fresh()->discount_bp, 'a line discount on a service is refused');

        $quote->refresh()->forceFill(['project_discount_bp' => 1000])->save();
        $quote->recalculate();
        $spiider = $quote->lines()->where('number', 'LT-SPIIDER')->first();
        $this->assertSame(2000, $service->fresh()->amount_cents);
        $this->assertSame((int) round($spiider->amount_cents * 0.1), $quote->fresh()->discount_cents, 'project discount only on the equipment');
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertSee(__('quotes.net_project'));
    }

    public function test_a_repair_line_takes_a_price_and_extra_information(): void
    {
        Item::create(['number' => 'WH-REPAIR', 'kind' => 'service', 'name' => 'Repair', 'category' => 'Warehouse', 'subcategory' => 'Repair', 'serial' => false, 'stock_qty' => 0, 'day_price_cents' => 0, 'price_unit' => 'event']);
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'WH-REPAIR', 'qty' => 1])->assertSessionHasNoErrors();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'WH-REPAIR', 'qty' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, $quote->lines()->count(), 'each repair is its own line');
        $quote->lines()->orderByDesc('id')->first()->delete();
        $line = $quote->lines()->firstOrFail();
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertSee(__('quotes.note.price_needed'))->assertSee(__('quotes.note.add'))->assertSee(__('quotes.repair.needed'));

        $this->actingAs($this->sales)->put('/sales/quotes/'.$quote->id, [
            'title' => 'Repair', 'language' => 'en', 'out_from' => '2026-11-13T14:00', 'out_until' => '2026-11-16T10:00', 'use_from' => '2026-11-14', 'use_until' => '2026-11-15',
            'lines' => [$line->id => ['name' => 'Repair', 'qty' => 1, 'price' => '145.50', 'serial' => '3021-0142', 'note' => "Robe Spiider: new fan\nand cleaning"]],
        ])->assertSessionHasNoErrors();
        $line->refresh();
        $this->assertSame([14550, "Robe Spiider: new fan\nand cleaning"], [$line->unit_price_cents, $line->note]);
        $this->assertSame('3021-0142', $line->serial);
        $this->assertSame('Repair · S/N 3021-0142 — Robe Spiider: new fan and cleaning', $line->nameWithNote());
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertDontSee(__('quotes.note.price_needed'));
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id.'/print')->assertOk()->assertSee('Robe Spiider: new fan<br />', false)->assertSee('S/N 3021-0142');
    }

    public function test_lines_prices_factor_discounts_and_vat(): void
    {
        $this->spiider();
        $quote = $this->quote();

        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 8])->assertSessionHasNoErrors();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'charge', 'name' => 'Delivery and collection', 'qty' => 1, 'price' => '95'])->assertSessionHasNoErrors();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'text', 'name' => 'Light'])->assertSessionHasNoErrors();
        $quote->refresh();
        // 8 × 65 × 1.5 = 780, + 95 (charge, factor 1) = 875; VAT 21%
        $this->assertSame(87500, $quote->net_cents);
        $this->assertSame(2100, $quote->vat_rate_bp);
        $this->assertSame(18375, $quote->vat_cents);
        $this->assertSame(105875, $quote->gross_cents);

        // Adding the same item again raises the qty.
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $line = $quote->lines()->where('kind', 'item')->first();
        $this->assertSame('10.00', $line->qty);

        // Under a subtitle the same item gets its own line, and adds up only within that subtitle.
        $other = $this->quote();
        $add = fn (array $l) => $this->actingAs($this->sales)->post('/sales/quotes/'.$other->id.'/lines', $l)->assertSessionHasNoErrors();
        $add(['kind' => 'text', 'name' => 'Room 1', 'heading' => 1]);
        $add(['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 4]);
        $add(['kind' => 'text', 'name' => 'Room 2', 'heading' => 1]);
        $add(['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $add(['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $this->assertSame(['4.00', '3.00'], $other->lines()->where('kind', 'item')->orderBy('position')->pluck('qty')->all());

        // Manual factor 1.2, 10% line discount, 3% project discount.
        $charge = $quote->lines()->where('kind', 'charge')->first();
        $text = $quote->lines()->where('kind', 'text')->first();
        $this->actingAs($this->sales)->put('/sales/quotes/'.$quote->id, [
            'title' => 'Company evening', 'language' => 'en', 'out_from' => '2026-11-13T14:00', 'out_until' => '2026-11-16T10:00',
            'use_from' => '2026-11-14', 'use_until' => '2026-11-15', 'project_discount' => '3',
            'lines' => [
                $line->id => ['name' => 'Robe Spiider', 'qty' => 10, 'factor' => '1.2', 'discount' => '10', 'price' => '65.00'],
                $charge->id => ['name' => 'Delivery and collection', 'qty' => 1, 'factor' => '', 'price' => '95'],
                $text->id => ['name' => 'Light', 'qty' => 0],
            ],
        ])->assertSessionHasNoErrors();
        $quote->refresh();
        // 10 × 65 × 1.2 × 0.9 = 702 + 95 = 797; −3% = 773.09
        $this->assertSame(79700, $quote->subtotal_cents);
        $this->assertSame(2391, $quote->discount_cents);
        $this->assertSame(77309, $quote->net_cents);
    }

    public function test_use_days_must_fall_inside_the_out_period(): void
    {
        $quote = $this->quote();
        $this->actingAs($this->sales)->put('/sales/quotes/'.$quote->id, [
            'title' => 'X', 'language' => 'en', 'out_from' => '2026-11-13T14:00', 'out_until' => '2026-11-16T10:00',
            'use_from' => '2026-11-12', 'use_until' => '2026-11-15',
        ])->assertSessionHasErrors('use_from');
    }

    public function test_vat_follows_the_customer(): void
    {
        $this->spiider();
        $eu = $this->company(['name' => 'Agentur GmbH', 'country' => 'DE']);
        $eu->forceFill(['vies_status' => 'valid'])->save();
        $quote = $this->quote($this->deal($eu));
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $quote->refresh();
        $this->assertSame('46', $quote->vat_code);
        $this->assertSame(0, $quote->vat_cents);

        // A private person (no company) pays Belgian VAT.
        $deal = Deal::create(['number' => Deal::nextNumber(), 'title' => 'Wedding', 'module' => 'dryhire', 'stage' => 'new', 'owner_id' => $this->sales->id, 'event_start' => '2026-12-05']);
        $private = $this->quote($deal);
        $this->actingAs($this->sales)->post('/sales/quotes/'.$private->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $this->assertSame(2100, $private->fresh()->vat_rate_bp);
        $this->assertSame(6500, $private->fresh()->net_cents); // one day: factor 1
    }

    public function test_sent_and_accepted_quotes_hold_equipment_on_overlapping_dates(): void
    {
        Notification::fake();
        $item = $this->spiider(10);
        $first = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$first->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 6]);

        $second = $this->quote();
        $avail = fn () => new Availability($second->out_from, $second->out_until, $second->number);
        $this->assertSame(10, $avail()->free($item)); // a draft holds nothing

        $this->sendIt($first);
        $this->assertSame(4, $avail()->free($item)); // sent: held during the option

        $first->forceFill(['reserved_until' => now()->subMinute()])->save();
        $this->assertSame(10, $avail()->free($item)); // option ran out

        $first->forceFill(['status' => 'accepted'])->save();
        $this->assertSame(4, $avail()->free($item)); // accepted: booked

        // The editor shows the shortage.
        $this->actingAs($this->sales)->post('/sales/quotes/'.$second->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 6]);
        $this->actingAs($this->sales)->get('/sales/quotes/'.$second->id)->assertOk()->assertSee('only 4 free');

        // Other dates are not affected.
        $later = new Availability(now()->addYears(2), now()->addYears(2)->addDays(2));
        $this->assertSame(10, $later->free($item));
    }

    public function test_send_freezes_the_quote_and_moves_the_deal(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $quote = $this->sendIt($quote);

        $this->assertSame('sent', $quote->status);
        $this->assertSame(48, strlen($quote->token));
        $this->assertSame(today()->addDays(30)->toDateString(), $quote->valid_until->toDateString());
        $this->assertSame(today()->addDays(3)->setTime(17, 0)->toDateTimeString(), $quote->reserved_until->toDateTimeString());
        $this->assertSame('proposal', $quote->deal->stage);
        $this->assertSame(19500, $quote->deal->value_cents);
        $this->assertTrue(AuditLog::where('action', 'quote.sent')->exists());
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n, $ch, $notifiable) => $notifiable->routes['mail'] === 'sarah@demo.be' && str_contains($n->subject, 'Company evening') && $n->signer?->is($this->sales));

        // Frozen: no more edits.
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1])->assertStatus(409);
    }

    public function test_customer_accepts_with_po_and_the_deal_is_won(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $quote = $this->sendIt($quote);
        auth('web')->logout();

        $this->get('/q/'.$quote->token)->assertOk()->assertSee('Company evening')->assertSee('Accept quote');
        $this->post('/q/'.$quote->token.'/accept', ['name' => 'Sarah Peeters', 'po_number' => 'PO 4500-9031'])->assertSessionHasErrors('terms');
        $this->post('/q/'.$quote->token.'/accept', ['name' => 'Sarah Peeters', 'po_number' => 'PO 4500-9031', 'terms' => '1'])->assertRedirect('/q/'.$quote->token);

        $quote->refresh();
        $this->assertSame('accepted', $quote->status);
        $this->assertSame('PO 4500-9031', $quote->po_number);
        $this->assertSame('won', $quote->deal->stage);
        $this->assertTrue(AuditLog::where('action', 'quote.accepted')->whereNull('actor_id')->exists());
        Notification::assertSentTo($this->sales, QuoteAnswered::class);
        // The customer gets a confirmation of what they did, with the PO.
        Notification::assertSentTo(new AnonymousNotifiable, Confirmation::class, fn ($n) => str_starts_with($n->subject, 'We received your confirmation') && in_array('PO 4500-9031', $n->details, true));

        // Answering twice is not possible.
        $this->post('/q/'.$quote->token.'/decline', ['reason' => 'price'])->assertStatus(409);
        $this->get('/q/'.$quote->token)->assertOk()->assertDontSee('Accept quote');
    }

    public function test_customer_asks_a_change_then_gets_a_new_version(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $quote = $this->sendIt($quote);

        $this->post('/q/'.$quote->token.'/change', ['message' => 'Can we have 4 more?'])->assertRedirect();
        $this->assertSame('change', $quote->fresh()->status);
        $this->assertStringContainsString('Can we have 4 more?', $quote->deal->activities()->latest('id')->value('body'));

        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/revise')->assertRedirect();
        $v2 = Quote::where('number', $quote->number)->where('version', 2)->firstOrFail();
        $this->assertSame('draft', $v2->status);
        $this->assertSame(1, $v2->lines()->count());
        $this->assertSame('replaced', $quote->fresh()->status);
        // The old link points to the newer version once that is sent.
        $v2 = $this->sendIt($v2);
        $this->get('/q/'.$quote->token)->assertOk()->assertSee('/q/'.$v2->token, false);
    }

    public function test_customer_declines_with_a_reason(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $quote = $this->sendIt($quote);

        $this->post('/q/'.$quote->token.'/decline', ['reason' => 'competitor', 'note' => 'Cheaper elsewhere'])->assertRedirect();
        $quote->refresh();
        $this->assertSame('declined', $quote->status);
        $this->assertNull($quote->reserved_until);
        $this->assertSame('proposal', $quote->deal->stage); // the salesperson decides about the deal
    }

    public function test_an_expired_quote_cannot_be_accepted(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $quote = $this->sendIt($quote);
        $quote->forceFill(['valid_until' => today()->subDay()])->save();

        $this->get('/q/'.$quote->token)->assertOk()->assertSee('was valid until');
        $this->post('/q/'.$quote->token.'/accept', ['name' => 'Sarah', 'terms' => '1'])->assertStatus(409);
    }

    public function test_drafts_and_unknown_links_are_not_public(): void
    {
        $quote = $this->quote();
        $quote->forceFill(['token' => str_repeat('a', 48)])->save();
        $this->get('/q/'.str_repeat('a', 48))->assertNotFound();
        $this->get('/q/'.str_repeat('b', 48))->assertNotFound();
    }

    public function test_staff_can_record_an_acceptance_by_phone(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $quote = $this->sendIt($quote);

        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/accepted', ['name' => 'Sarah Peeters', 'po_number' => 'PO 1'])->assertRedirect();
        $this->assertSame('accepted', $quote->fresh()->status);
        $this->assertSame($this->sales->id, AuditLog::where('action', 'quote.accepted')->value('actor_id'));
        Notification::assertNotSentTo($this->sales, QuoteAnswered::class);
    }

    /** Accepted, but the customer wants the invoice on another company: no new quote, everything follows. */
    public function test_an_accepted_quote_can_be_invoiced_to_another_company(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $quote = $this->sendIt($quote);
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/accepted', ['name' => 'Sarah Peeters', 'po_number' => 'PO 1']);
        $order = \App\Models\Rental\Order::where('quote_id', $quote->id)->firstOrFail();
        $pf = \App\Services\Finance\PreInvoices::make('rental', $order, $this->sales);

        $other = $this->company(['name' => 'Holding Peeters NV']);
        $main = Contact::create(['first_name' => 'Jan', 'last_name' => 'Main', 'email' => 'jan@holding.be', 'language' => 'en']);
        $billing = Contact::create(['first_name' => 'Els', 'last_name' => 'Boekhouding', 'email' => 'facturen@holding.be', 'language' => 'en']);
        $other->contacts()->attach($main->id, ['is_main' => true]);
        $other->contacts()->attach($billing->id, ['is_billing' => true]);

        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertSee('Invoice to another company');
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/bill-to', ['company_id' => $quote->company_id])->assertSessionHasErrors('company_id');
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/bill-to', ['company_id' => $other->id, 'resend' => '1'])
            ->assertSessionHas('status', 'The invoice now goes to Holding Peeters NV (contact: Els Boekhouding). The confirmation was sent again.');

        // The yes and the prices stay; quote, order, deal and the pre-invoice being checked follow.
        $quote->refresh();
        $this->assertSame(['accepted', 'Sarah Peeters', $other->id, $billing->id], [$quote->status, $quote->answered_name, $quote->company_id, $quote->contact_id]);
        $this->assertSame([$other->id, $billing->id, $quote->gross_cents], [$order->fresh()->company_id, $order->fresh()->contact_id, $order->fresh()->gross_cents]);
        $this->assertSame($other->id, $quote->deal->company_id);
        $this->assertSame([$other->id, 'check'], [$pf->fresh()->company_id, $pf->fresh()->status]);
        $this->assertTrue(AuditLog::where('action', 'quote.bill_to')->where('actor_id', $this->sales->id)->exists());
        $this->assertStringContainsString('Holding Peeters NV', $quote->deal->activities()->latest('id')->value('body'));

        // Once the invoice exists: no more changes (credit note and new invoice in the accounting).
        $pf->update(['status' => 'sent']);
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertSee('Make a credit note and a new invoice in OkiOki');
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/bill-to', ['company_id' => $this->company(['name' => 'Third BV'])->id])->assertSessionHasErrors('company_id');
        $this->assertSame($other->id, $quote->fresh()->company_id);
    }

    /** The deal moves to another company: drafts follow, a sent quote says so and its new version is for the new company. */
    public function test_quotes_follow_when_the_deal_moves_to_another_company(): void
    {
        Notification::fake();
        $this->spiider();
        $sent = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$sent->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $sent = $this->sendIt($sent);
        $deal = $sent->deal;
        $this->actingAs($this->sales)->post('/sales/deals/'.$deal->id.'/quotes');
        $draft = Quote::where('deal_id', $deal->id)->where('status', 'draft')->firstOrFail();

        $other = $this->company(['name' => 'Holding Peeters NV']);
        $billing = Contact::create(['first_name' => 'Els', 'last_name' => 'Boekhouding', 'email' => 'facturen@holding.be', 'language' => 'nl']);
        $other->contacts()->attach($billing->id, ['is_billing' => true]);
        $this->actingAs($this->sales)->put('/sales/deals/'.$deal->id, ['title' => $deal->title, 'module' => $deal->module, 'company_id' => $other->id, 'contact_id' => $deal->contact_id])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'The draft quote is now for Holding Peeters NV too.'));
        $this->assertSame([$other->id, $billing->id], [$draft->fresh()->company_id, $draft->fresh()->contact_id]);

        // The sent quote keeps what the customer saw, says the deal moved, and its new version is for the new company.
        $this->assertNotSame($other->id, $sent->fresh()->company_id);
        $this->actingAs($this->sales)->get('/sales/quotes/'.$sent->id)->assertSee('but the deal is now on Holding Peeters NV');
        $this->actingAs($this->sales)->post('/sales/quotes/'.$sent->id.'/revise')->assertRedirect();
        $new = Quote::where('number', $sent->number)->where('version', 2)->firstOrFail();
        $this->assertSame([$other->id, $billing->id, 'draft'], [$new->company_id, $new->contact_id, $new->status]);
        $this->assertSame(1, $new->lines()->count());
    }

    /** A lost deal: its open quotes are lost too (no mail), and leave the tasks. */
    public function test_losing_a_deal_closes_its_open_quotes(): void
    {
        Notification::fake();
        $this->spiider();
        $sent = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$sent->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $sent = $this->sendIt($sent);
        $deal = $sent->deal;
        $this->actingAs($this->sales)->post('/sales/deals/'.$deal->id.'/quotes');
        $draft = Quote::where('deal_id', $deal->id)->where('status', 'draft')->firstOrFail();
        $tasks = function () {
            $m = new \ReflectionMethod(\App\Services\Sales\CommercialTasks::class, 'quoteTasks');

            return collect($m->invoke(null))->pluck('quote_id')->filter()->all();
        };
        $this->travel(10)->days();
        $this->assertContains($sent->id, $tasks()); // a follow-up task for the sent quote

        Notification::fake(); // only what happens now
        $this->actingAs($this->sales)->post('/sales/deals/'.$deal->id.'/lose', ['reason' => 'price', 'note' => 'Too expensive for them'])->assertRedirect();
        $this->assertSame(['declined', 'price'], [$sent->fresh()->status, $sent->fresh()->decline_reason]);
        $this->assertSame('declined', $draft->fresh()->status);
        $this->assertStringContainsString('Deal lost', $sent->fresh()->answer_note);
        Notification::assertNothingSent(); // the customer gets no mail
        $this->assertNotContains($sent->id, $tasks()); // gone from the tasks
    }

    public function test_staff_can_record_a_decline_by_phone(): void
    {
        Notification::fake();
        $this->spiider();
        $quote = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $quote = $this->sendIt($quote);
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertSee('Mark as declined');

        $this->actingAs($this->sales)->post(route('quotes.declined', $quote), ['reason' => 'nonsense'])->assertSessionHasErrors('reason');
        $this->actingAs($this->sales)->post(route('quotes.declined', $quote), ['reason' => 'price', 'note' => 'Too expensive'])->assertRedirect();
        $quote->refresh();
        $this->assertSame(['declined', 'price', 'Too expensive'], [$quote->status, $quote->decline_reason, $quote->answer_note]);
        $this->assertSame($this->sales->id, AuditLog::where('action', 'quote.declined')->value('actor_id'));
        Notification::assertNotSentTo($this->sales, QuoteAnswered::class);

        // Only once: a declined quote cannot be declined again.
        $this->actingAs($this->sales)->post(route('quotes.declined', $quote), ['reason' => 'price'])->assertStatus(409);
    }

    public function test_staff_can_mark_a_draft_as_declined(): void
    {
        $quote = $this->quote();
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertSee('Mark as declined');
        $this->actingAs($this->sales)->post(route('quotes.declined', $quote), ['reason' => 'cancelled'])->assertRedirect();
        $this->assertSame(['declined', 'cancelled'], [$quote->fresh()->status, $quote->fresh()->decline_reason]);
        $this->actingAs($this->sales)->get('/sales/quotes/'.$quote->id)->assertOk()->assertDontSee('Mark as declined');
    }

    public function test_lines_move_up_and_down_with_subtitles_and_subtotals(): void
    {
        $this->spiider();
        $quote = $this->quote();
        $show = '/sales/quotes/'.$quote->id;
        $this->actingAs($this->sales)->post($show.'/lines', ['kind' => 'text', 'name' => 'Light', 'heading' => '1']);
        $this->actingAs($this->sales)->post($show.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $this->actingAs($this->sales)->post($show.'/lines', ['kind' => 'charge', 'name' => 'Cables', 'qty' => 1, 'price' => 30]);
        $this->actingAs($this->sales)->post($show.'/lines', ['kind' => 'text', 'name' => 'Audio', 'heading' => '1']);
        $this->actingAs($this->sales)->post($show.'/lines', ['kind' => 'charge', 'name' => 'Mixer', 'qty' => 1, 'price' => 100]);
        $quote->refresh();
        [$light, $spiider, $cables, $audio, $mixer] = $quote->lines->all();
        $this->assertTrue($light->heading);
        $this->assertFalse($cables->heading);

        $form = fn (array $extra) => $extra + [
            'title' => $quote->title, 'language' => 'en', 'out_from' => $quote->out_from->format('Y-m-d H:i'), 'out_until' => $quote->out_until->format('Y-m-d H:i'),
            'use_from' => $quote->use_from->toDateString(), 'use_until' => $quote->use_until->toDateString(),
            'lines' => $quote->fresh()->lines->mapWithKeys(fn ($l) => [$l->id => ['name' => $l->name, 'qty' => $l->qtyLabel() ?: 0, 'position' => $l->position]])->all(),
        ];
        // Move the cables down, under Audio… and back up; the name change in the same submit is kept.
        $data = $form(['move' => $cables->id.':down']);
        $data['lines'][$cables->id]['name'] = 'Cable set';
        $this->actingAs($this->sales)->put($show, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Light', 'LT-SPIIDER', 'Audio', 'Cable set', 'Mixer'], $quote->fresh()->lines->map(fn ($l) => $l->number ?: $l->name)->all());
        $this->actingAs($this->sales)->put($show, $form(['move' => $cables->id.':up']));
        $this->assertSame(['Light', 'LT-SPIIDER', 'Cable set', 'Audio', 'Mixer'], $quote->fresh()->lines->map(fn ($l) => $l->number ?: $l->name)->all());

        // Subtotals only when switched on.
        $this->actingAs($this->sales)->get($show)->assertSee('Add a subtitle')->assertDontSee('Subtotal Light');
        $this->actingAs($this->sales)->put($show, $form(['heading_totals' => '1']));
        $quote->refresh();
        $this->assertTrue($quote->heading_totals);
        $totals = \App\Support\LineSections::totals($quote->lines);
        $this->assertSame(['Light' => $spiider->fresh()->amount_cents + 3000, 'Audio' => 10000], collect($totals)->mapWithKeys(fn ($t) => [$t['name'] => $t['cents']])->all());
        $this->actingAs($this->sales)->get($show)->assertSee('Subtotal Light')->assertSee('Subtotal Audio');
        $this->actingAs($this->sales)->get(route('quotes.print', $quote))->assertSee('<b>Light</b>', false)->assertSee('Subtotal Audio');

        // The order keeps subtitles and subtotals.
        $order = \App\Services\Rental\Orders::fromQuote($quote->fresh());
        $this->assertTrue($order->heading_totals);
        $this->assertSame([true, false, false, true, false], $order->lines->map(fn ($l) => (bool) $l->heading)->all());
    }

    public function test_permissions(): void
    {
        $quote = $this->quote();
        $reader = $this->as('read-only');
        $this->actingAs($reader)->get('/sales/quotes/'.$quote->id)->assertOk()->assertDontSee('Send to');
        $this->actingAs($reader)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'text', 'name' => 'X'])->assertForbidden();

        $colleague = $this->as('sales');
        $this->actingAs($colleague)->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'text', 'name' => 'X'])->assertForbidden();
        $this->actingAs($this->as('manager'))->post('/sales/quotes/'.$quote->id.'/lines', ['kind' => 'text', 'name' => 'X'])->assertRedirect();
    }

    public function test_pages_work_in_every_language_without_missing_texts(): void
    {
        Notification::fake();
        $this->spiider();
        $draft = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$draft->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 2]);
        $this->actingAs($this->sales)->post('/sales/quotes/'.$draft->id.'/lines', ['kind' => 'text', 'name' => 'Light']);
        $sent = $this->quote();
        $this->actingAs($this->sales)->post('/sales/quotes/'.$sent->id.'/lines', ['kind' => 'item', 'number' => 'LT-SPIIDER', 'qty' => 1]);
        $sent = $this->sendIt($sent);
        $admin = $this->as('admin');
        $pattern = '/\b(quotes|deals|equipment|nav)\.[a-z_]+(\.[a-z_]+)*\b/';

        foreach (array_keys(config('cluk.locales')) as $locale) {
            $admin->forceFill(['locale' => $locale])->save();
            foreach (['/sales/quotes', '/sales/quotes?status=sent', '/sales/quotes/'.$draft->id, '/sales/quotes/'.$sent->id, '/sales/quotes/'.$draft->id.'/print', '/sales/deals/'.$draft->deal_id] as $url) {
                $html = $this->actingAs($admin->fresh())->get($url)->assertOk()->getContent();
                $this->assertDoesNotMatchRegularExpression($pattern, strip_tags($html), "{$url} ({$locale})");
            }
            $html = $this->get('/q/'.$sent->token.'?lang='.$locale)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression($pattern, strip_tags($html), "public ({$locale})");
        }

        $this->actingAs($admin)->getJson('/sales/quotes/'.$draft->id.'/search?q=spii')->assertOk()->assertJsonPath('0.number', 'LT-SPIIDER');
    }
}
