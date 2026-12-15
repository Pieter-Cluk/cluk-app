<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Finance\PreInvoice;
use App\Models\Role;
use App\Models\User;
use App\Services\Finance\OkiOki\UblInvoice;
use App\Services\Finance\PreInvoices;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Overdue invoices: a reminder tile for the accountant, and the interest proforma from the decision. */
class LatePaymentTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(int $daysLate): PreInvoice
    {
        $co = Company::create(['name' => 'Demo Production BV', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'nl', 'country' => 'BE',
            'vat_number' => 'BE0123456749', 'street' => 'Stationsstraat 1', 'postcode' => '9870', 'city' => 'Zulte']);

        return PreInvoice::create(['number' => 'R-PF-2026-'.random_int(1000, 9999), 'source_type' => 'rental', 'source_id' => 1, 'module' => 'dryhire', 'company_id' => $co->id, 'description' => 'Gala',
            'lines' => [], 'status' => 'sent', 'invoice_number' => 'INV-1140', 'net_cents' => 100000, 'vat_cents' => 21000, 'gross_cents' => 121000, 'vat_code' => '21', 'vat_rate_bp' => 2100,
            'invoice_date' => today()->subDays(30 + $daysLate), 'due_date' => today()->subDays($daysLate)]);
    }

    public function test_an_overdue_invoice_waits_on_the_dashboard_and_invoice_now_makes_the_interest_proforma(): void
    {
        Notification::fake();
        $this->seed(RoleSeeder::class);
        $boss = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);
        $pf = $this->invoice(73);

        $this->actingAs($boss, 'web')->get('/dashboard')->assertOk()->assertSee('Late payments to decide');
        $this->actingAs($boss, 'web')->post('/pre-invoicing/'.$pf->id.'/late', ['decision' => 'now'])->assertSessionHasNoErrors();

        $lp = PreInvoice::where('source_type', 'interest')->firstOrFail();
        $expected = (int) round(121000 * (float) config('afrit6.payment.statutory_rate') / 100 * 73 / 365);
        $this->assertSame($expected + (int) config('afrit6.payment.fixed_compensation'), $lp->net_cents);
        $this->assertSame([0, 'NS', 'check'], [$lp->vat_cents, $lp->vat_code, $lp->status]);
        $this->assertSame('LP-INV-1140', $lp->source_code);
        $this->assertStringContainsString('Verwijlinterest op factuur INV-1140 (73 dagen', $lp->lines[0]['d']);
        $this->assertSame($lp->id, $pf->fresh()->reminder->pre_invoice_made_id);
        $this->assertSame('monthly', $pf->fresh()->reminder->decision); // once started, it keeps going until paid
        $this->assertSame('E', UblInvoice::category($lp)[0]);
        $this->assertContains('vat_fits', array_column($lp->checks, 'key'));
        $this->actingAs($boss, 'web')->get('/dashboard')->assertOk()->assertDontSee('Late payments to decide');
        $this->actingAs($boss, 'web')->get(route('finance.index', ['pf' => $pf->id]))->assertOk()->assertSee('Interest proforma');

        // Deciding again does not make a second one.
        $this->actingAs($boss, 'web')->post('/pre-invoicing/'.$pf->id.'/late', ['decision' => 'now'])->assertSessionHasNoErrors();
        $this->assertSame(1, PreInvoice::where('source_type', 'interest')->count());
    }

    public function test_when_they_pay_the_interest_runs_until_the_payment(): void
    {
        Notification::fake();
        $this->seed(RoleSeeder::class);
        $boss = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);
        $pf = $this->invoice(10);
        PreInvoices::decide($pf, 'on_payment', null, $boss);
        $this->assertSame(0, PreInvoice::where('source_type', 'interest')->count());

        $this->travel(20)->days();
        PreInvoices::paid($pf->fresh(), $boss);
        $lp = PreInvoice::where('source_type', 'interest')->firstOrFail();
        $this->assertSame(30, $pf->fresh()->reminder->days);
        $this->assertSame((int) round(121000 * (float) config('afrit6.payment.statutory_rate') / 100 * 30 / 365) + (int) config('afrit6.payment.fixed_compensation'), $lp->net_cents);

        // Skip: nothing is made.
        $other = $this->invoice(5);
        PreInvoices::decide($other, 'skip', 'Good customer', $boss);
        $this->assertSame(1, PreInvoice::where('source_type', 'interest')->count());
    }

    public function test_an_earlier_invoice_with_a_part_payment_gets_interest_now_and_every_month_until_paid(): void
    {
        Notification::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->seed(RoleSeeder::class);
        $boss = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);
        $co = Company::create(['name' => 'Demo Club SAS', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'en', 'country' => 'FR', 'vat_number' => 'FR12345678901']);
        $rate = (float) config('afrit6.payment.statutory_rate');
        $fixed = (int) config('afrit6.payment.fixed_compensation');

        // Made before the app, 100 days late, 2,000 paid of 6,814.80.
        $this->actingAs($boss, 'web')->get('/pre-invoicing/earlier')->assertOk()->assertSee('Register an earlier invoice');
        $this->actingAs($boss, 'web')->post('/pre-invoicing/earlier', ['company_id' => $co->id, 'module' => 'dryhire', 'invoice_number' => 'INV-9104', 'invoice_date' => today()->subDays(130)->toDateString(),
            'due_date' => today()->subDays(100)->toDateString(), 'description' => 'Dry hire DJ gear', 'net' => '6814.80', 'vat' => '0', 'paid' => '2000', 'vat_code' => '0% 46/GO',
            'pdf' => \Illuminate\Http\UploadedFile::fake()->create('inv.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $pf = PreInvoice::where('invoice_number', 'INV-9104')->firstOrFail();
        $this->assertSame(['sent', 681480, 200000, 481480, 'earlier'], [$pf->status, $pf->gross_cents, $pf->paid_cents, $pf->openCents(), $pf->source_type]);
        $this->assertNull($pf->okioki_sent_at);
        $this->actingAs($boss, 'web')->get(route('finance.original', $pf))->assertOk();
        $this->actingAs($boss, 'web')->get(route('finance.index', ['pf' => $pf->id]))->assertOk()->assertSee('Invoice it now and every month until paid')->assertSee('still open');

        // Now and every month: the first one with the fixed compensation, on what is still open.
        $this->actingAs($boss, 'web')->post('/pre-invoicing/'.$pf->id.'/late', ['decision' => 'monthly'])->assertSessionHasNoErrors();
        $first = PreInvoice::where('source_type', 'interest')->firstOrFail();
        $this->assertSame((int) round(481480 * $rate / 100 * 100 / 365) + $fixed, $first->net_cents);
        $this->assertSame(0, PreInvoices::monthlyInterest()); // not a month yet

        // A month later: a new interest proforma for those days only, no second fixed compensation.
        $this->travel(31)->days();
        $this->assertSame(1, PreInvoices::monthlyInterest());
        $second = PreInvoice::where('source_type', 'interest_more')->firstOrFail();
        $this->assertSame((int) round(481480 * $rate / 100 * 31 / 365), $second->net_cents);
        $this->assertSame([0, 'NS'], [$second->vat_cents, $second->vat_code]);
        $this->assertStringContainsString('(31 days at', $second->lines[0]['d']);
        $this->assertFalse($second->chargesInterest()); // no interest on interest
        $this->assertSame(0, PreInvoices::monthlyInterest()); // once per month

        // Part payment 10 days later: interest up to then is invoiced on the old amount, after that on the rest.
        $this->travel(10)->days();
        $this->actingAs($boss, 'web')->post(route('finance.part', $pf), ['amount' => '1814.80'])->assertSessionHasNoErrors();
        $this->assertSame(300000, $pf->fresh()->openCents());
        $this->assertSame(2, PreInvoice::where('source_type', 'interest_more')->count());

        // Paid 5 days later: the last part up to the payment.
        $this->travel(5)->days();
        $this->actingAs($boss, 'web')->post(route('finance.paid', $pf))->assertSessionHasNoErrors();
        $last = PreInvoice::where('source_type', 'interest_more')->latest('id')->firstOrFail();
        $this->assertSame((int) round(300000 * $rate / 100 * 5 / 365), $last->net_cents);
        $this->travel(40)->days();
        $this->assertSame(0, PreInvoices::monthlyInterest());
        $this->assertSame(3, PreInvoice::where('source_type', 'interest_more')->count());

        // The main invoice is paid, the first interest invoice is not: no interest on it, but it is followed up.
        $first->update(['status' => 'sent', 'invoice_number' => 'INV-9200', 'due_date' => today()->subDays(5)]);
        $this->actingAs($boss, 'web')->get('/dashboard')->assertOk()->assertSee('Interest invoices not paid')->assertDontSee('Late payments to decide');
        $this->actingAs($boss, 'web')->get(route('finance.index', ['pf' => $first->id]))->assertOk()
            ->assertSee('Late-payment interest for invoice INV-9104')->assertSee('no more interest is added')->assertSee('No interest on interest')->assertDontSee('Save the decision');
        $this->actingAs($boss, 'web')->get(route('finance.index', ['pf' => $pf->id]))->assertOk()->assertSee('Interest invoices')->assertSee('INV-9200');
        $this->actingAs($boss, 'web')->post('/pre-invoicing/'.$first->id.'/late', ['decision' => 'monthly'])->assertStatus(409);
    }
}
