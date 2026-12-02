<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Finance\PreInvoice;
use App\Models\Role;
use App\Models\Sales\Deal;
use App\Models\Social\Account;
use App\Models\Social\Daily;
use App\Models\User;
use App\Services\Reports\Reports;
use App\Support\Charts;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $this->seed(RoleSeeder::class);

        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id'), 'locale' => 'en', 'is_commercial' => true]);
    }

    private function invoice(Company $c, string $module, int $net, int $cost, string $date, string $no): void
    {
        PreInvoice::create(['number' => 'PF-'.$no, 'source_type' => 'manual', 'source_id' => 1, 'module' => $module, 'company_id' => $c->id, 'description' => 'x',
            'lines' => [], 'status' => 'paid', 'net_cents' => $net, 'cost_cents' => $cost, 'vat_cents' => 0, 'gross_cents' => $net, 'invoice_date' => $date]);
    }

    public function test_reports_are_for_people_with_the_right_only(): void
    {
        $sales = $this->user('sales');
        $this->actingAs($sales)->get('/reports')->assertForbidden();
        $this->actingAs($sales)->get('/dashboard')->assertOk()->assertDontSee('href="'.url('/reports').'"', false);
        $this->assertContains('reports.view', config('cluk.rights'));
        $this->assertFalse(Role::where('slug', 'manager')->first()->hasRight('reports.view'), 'off by default');

        $sales->extraRights()->create(['right' => 'reports.view']);
        $this->actingAs($sales->fresh())->get('/reports')->assertOk()->assertSee(__('reports.business.title'))->assertSee(__('reports.media.title'));
    }

    public function test_the_four_reports_on_screen_and_as_pdf(): void
    {
        $admin = $this->user('admin');
        $this->travelTo(now()->setDate(2026, 6, 15));
        $a = Company::create(['name' => 'Demo Agency BV', 'country' => 'BE', 'is_customer' => true, 'vat_regime' => 'auto', 'language' => 'en']);
        $b = Company::create(['name' => 'Demo Theatre vzw', 'country' => 'BE', 'is_customer' => true, 'vat_regime' => 'auto', 'language' => 'en']);
        $this->invoice($a, 'dryhire', 1_000_000, 400_000, '2026-02-10', '1');
        $this->invoice($b, 'factory', 500_000, 100_000, '2026-04-02', '2');
        $this->invoice($a, 'dryhire', 600_000, 300_000, '2025-02-10', '3');
        $this->invoice($a, 'dryhire', 900_000, 300_000, '2025-09-10', '4');
        Deal::create(['number' => Deal::nextNumber(), 'title' => 'Gala', 'module' => 'dryhire', 'stage' => 'won', 'company_id' => $a->id, 'owner_id' => $admin->id, 'value_cents' => 1_000_000, 'closed_at' => '2026-03-01']);
        Deal::create(['number' => Deal::nextNumber(), 'title' => 'Fair', 'module' => 'dryhire', 'stage' => 'lost', 'lost_reason' => 'price', 'company_id' => $b->id, 'owner_id' => $admin->id, 'value_cents' => 400_000, 'closed_at' => '2026-04-01']);
        Deal::create(['number' => Deal::nextNumber(), 'title' => 'Concert', 'module' => 'dryhire', 'stage' => 'proposal', 'company_id' => $b->id, 'owner_id' => $admin->id, 'value_cents' => 800_000, 'event_start' => '2026-08-20']);
        $fb = Account::create(['platform' => 'facebook', 'external_id' => '1', 'name' => 'CLUK', 'status' => 'connected']);
        Daily::create(['account_id' => $fb->id, 'date' => '2026-01-02', 'followers' => 1000, 'reach' => 50]);
        Daily::create(['account_id' => $fb->id, 'date' => '2026-06-10', 'followers' => 1250, 'reach' => 80]);

        // Business: revenue YTD €15.000 against €6.000 last year, margin 66,7%, forecast for the year.
        $this->actingAs($admin)->get('/reports/business')->assertOk()
            ->assertSee('€ 15.000')->assertSee('+150%')->assertSee('67%')->assertSee('Demo Agency BV')->assertSee('<svg', false)
            ->assertSee(__('reports.business.t_forecast', ['year' => 2026]));
        $fc = Reports::forecast(PreInvoice::all());
        $this->assertSame(1_500_000, $fc['actual_total']);
        $this->assertGreaterThan($fc['actual_total'], $fc['total'], 'the rest of the year adds last year × growth');
        $this->assertEqualsWithDelta(2.0, $fc['growth'], 0.001, 'growth is capped at ×2');

        // A custom period, and last year.
        $this->actingAs($admin)->get('/reports/business?p=custom&from=2026-04-01&to=2026-04-30')->assertOk()->assertSee('€ 5.000');
        $this->actingAs($admin)->get('/reports/business?p=last_year')->assertOk()->assertSee('€ 15.000'); // 2025: 6.000 + 9.000

        $this->actingAs($admin)->get('/reports/sales')->assertOk()->assertSee('50%')->assertSee(__('deals.lost_reasons.price'))->assertSee(__('reports.sales.t_ahead'));
        $this->actingAs($admin)->get('/reports/operations')->assertOk()->assertSee(__('reports.operations.t_next'));
        $this->actingAs($admin)->get('/reports/media')->assertOk()->assertSee('1.250')->assertSee('+250');

        @mkdir(storage_path('app/report-preview'), 0777, true); // TEMP preview for review
        foreach (Reports::KEYS as $k) {
            file_put_contents(storage_path('app/report-preview/'.$k.'.html'), $this->actingAs($admin)->get('/reports/'.$k)->getContent());
            file_put_contents(storage_path('app/report-preview/'.$k.'.pdf'), $this->actingAs($admin)->get('/reports/'.$k.'/pdf?p=ytd')->getContent());
        }
        foreach (Reports::KEYS as $k) {
            $r = $this->actingAs($admin)->get('/reports/'.$k.'/pdf?p=ytd')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $r->getContent());
            $this->assertStringContainsString('attachment; filename="CLUK-', $r->headers->get('Content-Disposition'));
        }
        $this->actingAs($admin)->get('/reports/other')->assertNotFound();
    }

    public function test_charts_are_drawn_to_scale(): void
    {
        $svg = Charts::bars(['Jan', 'Feb'], [['name' => 'Revenue', 'values' => [100_00, 300_00]]], ['money' => true]);
        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringContainsString('>€300<', $svg, 'the top tick is a round value the data reaches');
        $this->assertStringNotContainsString('ch-legend', $svg, 'one series: no legend');
        $lines = Charts::lines(['a', 'b', 'c'], [['name' => 'x', 'values' => [1, null, 3]], ['name' => 'y', 'values' => [2, 2, 2], 'dashed' => true]]);
        $this->assertStringContainsString('stroke-dasharray', $lines);
        $this->assertStringContainsString('ch-legend', $lines);
        $this->assertStringContainsString('data:image/svg+xml;base64,', Charts::embed($svg, true));
    }
}
