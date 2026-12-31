<?php

declare(strict_types=1);

namespace Compleno\Support;

use Compleno\Signature\P384Verifier;
use InvalidArgumentException;

/**
 * Answers two questions about the signature settings: is verification on, and can
 * this configuration ever grant consent to anybody?
 *
 * One combination has no valid interpretation. With `required` on and no usable
 * public key, a signed cookie can't be verified (no key resolves) and an unsigned one
 * is refused, so no cookie value grants anything to any visitor: `@consent` blocks
 * stay empty, gated routes abort, and `granted()` is always false.
 *
 * It fails in the safe direction, so no error ever points at it: the symptom is
 * "gating does not work", and the cause is a missing environment variable or a key in
 * a format the verifier cannot use. The other
 * three states (lenient, strict with a key, strict with a rotation map) are
 * deliberate, so this is the only one worth a warning.
 *
 * Pure functions of the values rather than a config reader, so each decision can be
 * tested on its own and only the caller needs an application around it.
 */
final class SignatureConfiguration
{
    /**
     * Whether signature verification is on, read from the value of `compleno.signature.required`.
     *
     * The cookie parser and the boot warning both read the switch here, so the two cannot
     * disagree about it. The shipped config hands over a boolean. A host that writes the value
     * into its published copy as `1` or `0` hands over an integer, which reads as a boolean: `0`
     * is off and any other integer on. A host whose copy reads the variable raw hands over its
     * string instead, and that string is read the way the shipped config reads the variable:
     * `1`, `true`, `on` and `yes` switch verification on, `0`, `false`, `off` and `no` switch it
     * off, in any case, and a missing or empty value keeps the shipped default, off. Any other
     * string is refused with an exception that names the setting, at the boot warning first, so
     * the application does not start on a value that switches nothing.
     *
     * @param  mixed  $value  what the configuration holds under compleno.signature.required, of any type a host's copy hands over
     *
     * @throws InvalidArgumentException for a string that names neither off nor on
     */
    public static function required(mixed $value): bool
    {
        if (is_int($value)) {
            return $value !== 0;
        }

        return EnvSwitch::read($value, false, 'compleno.signature.required');
    }

    /**
     * Whether the configuration can never grant consent, whatever cookie arrives.
     *
     * Both arguments are `mixed` on purpose. They come from config, config comes from
     * the environment, and a host can put anything there — a string, a null, a
     * scalar where a map belongs. Narrowing them here is the check; demanding narrow
     * types would push that job onto every caller.
     *
     * @param  mixed  $required  what the configuration holds under compleno.signature.required
     * @param  mixed  $publicKeys  what the configuration holds under compleno.signature.public_keys
     */
    public static function cannotEverGrant(mixed $required, mixed $publicKeys): bool
    {
        if (! self::required($required)) {
            return false;
        }

        // Not `=== []`. A non-array (a string from a malformed env, say) resolves no key
        // either, and calling that "configured" would let the loudest misconfiguration of
        // all pass silently.
        if (! is_array($publicKeys)) {
            return true;
        }

        // Dead when no slot can verify, so one good key anywhere in a rotation map is enough
        // to stay quiet.
        return ! array_any($publicKeys, self::canVerify(...));
    }

    /**
     * Whether a configured key could verify a signature at all: a string that decodes as
     * strict base64 to the form of a P-384 public key, the same reading the cookie parser and
     * the verifier apply. A key pasted in hex, a placeholder or base64 of anything else never
     * verifies a cookie, so it counts as no key.
     *
     * @param  mixed  $key  one value of compleno.signature.public_keys, which a host can set to anything
     */
    private static function canVerify(mixed $key): bool
    {
        if (! is_string($key)) {
            return false;
        }

        $decoded = base64_decode($key, true);

        return $decoded !== false && P384Verifier::isPublicKey($decoded);
    }
}
