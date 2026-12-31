<?php

declare(strict_types=1);

return [
    // The text of the <noscript> element that @complenoNoscript renders, read by a visitor
    // whose browser runs no JavaScript.
    'noscript' => 'This site uses cookies. Enable JavaScript to review or change your consent preferences.',

    // The message of the 403 the consent middleware refuses a request with. Laravel's
    // default 403 page shows it to the visitor, and a request that expects JSON receives
    // it as `message`.
    'consent_required' => 'Your consent is required for this page.',

    // Output of the `compleno:install` command.
    'install' => [
        'published' => 'Published config/compleno.php.',
        'kept' => 'Kept the existing config/compleno.php. Pass --force to overwrite it.',
        'steps' => [
            'site_id' => 'Set COMPLENO_SITE_ID in your .env to your property\'s public Site-ID.',
            'directive' => 'Add @compleno to your layout\'s <head>, as early as possible, and @complenoNoscript right after <body>.',
            'csp' => 'In your Content-Security-Policy, allow the loader host in script-src and connect-src, and the ingestion host in connect-src. Pass a nonce to @compleno if you use one. Without nonces, add the Consent-Mode stub\'s sha256 hash from the README\'s Content-Security-Policy section to script-src.',
            'signature' => 'For server-side gating, configure the P-384 public key under compleno.signature.',
        ],
    ],
];
