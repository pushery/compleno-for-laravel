<?php

declare(strict_types=1);

namespace Compleno\Cookie;

/**
 * The immutable, validated payload of the consent cookie. Mirrors exactly what
 * the loader writes — `{ material_hash, categories: {key: bool}, refused, ts }`
 * — plus the `site_id` of every token the control plane issues and a `kid`
 * naming the signing key. This package's own signed tokens always carry a `kid`;
 * the control plane's carry one only when its signing key has an id. `fromArray()`
 * rejects any wrong- or missing-typed field: a malformed payload is never
 * half-trusted, it is `null`.
 *
 * `siteId` is read but not enforced here. Whether a token belongs to the site of a
 * request is a question about that request, and this object knows nothing about
 * requests, so ConsentCookieParser owns that comparison. It needs the value: the
 * signing key is platform-wide, so a token issued for another site carries a
 * genuine signature, and only the site id tells the two apart.
 */
final readonly class ConsentPayload
{
    /**
     * @param  array<string, bool>  $categories  Non-essential categories only.
     */
    public function __construct(
        public string $materialHash,
        public array $categories,
        public bool $refused,
        public int $ts,
        public ?string $kid = null,
        public ?string $siteId = null,
    ) {}

    /**
     * @param  mixed  $data  the decoded JSON of a cookie, in whatever shape it arrived; this is the check that narrows it
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $materialHash = $data['material_hash'] ?? null;
        $categories = $data['categories'] ?? null;
        $ts = $data['ts'] ?? null;
        $refused = $data['refused'] ?? false;
        $kid = $data['kid'] ?? null;
        $siteId = $data['site_id'] ?? null;

        if (! is_string($materialHash) || ! is_array($categories) || ! is_int($ts) || ! is_bool($refused)) {
            return null;
        }

        // `is_int()` alone admits the whole 64-bit range, and `ts` is unauthenticated input in
        // the shipped default configuration: `signature.required` is false, so a visitor can
        // write this cookie from the browser console.
        //
        // The bound runs from the Unix epoch through the last millisecond of 9999. Outside it a
        // decision timestamp means nothing, and near PHP_INT_MAX it does harm:
        // `CarbonImmutable::createFromTimestampMs()` does an unguarded float modulo there, PHP
        // raises a warning, and Laravel's error handler turns it into an ErrorException. The
        // visitor would get a 500 on every request until the cookie is cleared. The error
        // surfaces at the first `decidedAt()` or `toArray()` call, and its stack trace names
        // neither the cookie nor this class.
        //
        // Checked here rather than where the value is formatted, because every call site that
        // reads `ts` would otherwise need its own guard. Out of range is malformed, and a
        // malformed payload is null, never half-trusted.
        if ($ts < 0 || $ts > 253402300799999) {
            return null;
        }

        if ($kid !== null && ! is_string($kid)) {
            return null;
        }

        // A non-string `site_id` is a malformed payload, not an absent one — refused rather
        // than coerced, so it can never be compared as the string "1" or "Array".
        if ($siteId !== null && ! is_string($siteId)) {
            return null;
        }

        $clean = [];

        foreach ($categories as $key => $value) {
            if (! is_string($key) || ! is_bool($value)) {
                return null;
            }

            $clean[$key] = $value;
        }

        return new self($materialHash, $clean, $refused, $ts, $kid, $siteId);
    }
}
