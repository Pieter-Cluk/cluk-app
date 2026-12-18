<?php

// Mail health: DMARC reports of mail sent as cluk.live.
return [
    'title' => 'Santé des mails',
    'intro' => 'Les fournisseurs (Google, Microsoft, Yahoo…) signalent chaque jour quels serveurs ont envoyé des mails au nom de :domain et s’ils ont passé les contrôles SPF et DKIM. La plateforme lit ces rapports DMARC et ne prévient les admins qu’en cas de problème. 30 derniers jours.',
    'kpi' => [
        'mails' => 'Mails signalés',
        'reports' => '{1} dans :n rapport|[0,*] dans :n rapports',
        'passed' => 'Conformes',
        'passed_hint' => 'SPF ou DKIM en ordre',
        'failing' => 'Serveurs en échec',
        'failing_hint' => 'envoient au nom de CLUK sans passer',
    ],
    'setting' => [
        'title' => 'Réglage DMARC (DNS)',
        'none' => 'Aucun enregistrement DMARC trouvé.',
        'change' => 'Les rapports partent encore vers une autre adresse. Modifiez l’enregistrement DMARC chez one.com pour qu’ils arrivent à la plateforme (:mailbox) :',
        'ok' => 'Les rapports arrivent à la plateforme (:mailbox).',
    ],
    'last' => 'Dernier rapport lu : :when',
    'none_yet' => 'Aucun rapport lu pour l’instant.',
    'failing' => [
        'title' => 'Serveurs en échec',
        'hint' => 'Ces serveurs ont envoyé des mails au nom de cluk.live qui n’ont pas passé SPF ou DKIM. Un service que vous utilisez pour envoyer au nom de cluk.live (facturation, outil de newsletter, formulaire web) doit être ajouté aux réglages SPF/DKIM. Un serveur inconnu peut être quelqu’un qui se fait passer pour CLUK ; avec p=none ces mails sont encore délivrés. Un mail transféré par un destinataire échoue parfois aussi : de petits nombres sont normaux.',
        'server' => 'Serveur',
        'mails' => 'Mails',
        'reported_by' => 'Signalé par',
        'none' => 'Tout ce qui a été envoyé au nom de cluk.live est conforme.',
    ],
    'by_org' => 'Par fournisseur',
    'mail' => [
        'subject' => 'Des mails envoyés au nom de cluk.live ont échoué aux contrôles',
        'intro' => 'Les fournisseurs signalent des mails au nom de cluk.live venant de ces serveurs, sans SPF ni DKIM valable (7 derniers jours) :',
        'count' => '{1} :n mail|[0,*] :n mails',
        'what' => 'S’agit-il d’un service que vous utilisez pour envoyer au nom de cluk.live (facturation, outil de newsletter…) ? Il doit alors être ajouté aux réglages SPF/DKIM. Vous ne le reconnaissez pas ? Quelqu’un se fait peut-être passer pour CLUK.',
        'button' => 'Ouvrir Santé des mails',
    ],
];
