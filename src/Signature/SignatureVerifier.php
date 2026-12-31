<?php

declare(strict_types=1);

namespace Compleno\Signature;

interface SignatureVerifier
{
    /**
     * Verify a detached signature over the exact message bytes with the given public key, passed
     * as the bytes its configured base64 decodes to. Never throws — a malformed key or signature
     * is a `false`.
     */
    public function verify(string $message, string $signature, string $publicKey): bool;
}
