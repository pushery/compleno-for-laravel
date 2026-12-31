<?php

declare(strict_types=1);

return [
    'noscript' => 'Este site usa cookies. Ativa o JavaScript para revisar ou alterar as tuas preferências de consentimento.',

    'consent_required' => 'Esta página precisa do teu consentimento.',

    'install' => [
        'published' => 'config/compleno.php foi publicado.',
        'kept' => 'O config/compleno.php existente mantém-se. Usa --force para o substituir.',
        'steps' => [
            'site_id' => 'Define COMPLENO_SITE_ID no teu .env com o Site-ID público da tua propriedade.',
            'directive' => 'Adiciona @compleno ao <head> do teu layout, o mais cedo possível, e @complenoNoscript logo a seguir a <body>.',
            'csp' => 'Na tua Content-Security-Policy, permite o host do loader em script-src e connect-src, e o host de ingestion em connect-src. Passa um nonce ao @compleno se usares um. Sem nonces, acrescenta a script-src o hash sha256 do stub de Consent Mode indicado na secção Content-Security-Policy do README.',
            'signature' => 'Para o gating no servidor, configura a chave pública P-384 em compleno.signature.',
        ],
    ],
];
