<?php

namespace Tests\Feature;

use App\Models\Afrit6\ServiceRequest;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse\Position;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A member's storage gets its exact shelf or pallet place: on the member card, or by scanning on the phone. */
class Afrit6StoragePlacesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Position::whereIn('code', ['GF5B1', 'GF5B2'])->update(['use' => 'afrit6']);
    }

    private function as(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('slug', $role)->value('id'), 'locale' => 'en']);
    }

    private function shelf(Member $m, array $attrs = []): ServiceRequest
    {
        return ServiceRequest::create($attrs + ['member_id' => $m->id, 'kind' => 'shelf', 'status' => 'confirmed', 'date' => today(), 'qty' => 1]);
    }

    public function test_staff_set_and_free_a_place_on_the_member_card(): void
    {
        $admin = $this->as('admin');
        $a = Member::factory()->active()->create(['locale' => 'en', 'reg_company_name' => 'Studio Noord']);
        $b = Member::factory()->active()->create(['locale' => 'en', 'reg_company_name' => 'Pixel Co']);
        $ra = $this->shelf($a);
        $rb = $this->shelf($b);
        $p1 = Position::byCode('GF5B1');
        $rental = Position::byCode('GA1B1');

        $this->actingAs($admin)->get('/afrit6-staff/members/'.$a->id)->assertOk()->assertSee('Storage places')->assertSee('No exact place yet.')->assertSee('GF5B1');
        $this->actingAs($admin)->post('/afrit6-staff/storage/'.$ra->id.'/places', ['position_id' => $p1->id])->assertRedirect();
        $this->assertSame(['GF5B1'], $ra->places()->pluck('code')->all());
        $this->assertTrue(AuditLog::where('action', 'afrit6.place_set')->exists());

        // Taken by A: not offered to B, and refused.
        $this->actingAs($admin)->get('/afrit6-staff/members/'.$b->id)->assertOk()->assertDontSee('<option value="'.$p1->id.'"', false);
        $this->actingAs($admin)->post('/afrit6-staff/storage/'.$rb->id.'/places', ['position_id' => $p1->id])->assertSessionHasErrors('place');
        $this->actingAs($admin)->post('/afrit6-staff/storage/'.$rb->id.'/places', ['position_id' => $rental->id])->assertSessionHasErrors('place');

        // Shown on the place and in the member's portal.
        $this->actingAs($admin)->get(route('locations.positions', ['floor' => 'G', 'row' => 'F', 'p' => 'GF5B1']))->assertOk()->assertSee('Studio Noord');
        $this->actingAs($a, 'member')->get('/afrit6/portal/services')->assertOk()->assertSee('Your place: GF5B1');

        $this->actingAs($admin)->delete('/afrit6-staff/storage/'.$ra->id.'/places/'.$p1->id)->assertRedirect();
        $this->assertSame(0, $ra->places()->count());
        $this->actingAs($admin)->post('/afrit6-staff/storage/'.$rb->id.'/places', ['position_id' => $p1->id])->assertSessionHasNoErrors();
    }

    public function test_places_are_billed_per_day_used_and_roll_into_the_next_month(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-30 09:00'));
        $admin = $this->as('admin');
        Position::byCode('GF5B1')->update(['kind' => 'pallet']);
        Position::byCode('GF5B2')->update(['kind' => 'shelf']);
        $m = Member::factory()->active()->create(['locale' => 'en', 'reg_company_name' => 'Be Loud']);
        $r = ServiceRequest::create(['member_id' => $m->id, 'kind' => 'pallet', 'status' => 'done', 'date' => '2026-11-01', 'qty' => 1]);
        $this->actingAs($admin)->post('/afrit6-staff/storage/'.$r->id.'/places', ['position_id' => Position::byCode('GF5B1')->id, 'from_on' => '2026-11-01'])->assertSessionHasNoErrors();
        // Shelf added later in the month: only its own days.
        $this->actingAs($admin)->post('/afrit6-staff/storage/'.$r->id.'/places', ['position_id' => Position::byCode('GF5B2')->id, 'from_on' => '2026-11-24'])->assertSessionHasNoErrors();
        $pallet = \App\Services\Afrit6\Pricing::dayPrice('pallet');
        $shelf = \App\Services\Afrit6\Pricing::dayPrice('shelf');

        $bill = (new \App\Services\Afrit6\StatementBuilder($m))->build(today());
        $lines = collect($bill['lines'])->keyBy('type');
        $this->assertSame(30, (int) $lines['pallet']['qty']);
        $this->assertSame(30 * $pallet, $lines['pallet']['amount_cents']);
        $this->assertSame(7, (int) $lines['shelf']['qty']);
        $this->assertSame(7 * $shelf, $lines['shelf']['amount_cents']);
        $this->assertStringContainsString('24 Nov – 30 Nov', $lines['shelf']['text']);
        $this->assertStringContainsString('GF5B2', $lines['shelf']['text']);

        // The month ends today: a notice on the dashboard, the statement comes tomorrow.
        $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('Afrit 6 contract month ends today')->assertSee('Be Loud');

        // Correct a start date, and free the pallet place on the 10th: billed up to and including that day.
        $this->actingAs($admin)->patch('/afrit6-staff/storage/'.$r->id.'/places/'.Position::byCode('GF5B2')->id, ['from_on' => '2026-11-25'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->delete('/afrit6-staff/storage/'.$r->id.'/places/'.Position::byCode('GF5B1')->id, ['until_on' => '2026-11-10'])->assertSessionHasNoErrors();
        $this->assertSame(['GF5B2'], $r->places()->pluck('code')->all());
        $lines = collect((new \App\Services\Afrit6\StatementBuilder($m))->build(today())['lines'])->keyBy('type');
        $this->assertSame(10, (int) $lines['pallet']['qty']);
        $this->assertSame(6, (int) $lines['shelf']['qty']);
        $this->actingAs($admin)->get('/afrit6-staff/members/'.$m->id)->assertOk()->assertSee('Freed recently:')->assertSee('GF5B1 (01/11 – 10/11)', false);

        // Next morning: the statement is in pre-invoicing and on the dashboard.
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 07:00'));
        $this->assertSame(1, \App\Services\Afrit6\Statements::monthly());
        $html = $this->actingAs($admin)->get('/dashboard')->assertOk()->assertSee('Afrit 6 statements to invoice')->assertSee('Invoice · do it now')->getContent();
        $this->assertMatchesRegularExpression('/db-hot[^>]*>\s*<b>\d+<\/b>\s*<span>Afrit 6 statements to invoice/', $html);

        // December: the shelf that is still in use rolls on by itself, the freed pallet place does not.
        $dec = collect((new \App\Services\Afrit6\StatementBuilder($m))->build(\Illuminate\Support\Carbon::parse('2026-12-15'))['lines']);
        $this->assertSame(['shelf'], $dec->pluck('type')->all());
        $this->assertSame(31, (int) $dec->first()['qty']);
    }

    public function test_ended_storage_frees_the_place(): void
    {
        $a = Member::factory()->active()->create();
        $b = Member::factory()->active()->create();
        $old = $this->shelf($a, ['status' => 'done', 'date' => today()->subMonth(), 'ends_on' => today()->subDay()]);
        $old->places()->attach(Position::byCode('GF5B1')->id);
        $this->assertNull(\App\Services\Afrit6\StoragePlaces::problem($this->shelf($b), Position::byCode('GF5B1')));
    }

    public function test_scanning_a_place_on_the_phone_sets_it_and_refuses_another_members_place(): void
    {
        $crew = $this->as('warehouse');
        $a = Member::factory()->active()->create(['reg_company_name' => 'Studio Noord']);
        $b = Member::factory()->active()->create();
        $ra = $this->shelf($a);
        $rb = $this->shelf($b);
        $this->actingAs($crew)->post('/w/afrit6/'.$ra->id.'/scan', ['code' => 'GF5B1'])->assertSessionHasNoErrors();
        $this->assertSame(['GF5B1'], $ra->places()->pluck('code')->all());
        $this->actingAs($crew)->post('/w/afrit6/'.$rb->id.'/scan', ['code' => 'GF5B1'])->assertSessionHasErrors('code');
        $this->actingAs($crew)->post('/w/afrit6/'.$rb->id.'/scan', ['code' => 'GF5B2'])->assertSessionHasNoErrors();
        $this->assertSame(['GF5B2'], $rb->places()->pluck('code')->all());
    }
}
