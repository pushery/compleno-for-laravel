<?php

declare(strict_types=1);

namespace Compleno\Loader;

use Compleno\Support\CurrentSite;
use Compleno\Support\Settings;
use Illuminate\Contracts\Translation\Translator;

/**
 * Renders the @compleno embed: the consent default stub for Google Consent Mode v2
 * and Microsoft UET (every signal denied before any tag can load) followed by the
 * central Compleno loader script, carrying only the public Site-ID (never a
 * secret). Fail-closed —
 * for a request without a Site-ID it renders nothing tracking-related.
 *
 * The embed belongs in the <head> and holds only what a <head> may hold. The
 * localized <noscript> message is rendered apart, by renderNoscript() for the
 * directive @complenoNoscript at the start of the <body>: a <noscript> inside the
 * <head> may contain only link, style and meta elements, and text there ends the
 * head for any parser that runs without scripting, so the title, meta tags and
 * links written after the embed would be read as part of the body.
 */
final readonly class LoaderEmbed
{
    /**
     * Consent Mode v2 signals, all denied by default except the always-on
     * security storage. Set synchronously so they take effect before any Google
     * tag loads (the EU user-consent policy).
     *
     * @var array<string, string>
     */
    private const array CONSENT_DEFAULTS = [
        'ad_storage' => 'denied',
        'ad_user_data' => 'denied',
        'ad_personalization' => 'denied',
        'analytics_storage' => 'denied',
        'functionality_storage' => 'denied',
        'personalization_storage' => 'denied',
        'security_storage' => 'granted',
    ];

    /**
     * Microsoft UET Consent Mode, which reads one signal. Set beside the Google defaults, so a UET
     * tag keeps ad storage off until the loader sends the visitor's choice, and also when the
     * loader does not run at all.
     *
     * @var array<string, string>
     */
    private const array UET_DEFAULTS = [
        'ad_storage' => 'denied',
    ];

    /**
     * The loader's address when the configured base is empty, blank or not text. It is the
     * address `config/compleno.php` ships, and a test holds the two equal.
     */
    private const string DEFAULT_LOADER_BASE_URL = 'https://cdn.compleno.com';

    /**
     * Where Compleno accepts consent decisions, named in the policy when the configured address is
     * empty, blank or not text. It is the address `config/compleno.php` ships, and a test holds the
     * two equal.
     */
    private const string DEFAULT_INGEST_URL = 'https://ingest.compleno.com';

    public function __construct(
        private Translator $translator,
        private CurrentSite $currentSite,
    ) {}

    /**
     * Render the embed for the <head>. Pass a CSP nonce to place it on both script tags.
     */
    public function render(?string $nonce = null): string
    {
        $siteId = $this->siteId();

        if ($siteId === null) {
            return '';
        }

        $nonceAttribute = $nonce !== null && $nonce !== ''
            ? ' nonce="'.$this->escape($nonce).'"'
            : '';

        return $this->consentModeStub($nonceAttribute)
            .$this->loaderScript($siteId, $nonceAttribute);
    }

    /**
     * Render the localized <noscript> message for the start of the <body>. Like the embed, it
     * renders nothing without a usable Site-ID, because no consent is managed then.
     */
    public function renderNoscript(): string
    {
        if ($this->siteId() === null) {
            return '';
        }

        return '<noscript>'.$this->escape($this->noscriptMessage()).'</noscript>';
    }

    /**
     * The sources a Content-Security-Policy has to allow for the embed and the loader, by
     * directive. The hash admits the inline stub under a policy that passes no nonce. Without a
     * usable Site-ID both lists are empty, because the embed renders nothing then.
     *
     * @return array{'script-src': list<string>, 'connect-src': list<string>}
     */
    public function contentSecurityPolicy(): array
    {
        if ($this->siteId() === null) {
            return ['script-src' => [], 'connect-src' => []];
        }

        $loader = $this->policySource($this->loaderSource($this->loaderPin()));
        $stubHash = "'sha256-".base64_encode(hash('sha256', $this->consentModeScript(), true))."'";

        return [
            'script-src' => [$loader, $stubHash],
            'connect-src' => array_values(array_unique([$loader, $this->policySource($this->ingestAddress())])),
        ];
    }

    /**
     * The Site-ID the embed carries: the current one of this request, or null where it has none.
     */
    private function siteId(): ?string
    {
        return $this->currentSite->ids()[0] ?? null;
    }

    private function consentModeStub(string $nonceAttribute): string
    {
        return '<script'.$nonceAttribute.'>'.$this->consentModeScript().'</script>';
    }

    /**
     * The text between the tags of the inline stub. The embed prints it and the policy hashes it,
     * so the hash follows every change to the stub.
     */
    private function consentModeScript(): string
    {
        $defaults = json_encode(
            [...self::CONSENT_DEFAULTS, 'wait_for_update' => 500],
            JSON_THROW_ON_ERROR,
        );

        $uetDefaults = json_encode(self::UET_DEFAULTS, JSON_THROW_ON_ERROR);

        return 'window.dataLayer=window.dataLayer||[];'
            .'function gtag(){dataLayer.push(arguments);}'
            ."gtag('consent','default',".$defaults.');'
            ."window.uetq=window.uetq||[];window.uetq.push('consent','default',".$uetDefaults.');';
    }

    /**
     * The loader tag. It carries neither async nor defer, so the loader runs at its place in the
     * head, before the tags that follow it, and can hold back the ones the visitor has not
     * consented to. An async script runs whenever it has loaded, which is after an inline tag that
     * follows it and often after another script.
     *
     * The loader that updates itself is asked for with `?site=`, so the property's configuration
     * comes with it and a known tracker written into the page does not run before consent.
     */
    private function loaderScript(string $siteId, string $nonceAttribute): string
    {
        $pin = $this->loaderPin();
        $source = $this->loaderSource($pin);

        // A pinned build keeps its address: its content never changes, and its hash depends on that.
        if ($pin === null) {
            $source .= '?site='.rawurlencode($siteId);
        }

        return '<script src="'.$this->escape($source).'"'
            .' data-compleno-site="'.$this->escape($siteId).'"'
            .$this->integrityAttributes($pin).$nonceAttribute.'></script>';
    }

    /**
     * The hash of a pinned loader build, or null for the loader that updates itself. Compleno's
     * CDN serves the current loader as `loader.js` and every released build under its content
     * hash, `loader.<hash>.js`.
     *
     * The whitespace around the hash is taken off, since a space in the file name is a 404, and a
     * version of whitespace alone pins nothing, as an empty one does.
     */
    private function loaderPin(): ?string
    {
        $version = Settings::get('compleno.loader.version');
        $version = is_string($version) ? trim($version) : '';

        return $version !== '' ? $version : null;
    }

    /**
     * The whitespace around the base is taken off first, and an empty base after that, or a base of
     * nothing but whitespace, or one that is not text, means the default address. Only then is the
     * trailing slash taken off, so `/` stays the application's own host and yields `/loader.js`, and
     * a space after that slash would not land in the middle of the path.
     */
    private function loaderSource(?string $pin): string
    {
        $base = Settings::get('compleno.loader.base_url');
        $base = is_string($base) ? trim($base) : '';

        if ($base === '') {
            $base = self::DEFAULT_LOADER_BASE_URL;
        }

        return rtrim($base, '/').'/loader'.($pin === null ? '' : '.'.$pin).'.js';
    }

    /**
     * The configured address of the decisions. A value without a scheme is a host, as in
     * `ingest.example.com`, so it gets the `//` that keeps it from being read as a path. A value
     * that starts with a slash stays as it is.
     */
    private function ingestAddress(): string
    {
        $address = Settings::get('compleno.loader.ingest_url');
        $address = is_string($address) ? trim($address) : '';

        if ($address === '') {
            return self::DEFAULT_INGEST_URL;
        }

        return str_starts_with($address, '/') || str_contains($address, '://') ? $address : '//'.$address;
    }

    /**
     * The policy source that admits an address: its scheme, host and port. An address that names
     * no host is on the application's own host, which a policy calls 'self'.
     */
    private function policySource(string $address): string
    {
        $parts = parse_url($address);

        if (! isset($parts['host'])) {
            return "'self'";
        }

        $scheme = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $scheme.$parts['host'].$port;
    }

    /**
     * The Subresource Integrity attributes of a pinned build. The loader that updates itself never
     * carries them, because its next release would no longer match the hash and the browser would
     * refuse to run it. The browser checks the hash of a script from another origin only with the
     * `crossorigin` attribute.
     */
    private function integrityAttributes(?string $pin): string
    {
        $integrity = Settings::get('compleno.loader.integrity');

        if ($pin === null || ! is_string($integrity) || $integrity === '') {
            return '';
        }

        return ' integrity="'.$this->escape($integrity).'" crossorigin="anonymous"';
    }

    private function noscriptMessage(): string
    {
        $message = $this->translator->get('compleno::messages.noscript');

        return is_string($message) ? $message : '';
    }

    /**
     * Escape a value for an HTML attribute or text node.
     *
     * ENT_SUBSTITUTE matters here. PHP 8.1 made it part of the default flag set, and passing
     * ENT_QUOTES on its own opts back out of it, which brings back the older behavior: the whole
     * value becomes an empty string as soon as one byte isn't decodable.
     * htmlspecialchars("site\xFFid", ENT_QUOTES, 'UTF-8') returns '', not the value minus one byte.
     *
     * Two of the three values that pass through here are ones this package does not get to
     * refuse. The noscript message is translator output, and the nonce comes from the host. A
     * silent total loss there is worse than a replacement character: an empty <noscript> tells a
     * visitor without JavaScript nothing at all, and an empty nonce attribute is not neutral
     * under a strict policy.
     */
    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
