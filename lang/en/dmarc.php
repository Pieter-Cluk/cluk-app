<?php

// Mail health: DMARC reports of mail sent as cluk.live.
return [
    'title' => 'Mail health',
    'intro' => 'Mail providers (Google, Microsoft, Yahoo…) report every day which servers sent mail as :domain and whether it passed the SPF and DKIM checks. The platform reads these DMARC reports and only warns the admins when something fails. Last 30 days.',
    'kpi' => [
        'mails' => 'Mails reported',
        'reports' => '{1} from :n report|[0,*] from :n reports',
        'passed' => 'Passed',
        'passed_hint' => 'SPF or DKIM in order',
        'failing' => 'Failing servers',
        'failing_hint' => 'sending as CLUK without passing',
    ],
    'setting' => [
        'title' => 'DMARC setting (DNS)',
        'none' => 'No DMARC record found.',
        'change' => 'The reports still go to another address. Change the DMARC record at one.com so they reach the platform (:mailbox):',
        'ok' => 'The reports reach the platform (:mailbox).',
    ],
    'last' => 'Last report read: :when',
    'none_yet' => 'No report read yet.',
    'failing' => [
        'title' => 'Servers that failed',
        'hint' => 'These servers sent mail as cluk.live that did not pass SPF or DKIM. A service you use to send as cluk.live (invoicing, a newsletter tool, a website form) must be added to the SPF/DKIM settings. A server you do not recognise may be someone pretending to be CLUK; with p=none those mails are still delivered. Mail forwarded by a recipient also fails now and then: small numbers are normal.',
        'server' => 'Server',
        'mails' => 'Mails',
        'reported_by' => 'Reported by',
        'none' => 'Everything sent as cluk.live passed.',
    ],
    'by_org' => 'By provider',
    'mail' => [
        'subject' => 'Mail sent as cluk.live failed the checks',
        'intro' => 'Mail providers report mail sent as cluk.live from these servers that did not pass SPF or DKIM (last 7 days):',
        'count' => '{1} :n mail|[0,*] :n mails',
        'what' => 'Is it a service you use to send as cluk.live (invoicing, a newsletter tool…)? Then it must be added to the SPF/DKIM settings. Don’t you recognise it? Then someone may be pretending to be CLUK.',
        'button' => 'Open Mail health',
    ],
];
