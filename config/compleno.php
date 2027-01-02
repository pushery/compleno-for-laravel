<?php

declare(strict_types=1);

use Compleno\Support\EnvSwitch;

return [

    /*
    |--------------------------------------------------------------------------
    | Site ID
    |--------------------------------------------------------------------------
    |
    | The property's public identifier. It identifies, never authorizes, and is
    | never a secret — it is emitted into the page by the @compleno directive.
    | A consent cookie that names a site counts only while it names this one.
    |
    | An application with several properties names the Site-ID of each request
    | with Compleno::resolveSiteUsing() instead. While it does, this key and
    | the next one are not read.
    |
    */

    'site_id' => env('COMPLENO_SITE_ID'),

    /*
    |--------------------------------------------------------------------------
    | Previous Site IDs
    |--------------------------------------------------------------------------
    |
    | The Site-IDs this property carried before a rotation, separated by commas.
    | A rotation asks no visitor again, so a cookie the consent-capture server
    | signed before it still names the old ID, and with that ID listed here it
    | still counts as this site's. Leave it empty while the Site-ID was never
    | rotated.
    |
    */

    'previous_site_ids' => env('COMPLENO_PREVIOUS_SITE_IDS'),

    /*
    |--------------------------------------------------------------------------
    | Loader (Read-Plane)
    |--------------------------------------------------------------------------
    |
    | The central vanilla loader is served from Compleno's CDN. An empty "base_url"
    | means that default, and "/" loads the loader from the application's own host.
    | The @compleno directive emits the Consent Mode defaults and then the loader,
    | and both belong at the top of the <head>. Leave "version" null for "loader.js", the
    | stable URL that updates itself. To pin one build, set "version" to the hash
    | in its file name, "loader.<hash>.js", and "integrity" to its Subresource
    | Integrity hash, such as "sha384-...". A pinned build never updates itself,
    | and "integrity" has no effect without a pin. Beside a pinned version, every
    | tracker must be marked in the HTML, or it can run before consent.
    |
    | "ingest_url" is where the loader posts each consent decision, as the whole
    | address Compleno accepts decisions at or as the host alone. The package
    | sends nothing there itself, and the loader reads the address from the
    | property's configuration: this value serves only the sources that
    | Compleno::contentSecurityPolicy() names. An empty value means the default.
    |
    */

    'loader' => [
        'base_url' => env('COMPLENO_LOADER_BASE_URL', 'https://cdn.compleno.com'),
        'version' => env('COMPLENO_LOADER_VERSION'),
        'integrity' => env('COMPLENO_LOADER_INTEGRITY'),
        'ingest_url' => env('COMPLENO_INGEST_URL', 'https://ingest.compleno.com'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Consent cookie
    |--------------------------------------------------------------------------
    |
    | The first-party consent cookie written by the loader. It is not
    | Laravel-encrypted: the package keeps this name out of EncryptCookies.
    | An empty value means the default name.
    |
    | The loader always writes "compleno_consent", and this value does not
    | rename that cookie. It names the cookie as the server receives it, so
    | change it only where something between the browser and the application
    | renames the cookie; otherwise the server reads no consent at all.
    |
    | "max_age_days" is how long a decision counts on the server, 180 days by
    | default. An older one counts as none, and so does one dated more than 24
    | hours ahead. The banner does not read this value and asks again after 180
    | days at the latest, so a smaller one denies visitors whom nobody asks yet.
    | It takes a whole number from 1; any other value means 180, and none turns
    | the check off.
    |
    */

    'cookie' => [
        'name' => env('COMPLENO_COOKIE_NAME', 'compleno_consent'),
        'max_age_days' => env('COMPLENO_CONSENT_MAX_AGE_DAYS', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | Essential categories
    |--------------------------------------------------------------------------
    |
    | Categories that are always granted and never stored in the cookie (an
    | essential category can never be a user toggle). granted() returns true for
    | these regardless of the stored consent.
    |
    | Keep it at "essential", the one category a Compleno property always
    | grants. The loader asks the visitor about every other one, so a category
    | added here would be granted on the server to a visitor who refused it.
    |
    */

    'essential_categories' => ['essential'],

    /*
    |--------------------------------------------------------------------------
    | Signature verification
    |--------------------------------------------------------------------------
    |
    | Server-side verification of the consent cookie. The server that captures
    | consent signs the payload with a private key on the curve P-384 (ECDSA with
    | SHA-384); the package verifies it here with the matching PUBLIC key (never
    | a secret), addressed by "kid" for rotation. Add more keys to "public_keys"
    | to rotate. Each key is the base64 of the public key in its DER
    | SubjectPublicKeyInfo form, as the server publishes it at
    | /cmp/consent-key.pub.
    |
    | COMPLENO_SIGNATURE_PUBLIC_KEY fills the entry "default", which verifies a
    | token that names no key id. A token that names one is verified with the
    | entry of that id only, so where the server names its key, set
    | COMPLENO_SIGNATURE_KEY_ID to that id as well: the key then stands under
    | "default" and under the id. The server's JSON answer at that address lists
    | each key under its id. Whitespace around the id is ignored, and without a
    | key the id adds nothing.
    |
    | When "required" is true, a missing or invalid signature is treated as no
    | consent (fail-closed default-deny).
    |
    | The default is false. The loader writes the visitor's choice as plain JSON
    | straight away, so the choice stands even offline, and replaces it with the
    | signed token afterwards. That leaves an unsigned window for every visitor,
    | and for one whose signing call never succeeds (offline, the signer answering
    | 503, a site the signer doesn't know) the window never closes.
    |
    | Setting it to true therefore also discards the consent of every visitor
    | whose cookie was never upgraded. Consent isn't an access boundary: refusing
    | an unsigned cookie protects no resource, it drops a decision the visitor
    | made. Turn it on once the signer is reliably reachable for your traffic.
    |
    */

    'signature' => [
        // Parsed rather than cast: a plain (bool) reads the strings 'off' and 'no' as true.
        // EnvSwitch accepts 1/0, true/false, on/off and yes/no in any case, as well as Laravel's
        // (true) and (false), which env() turns into booleans first. A missing or empty value keeps
        // the default, and any other value stops the boot and config:cache with an error that
        // names the variable. See Compleno\Support\EnvSwitch.
        'required' => EnvSwitch::read(env('COMPLENO_SIGNATURE_REQUIRED'), false, 'COMPLENO_SIGNATURE_REQUIRED'),
        // One key from the environment, under `default` and under its key id where one is set.
        'public_keys' => array_filter(array_fill_keys(
            array_filter(
                ['default', is_string($keyId = env('COMPLENO_SIGNATURE_KEY_ID')) ? trim($keyId) : ''],
                static fn (string $id): bool => $id !== '',
            ),
            env('COMPLENO_SIGNATURE_PUBLIC_KEY'),
        )),
    ],

    /*
    |--------------------------------------------------------------------------
    | Server-side gating
    |--------------------------------------------------------------------------
    |
    | Where the "consent" middleware redirects when it runs in redirect mode and
    | consent for the required category is absent: a path such as "/consent", or
    | an absolute URL. The value is used as it stands, apart from the whitespace
    | around it, so a route name does not work here. Any other form, such as a
    | route name or a path without its leading slash, makes every request to a
    | route in redirect mode throw an exception. Null disables redirect mode,
    | and so does a value that is empty or only whitespace.
    | A request that expects JSON gets the 403 instead of the redirect, and so
    | does a request for the target page itself.
    |
    */

    'gate' => [
        'redirect_to' => env('COMPLENO_GATE_REDIRECT_TO'),
    ],

];
