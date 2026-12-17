<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\EmailBlock;
use App\Models\Media\Message;
use App\Models\Media\MessageSend;
use App\Models\Member;
use App\Models\Role;
use App\Models\Sales\SalesTask;
use App\Models\User;
use App\Models\Web\CustomerAccount;
use App\Notifications\Confirmation;
use App\Services\Mail\Bounces;
use App\Services\Mail\MailProblems;
use App\Services\Media\Messages;
use App\Services\Sales\CommercialTasks;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Tests\TestCase;

/** Greetings (e.g. Christmas) to every address we have; mails that fail are explained to the account owner. */
class MailingGreetingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
        Http::preventStrayRequests();
        $this->admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en', 'email' => 'pieter@cluk.live']);
        $this->owner = User::factory()->create(['role_id' => Role::where('slug', 'sales')->value('id'), 'locale' => 'en', 'first_name' => 'Kevin']);
    }

    protected function tearDown(): void
    {
        Messages::$deliverUsing = null;
        parent::tearDown();
    }

    private function company(array $a = []): Company
    {
        return Company::create($a + ['name' => 'Demo Events BV', 'is_customer' => true, 'is_supplier' => false, 'vat_regime' => 'auto', 'language' => 'nl', 'account_owner_id' => $this->owner->id]);
    }

    /** A customer with a general address and two contacts, a member, a website account, someone who unsubscribed and a blocked address. */
    private function people(): Company
    {
        $co = $this->company(['email' => 'Info@Demo-Events.example']);
        $co->contacts()->attach(Contact::create(['first_name' => 'Jo', 'last_name' => 'Peeters', 'email' => 'jo@demo-events.example'])->id);
        $co->contacts()->attach(Contact::create(['first_name' => 'An', 'last_name' => 'Wouters', 'email' => 'an@demo-events.example'])->id);
        Contact::create(['first_name' => 'Ana', 'email' => 'ana@demo.example', 'promo_opt_out' => true]);
        Contact::create(['first_name' => 'Typo', 'email' => 'not an address']);
        Contact::create(['first_name' => 'Gone', 'email' => 'gone@old.example']);
        Bounces::block('gone@old.example', '550 5.1.1 user unknown');
        EmailBlock::query()->update(['notified_at' => now()]);
        Member::factory()->active()->create(['email' => 'lien@studio.example', 'locale' => 'nl']);
        CustomerAccount::create(['email' => 'web@theatre.example', 'password' => 'secret-pass-1', 'first_name' => 'Wim', 'last_name' => 'Claes', 'status' => 'active', 'locale' => 'fr']);

        return $co;
    }

    public function test_greetings_go_to_every_address_once(): void
    {
        $co = $this->people();
        $list = Messages::everyone();
        ksort($list);
        $this->assertSame(['an@demo-events.example', 'info@demo-events.example', 'jo@demo-events.example', 'lien@studio.example', 'web@theatre.example'], array_keys($list));
        $this->assertSame($co->id, $list['info@demo-events.example']['company_id']);
        $this->assertSame('nl', $list['info@demo-events.example']['locale']);
        $this->assertSame('fr', $list['web@theatre.example']['locale']);

        // The ready-made Christmas text, in four languages; {name} disappears neatly for a company's general address.
        $this->actingAs($this->admin)->post(route('messages.greeting_draft'))->assertRedirect();
        $m = Message::kind('greeting')->firstOrFail();
        $this->assertStringContainsString('Prettige feestdagen', $m->subject['nl']);
        $this->assertSame('Merry Christmas and a happy '.now()->addMonth()->year.'!', Messages::fill($m->subject['en'], []));
        $this->actingAs($this->admin)->get(route('messages.index', ['kind' => 'greeting']))->assertOk()->assertSee('Start from our Christmas text')->assertSee('5 people on the list now');

        // Unsubscribing from a mail to the general address: that address gets no promotions or greetings any more.
        $send = MessageSend::create(['message_id' => $m->id, 'email' => 'info@demo-events.example', 'company_id' => $co->id, 'locale' => 'nl', 'status' => 'sent']);
        $this->post(URL::signedRoute('messages.unsubscribe', ['list' => 'promo', 'send' => $send->id]))->assertOk();
        $this->assertTrue((bool) $co->fresh()->promo_opt_out);
        $this->assertArrayNotHasKey('info@demo-events.example', Messages::everyone());
    }

    public function test_a_refused_address_is_blocked_and_the_owner_is_told_what_to_check(): void
    {
        $this->people();
        $busy = 0;
        Messages::$deliverUsing = function (MessageSend $s) use (&$busy) {
            if ($s->email === 'an@demo-events.example') {
                throw new RuntimeException('ErrorInvalidRecipients: At least one recipient is not valid.');
            }
            if ($s->email === 'web@theatre.example' && $busy++ === 0) {
                throw new RuntimeException('429 Too Many Requests: the mailbox is throttled, try again later.');
            }
        };
        $this->actingAs($this->admin)->post(route('messages.greeting_draft'));
        $m = Message::kind('greeting')->firstOrFail();
        $this->actingAs($this->admin)->post(route('messages.send', $m))->assertSessionHasNoErrors();

        $status = fn (string $email) => $m->sends()->where('email', $email)->value('status');
        $this->assertSame('sent', $status('jo@demo-events.example'));
        $this->assertSame('failed', $status('an@demo-events.example'));
        $this->assertSame('queued', $status('web@theatre.example'), 'a passing problem: tried again later');
        $this->assertSame(1, $m->sends()->where('email', 'web@theatre.example')->value('attempts'));
        $this->assertSame('sending', $m->fresh()->status);

        // The refused address is blocked; the account owner gets one mail saying what to check, and a red task.
        $b = EmailBlock::active()->where('email', 'an@demo-events.example')->firstOrFail();
        $this->assertSame(['invalid', 'invalid', $m->id], [$b->reason, $b->cause, $b->message_id]);
        Notification::assertSentTo($this->owner, Confirmation::class, fn ($n) => str_contains(implode(' ', $n->intro), 'an@demo-events.example')
            && str_contains(implode(' ', $n->intro), 'Demo Events BV · An Wouters') && str_contains(implode(' ', $n->intro), 'Correct the address on the card'));
        $this->assertSame(0, MailProblems::notify(), 'told once');
        $task = SalesTask::where('kind', 'mail')->firstOrFail();
        $this->assertSame([$this->owner->id, 'invalid'], [$task->owner_id, $task->data['cause']]);

        // The next round sends the rest; the report shows what happened.
        Messages::work();
        $this->assertSame('sent', $status('web@theatre.example'));
        $this->assertSame('sent', $m->fresh()->status);
        $this->actingAs($this->admin)->get(route('messages.edit', $m))->assertOk()
            ->assertSee('Delivery')->assertSee('4 sent')->assertSee('1 refused')->assertSee('an@demo-events.example')->assertSee('This is not a valid email address.')->assertSee('Kevin');
    }

    public function test_a_bounce_is_explained_to_the_account_owner_in_their_language(): void
    {
        $this->owner->update(['locale' => 'nl']);
        $co = $this->company();
        $co->contacts()->attach(Contact::create(['first_name' => 'Jo', 'last_name' => 'Peeters', 'email' => 'jo@demo-events.example'])->id);
        $body = "Your message to jo@demo-events.example couldn't be delivered.\nRemote server returned '550 5.1.1 RESOLVER.ADR.RecipNotFound; not found'";
        $this->assertSame(1, Bounces::handle('Undeliverable: Merry Christmas', 'postmaster@outlook.com', $body));
        $this->assertSame('unknown_mailbox', EmailBlock::firstOrFail()->cause);

        $this->assertSame(1, MailProblems::notify());
        Notification::assertSentTo($this->owner, Confirmation::class, fn ($n) => str_contains($n->subject, 'kon niet afgeleverd worden')
            && str_contains(implode(' ', $n->intro), 'Is de persoon vertrokken bij het bedrijf?') && str_contains(implode(' ', $n->intro), 'Merry Christmas'));

        CommercialTasks::refresh();
        $this->actingAs($this->owner)->get(route('salestasks.index', ['who' => 'me']))->assertOk()->assertSee('De mailbox bestaat niet (meer).');
        $this->actingAs($this->admin)->get(route('companies.show', $co))->assertOk()->assertSee('Has the person left the company?');

        // Who switched these mails off in "My preferences" only has the task.
        $this->owner->update(['notify' => ['mail_bounce' => false]]);
        Contact::create(['first_name' => 'An', 'email' => 'an@demo-events.example'])->companies()->attach($co->id);
        Bounces::block('an@demo-events.example', '550 5.1.1 not found');
        MailProblems::notify();
        Notification::assertSentToTimes($this->owner, Confirmation::class, 1);
        $this->assertNotNull(EmailBlock::where('email', 'an@demo-events.example')->value('notified_at'));
    }

    public function test_the_causes(): void
    {
        $cases = [
            "Remote server returned '550 5.1.1 RESOLVER.ADR.RecipNotFound; not found'" => 'unknown_mailbox',
            '552 5.2.2 The email account that you tried to reach is over quota' => 'mailbox_full',
            '550 5.7.1 Message rejected as spam by Content Filtering' => 'refused',
            "Remote server returned '554 5.4.4 SMTPSEND.DNS.NonExistentDomain; nonexistent domain'" => 'unknown_domain',
            'Host or domain name not found. Name service error' => 'unknown_domain',
            '552 5.3.4 Message size exceeds fixed maximum message size' => 'too_big',
            'Something odd happened' => 'other',
        ];
        foreach ($cases as $text => $cause) {
            $this->assertSame($cause, MailProblems::cause($text), $text);
        }
        $this->assertSame('invalid', MailProblems::cause('ErrorInvalidRecipients', 'invalid'));
        $this->assertTrue(MailProblems::permanent('ErrorInvalidRecipients: At least one recipient is not valid.'));
        $this->assertFalse(MailProblems::permanent('cURL error 28: Operation timed out'));
        $this->assertFalse(MailProblems::permanent('Microsoft Graph token failed: invalid_client'));
    }
}
