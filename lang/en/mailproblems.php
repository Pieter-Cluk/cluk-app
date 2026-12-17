<?php

// Mails that could not be delivered: the cause and what the account owner should check.
return [
    'causes' => [
        'unknown_mailbox' => 'The mailbox does not exist (any more).',
        'unknown_domain' => 'The part after the @ does not exist or takes no mail.',
        'mailbox_full' => 'Their mailbox is full.',
        'refused' => 'Their mail server refused our mail (spam filter or rules).',
        'too_big' => 'The mail was too large for their server.',
        'invalid' => 'This is not a valid email address.',
        'other' => 'The mail could not be delivered.',
    ],
    'todo' => [
        'unknown_mailbox' => 'Check the spelling. Has the person left the company? Ask the customer for the new address and change it on the card, or remove the contact.',
        'unknown_domain' => 'Check the part after the @ for a typo. Did the company change its name or website? Ask the customer for the right address and change it on the card.',
        'mailbox_full' => 'The address itself is fine. Let the customer know their mailbox is full, and click Unblock on the card in a few days.',
        'refused' => 'The address is probably right. Ask the customer (or their IT) to accept mails from cluk.live, then click Unblock on the card.',
        'too_big' => 'The address is fine: click Unblock on the card. For large files, send a download link instead.',
        'invalid' => 'Correct the address on the card (a typo, a space, two addresses in one field…).',
        'other' => 'Check the address with the customer and change it on the card, or click Unblock if it is right.',
    ],
    'why' => 'Why:',
    'check' => 'To check:',
    'mail_was' => 'The mail was: “:subject”',
    'mail' => [
        'subject' => '{1} A mail to one of your customers could not be delivered|[2,*] :n mails to your customers could not be delivered',
        'intro' => '{1} This address could not get our mail. It is blocked now: no more mails go to it until it is fixed.|[2,*] These :n addresses could not get our mail. They are blocked now: no more mails go to them until they are fixed.',
        'after' => 'Changing the address on the card, or clicking Unblock, ends the block and closes the red task.',
        'button' => 'Open my tasks',
    ],
];
