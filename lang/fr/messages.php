<?php

declare(strict_types=1);

return [
    'noscript' => 'Ce site utilise des cookies. Active JavaScript pour consulter ou modifier tes préférences de consentement.',

    'consent_required' => 'Cette page nécessite ton consentement.',

    'install' => [
        'published' => 'config/compleno.php a été publié.',
        'kept' => 'Le fichier config/compleno.php existant est conservé. Ajoute --force pour le remplacer.',
        'steps' => [
            'site_id' => 'Définis COMPLENO_SITE_ID dans ton .env avec le Site-ID public de ta propriété.',
            'directive' => 'Ajoute @compleno dans le <head> de ta mise en page, le plus tôt possible, et @complenoNoscript juste après <body>.',
            'csp' => 'Dans ta Content-Security-Policy, autorise l\'hôte du loader dans script-src et connect-src, et l\'hôte d\'ingestion dans connect-src. Passe un nonce à @compleno si tu en utilises un. Sans nonces, ajoute à script-src le hash sha256 du stub Consent Mode indiqué dans la section Content-Security-Policy du README.',
            'signature' => 'Pour le gating côté serveur, configure la clé publique P-384 dans compleno.signature.',
        ],
    ],
];
