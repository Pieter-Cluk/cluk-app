<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Notifications\Confirmation;
use App\Services\Mail\DmarcReports;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** DMARC reports: read and kept; the admins hear only about servers that send failing mail as cluk.live. */
class DmarcReportsTest extends TestCase
{
    use RefreshDatabase;

    private function xml(string $id, array $rows): string
    {
        $recs = '';
        foreach ($rows as [$ip, $n, $dkim, $spf]) {
            $recs .= "<record><row><source_ip>$ip</source_ip><count>$n</count><policy_evaluated><disposition>none</disposition><dkim>$dkim</dkim><spf>$spf</spf></policy_evaluated></row>"
                ."<identifiers><header_from>cluk.live</header_from></identifiers><auth_results><dkim><domain>cluk.live</domain><result>$dkim</result></dkim><spf><domain>cluk.live</domain><result>$spf</result></spf></auth_results></record>";
        }

        return '<?xml version="1.0"?><feedback><report_metadata><org_name>google.com</org_name><email>noreply-dmarc-support@google.com</email><report_id>'.$id.'</report_id>'
            .'<date_range><begin>'.now()->subDay()->timestamp.'</begin><end>'.now()->timestamp.'</end></date_range></report_metadata>'
            .'<policy_published><domain>cluk.live</domain><p>none</p></policy_published>'.$recs.'</feedback>';
    }

    public function test_reports_are_read_zipped_or_gzipped_and_failures_are_reported_once(): void
    {
        $this->seed(RoleSeeder::class);
        Notification::fake();
        $admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id'), 'locale' => 'en']);

        // Microsoft 365 passes; an unknown server sends 6 mails as cluk.live that fail.
        $this->assertTrue(DmarcReports::store(gzencode($this->xml('r1', [['40.107.1.1', 120, 'pass', 'pass'], ['203.0.113.9', 6, 'fail', 'fail']]))));
        $zip = tempnam(sys_get_temp_dir(), 'z');
        $z = new \ZipArchive;
        $z->open($zip, \ZipArchive::OVERWRITE);
        $z->addFromString('google.com!cluk.live!1!2.xml', $this->xml('r2', [['40.107.1.2', 30, 'pass', 'fail']]));
        $z->close();
        $this->assertTrue(DmarcReports::store((string) file_get_contents($zip)));
        $this->assertFalse(DmarcReports::store(gzencode($this->xml('r1', []))), 'a report is kept once');
        $this->assertFalse(DmarcReports::store('not a report'));

        $this->assertSame([156, 150], [(int) DB::table('dmarc_reports')->sum('total'), (int) DB::table('dmarc_reports')->sum('passed')]);
        $this->assertSame([['ip' => '203.0.113.9', 'host' => null, 'count' => 6, 'orgs' => 'google.com']], DmarcReports::failing());

        $this->assertSame(1, DmarcReports::alert());
        Notification::assertSentTo($admin, Confirmation::class, fn ($n) => str_contains(implode(' ', $n->intro), '203.0.113.9') && str_contains(implode(' ', $n->intro), '6 mails'));
        $this->assertSame(0, DmarcReports::alert(), 'once a week per server');

        $this->actingAs($admin)->get(route('management.mail'))->assertOk()->assertSee('Mail health')->assertSee('96,2 %')->assertSee('203.0.113.9');
        $this->assertTrue(DmarcReports::isReport('Report domain: cluk.live Submitter: google.com Report-ID: 123'));
        $this->assertFalse(DmarcReports::isReport('Undeliverable: Merry Christmas'));
    }
}
