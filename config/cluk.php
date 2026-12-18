<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Languages
    |--------------------------------------------------------------------------
    | Languages offered in the app and on documents. More follow later
    | (the documents will need 14 languages).
    */

    // Staff without Microsoft 365 sign in with a code sent to an address on this domain.
    'staff_email_domain' => env('STAFF_EMAIL_DOMAIN', 'cluk.live'),

    // A blind copy of every mail to customers and other outside people (empty: none). See App\\Support\\MailCopy.
    'mail_copy' => env('MAIL_COPY_TO', 'info@cluk.live'),
    // Shared mailbox for requests: every mail there (sent or forwarded) becomes an item in Sales › Incoming.
    'requests_mailbox' => env('REQUESTS_MAILBOX', 'requests@cluk.live'),
    // DMARC reports (rua) are read from this mailbox; empty = the sending mailbox (noreply@).
    'dmarc_mailbox' => env('DMARC_MAILBOX'),

    // Backups (database + uploaded files): a folder outside the website.
    'backup_path' => env('BACKUP_PATH', storage_path('backups')),
    // A copy of every backup in Microsoft 365 (OneDrive of this person, folder below). Empty = no copy.
    'backup_offsite_user' => env('BACKUP_OFFSITE_USER'),
    'backup_offsite_folder' => env('BACKUP_OFFSITE_FOLDER', 'CLUK app backups'),

    'locales' => [
        'en' => 'English',
        'nl' => 'Nederlands',
        'fr' => 'Français',
        'es' => 'Español',
    ],

    /*
    |--------------------------------------------------------------------------
    | Modules and access levels
    |--------------------------------------------------------------------------
    | Each role gets a level per module; a person can get a different level
    | for one module (an override). The menu only shows modules with level > 0.
    */

    'levels' => [
        0 => 'none',
        1 => 'view',
        2 => 'edit',
        3 => 'manage',
    ],

    'modules' => [
        'companies',   // Companies & contacts
        'sales',       // Quotes & sales (rental quotes, product sales, deals)
        'purchasing',  // Purchasing and sub-hire
        'dryhire',     // Dry-hire items & assets
        'warehouse',   // Warehouse
        'factory',     // Cluk Factory
        'afrit6',      // Afrit 6 (co-working)
        'preinvoice',  // Pre-invoicing / finance
        'settings',    // Users & settings
    ],

    /*
    |--------------------------------------------------------------------------
    | Extra rights
    |--------------------------------------------------------------------------
    | Rights on top of the module levels. Given per role, and per person.
    */

    'rights' => [
        'afrit6.approve_members',
        'afrit6.door_codes',
        'afrit6.manage_members',
        'companies.see_health',
        'equipment.website',
        'finance.see_margins',
        'finance.send_to_okioki',
        'finance.vat_treatment',
        'gdpr.export_erase',
        'help.manage',
        'meetings.see_all',
        'orders.approve',
        'products.classify',
        'reports.view',
        'sales.approve_low_margin',
        'sales.edit_items',
        'social.connect',
        'social.publish',
        'users.manage',
        'wall.screens',
        'warehouse.build_checks',
        'warehouse.release_repair',
        'warehouse.setup_locations',
        'warehouse.sign_delivery',
        'warehouse.write_off',
        'website.edit',
    ],

];
