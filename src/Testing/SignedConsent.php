<?php

declare(strict_types=1);

namespace Compleno\Testing;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * A signed consent for the tests of an application: the value of the consent cookie in the form
 * Compleno issues once it has signed a decision, `v1.<payload>.<signature>`.
 *
 * The key that signs it is made for the running process and is none of Compleno's. Its public half
 * goes into the configuration of the application under test, so that the application accepts the
 * token. Use it in tests only.
 */
final class SignedConsent
{
    /** @var array{OpenSSLAsymmetricKey, string}|null the private key, and the public key in base64 as the configuration holds it */
    private static ?array $keyPair = null;

    /**
     * The value to send as the consent cookie, for example with `withUnencryptedCookie()`.
     *
     * The matching public key is added to `compleno.signature.public_keys`, under `$keyId` or under
     * `default`, and the other entries stay. `signature.required` and the Site-ID are left as they
     * are.
     *
     * @param  string  $siteId  the Site-ID the application under test has for the request
     * @param  array<string, bool>  $categories  each category with whether the visitor allowed it
     * @param  ?DateTimeInterface  $decidedAt  when the visitor decided, now where none is given
     * @param  ?string  $keyId  the `kid` the token names, none where none is given
     * @param  ?bool  $refused  what the token says about `refused`, taken as given; where none is given, true if no category but `essential` is allowed
     */
    public static function token(
        string $siteId,
        array $categories,
        ?DateTimeInterface $decidedAt = null,
        ?string $keyId = null,
        ?bool $refused = null,
    ): string {
        [$privateKey, $publicKey] = self::$keyPair ??= self::newKeyPair();

        $config = Container::getInstance()->make(Config::class);
        $publicKeys = $config->get('compleno.signature.public_keys');

        // array_replace() rather than a spread, which would renumber a numeric key id.
        $config->set('compleno.signature.public_keys', array_replace(
            is_array($publicKeys) ? $publicKeys : [],
            [$keyId ?? 'default' => $publicKey],
        ));

        // The fields of the control plane's token, in its order, without the optional `event_id`
        // of the server. `categories` is an object also when it is empty, and `essential` is no
        // decision, so it does not count against a refusal.
        $payload = [
            'site_id' => $siteId,
            'material_hash' => 'sha256:0000000000000000000000000000000000000000000000000000000000000000',
            'categories' => (object) $categories,
            'refused' => $refused ?? array_diff(array_keys($categories, true, true), ['essential']) === [],
            'ts' => CarbonImmutable::instance($decidedAt ?? CarbonImmutable::now())->getTimestampMs(),
        ];

        if ($keyId !== null) {
            $payload['kid'] = $keyId;
        }

        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = '';
        openssl_sign($json, $signature, $privateKey, OPENSSL_ALGO_SHA384);

        // The signature covers the JSON itself, not its base64url segment.
        return 'v1.'.self::base64Url($json).'.'.self::base64Url(is_string($signature) ? $signature : '');
    }

    /**
     * A key pair on P-384: the private key OpenSSL signs with, and the public key as the base64 of
     * its DER form, which is the body of its PEM.
     *
     * @return array{OpenSSLAsymmetricKey, string}
     */
    private static function newKeyPair(): array
    {
        $privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']) ?: throw new RuntimeException('OpenSSL made no key pair on P-384.');
        $pem = (openssl_pkey_get_details($privateKey) ?: [])['key'] ?? null;

        return [$privateKey, str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n"], '', is_string($pem) ? $pem : '')];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
