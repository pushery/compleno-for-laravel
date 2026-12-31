<?php

declare(strict_types=1);

return [
    'noscript' => 'Este sitio utiliza cookies. Activa JavaScript para revisar o cambiar tus preferencias de consentimiento.',

    'consent_required' => 'Esta página requiere tu consentimiento.',

    'install' => [
        'published' => 'Se ha publicado config/compleno.php.',
        'kept' => 'Se conserva el config/compleno.php existente. Usa --force para sobrescribirlo.',
        'steps' => [
            'site_id' => 'Define COMPLENO_SITE_ID en tu .env con el Site-ID público de tu propiedad.',
            'directive' => 'Añade @compleno al <head> de tu plantilla, lo antes posible, y @complenoNoscript justo después de <body>.',
            'csp' => 'En tu Content-Security-Policy, permite el host del loader en script-src y connect-src, y el host de ingestion en connect-src. Pasa un nonce a @compleno si usas uno. Sin nonces, añade a script-src el hash sha256 del stub de Consent Mode que figura en la sección Content-Security-Policy del README.',
            'signature' => 'Para el gating en el servidor, configura la clave pública P-384 en compleno.signature.',
        ],
    ],
];
