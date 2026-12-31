<?php

declare(strict_types=1);

namespace Compleno\Signature;

/**
 * Verifies an ECDSA signature on the curve P-384 with SHA-384 through OpenSSL. Asymmetric by
 * design: the consent-capture server signs with the private key, this package verifies with the
 * public key from config, so the host app never holds a shared secret.
 *
 * The signature is the DER form that `openssl_sign()` writes, and the public key is the DER
 * SubjectPublicKeyInfo of the point, uncompressed.
 */
final class P384Verifier implements SignatureVerifier
{
    /**
     * The first 24 bytes of every such public key on this curve, in hex. They name the algorithm
     * and the curve, and announce an uncompressed point.
     */
    private const string PUBLIC_KEY_HEADER = '3076301006072a8648ce3d020106052b8104002203620004';

    /**
     * The header above and the two coordinates of the point, 48 bytes each.
     */
    private const int PUBLIC_KEY_BYTES = 120;

    /**
     * Whether the bytes have the form of a public key on P-384, by their length and their header.
     * The point itself is not checked here: OpenSSL refuses one off the curve when it reads the key.
     */
    public static function isPublicKey(string $publicKey): bool
    {
        return strlen($publicKey) === self::PUBLIC_KEY_BYTES
            && str_starts_with(bin2hex($publicKey), self::PUBLIC_KEY_HEADER);
    }

    public function verify(string $message, string $signature, string $publicKey): bool
    {
        if (! self::isPublicKey($publicKey)) {
            return false;
        }

        // OpenSSL reads a public key as PEM: the same bytes in base64 between two frame lines.
        $label = 'PUBLIC KEY';
        $key = openssl_pkey_get_public(
            "-----BEGIN {$label}-----\n".chunk_split(base64_encode($publicKey), 64, "\n")."-----END {$label}-----\n"
        );

        // The key is read here rather than by openssl_verify(), which raises a warning on a key it
        // cannot read. The application would turn that warning into an exception, and a bad key
        // has to read as no consent.
        if ($key === false) {
            return false;
        }

        // Only 1 is a valid signature: 0 is a mismatch, and -1 and false are errors.
        return openssl_verify($message, $signature, $key, OPENSSL_ALGO_SHA384) === 1;
    }
}
