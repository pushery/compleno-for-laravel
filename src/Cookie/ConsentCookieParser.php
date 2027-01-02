<?php

declare(strict_types=1);

namespace Compleno\Cookie;

use Compleno\Signature\SignatureVerifier;
use Compleno\Support\ConsentAge;
use Compleno\Support\ConsentCookieName;
use Compleno\Support\CurrentSite;
use Compleno\Support\Settings;
use Compleno\Support\SignatureConfiguration;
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
 * A decision that names a site which is not the request's, or whose `ts` no longer counts today (see
 * ConsentAge), is no decision of this visitor either. Neither is a control plane token that names
 * no site.
 *
 * Any failure resolves to null; the caller treats null as no consent.
 */
final readonly class ConsentCookieParser
{
    public function __construct(
        private SignatureVerifier $verifier,
        private CurrentSite $currentSite,
    ) {}

    public function parse(Request $request): ?ConsentPayload
    {
        $raw = $request->cookie($this->cookieName());

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $payload = $this->parseShape($raw);

        // The tenant check and the age check run here, once, for every shape. The signing key is
        // platform-wide, so a token minted for another property carries a genuine signature and
        // verifies — it answers a different question, and only the site comparison catches that.
        // A signature does not expire either: it says who recorded a decision, not that the
        // decision still holds, so only the age check catches an old one.
        //
        // Placing a check per arm would leave it correct in the arm being read and absent from
        // the next shape added. One choke point covers every shape, including the unsigned
        // cookie; it compares only a cookie that names a site, so the others lose nothing by it.
        return $payload instanceof ConsentPayload
            && $this->belongsToThisSite($payload, $request)
            && ConsentAge::counts($payload->ts, Settings::get('compleno.cookie.max_age_days'))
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

        // The control plane writes the site into every token it signs, so a `v1` token that names
        // none is none of its.
        if (! $payload instanceof ConsentPayload || $payload->siteId === null) {
            return null;
        }

        // A `kid` when the token carries one, `default` otherwise. The control plane names a
        // `kid` once a key id is set there, and such a token is verified with the entry of that
        // id only, never with `default`. Resolving to null when the entry is missing keeps this
        // fail-closed: an unresolvable key is "no consent", never "trust it anyway".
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
     * Does this decision belong to the site of this request?
     *
     * The signing key is platform-wide, not per property, so a token issued for someone else's
     * site carries a genuine signature and verifies here perfectly. The cryptography is doing its
     * job; it answers a different question than the one that matters. Without this check a
     * visitor who accepted everything on any other Compleno site arrives carrying a cookie that
     * switches tracking on here — and the record produced in a dispute shows a valid signature.
     *
     * Consent is not a security boundary, and this is not about access: it is about not treating
     * a decision as given when it was never given for this site. The control plane guards its own
     * half of exactly this (`isConsistentBundle`: "site_id must match the requested site").
     *
     * A cookie that names a site counts only where CurrentSite names the same one, by its current
     * Site-ID or by one it carried before a rotation, so a request without a site counts no such
     * cookie. A rotation asks no visitor again and leaves every signed cookie naming the old ID, and
     * the control plane signs nothing under an ID it has rotated away, so a listed former ID names
     * this property and no other. A cookie that names no site is not compared: the plain JSON the
     * loader writes first and this package's own `<payload>.<sig>` form carry none.
     */
    private function belongsToThisSite(ConsentPayload $payload, Request $request): bool
    {
        if ($payload->siteId === null) {
            return true;
        }

        // Trimmed like the Site-IDs it is compared with.
        $siteId = trim($payload->siteId);

        return array_any(
            $this->currentSite->ids($request),
            static fn (string $known): bool => hash_equals($known, $siteId),
        );
    }

    private function publicKey(string $kid): ?string
    {
        $keys = Settings::get('compleno.signature.public_keys');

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
        return SignatureConfiguration::required(Settings::get('compleno.signature.required'));
    }

    private function cookieName(): string
    {
        return ConsentCookieName::read(Settings::get('compleno.cookie.name'));
    }
}
