<?php

declare(strict_types=1);

return [
    'noscript' => 'Diese Website verwendet Cookies. Aktiviere JavaScript, um deine Einwilligung zu prüfen oder zu ändern.',

    'consent_required' => 'Für diese Seite ist deine Einwilligung nötig.',

    'install' => [
        'published' => 'config/compleno.php wurde veröffentlicht.',
        'kept' => 'Die vorhandene config/compleno.php bleibt, wie sie ist. Mit --force überschreibst du sie.',
        'steps' => [
            'site_id' => 'Trage COMPLENO_SITE_ID in deiner .env als öffentliche Site-ID deiner Property ein.',
            'directive' => 'Füge @compleno so früh wie möglich in den <head> deines Layouts ein und @complenoNoscript direkt nach <body>.',
            'csp' => 'Erlaube in deiner Content-Security-Policy den Loader-Host in script-src und connect-src und den Ingestion-Host in connect-src. Übergib @compleno bei Bedarf eine Nonce. Ohne Nonces nimm den sha256-Hash des Consent-Mode-Stubs aus dem Abschnitt Content-Security-Policy im README in script-src auf.',
            'signature' => 'Für serverseitiges Gating hinterlege den öffentlichen P-384-Schlüssel unter compleno.signature.',
        ],
    ],
];
