<?php

// Mails that could not be delivered: the cause and what the account owner should check.
return [
    'causes' => [
        'unknown_mailbox' => 'La boîte mail n’existe pas (ou plus).',
        'unknown_domain' => 'La partie après le @ n’existe pas ou ne reçoit pas de mail.',
        'mailbox_full' => 'Leur boîte mail est pleine.',
        'refused' => 'Leur serveur a refusé notre mail (filtre anti-spam ou règles).',
        'too_big' => 'Le mail était trop lourd pour leur serveur.',
        'invalid' => 'Ce n’est pas une adresse e-mail valable.',
        'other' => 'Le mail n’a pas pu être remis.',
    ],
    'todo' => [
        'unknown_mailbox' => 'Vérifiez l’orthographe. La personne a-t-elle quitté la société ? Demandez la nouvelle adresse au client et changez-la sur la fiche, ou supprimez le contact.',
        'unknown_domain' => 'Vérifiez la partie après le @ (faute de frappe ?). La société a-t-elle changé de nom ou de site ? Demandez la bonne adresse au client et changez-la sur la fiche.',
        'mailbox_full' => 'L’adresse elle-même est bonne. Prévenez le client que sa boîte est pleine et cliquez sur Débloquer sur la fiche dans quelques jours.',
        'refused' => 'L’adresse est sans doute bonne. Demandez au client (ou à son informatique) d’accepter les mails de cluk.live, puis cliquez sur Débloquer sur la fiche.',
        'too_big' => 'L’adresse est bonne : cliquez sur Débloquer sur la fiche. Pour les gros fichiers, envoyez plutôt un lien de téléchargement.',
        'invalid' => 'Corrigez l’adresse sur la fiche (faute de frappe, espace, deux adresses dans un champ…).',
        'other' => 'Vérifiez l’adresse avec le client et changez-la sur la fiche, ou cliquez sur Débloquer si elle est correcte.',
    ],
    'why' => 'Pourquoi :',
    'check' => 'À vérifier :',
    'mail_was' => 'Le mail était : « :subject »',
    'mail' => [
        'subject' => '{1} Un mail à un de vos clients n’a pas pu être remis|[2,*] :n mails à vos clients n’ont pas pu être remis',
        'intro' => '{1} Cette adresse n’a pas pu recevoir notre mail. Elle est bloquée : plus aucun mail n’y part tant qu’elle n’est pas corrigée.|[2,*] Ces :n adresses n’ont pas pu recevoir notre mail. Elles sont bloquées : plus aucun mail n’y part tant qu’elles ne sont pas corrigées.',
        'after' => 'Changer l’adresse sur la fiche, ou cliquer sur Débloquer, lève le blocage et ferme la tâche rouge.',
        'button' => 'Ouvrir mes tâches',
    ],
];
