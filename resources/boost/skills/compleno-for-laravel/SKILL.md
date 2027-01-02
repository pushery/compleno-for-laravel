---
name: compleno-for-laravel
description: >
  Integrate the Compleno consent management platform into a Laravel
  application: embed the loader and gate non-essential behavior on the
  server.
license: MIT
metadata:
  author: PUSHERY
---

# Compleno for Laravel

Use this skill when a Laravel application installs or integrates the
`pushery/compleno-for-laravel` package. The full reference is the README at
<https://github.com/pushery/compleno-for-laravel>.

## Primary Goal

Nothing that can measure a visitor runs before that visitor has consented, and
the decision is read on the server rather than inferred in the browser.

## Workflow

### 1. Install

```bash
composer require pushery/compleno-for-laravel
```

The service provider is registered automatically through package discovery.

### 2. Configure

```bash
php artisan compleno:install
```

That publishes the config file and prints the remaining steps. To publish the
config file by hand instead:

```bash
php artisan vendor:publish --tag="compleno-config"
```

The other publish tags:

| Tag | Publishes |
|---|---|
| `compleno-lang` | the translations, to override them in the application |
| `compleno` | the config file and the translations at once |

Set the property's identifier in `.env`:

```dotenv
COMPLENO_SITE_ID=your-site-id
```

The Site-ID identifies and never authorizes. It is emitted into the page, so
treat it as public: it needs no secret handling, and rotating it is a
configuration change, not an incident. A rotation asks no visitor again, so a
cookie signed before it still names the old ID: put the new ID in
`COMPLENO_SITE_ID` and the old one in `COMPLENO_PREVIOUS_SITE_IDS`, or those
visitors read as having no consent until they choose again.

An application that serves several properties, one per shop or tenant, names the
site of each request instead, in the `boot()` method of a service provider:

```php
use Compleno\Facades\Compleno;
use Illuminate\Http\Request;

Compleno::resolveSiteUsing(fn (Request $request): ?string => match ($request->getHost()) {
    'shop-a.example' => 'site-id-of-shop-a',
    'shop-b.example' => 'site-id-of-shop-b',
    default => null,
});
```

The function answers on every route, in the `web` group or not. It is asked more than
once in a request, so let it answer from memory or a cache. Where it returns `null`,
`@compleno` renders nothing and no cookie that names a site counts. It may return a
list with the current Site-ID first and the ones from before a rotation after it.
While a function is set, `compleno.site_id` and `compleno.previous_site_ids` are not
read. A request's consent is read once, so what the function depends on, such as the
current tenant, has to be known before anything reads consent.

Leave `COMPLENO_LOADER_VERSION` unset: the embed then loads
`loader.js?site=<site id>`, which updates itself. At that address Compleno serves the
loader together with the property's configuration, so a known tracker written into the
HTML does not run before consent, even without a mark. A test that compares the tag's
`src` literally has to expect the parameter.

Pin a build only where a policy requires Subresource Integrity:
`COMPLENO_LOADER_VERSION` takes the hash in the build's file name,
`loader.<hash>.js`, and `COMPLENO_LOADER_INTEGRITY` its `sha384-…` hash, which the
loader tag then carries with `crossorigin="anonymous"`. A pinned build never
updates itself. Beside a pinned version, every tracker written into the HTML has to
be marked, otherwise it can run before consent: `type="text/plain"`,
`data-compleno-category="statistics"` and the address in `data-compleno-src` instead
of `src`.

### 3. Apply the package

**Embed the loader first in `<head>`**, ahead of anything that could measure, and
the `<noscript>` message right after the opening `<body>` tag:

```blade
<head>
    @compleno
    {{-- everything else --}}
</head>
<body>
    @complenoNoscript
    {{-- everything else --}}
</body>
```

`@compleno` emits the Consent Mode v2 defaults — every tracking signal `denied`, with
`security_storage` `granted` because it carries no tracking and denying it breaks
sessions — and Microsoft UET's `ad_storage` `denied`, and then the loader. For a request without a Site-ID it renders nothing tracking-related
rather than falling back to a permissive default. Pass a nonce under a strict CSP:
`@compleno($cspNonce)` places it on both the stub and the loader script. A policy
without nonces admits the inline stub by its `'sha256-…'` hash in `script-src`;
without either, the stub is blocked and Google's tags run without the denied defaults.

Ask the package for the policy sources instead of copying hosts and the hash:

```php
use Compleno\Facades\Compleno;

$sources = Compleno::contentSecurityPolicy();

$scripts = implode(' ', ["'self'", ...$sources['script-src']]);
$connections = implode(' ', ["'self'", ...$sources['connect-src']]);
```

It returns both directives with the stub's hash, and two empty lists without a
Site-ID. Once `script-src` names a hash, a browser ignores `'unsafe-inline'`, so give
the application's own inline scripts a nonce or a hash before you add it. The package
sets no header. `COMPLENO_INGEST_URL` names the ingestion host,
`https://ingest.compleno.com` by default. Where a service of the property has
cookies that the application's own server deletes, `connect-src` also needs
`'self'`. Written by hand, the policy needs the loader host,
`https://cdn.compleno.com` by default, in `script-src` and `connect-src`, and the
ingestion host in `connect-src`; without the latter, every consent decision is
blocked and the page says nothing about it. The package README names the hash in
its CSP section.

`@complenoNoscript` emits the localized message for visitors without JavaScript. Keep
it out of the `<head>`: text in a `<noscript>` there ends the head for a parser that
runs without scripting, and the title and meta tags after it land in the body.

**The cookie stays out of cookie encryption.** The loader writes and reads a
first-party cookie in the browser, so it is not Laravel-encrypted, and the
package keeps its name out of Laravel's `EncryptCookies` by itself. Nothing is
added to the host's middleware. An application that replaced `EncryptCookies`
with a middleware that does not extend it has to exempt the cookie there; if a
visitor's choice does not stick, check that first. The cookie has no `Domain`
attribute, so only requests to the host that served the page carry it: an API on
another subdomain, or `www` next to the bare domain, reads no consent. It is
`SameSite=Lax`, so a POST from another site, such as a payment provider's return,
carries no consent either: gate the page it redirects to, not the endpoint.

**Gate on the server.** Three surfaces, same underlying state:

```php
use Compleno\Facades\Compleno;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Compleno::granted('statistics'); // the current request

Route::get('/checkout', function (Request $request) {
    Compleno::for($request)->granted('marketing');  // an explicit request
    compleno()->for($request)->granted('marketing'); // the helper, no facade
});
```

```blade
@consent('marketing')
    {{-- omitted entirely without consent, not hidden with CSS --}}
@elseconsent
    {{-- fallback --}}
@endconsent
```

`@elseconsent('statistics')` checks a further category, like `@elseif`; a bare `@elseconsent` is the fallback.

A decision reaches the server with the next request: on the page a visitor agrees on, a `@consent` block stays as it was rendered until the next page load, while the loader starts the tags it manages at once.

```php
Route::get('/reports', ReportController::class)->middleware('consent:statistics');
Route::get('/reports', ReportController::class)->middleware('consent:statistics,redirect');
```

The package takes the `consent` alias only when the application has none of that
name. An application with its own `consent` alias gates with
`->middleware(\Compleno\Http\Middleware\RequiresConsent::class.':statistics')`.

On a Livewire page behind `consent:`, component updates skip the gate unless the
application adds `RequiresConsent::class` through `Livewire::addPersistentMiddleware()`
in a service provider's `boot()`. A `@consent` block or `Compleno::granted()` call
inside a component reads the cookie of each update and needs nothing extra.

Redirect mode needs `compleno.gate.redirect_to`, a path such as `/consent` or an
absolute URL. A route name does not work, because the value is used as it stands,
and any other form makes every request to a route in redirect mode throw an
exception, with or without consent. With none set the middleware aborts 403 instead of redirecting to a route that may
itself be gated. A request that expects JSON (`Accept: application/json`, or
`X-Requested-With: XMLHttpRequest` as axios sends it) gets the 403 in redirect mode
too, and so does a request for the target page itself, which a redirect would only
send back to the same refusal. A `fetch()` without headers of its own follows the
redirect, so leave a route that scripts call on the default mode. A Livewire update
on a route in redirect mode follows it as well, and Livewire then sends the visitor
to the target.

One category per check. Nest `@consent` blocks, or stack the middleware as
`['consent:statistics', 'consent:marketing']`, to require several:
`@consent('statistics', 'marketing')`, `->granted('statistics', 'marketing')` and
`consent:statistics,marketing` throw an `InvalidArgumentException` rather than
checking only the first category, and so does `->denied()` with two.

Never put a gated page in a shared cache: it differs per visitor's decision. Leave
Laravel's default `no-cache, private` in place (no `cache.headers:public` on it),
and key any full-page cache on `Compleno::for($request)->all()` as well as the URL.

**Test a gated route or block** with the cookie as the loader writes it, sent
through `withUnencryptedCookie()`:

```php
$this->get('/reports')->assertForbidden();

$this->withUnencryptedCookie('compleno_consent', json_encode([
    'material_hash' => 'test',
    'categories' => ['statistics' => true],
    'refused' => false,
    'ts' => now()->getTimestampMs(),
], JSON_THROW_ON_ERROR))->get('/reports')->assertOk();
```

`withCookie()` encrypts the value, and the package keeps the cookie out of
`EncryptCookies`, so it reads as no decision. The cookie stays on the test case for
every later request, so assert the refusal first. With `COMPLENO_SIGNATURE_REQUIRED`
on, turn it off for the test run, or no unsigned cookie counts. A payload that names a
`site_id` counts only where the request has that Site-ID. Don't mock the facade:
`Compleno::shouldReceive()` throws, because the class behind it is final.

To keep verification on in a test, send
`\Compleno\Testing\SignedConsent::token('your-site-id', ['statistics' => true])` through
`withUnencryptedCookie()`, with the Site-ID the application has for the request. It signs
the cookie with a key of the test process and adds the public half to
`compleno.signature.public_keys`, under `default` unless you pass a `keyId`. Pass
`refused: false` for a saved selection with every category off, which is no refusal.

**Configure the public key for server-side gating.** The loader replaces the
plain JSON cookie with a signed token once the consent-capture server has signed
it, and the package reads a signed token only when its signature verifies. Set
that server's P-384 public key, the line of base64 it publishes at
`/cmp/consent-key.pub`, in `COMPLENO_SIGNATURE_PUBLIC_KEY` whichever mode you run
in. Without it, consent reads as absent as soon as the cookie is upgraded. Where the
server names its key with a key id, set that id in `COMPLENO_SIGNATURE_KEY_ID` as
well: a token that names an id is verified with the entry of that id only, and the
JSON answer of `/cmp/consent-key.pub` lists each key under its id. Further keys go
in `compleno.signature.public_keys`, keyed by `kid`. A published `public_keys` map
is the whole map, so where it doesn't read the variable, add the id there.

**Verifying a signed cookie.** To trust only a verified signature, set
`signature.required` to `true`. A missing, tampered, or unknown-key signature
then counts as no consent, and so does an unsigned cookie.

Set the flag through `COMPLENO_SIGNATURE_REQUIRED`, and give it a value the
package parses: `true`/`1`/`on`/`yes` enable it, `false`/`0`/`off`/`no` disable
it. An empty value reads as disabled while the key still sits in `.env` looking
configured, and any other value stops the boot and `config:cache` with an error
that names the variable.

**An old decision counts as none.** The server reads a decision for
`compleno.cookie.max_age_days` days (`COMPLENO_CONSENT_MAX_AGE_DAYS`, 180 by default).
An older one, or one dated more than 24 hours ahead, is no consent, so a test cookie
carries a current `ts`, such as `now()->getTimestampMs()`. Leave the setting at 180: the
banner does not read it and asks again after 180 days at the latest, so a smaller value
denies visitors whom nobody asks yet.

## Examples

Server-rendered analytics that must not run without consent:

```php
public function show(Request $request): View
{
    if (Compleno::for($request)->granted('statistics')) {
        RecordPageView::dispatch($request->path());
    }

    return view('reports.show');
}
```

The category keys are the ones of the Compleno property: `functional`,
`statistics` and `marketing` in every property, and `custom-<name>` for one the
owner added, such as `custom-newsletter`. There is no `analytics` key: analytics
belongs to `statistics`, which also drives Consent Mode's `analytics_storage`, and
a key the property doesn't have is never granted. `essential` is granted
unconditionally — it is never a visitor toggle, so it is never stored in the cookie.
Global Privacy Control (`Sec-GPC: 1`) is recorded, not binding, as in the loader: the
grants follow the stored decision with or without it, and `Compleno::for($request)->gpc()`
reports the signal for an application that honors it on its own. After the property's consent material changes, the loader asks again,
grants only essential categories until the visitor answers, and takes the earlier
consents out of the cookie on that page view, so the server denies them from the next
request on. `materialHash()` names the material a decision covers. For an emptied cookie
it is an empty string, or `null` with `signature.required` on, where the unsigned cookie
doesn't count.

## Anti-Patterns

- Do not treat consent as an authorization check. It gates non-essential
  behavior; authentication and authorization stay exactly where they were.
- Do not read the cookie directly. Its shape, its signature mode, and its
  essential-category handling are the package's job, and a hand-rolled reader
  is the one that will still return a stale grant after a policy change.
- Do not render a gated block and hide it with CSS or a client-side check. The
  markup — and any pixel inside it — must not reach the page at all.
- Do not call `Compleno::granted()` in a queued job, a command or a scheduled
  task. There is no visitor there: it reads Laravel's console request, which has
  no cookie, and answers `false` for every category outside
  `essential_categories` (those stay granted). Check in the request and dispatch
  only when granted; a `sync` queue in tests runs the job inside the request and
  hides this.
- Do not place `@compleno` after a tag manager or an analytics snippet. The
  Consent Mode defaults have to arrive first to have any effect.
