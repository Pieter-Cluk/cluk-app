<?php

// Mail health: DMARC reports of mail sent as cluk.live.
return [
    'title' => 'Mailgezondheid',
    'intro' => 'Mailproviders (Google, Microsoft, Yahoo…) melden elke dag welke servers mail verstuurden als :domain en of die door de SPF- en DKIM-controle kwam. Het platform leest die DMARC-rapporten en waarschuwt de admins enkel als er iets misgaat. Laatste 30 dagen.',
    'kpi' => [
        'mails' => 'Gemelde mails',
        'reports' => '{1} uit :n rapport|[0,*] uit :n rapporten',
        'passed' => 'In orde',
        'passed_hint' => 'SPF of DKIM in orde',
        'failing' => 'Servers met fouten',
        'failing_hint' => 'versturen als CLUK zonder controle',
    ],
    'setting' => [
        'title' => 'DMARC-instelling (DNS)',
        'none' => 'Geen DMARC-record gevonden.',
        'change' => 'De rapporten gaan nog naar een ander adres. Pas het DMARC-record aan bij one.com zodat ze bij het platform komen (:mailbox):',
        'ok' => 'De rapporten komen bij het platform aan (:mailbox).',
    ],
    'last' => 'Laatste rapport gelezen: :when',
    'none_yet' => 'Nog geen rapport gelezen.',
    'failing' => [
        'title' => 'Servers die niet door de controle kwamen',
        'hint' => 'Deze servers verstuurden mail als cluk.live die niet door SPF of DKIM kwam. Een dienst die je gebruikt om als cluk.live te mailen (facturatie, een nieuwsbrieftool, een websiteformulier) moet toegevoegd worden aan de SPF/DKIM-instellingen. Een server die je niet kent, kan iemand zijn die zich voordoet als CLUK; met p=none worden die mails nog afgeleverd. Mail die een ontvanger doorstuurt faalt soms ook: kleine aantallen zijn normaal.',
        'server' => 'Server',
        'mails' => 'Mails',
        'reported_by' => 'Gemeld door',
        'none' => 'Alles wat als cluk.live verstuurd werd, is in orde.',
    ],
    'by_org' => 'Per provider',
    'mail' => [
        'subject' => 'Mail verstuurd als cluk.live kwam niet door de controle',
        'intro' => 'Mailproviders melden mail als cluk.live van deze servers die niet door SPF of DKIM kwam (laatste 7 dagen):',
        'count' => '{1} :n mail|[0,*] :n mails',
        'what' => 'Is het een dienst die je gebruikt om als cluk.live te mailen (facturatie, een nieuwsbrieftool…)? Dan moet die toegevoegd worden aan de SPF/DKIM-instellingen. Ken je hem niet? Dan doet iemand zich misschien voor als CLUK.',
        'button' => 'Mailgezondheid openen',
    ],
];
