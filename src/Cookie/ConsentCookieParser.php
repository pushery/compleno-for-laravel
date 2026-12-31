<?php

declare(strict_types=1);

namespace Compleno\Cookie;

use Compleno\Signature\SignatureVerifier;
use Compleno\Support\ConsentCookieName;
use Compleno\Support\SignatureConfiguration;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use JsonException;

/**
 * Reads the first-party consent cookie from a request and returns a validated
 * ConsentPayload — or null when it is absent, malformed, or (in signed mode)
 * carries no valid signature. Three accepted shapes:
 *
 *  - unsigned: the raw plain JSON the loader writes first, so a visitor's choice
 *    stands even offline. Trusted only while `signature.required` is false.
 *  - control plane: `v1.<payload_b64url>.<sig_b64url>` — what the loader UPGRADES
 *    the cookie to once the control plane signs it. The signature covers the RAW
 *    JSON bytes, and the key is addressed by the payload's `kid` or, when it
 *    carries none, by `default`.
 *  - keyed:    `<payload_b64url>.<sig_b64url>` — this package's own shape, where
 *    the signature covers the payload SEGMENT and a `kid` is mandatory.
 *
 * The two signed shapes sign different bytes, which is why both exist here rather than
 * one being folded into the other. The control plane signs `json_encode($payload)`;
 * this package's own form signs the base64url text of it. Verifying either over the
 * other's bytes fails every time, so the shape decides the message and never the
 * reverse.
 *
 * Any failure resolves to null; the caller treats null as no consent.
 */
final readonly class ConsentCookieParser
{
    public function __construct(
        private Config $config,
        private SignatureVerifier $verifier,
    ) {}

    public function parse(Request $request): ?ConsentPayload
    {
        $raw = $request->cookie($this->cookieName());

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $payload = $this->parseShape($raw);

        // The tenant check runs here, once, for every shape. The signing key is platform-wide,
        // so a token minted for another property carries a genuine signature and verifies — it
        // answers a different question, and only the site comparison catches that.
        //
        // Placing the check per arm would leave it correct in the arm being read and absent from
        // the next shape added. One choke point covers every shape, including the unsigned
        // cookie; belongsToThisSite() states why that costs nothing.
        return $payload instanceof ConsentPayload && $this->belongsToThisSite($payload)
            ? $payload
            : null;
    }

    /**
     * Dispatch the raw cookie value to the arm that understands its shape.
     *
     * Shape selection only — every arm returns a payload that still has to clear the tenant
     * check in parse(). Split out so that check has exactly one place to be applied.
     */
    private function parseShape(string $raw): ?ConsentPayload
    {
        if (str_starts_with($raw, '{')) {
            return $this->signatureRequired() ? null : $this->parseUnsigned($raw);
        }

        // Matched BEFORE the keyed shape, and anchored on the literal `v1.` rather than on
        // "three segments". The version is a contract marker: a `v2` would mean the control
        // plane changed what it signs, and accepting it because the shape still parses is how
        // a package verifies a payload under rules that no longer hold.
        if (preg_match('/^v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $raw) === 1) {
            return $this->parseControlPlaneToken($raw);
        }

        if (preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $raw) === 1) {
            return $this->parseSigned($raw);
        }

        return null;
    }

    /**
     * Verify the control plane's `v1.<payload>.<signature>` token.
     *
     * The signature covers the decoded JSON, not the segment: `ConsentToken::sign()` passes
     * `json_encode($payload)` to `openssl_sign()` with SHA-384 and base64url-encodes the two
     * halves afterwards. Verified over the segment, every genuine token would fail, and it would
     * fail exactly the way a forged one does.
     */
    private function parseControlPlaneToken(string $token): ?ConsentPayload
    {
        [, $payloadSegment, $signatureSegment] = explode('.', $token, 3);

        $payloadJson = $this->base64UrlDecode($payloadSegment);
        $signature = $this->base64UrlDecode($signatureSegment);

        if ($payloadJson === null || $signature === null) {
            return null;
        }

        $payload = ConsentPayload::fromArray($this->decodeJson($payloadJson));

        if (! $payload instanceof ConsentPayload) {
            return null;
        }

        // A `kid` when the token carries one, `default` otherwise. The control plane runs a
        // single signing key today and emits no `kid`, so `default` is the address a kid-less
        // token resolves to — the same key slot `COMPLENO_SIGNATURE_PUBLIC_KEY` already fills.
        // Resolving to null when that slot is empty keeps this fail-closed: an unresolvable key
        // is "no consent", never "trust it anyway".
        $publicKey = $this->publicKey($payload->kid ?? 'default');

        if ($publicKey === null) {
            return null;
        }

        return $this->verifier->verify($payloadJson, $signature, $publicKey) ? $payload : null;
    }

    private function parseUnsigned(string $raw): ?ConsentPayload
    {
        return ConsentPayload::fromArray($this->decodeJson($raw));
    }

    private function parseSigned(string $token): ?ConsentPayload
    {
        [$payloadSegment, $signatureSegment] = explode('.', $token, 2);

        $payloadJson = $this->base64UrlDecode($payloadSegment);
        $signature = $this->base64UrlDecode($signatureSegment);

        if ($payloadJson === null || $signature === null) {
            return null;
        }

        $payload = ConsentPayload::fromArray($this->decodeJson($payloadJson));

        if (! $payload instanceof ConsentPayload || $payload->kid === null) {
            return null;
        }

        $publicKey = $this->publicKey($payload->kid);

        if ($publicKey === null) {
            return null;
        }

        // The signature is over the exact payload segment bytes as received.
        return $this->verifier->verify($payloadSegment, $signature, $publicKey) ? $payload : null;
    }

    /**
     * Does this token belong to the site this application is?
     *
     * The signing key is PLATFORM-WIDE, not per property, so a token issued for someone else's
     * site carries a genuine signature and verifies here perfectly. The cryptography is doing its
     * job; it answers a different question than the one that matters. Without this check a
     * visitor who accepted everything on any other Compleno site arrives carrying a cookie that
     * switches tracking on here — and the record produced in a dispute shows a valid signature.
     *
     * Consent is not a security boundary, and this is not about access: it is about not treating
     * a decision as given when it was never given for this site. The control plane guards its own
     * half of exactly this (`isConsistentBundle`: "site_id must match the requested site").
     *
     * Called once, from parse(), for every shape. A shape that carries no `site_id` is handled
     * by the first return below, so calling this from every arm refuses nothing that a narrower
     * placement would have accepted.
     *
     * It fails open in two named cases and nowhere else:
     *
     *  - the token carries no `site_id`. This package's own `<payload>.<sig>` form does not emit
     *    one, and neither does the plain-JSON cookie the loader writes first.
     *  - no `site_id` is configured locally. Such an installation renders no embed at all
     *    (fail-closed there), but it can still be handed a cookie; refusing here would turn a
     *    missing setting into a silent consent outage rather than a visible one.
     *
     * A Site-ID the property carried before a rotation matches as well, once it is listed in
     * `compleno.previous_site_ids`. A rotation asks no visitor again and leaves every signed cookie
     * naming the old ID, and the control plane signs nothing under an ID it has rotated away, so
     * a listed former ID names this property and no other.
     */
    private function belongsToThisSite(ConsentPayload $payload): bool
    {
        if ($payload->siteId === null) {
            return true;
        }

        $configured = $this->config->get('compleno.site_id');

        if (! is_string($configured) || trim($configured) === '') {
            return true;
        }

        // Trimmed on both sides for the same reason the embed trims: a trailing newline in a
        // .env value is invisible in every editor and would refuse every token on that host.
        $siteId = trim($payload->siteId);

        return array_any(
            [trim($configured), ...$this->previousSiteIds()],
            static fn (string $known): bool => hash_equals($known, $siteId),
        );
    }

    /**
     * The Site-IDs listed in `compleno.previous_site_ids`: a comma-separated string as the
     * environment gives it, or a list in a published config. Whitespace around each one is taken
     * off, and an entry that is empty or no string names no site.
     *
     * @return list<string>
     */
    private function previousSiteIds(): array
    {
        $configured = $this->config->get('compleno.previous_site_ids');

        $entries = match (true) {
            is_string($configured) => explode(',', $configured),
            is_array($configured) => $configured,
            default => [],
        };

        $siteIds = [];

        foreach ($entries as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $siteIds[] = trim($entry);
            }
        }

        return $siteIds;
    }

    private function publicKey(string $kid): ?string
    {
        $keys = $this->config->get('compleno.signature.public_keys');

        if (! is_array($keys) || ! isset($keys[$kid]) || ! is_string($keys[$kid])) {
            return null;
        }

        $decoded = base64_decode($keys[$kid], true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * @return mixed any value a JSON text can hold, or null where the text is no JSON; ConsentPayload::fromArray() narrows it
     */
    private function decodeJson(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Read by the same reader as the boot warning, so the two agree on a value that is not a
     * boolean. A cast would read the strings 'off' and 'no' as on.
     */
    private function signatureRequired(): bool
    {
        return SignatureConfiguration::required($this->config->get('compleno.signature.required'));
    }

    private function cookieName(): string
    {
        return ConsentCookieName::read($this->config->get('compleno.cookie.name'));
    }
}
