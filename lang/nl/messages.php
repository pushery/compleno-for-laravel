<?php

declare(strict_types=1);

return [
    'noscript' => 'Deze website gebruikt cookies. Schakel JavaScript in om je toestemmingsvoorkeuren te bekijken of te wijzigen.',

    'consent_required' => 'Voor deze pagina is je toestemming nodig.',

    'install' => [
        'published' => 'config/compleno.php is gepubliceerd.',
        'kept' => 'Het bestaande config/compleno.php blijft behouden. Gebruik --force om het te overschrijven.',
        'steps' => [
            'site_id' => 'Stel COMPLENO_SITE_ID in je .env in op de openbare Site-ID van je property.',
            'directive' => 'Voeg @compleno zo vroeg mogelijk toe aan de <head> van je layout, en @complenoNoscript direct na <body>.',
            'csp' => 'Sta de loader-host toe in script-src en connect-src van je Content-Security-Policy, en de ingestion-host in connect-src. Geef @compleno een nonce door als je die gebruikt. Zonder nonces voeg je de sha256-hash van de Consent Mode-stub uit de sectie Content-Security-Policy van de README toe aan script-src.',
            'signature' => 'Voor server-side gating stel je de publieke P-384-sleutel in onder compleno.signature.',
        ],
    ],
];
