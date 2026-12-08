<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send any email
    | messages sent by your application. Alternative mailers may be setup
    | and used as needed; however, this mailer will be used by default.
    |
    */

    'default' => env('MAIL_MAILER', 'smtp'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers to be used while
    | sending an e-mail. You will specify which one you are using for your
    | mailers below. You are free to add additional mailers as required.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses",
    |            "postmark", "log", "array", "failover"
    |
    */

    'mailers' => [
        'smtp' => [
            'transport' => 'smtp',
            'host' => env('MAIL_HOST', 'smtp.mailgun.org'),
            'port' => env('MAIL_PORT', 587),
            'encryption' => env('MAIL_ENCRYPTION', 'tls'),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN'),
        ],

        /*
         * Website "Contact us" inbox. SMTP sign-in lives ONLY in .env (CONTACT_MAIL_*, each falling back to MAIL_*),
         * never in the database or Angular. Works with Gmail, Google Workspace, Hostinger or any SMTP host.
         * The RECIPIENT is not here: it comes from Nexsuz Information.
         */
        'contact' => [
            'transport' => 'smtp',
            'host' => env('CONTACT_MAIL_HOST', env('MAIL_HOST')),
            'port' => (int) env('CONTACT_MAIL_PORT', env('MAIL_PORT', 587)),
            'encryption' => env('CONTACT_MAIL_ENCRYPTION', env('MAIL_ENCRYPTION', 'tls')),
            'username' => env('CONTACT_MAIL_USERNAME', env('MAIL_USERNAME')),
            'password' => env('CONTACT_MAIL_PASSWORD', env('MAIL_PASSWORD')),
            // implicit TLS (smtps) for ssl, otherwise plain SMTP that upgrades with STARTTLS
            'scheme' => in_array(strtolower((string) env('CONTACT_MAIL_ENCRYPTION', env('MAIL_ENCRYPTION', 'tls'))), ['ssl', 'smtps'], true) ? 'smtps' : 'smtp',
            'timeout' => 15,
            'local_domain' => env('MAIL_EHLO_DOMAIN'),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'mailgun' => [
            'transport' => 'mailgun',
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all e-mails sent by your application to be sent from
    | the same address. Here, you may specify a name and address that is
    | used globally for all e-mails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', 'Example'),
    ],

    /* Sender of website inquiries: the authenticated mailbox (Gmail requires it to match the sign-in or an alias). */
    'contact_from' => [
        'address' => env('CONTACT_MAIL_FROM_ADDRESS', env('MAIL_FROM_ADDRESS')),
        'name' => env('CONTACT_MAIL_FROM_NAME', env('MAIL_FROM_NAME', 'Nexsuz Website')),
    ],

    /*
    | Contact Inquiries: reading visitors' email answers back from the business mailbox (IMAP, read-only).
    | The sign-in defaults to the contact SMTP mailbox; the host is derived from the SMTP host for Gmail and
    | Hostinger when CONTACT_IMAP_HOST is empty. Nothing here is ever sent to the browser except the host name.
    */
    'contact_imap' => [
        'enabled' => (bool) env('CONTACT_IMAP_ENABLED', true),
        'host' => env('CONTACT_IMAP_HOST'),
        'port' => (int) env('CONTACT_IMAP_PORT', 993),
        'encryption' => env('CONTACT_IMAP_ENCRYPTION', 'ssl'),          // ssl | tls | none
        'validate_cert' => (bool) env('CONTACT_IMAP_VALIDATE_CERT', true),
        'username' => env('CONTACT_IMAP_USERNAME', env('CONTACT_MAIL_USERNAME', env('MAIL_USERNAME'))),
        'password' => env('CONTACT_IMAP_PASSWORD', env('CONTACT_MAIL_PASSWORD', env('MAIL_PASSWORD'))),
        'mailbox' => env('CONTACT_IMAP_MAILBOX', 'INBOX'),
        'lookback_days' => (int) env('CONTACT_IMAP_LOOKBACK_DAYS', 7),   // how far back each check looks
    ],

    /*
    |--------------------------------------------------------------------------
    | Markdown Mail Settings
    |--------------------------------------------------------------------------
    |
    | If you are using Markdown based email rendering, you may configure your
    | theme and component paths here, allowing you to customize the design
    | of the emails. Or, you may simply stick with the Laravel defaults!
    |
    */

    'markdown' => [
        'theme' => 'default',

        'paths' => [
            resource_path('views/vendor/mail'),
        ],
    ],

];
