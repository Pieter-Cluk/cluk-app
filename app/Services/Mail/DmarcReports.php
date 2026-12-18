<?php

namespace App\Services\Mail;

use App\Models\User;
use App\Notifications\Confirmation;
use App\Support\InLocale;
use App\Support\StaffMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Throwable;
use ZipArchive;

/**
 * DMARC aggregate reports (rua): mail providers send a daily XML report (zip or gz attachment) of the mail they
 * received "from" cluk.live: which server sent it, how many, and whether SPF and DKIM passed. The platform reads
 * them from its own mailbox (DMARC record rua=mailto:noreply@cluk.live), keeps the figures (Management › Mail
 * health) and mails the admins only when a server sends mail as cluk.live that fails the checks.
 */
class DmarcReports
{
    /** Failing mails from one server within 7 days before the admins are warned (forwarded mail fails now and then). */
    public const ALERT_MIN = 5;

    public static function mailbox(): string
    {
        return (string) (config('cluk.dmarc_mailbox') ?: config('mail.from.address'));
    }

    /** Read new reports from the mailbox (every hour). */
    public static function scan(): int
    {
        if (config('mail.default') !== 'microsoft-graph' || Cache::get('bounces.no_access')) {
            return 0;
        }
        $box = self::mailbox();
        $since = Carbon::parse(Cache::get('dmarc.since', now()->subDays(14)->toIso8601String()));
        $n = 0;
        try {
            $token = Bounces::token();
            $base = 'https://graph.microsoft.com/v1.0/users/'.rawurlencode($box);
            $url = $base.'/mailFolders/inbox/messages';
            $query = ['$filter' => 'receivedDateTime ge '.$since->copy()->utc()->format('Y-m-d\TH:i:s\Z'), '$orderby' => 'receivedDateTime asc',
                '$top' => 100, '$select' => 'id,subject,receivedDateTime,hasAttachments'];
            $last = $since;
            $first = $url;
            $page0 = false;
            for ($page = 0; $page < 10 && $url; $page++) {
                $r = Http::withToken($token)->timeout(20)->get($url, ($page === 0 || $page0) ? $query : []);
                $page0 = false;
                if (! $r->successful()) {
                    Log::warning('Reading DMARC reports failed', ['status' => $r->status()]);
                    break;
                }
                foreach ($r->json('value', []) as $m) {
                    $last = Carbon::parse($m['receivedDateTime']);
                    if (empty($m['hasAttachments']) || ! self::isReport((string) ($m['subject'] ?? ''))) {
                        continue;
                    }
                    $att = Http::withToken($token)->timeout(30)->get($base.'/messages/'.rawurlencode($m['id']).'/attachments');
                    foreach ($att->json('value', []) as $a) {
                        if (! empty($a['contentBytes'])) {
                            $n += self::store((string) base64_decode($a['contentBytes']), (string) ($a['name'] ?? '')) ? 1 : 0;
                        }
                    }
                }
                Cache::forever('dmarc.since', $last->toIso8601String()); // progress kept, also if the run is cut off
                // Microsoft gives no next page for a filtered, sorted list: ask again from the last mail read.
                $url = $r->json('@odata.nextLink') ?: (count($r->json('value', [])) >= 100 ? $first : null);
                if ($url === $first) {
                    $query['$filter'] = 'receivedDateTime ge '.$last->copy()->utc()->format('Y-m-d\\TH:i:s\\Z');
                    $page0 = true;
                }
            }
            Cache::forever('dmarc.since', $last->copy()->addSecond()->toIso8601String());
            Cache::put('dmarc.status', 'ok', 86400 * 2);
            if ($n) {
                self::alert();
            }
        } catch (Throwable $e) {
            Log::warning('Reading DMARC reports failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        return $n;
    }

    public static function isReport(string $subject): bool
    {
        return (bool) preg_match('/report domain|dmarc|aggregate report/i', $subject);
    }

    /** Unpack (zip, gzip or plain XML) and keep one report; false when it is not a report or already known. */
    public static function store(string $raw, string $name = ''): bool
    {
        $xml = self::unpack($raw);
        if ($xml === null) {
            return false;
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if (! $doc || ! isset($doc->report_metadata)) {
            return false;
        }
        $org = mb_substr(trim((string) $doc->report_metadata->org_name), 0, 120) ?: 'unknown';
        $rid = mb_substr(trim((string) $doc->report_metadata->report_id), 0, 190) ?: sha1($xml);
        if (DB::table('dmarc_reports')->where('org', $org)->where('report_id', $rid)->exists()) {
            return false;
        }
        $rows = [];
        foreach ($doc->record as $rec) {
            $pe = $rec->row->policy_evaluated;
            $dkim = strtolower((string) $pe->dkim);
            $spf = strtolower((string) $pe->spf);
            $rows[] = [
                'source_ip' => mb_substr((string) $rec->row->source_ip, 0, 45), 'count' => (int) $rec->row->count,
                'disposition' => mb_substr((string) $pe->disposition, 0, 20) ?: null, 'dkim' => $dkim ?: null, 'spf' => $spf ?: null,
                'aligned' => $dkim === 'pass' || $spf === 'pass',
                'header_from' => mb_substr((string) $rec->identifiers->header_from, 0, 190) ?: null,
                'dkim_domain' => mb_substr((string) ($rec->auth_results->dkim[0]->domain ?? ''), 0, 190) ?: null,
                'spf_domain' => mb_substr((string) ($rec->auth_results->spf[0]->domain ?? ''), 0, 190) ?: null,
            ];
        }
        $range = $doc->report_metadata->date_range;
        DB::transaction(function () use ($org, $rid, $doc, $range, $rows) {
            $id = DB::table('dmarc_reports')->insertGetId([
                'org' => $org, 'report_id' => $rid, 'domain' => mb_substr((string) $doc->policy_published->domain, 0, 120) ?: null,
                'begins_at' => isset($range->begin) ? Carbon::createFromTimestamp((int) $range->begin) : null,
                'ends_at' => isset($range->end) ? Carbon::createFromTimestamp((int) $range->end) : null,
                'total' => array_sum(array_column($rows, 'count')), 'passed' => array_sum(array_map(fn ($r) => $r['aligned'] ? $r['count'] : 0, $rows)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($rows as $r) {
                DB::table('dmarc_records')->insert($r + ['dmarc_report_id' => $id]);
            }
        });

        return true;
    }

    private static function unpack(string $raw): ?string
    {
        if (str_starts_with($raw, "PK\x03\x04")) {
            if (! class_exists(ZipArchive::class)) {
                return null;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'dmarc');
            file_put_contents($tmp, $raw);
            $zip = new ZipArchive;
            $xml = null;
            if ($zip->open($tmp) === true) {
                for ($i = 0; $i < $zip->numFiles && $xml === null; $i++) {
                    if (str_ends_with(strtolower((string) $zip->getNameIndex($i)), '.xml') && $zip->statIndex($i)['size'] < 20_000_000) {
                        $xml = $zip->getFromIndex($i) ?: null;
                    }
                }
                $zip->close();
            }
            @unlink($tmp);

            return $xml;
        }
        if (str_starts_with($raw, "\x1f\x8b")) {
            $xml = @gzdecode($raw, 20_000_000);

            return $xml === false ? null : $xml;
        }

        return str_contains($raw, '<feedback') ? $raw : null;
    }

    /** Servers that sent failing mail as cluk.live in the last 7 days. @return array<int, array{ip: string, host: ?string, count: int, orgs: string}> */
    public static function failing(int $days = 7): array
    {
        return DB::table('dmarc_records')->join('dmarc_reports', 'dmarc_reports.id', '=', 'dmarc_records.dmarc_report_id')
            ->where('dmarc_records.aligned', false)->where('dmarc_reports.ends_at', '>=', now()->subDays($days))
            ->groupBy('dmarc_records.source_ip')->selectRaw('dmarc_records.source_ip as ip, sum(dmarc_records.count) as n, max(dmarc_records.host) as host')
            ->orderByDesc('n')->get()
            ->map(fn ($r) => ['ip' => $r->ip, 'host' => $r->host ?: self::host($r->ip), 'count' => (int) $r->n,
                'orgs' => DB::table('dmarc_records')->join('dmarc_reports', 'dmarc_reports.id', '=', 'dmarc_records.dmarc_report_id')
                    ->where('dmarc_records.source_ip', $r->ip)->where('dmarc_records.aligned', false)->distinct()->pluck('org')->implode(', ')])
            ->all();
    }

    /** The name of a sending server (reverse DNS), remembered for a week. */
    public static function host(string $ip): ?string
    {
        if (app()->runningUnitTests() || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        return Cache::remember('dmarc.host.'.$ip, 604800, function () use ($ip) {
            $h = @gethostbyaddr($ip);
            $h = $h && $h !== $ip ? mb_substr($h, 0, 190) : null;
            DB::table('dmarc_records')->where('source_ip', $ip)->whereNull('host')->update(['host' => $h]);

            return $h;
        });
    }

    /** Warn the admins once a week per server that sends failing mail as cluk.live. */
    public static function alert(): int
    {
        $new = array_filter(self::failing(), fn ($s) => $s['count'] >= self::ALERT_MIN && Cache::add('dmarc.alerted.'.$s['ip'], 1, 604800));
        if (! $new) {
            return 0;
        }
        $sent = 0;
        foreach (User::where('status', User::STATUS_ACTIVE)->whereHas('role', fn ($q) => $q->where('slug', 'admin'))->get() as $u) {
            $loc = $u->locale ?: 'en';
            $mail = InLocale::run($loc, fn () => new Confirmation(
                subject: __('dmarc.mail.subject'),
                greeting: __('mails.hello', ['name' => $u->first_name]),
                intro: array_merge([__('dmarc.mail.intro')], array_map(fn ($s) => '**'.($s['host'] ?: $s['ip']).'** ('.$s['ip'].') — '
                    .trans_choice('dmarc.mail.count', $s['count'], ['n' => $s['count']]).' · '.$s['orgs'], array_values($new))),
                next: [__('dmarc.mail.what')],
                button: [__('dmarc.mail.button'), route('management.mail')],
            ));
            $sent += StaffMail::send($u, 'mail_health', $mail->locale($loc)) ? 1 : 0;
        }

        return $sent;
    }

    /** Figures for Management › Mail health. */
    public static function summary(int $days = 30): array
    {
        $reports = DB::table('dmarc_reports')->where('ends_at', '>=', now()->subDays($days));
        $total = (int) (clone $reports)->sum('total');
        $passed = (int) (clone $reports)->sum('passed');
        $byOrg = (clone $reports)->groupBy('org')->selectRaw('org, sum(total) as total, sum(passed) as passed, count(*) as reports')->orderByDesc('total')->get();
        $record = null;
        try {
            $txt = app()->runningUnitTests() ? [] : (dns_get_record('_dmarc.'.self::domain(), DNS_TXT) ?: []);
            $record = collect($txt)->pluck('txt')->first(fn ($t) => str_starts_with((string) $t, 'v=DMARC1'));
        } catch (Throwable) {
        }

        return [
            'total' => $total, 'passed' => $passed, 'rate' => $total ? round(100 * $passed / $total, 1) : null,
            'reports' => (int) (clone $reports)->count(), 'by_org' => $byOrg, 'failing' => self::failing($days),
            'record' => $record, 'mailbox' => self::mailbox(), 'domain' => self::domain(),
            'rua_ok' => $record ? str_contains(strtolower($record), 'mailto:'.strtolower(self::mailbox())) : null,
            'last' => DB::table('dmarc_reports')->max('created_at'),
        ];
    }

    public static function domain(): string
    {
        return substr(strrchr(self::mailbox(), '@') ?: '@cluk.live', 1);
    }
}
