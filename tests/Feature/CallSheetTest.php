<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmailBlock;
use App\Models\Role;
use App\Models\Sales\SalesTask;
use App\Models\User;
use App\Services\Mail\Bounces;
use App\Services\Sales\CommercialTasks;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** A mail bounced: the account owner opens the call sheet from the task, asks the questions and saves the answers on the cards. */
class CallSheetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Company $co;

    private Contact $jo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->owner = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en', 'first_name' => 'Pieter']);
        $this->co = Company::create(['name' => 'Demo Events BV', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'nl',
            'country' => 'BE', 'street' => 'Kerkstraat 1', 'postcode' => '9000', 'city' => 'Gent', 'phone' => '+32 9 123 45 67', 'email' => 'info@demo-events.example', 'account_owner_id' => $this->owner->id]);
        $this->jo = Contact::create(['first_name' => 'Jo', 'last_name' => 'Peeters', 'email' => 'jo@demo-events.example', 'mobile' => '+32 470 12 34 56']);
        $this->co->contacts()->attach($this->jo->id, ['job_title' => 'Production manager']);
    }

    private function task(string $detail = '550 5.1.1 RESOLVER.ADR.RecipNotFound; not found'): SalesTask
    {
        Bounces::block('jo@demo-events.example', $detail, 'Merry Christmas');
        CommercialTasks::refresh();

        return SalesTask::where('kind', 'mail')->where('contact_id', $this->jo->id)->firstOrFail();
    }

    public function test_the_task_opens_a_call_sheet_in_the_customers_language(): void
    {
        $t = $this->task();
        $this->actingAs($this->owner)->get(route('salestasks.index', ['kind' => 'mail']))->assertOk()->assertSee(route('salestasks.call', $t), false)->assertSee('Call sheet');
        $this->actingAs($this->owner)->get(route('salestasks.call', $t))->assertOk()
            ->assertSee('Goedendag, u spreekt met Pieter van CLUK.')          // what to say, in Dutch (the customer's language)
            ->assertSee('Hello, this is Pieter from CLUK.')                    // and in the caller's own language
            ->assertSee('Werkt Jo Peeters nog bij Demo Events BV?')
            ->assertSee('Is uw adres nog altijd Kerkstraat 1, 9000 Gent?')
            ->assertSee('tel:+32470123456', false)
            ->assertSee('The mailbox does not exist (any more).');
    }

    public function test_the_new_address_is_saved_and_the_task_closes(): void
    {
        $t = $this->task();
        $this->actingAs($this->owner)->post(route('salestasks.call.save', $t), [
            'still' => 'yes', 'email' => 'Jo.Peeters@Demo-Events.example', 'mobile' => '+32 470 12 34 56', 'job_title' => 'Head of production',
            'co_email' => 'info@demo-events.example', 'postcode' => '9000', 'language' => 'nl', 'notes' => 'Invoices go to accounting@demo-events.example',
        ])->assertRedirect(route('salestasks.index', ['kind' => 'mail']))->assertSessionHas('status');
        $this->assertSame('jo.peeters@demo-events.example', $this->jo->fresh()->email);
        $this->assertSame('Head of production', $this->co->contacts()->first()->pivot->job_title);
        $this->assertStringContainsString('Invoices go to accounting@demo-events.example', $this->co->fresh()->notes);
        $this->assertFalse(SalesTask::open()->where('kind', 'mail')->exists(), 'the task is closed');
        $this->assertTrue(AuditLog::where('action', 'sales.call_sheet')->exists());
    }

    public function test_someone_who_left_is_replaced(): void
    {
        $t = $this->task();
        $this->actingAs($this->owner)->post(route('salestasks.call.save', $t), [
            'still' => 'no', 'remove_old' => '1', 'new_first_name' => 'An', 'new_last_name' => 'Wouters', 'new_email' => 'an@demo-events.example', 'new_job_title' => 'Production manager',
        ])->assertRedirect();
        $this->assertNull(Contact::find($this->jo->id), 'Jo worked only here: removed, as on the company card');
        $an = $this->co->contacts()->firstOrFail();
        $this->assertSame(['An Wouters', 'an@demo-events.example', 'Production manager'], [$an->name, $an->email, $an->pivot->job_title]);
        $this->assertFalse(SalesTask::open()->where('kind', 'mail')->exists());
    }

    public function test_a_full_mailbox_is_unblocked_when_they_fix_it(): void
    {
        $t = $this->task('552 5.2.2 Mailbox full');
        $this->actingAs($this->owner)->get(route('salestasks.call', $t))->assertOk()->assertSee('Uw mailbox lijkt vol te zitten.');
        $this->actingAs($this->owner)->post(route('salestasks.call.save', $t), ['still' => 'yes', 'email' => 'jo@demo-events.example', 'fixed' => '1'])->assertRedirect();
        $this->assertSame(0, EmailBlock::active()->count());
        $this->assertFalse(SalesTask::open()->where('kind', 'mail')->exists());
    }

    public function test_a_company_that_closed_is_archived_and_left_alone(): void
    {
        $t = $this->task();
        $this->actingAs($this->owner)->get(route('salestasks.call', $t))->assertOk()->assertSee('Demo Events BV has closed for good');
        $this->actingAs($this->owner)->post(route('salestasks.call.save', $t), ['outcome' => 'closed', 'closed_note' => 'Bankrupt since October'])
            ->assertRedirect(route('salestasks.index', ['kind' => 'mail']));
        $co = $this->co->fresh();
        $this->assertNotNull($co->archived_at);
        $this->assertStringContainsString('Company closed for good. Bankrupt since October', $co->notes);
        $this->assertFalse(SalesTask::open()->where('kind', 'mail')->exists(), 'no task for a closed company');
        $this->assertTrue(AuditLog::where('action', 'crm.company_archived')->exists());

        // Its contacts get no greetings or promotions any more.
        $this->assertArrayNotHasKey('jo@demo-events.example', \App\Services\Media\Messages::everyone());
        $this->assertArrayNotHasKey('info@demo-events.example', \App\Services\Media\Messages::everyone());
    }

    public function test_the_contact_can_be_picked_from_the_company(): void
    {
        // The general address bounced, but Jo uses it too: the call sheet picks Jo, and any other contact can be chosen.
        $this->jo->update(['email' => 'info@demo-events.example']);
        $an = Contact::create(['first_name' => 'An', 'last_name' => 'Wouters', 'email' => 'an@demo-events.example']);
        $this->co->contacts()->attach($an->id);
        Bounces::block('info@demo-events.example', '550 5.1.1 not found');
        CommercialTasks::refresh();
        $t = SalesTask::where('kind', 'mail')->whereNull('contact_id')->firstOrFail();
        $this->actingAs($this->owner)->get(route('salestasks.call', $t))->assertOk()
            ->assertSee('Werkt Jo Peeters nog bij Demo Events BV?')->assertSee('⚠ Jo Peeters', false)->assertSee(route('companies.contacts.edit', [$this->co, $this->jo]), false);
        $this->actingAs($this->owner)->get(route('salestasks.call', [$t, 'contact' => $an->id]))->assertOk()->assertSee('Werkt An Wouters nog bij Demo Events BV?');

        $this->actingAs($this->owner)->post(route('salestasks.call.save', $t), ['contact' => $this->jo->id, 'still' => 'yes', 'email' => 'jo@demo-events.example', 'co_email' => 'hello@demo-events.example'])->assertRedirect();
        $this->assertSame('jo@demo-events.example', $this->jo->fresh()->email);
        $this->assertSame('hello@demo-events.example', $this->co->fresh()->email);
        $this->assertFalse(SalesTask::open()->where('kind', 'mail')->exists());
    }

    public function test_the_mailing_that_bounced_is_sent_again_to_the_new_address(): void
    {
        $m = \App\Models\Media\Message::create(['kind' => 'greeting', 'title' => 'Christmas', 'status' => 'sent', 'subject' => ['en' => 'Merry Christmas', 'nl' => 'Vrolijk kerstfeest'],
            'body' => ['en' => 'Hi', 'nl' => 'Hallo'], 'sent_count' => 1]);
        \App\Models\Media\MessageSend::create(['message_id' => $m->id, 'email' => 'jo@demo-events.example', 'contact_id' => $this->jo->id, 'locale' => 'nl', 'status' => 'sent', 'sent_at' => now()->subHour()]);
        $t = $this->task();
        $this->actingAs($this->owner)->get(route('salestasks.call', $t))->assertOk()->assertSee('Send “Vrolijk kerstfeest” again to the corrected address', false);
        $this->actingAs($this->owner)->post(route('salestasks.call.save', $t), ['contact' => $this->jo->id, 'still' => 'yes', 'email' => 'jo.peeters@demo-events.example', 'resend' => '1'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'sent again to jo.peeters@demo-events.example'));
        $send = $m->sends()->where('email', 'jo.peeters@demo-events.example')->firstOrFail();
        $this->assertSame(['sent', 'nl', $this->jo->id], [$send->status, $send->locale, $send->contact_id]);
        Notification::assertSentOnDemand(\App\Notifications\MessageMail::class, fn ($n, $c, $to) => $to->routes['mail'] === 'jo.peeters@demo-events.example');
    }

    public function test_a_quote_that_bounced_is_shown_to_check_and_send_by_hand(): void
    {
        AuditLog::record('quote.sent', $this->co, ['to' => 'jo@demo-events.example', 'total' => '€ 1.200,00']);
        $t = $this->task();
        $this->actingAs($this->owner)->get(route('salestasks.call', $t))->assertOk()
            ->assertSee('The mail that came back:')->assertSee('Check if it is still correct, then send it again from there.')->assertDontSee('again to the corrected address');
    }
}
