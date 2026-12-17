<?php

// Mails that could not be delivered: the cause and what the account owner should check.
return [
    'causes' => [
        'unknown_mailbox' => 'De mailbox bestaat niet (meer).',
        'unknown_domain' => 'Het deel na de @ bestaat niet of ontvangt geen mail.',
        'mailbox_full' => 'Hun mailbox zit vol.',
        'refused' => 'Hun mailserver weigerde onze mail (spamfilter of regels).',
        'too_big' => 'De mail was te groot voor hun server.',
        'invalid' => 'Dit is geen geldig e-mailadres.',
        'other' => 'De mail kon niet afgeleverd worden.',
    ],
    'todo' => [
        'unknown_mailbox' => 'Kijk de spelling na. Is de persoon vertrokken bij het bedrijf? Vraag de klant het nieuwe adres en pas het aan op de fiche, of verwijder de contactpersoon.',
        'unknown_domain' => 'Kijk het deel na de @ na op een tikfout. Veranderde het bedrijf van naam of website? Vraag de klant het juiste adres en pas het aan op de fiche.',
        'mailbox_full' => 'Het adres zelf is in orde. Laat de klant weten dat zijn mailbox vol zit en klik over een paar dagen op Deblokkeren op de fiche.',
        'refused' => 'Het adres klopt waarschijnlijk. Vraag de klant (of zijn IT) om mails van cluk.live toe te laten en klik dan op Deblokkeren op de fiche.',
        'too_big' => 'Het adres is in orde: klik op Deblokkeren op de fiche. Stuur grote bestanden voortaan als downloadlink.',
        'invalid' => 'Verbeter het adres op de fiche (een tikfout, een spatie, twee adressen in één veld…).',
        'other' => 'Kijk het adres na met de klant en pas het aan op de fiche, of klik op Deblokkeren als het juist is.',
    ],
    'why' => 'Waarom:',
    'check' => 'Na te kijken:',
    'mail_was' => 'De mail was: “:subject”',
    'mail' => [
        'subject' => '{1} Een mail aan een van je klanten kon niet afgeleverd worden|[2,*] :n mails aan je klanten konden niet afgeleverd worden',
        'intro' => '{1} Dit adres kon onze mail niet ontvangen. Het is nu geblokkeerd: er gaan geen mails meer naartoe tot het in orde is.|[2,*] Deze :n adressen konden onze mail niet ontvangen. Ze zijn nu geblokkeerd: er gaan geen mails meer naartoe tot ze in orde zijn.',
        'after' => 'Het adres aanpassen op de fiche, of op Deblokkeren klikken, heft de blokkering op en sluit de rode taak.',
        'button' => 'Open mijn taken',
    ],
];
