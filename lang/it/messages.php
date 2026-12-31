<?php

declare(strict_types=1);

return [
    'noscript' => 'Questo sito utilizza i cookie. Attiva JavaScript per rivedere o modificare le tue preferenze di consenso.',

    'consent_required' => 'Questa pagina richiede il tuo consenso.',

    'install' => [
        'published' => 'config/compleno.php è stato pubblicato.',
        'kept' => 'Il file config/compleno.php esistente resta invariato. Usa --force per sovrascriverlo.',
        'steps' => [
            'site_id' => 'Imposta COMPLENO_SITE_ID nel tuo .env con il Site-ID pubblico della tua proprietà.',
            'directive' => 'Aggiungi @compleno nell\'<head> del tuo layout, il prima possibile, e @complenoNoscript subito dopo <body>.',
            'csp' => 'Nella tua Content-Security-Policy, consenti l\'host del loader in script-src e connect-src e l\'host di ingestion in connect-src. Passa un nonce a @compleno se ne usi uno. Senza nonce, aggiungi a script-src l\'hash sha256 dello stub di Consent Mode indicato nella sezione Content-Security-Policy del README.',
            'signature' => 'Per il gating lato server, configura la chiave pubblica P-384 in compleno.signature.',
        ],
    ],
];
