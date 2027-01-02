<p align="center">
  <a href="https://github.com/pushery/compleno-for-laravel">
    <img src="https://raw.githubusercontent.com/pushery/compleno-for-laravel/main/art/header.png" alt="Compleno for Laravel" width="100%">
  </a>
</p>

# Compleno for Laravel

[![Latest Version](https://img.shields.io/packagist/v/pushery/compleno-for-laravel.svg)](https://packagist.org/packages/pushery/compleno-for-laravel)
[![PHP Version](https://img.shields.io/packagist/dependency-v/pushery/compleno-for-laravel/php.svg)](https://packagist.org/packages/pushery/compleno-for-laravel)
[![Laravel Versions](https://badge.laravel.cloud/badge/pushery/compleno-for-laravel?style=flat)](https://packagist.org/packages/pushery/compleno-for-laravel)
[![License](https://img.shields.io/packagist/l/pushery/compleno-for-laravel.svg)](LICENSE)

[![Tests: Pest 5](https://img.shields.io/badge/tests-Pest%205-8BC34A.svg)](https://pestphp.com)
![Coverage: 100%](https://img.shields.io/badge/coverage-100%25-brightgreen.svg)
![Type coverage: 100%](https://img.shields.io/badge/types-100%25-brightgreen.svg)
[![PHPStan: level 10](https://img.shields.io/badge/PHPStan-10-blue.svg)](https://phpstan.org)
[![Code style: Pint](https://img.shields.io/badge/code%20style-pint-orange.svg)](https://laravel.com/docs/pint)
![Mutation score: ≥85%](https://img.shields.io/badge/mutation-%E2%89%A585%25-blueviolet.svg)

Consent-management client for Laravel: embed the Compleno loader with one Blade
directive, and gate server-side behavior on the visitor's consent, which you can
require to carry a verified signature.

The loader — the script that renders the banner and enforces consent in the
browser — is served and versioned centrally, so every site stays current without
a package update. This package is a thin client: it injects the loader carrying
only your public Site-ID, and reads the first-party consent cookie server-side so
you can gate what runs on the server. It ships no database, models, or migrations.

## Requirements

- PHP 8.4+ (tested on 8.4.27, 8.5.x and 8.6.x) with `ext-openssl`
- Laravel 12 or 13; version 0.2.0 is the last one that installs on Laravel 11

Tested on the floor of the declared PHP range, because a `>=` promise is only proven by
running on the boundary, and on the minor versions above it. The patch named for the floor
is the one the tests run on, and a newer patch of that minor is covered by the same
promise.

## Installation

```bash
composer require pushery/compleno-for-laravel
```

The service provider is registered automatically through package discovery. Then
run the installer, which publishes the config and prints the integration steps:

```bash
php artisan compleno:install
```

## Configuration

`compleno:install` publishes `config/compleno.php`, where every option is
documented inline. `php artisan vendor:publish --tag=compleno-config` publishes
the same file by hand, `--tag=compleno-lang` publishes the translations into
`lang/vendor/compleno`, and `--tag=compleno` publishes both.

The keys of the config file are:

| Key | Purpose |
| --- | --- |
| `site_id` | Your property's public Site-ID (`COMPLENO_SITE_ID`). It identifies, never authorizes, and is not a secret. An application with several sites names the site of each request instead, as [section 3](#3-gate-on-the-server) shows. |
| `previous_site_ids` | The Site-IDs your property carried before a rotation, separated by commas (`COMPLENO_PREVIOUS_SITE_IDS`). A cookie signed under one of them still counts as this site's. Whitespace around each ID is ignored. |
| `loader.base_url` | Where the central loader is served from (`COMPLENO_LOADER_BASE_URL`). Whitespace around it is ignored. An empty value means the default, `https://cdn.compleno.com`; `/` loads the loader from the application's own host. |
| `loader.version` | Leave it unset for `loader.js`, the stable URL that updates itself. To pin one build, set it to the hash in the build's file name, `loader.<hash>.js` (`COMPLENO_LOADER_VERSION`). Whitespace around the hash is ignored, and a value of whitespace alone pins nothing. A pinned build never updates itself. Beside a pinned version, every tracker written into the HTML has to be marked, as [section 3](#3-gate-on-the-server) shows, otherwise it can run before consent. |
| `loader.integrity` | The Subresource Integrity hash of the pinned build, such as `sha384-…` (`COMPLENO_LOADER_INTEGRITY`). With a pin, the loader tag carries it with `crossorigin="anonymous"`; without one it has no effect. |
| `loader.ingest_url` | Where the loader posts each consent decision (`COMPLENO_INGEST_URL`, default `https://ingest.compleno.com`), as the whole address or as the host alone. The package sends nothing there: the value serves only the Content-Security-Policy sources. An empty value means the default. |
| `cookie.name` | The name the server reads the consent cookie under (`COMPLENO_COOKIE_NAME`, default `compleno_consent`, also when the variable is empty or holds only whitespace; whitespace around a name is ignored). The loader always writes `compleno_consent`, and this setting doesn't rename that cookie: change it only where something between the browser and the application renames the cookie, or the server reads no consent at all. |
| `cookie.max_age_days` | How many days a decision counts on the server (`COMPLENO_CONSENT_MAX_AGE_DAYS`, default `180`). The banner does not read this value and asks again after 180 days at the latest, so a smaller one denies a visitor here whom nobody asks yet. It takes a whole number from 1, also with whitespace around it; any other value means `180`, and none turns the check off. |
| `essential_categories` | Categories that are always granted (default `['essential']`). Keep the default: `essential` is the one category a Compleno property always grants, and the loader asks the visitor about every other, so one added here would be granted on the server to a visitor who refused it. |
| `signature.required` | When true (`COMPLENO_SIGNATURE_REQUIRED`), an unsigned cookie no longer counts and only a verified signature does (fail-closed). |
| `signature.public_keys` | P-384 public keys by `kid`, each the base64 of the key in its SPKI DER form, which is what the consent-capture server publishes at `/cmp/consent-key.pub`; `COMPLENO_SIGNATURE_PUBLIC_KEY` sets the `default` one, and `COMPLENO_SIGNATURE_KEY_ID` files the same key under its key id too. Server-side gating needs at least the consent-capture server's key, because a signed cookie is read only when it verifies. |
| `gate.redirect_to` | Where the `consent` middleware redirects in redirect mode: a path such as `/consent` or an absolute URL, not a route name (`COMPLENO_GATE_REDIRECT_TO`). Whitespace around it is ignored, and a value that is empty or only whitespace turns redirect mode off, so the middleware answers 403. A request for that page itself gets the 403. Any other form, such as a route name, makes every request to a route in redirect mode throw an exception, with or without consent, so it shows on the first try. |

## Usage

### 1. Embed the loader

Add the `@compleno` directive to the `<head>` of your layout, as early as
possible — before any analytics or marketing tag — and `@complenoNoscript` right
after the opening `<body>` tag:

```blade
<head>
    @compleno
    {{-- … --}}
</head>
<body>
    @complenoNoscript
    {{-- … --}}
</body>
```

`@compleno` emits the Google Consent Mode v2 defaults followed by the loader script, carrying
only your public Site-ID. Every tracking signal starts `denied` and stays that way
until the visitor consents; `security_storage` is the one exception and starts
`granted`, because it is what keeps a session and a CSRF token working and it carries
no tracking of its own. The same inline script sets Microsoft UET's `ad_storage` to
`denied`, so a UET tag also starts without ad storage, even when the loader can't run.
For a request without a Site-ID, it renders nothing tracking-related
(fail-closed). Pass a CSP nonce when you use one:

```blade
@compleno($cspNonce)
```

`@complenoNoscript` emits the localized `<noscript>` message for visitors without
JavaScript. It belongs in the `<body>`: inside the `<head>`, a `<noscript>` may hold
only `link`, `style` and `meta` elements, and text there ends the head for any parser
that runs without scripting, so the title and meta tags after it would be read as
part of the body. Without a Site-ID it renders nothing, like `@compleno`.

### 2. The consent cookie and cookie encryption

The consent cookie is a first-party cookie the loader writes and reads in the
browser, so it is **not** Laravel-encrypted. The package tells Laravel's
`EncryptCookies` to leave it alone, under the name `compleno.cookie.name` gives
it, so there is nothing to add to your middleware.

Only an application that replaced `EncryptCookies` with a middleware of its own,
one that does not extend Laravel's, has to exempt the cookie there by hand.
Otherwise that middleware discards the cookie and every visitor reads as
having decided nothing.

The loader sets the cookie without a `Domain` attribute, so it belongs to the
host that served the page and only requests to that host carry it. Gate on the
host that renders the page: a route on another host sees no consent at all, be it
an API on its own subdomain or `www.example.com` next to `example.com`.

The cookie is also `SameSite=Lax`. A link from another site brings it along, but a
form that another site posts to yours does not, so a payment provider that sends the
visitor back with a POST arrives with no consent. Gate the page that request
redirects to, not the endpoint that receives the POST.

A decision counts on the server for `compleno.cookie.max_age_days` days, 180 by default.
An older one counts as none, signed or not, and so does one dated more than 24 hours ahead:
the request reads as having decided nothing, and only the essential categories are granted.
The setting does not reach the banner, which asks again once the browser has dropped the
cookie: after 180 days, or after seven days without a visit in Safari. With a smaller value
the server denies a visitor from that day on, and nobody asks them until then. A larger value
gains nothing.

### 3. Gate on the server

Read consent for the current request through the `Compleno` facade:

```php
use Compleno\Facades\Compleno;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

if (Compleno::granted('statistics')) {
    // run server-side analytics
}

// or explicitly, for a given request, such as the one a route hands its closure:
Route::get('/checkout', function (Request $request) {
    if (Compleno::for($request)->granted('marketing')) {
        // render the marketing tags
    }
});
```

A category is named by its key in your Compleno property. Every property starts with
`functional`, `statistics` and `marketing`, which the visitor decides on, and
`essential`, which is always granted. A category you add yourself is keyed `custom-`
followed by its name, such as `custom-newsletter`. There is no `analytics` category:
analytics cookies belong to `statistics`, and Google Consent Mode's
`analytics_storage` follows it. A key the property doesn't have is never granted.

`Compleno::for($request)` hands back an immutable `ConsentState`. `granted()` is the
one you reach for most, but it is not the whole surface:

| Method | Answers |
| --- | --- |
| `granted(string $category)` | did the visitor allow this category? |
| `denied(string $category)` | the inverse — useful when the negative branch is the interesting one |
| `hasDecision()` | has the visitor decided at all, or are we still on the default? |
| `refused()` | did the visitor choose “reject all”, as opposed to never answering? A selection saved with every category off is a decision, not a refusal: check `hasDecision()` and `isEssentialOnly()` to cover both |
| `gpc()` | did the browser send a Global Privacy Control signal? |
| `isEssentialOnly()` | is nothing beyond the essential categories allowed? |
| `categories()` | the non-essential categories as decided |
| `all()` | every category, essential ones included |
| `materialHash()` | which version of your consent material the decision was made against |
| `decidedAt()` | when the decision was made, in UTC, or `null` |
| `toArray()` | the whole state, ready to hand to a client-side banner |

**Global Privacy Control.** The signal is recorded, not binding, as it is in the Compleno
loader. The loader shows the banner to a visitor whose browser sends it like to any other,
keeps the choice they make and logs the signal with it, so the server grants what that
stored decision grants, with the `Sec-GPC: 1` request header as without it. `gpc()` says the
signal was there, for an application that wants to honor it on its own:

```php
$state = Compleno::for($request);

if ($state->gpc()) {
    // the browser sent Global Privacy Control; decide here what it means for this request
}
```

**After a change to your consent material.** When you change a consent-relevant part
of the property, such as a vendor or a purpose, and publish it, the loader asks every
visitor again and grants only the essential categories until they answer. On that same
page view it takes the earlier consents out of the cookie, so the server denies them from
the visitor's next request on. The one request that brings the visitor back still carries
the earlier decision, and the server grants by it. Where the server has to stop at once,
compare `materialHash()`, which names the material the stored decision was made against,
with the `material_hash` of the bundle the loader fetches, `/cmp/<site id>.json` on the
loader's host.

The loader writes the emptied cookie without a signature. Where `signature.required` is
off, a visitor whose consents were taken out reads as having decided, with nothing but the
essential categories, and `materialHash()` is an empty string. Where it is on, the emptied
cookie doesn't count, so `hasDecision()` is `false` and `materialHash()` is `null`, as for
a visitor who never answered. A visitor who had refused everything is asked again as well,
but there is no consent to take out: that cookie stays as it was, with the hash of the
earlier material.

Gate a Blade block — the markup is omitted entirely without consent:

```blade
@consent('marketing')
    {{-- personalized block, server-side pixel, GTM-server snippet … --}}
@elseconsent
    {{-- fallback --}}
@endconsent
```

`@elseconsent('statistics')` checks a further category, the way `@elseif` does, so its
branch stays empty for a visitor who allowed neither. Without a category, `@elseconsent`
is the fallback.

Gate a route with the `consent` middleware — 403 by default, or redirect:

```php
Route::get('/reports', ReportController::class)->middleware('consent:statistics');
Route::get('/reports', ReportController::class)->middleware('consent:statistics,redirect');
```

In redirect mode, a request that expects JSON gets the 403 instead of the redirect,
the way Laravel's `auth` and `verified` middleware answer it: one whose `Accept`
header asks for JSON first, or one sent with `X-Requested-With: XMLHttpRequest`, as
axios sends it. A client that followed the redirect would receive the target page
with a 200 and could not tell the refusal from success, and a `fetch()` without
headers of its own does exactly that. Leave a route that scripts call on the default
mode, which answers every client with the 403, or send `Accept: application/json`.

The 403 carries a message from the package's translations, in the application's
locale, and Laravel's default error page shows it. To word it differently, publish
the translations with `php artisan vendor:publish --tag=compleno-lang` and change
`consent_required` in `lang/vendor/compleno/<locale>/messages.php`.

The package registers the `consent` alias only when your application defines none
under that name. If yours does, it keeps the name, and you gate with the class
instead:

```php
Route::get('/reports', ReportController::class)
    ->middleware(\Compleno\Http\Middleware\RequiresConsent::class.':statistics');
```

Each check takes one category. To require several, nest `@consent` blocks, and give
a route one `consent:` entry per category:

```php
Route::get('/campaigns', CampaignController::class)->middleware(['consent:statistics', 'consent:marketing']);
```

A second category in one check, such as `@consent('statistics', 'marketing')`,
`Compleno::for($request)->granted('statistics', 'marketing')` or
`consent:statistics,marketing`, throws an `InvalidArgumentException` instead of
checking the first one alone and ignoring the second. `denied()` refuses a second category the same
way.

**A decision reaches the server with the next request.** The page a visitor decides
on was rendered before the choice, so its `@consent` blocks show what they showed and
a route the gate refused stays refused until the next page load. The loader starts
the tags it manages on that page at once, and it does not reload the page after a
visitor agrees. Leave to the loader what has to start the moment a visitor agrees,
and gate on the server what can wait for the next page.

**Mark what the loader starts.** A script marked with its category does not run until
the visitor has granted that category, and the loader then starts it on the same page:

```html
<script type="text/plain" data-compleno-category="statistics"
        data-compleno-src="https://analytics.example.com/tag.js"></script>
```

An inline script carries the same `type` and category, with its code between the tags
and no `data-compleno-src`. An `<iframe>` or an `<img>` takes the category and
`data-compleno-src` in place of its `src`.

**Keep gated pages out of shared caches.** A page with a `@consent` block, or a
route behind `consent:`, answers each visitor according to their own decision. A
cache that stores it by URL alone can serve a visitor who refused the markup that
someone else consented to. Laravel sends a response without cache
headers as `Cache-Control: no-cache, private`, which a shared cache does not keep,
so the default is safe. Don't add `cache.headers:public` or another public cache
policy to such a page, and if a full-page cache in front of the application or
inside it stores gated pages, make the visitor's decision part of its key, for
example from `Compleno::for($request)->all()`.

**Check consent in the request, not in a queued job.** Consent belongs to a
visitor's request, and a queued job, an Artisan command or a scheduled task has
none. Laravel gives the console a request without cookies, so `Compleno::granted()`
answers `false` there for every category outside `essential_categories`, and a
`@consent` block for one of them in a mail rendered on the queue stays empty. The
essential categories stay granted there, as they do everywhere. Check consent
while you handle the request, and dispatch the job only when it is granted. A
test suite on the `sync` queue runs the job inside the request, where it does
see the cookie, so the difference only shows on a real queue.

**Livewire components on a gated page.** The middleware checks the request for the
page. Livewire sends a component's updates to its own endpoint and runs only the
route middleware it treats as persistent there, so a visitor who withdraws consent
on the page can go on using its components until the next page load. To keep them
behind the gate, add the middleware to that list, in a service provider's `boot()`:

```php
\Livewire\Livewire::addPersistentMiddleware([
    \Compleno\Http\Middleware\RequiresConsent::class,
]);
```

An update after a withdrawal then gets the 403. On a route in redirect mode it gets
the redirect instead, since an update asks for no JSON in Laravel's sense, and
Livewire follows it by sending the visitor to `gate.redirect_to`. A `@consent` block or a
`Compleno::granted()` call inside a component needs none of this, because it reads
the cookie of each update.

**Several sites in one application.** An application that serves several Compleno
properties, one per shop or tenant, names the site of each request with
`Compleno::resolveSiteUsing()`, in the `boot()` method of a service provider:

```php
use Compleno\Facades\Compleno;
use Illuminate\Http\Request;

Compleno::resolveSiteUsing(fn (Request $request): ?string => match ($request->getHost()) {
    'shop-a.example' => 'site-id-of-shop-a',
    'shop-b.example' => 'site-id-of-shop-b',
    default => null,
});
```

The function answers on every route, in the `web` group or not. The embed renders the
Site-ID it returns, and a cookie that names a site counts only if it names that one, so
a cookie of another site grants nothing. Where the function returns `null`, `@compleno`
renders nothing and no cookie that names a site counts. While a function is set,
`compleno.site_id` and `compleno.previous_site_ids` are not read. It is asked more than
once in a request, so let it answer from memory or a cache rather than query the
database each time.

The package reads a request's consent once and keeps that answer for the rest of the
request, so the function has to know the site by that first read. Where it takes the
site from something a middleware sets, such as the current tenant, that middleware has
to run before anything reads consent, a `consent:` gate included.

An application can also set `compleno.site_id` for each request in a middleware, but
that reaches only the routes that run it. Every other route keeps the configured
value, and without `COMPLENO_SITE_ID` no cookie that names a site counts there.

**Rotating the Site-ID.** A rotation in Compleno gives the property a new Site-ID and
asks no visitor again, so every cookie the consent-capture server signed before it
still names the old one. Set the new ID in `COMPLENO_SITE_ID` and the old one in
`COMPLENO_PREVIOUS_SITE_IDS`. Without that, those cookies grant nothing here until
each visitor chooses again, which can take as long as the cookie lives. After a
second rotation the variable lists both earlier IDs, separated by commas. With several
sites, the function behind `resolveSiteUsing()` returns them instead, as a list with
the current Site-ID first and the earlier ones after it, such as
`['new-id-of-shop-a', 'old-id-of-shop-a']`. A cookie that names any other site still
grants nothing.

Consent is **not** a security boundary — it gates non-essential behavior and
never replaces authentication or authorization.

### 4. Content-Security-Policy

If you run a strict CSP, the loader needs two directives. It loads as a script from
the loader host, fetches its configuration from the same host, and posts each
consent decision to the ingestion host. `Compleno::contentSecurityPolicy()` returns
the sources for both, so your policy copies none of them by hand:

```php
use Compleno\Facades\Compleno;

$sources = Compleno::contentSecurityPolicy();
// [
//     'script-src' => ['https://cdn.compleno.com', "'sha256-…'"],
//     'connect-src' => ['https://cdn.compleno.com', 'https://ingest.compleno.com'],
// ]

// Your own sources first, the ones for Compleno after them.
$scripts = implode(' ', ["'self'", ...$sources['script-src']]);
$connections = implode(' ', ["'self'", ...$sources['connect-src']]);

$policy = "script-src {$scripts}; connect-src {$connections}";
```

The hosts follow `loader.base_url` and `loader.ingest_url`, and a loader served by
your own application appears as `'self'`. The hash is computed from the stub that
`@compleno` renders, so it stays right across releases. A browser ignores
`'unsafe-inline'` once `script-src` names a hash, so a policy that still relies on it
needs a nonce or a hash for its own inline scripts first. The package sets no header,
and without a Site-ID both lists are empty. The method does not know your
property's services: where one has cookies that your own server deletes,
`connect-src` also needs `'self'`.

To write the policy by hand, these are the two directives:

```text
script-src  https://cdn.compleno.com ;
connect-src https://cdn.compleno.com https://ingest.compleno.com ;
```

Take the exact hosts from your property's Install screen. The loader host is the
one `loader.base_url` points to, `https://cdn.compleno.com` by default. Allow both
hosts in `connect-src`: with the loader host alone the banner appears, but every
consent decision is blocked on its way to the ingestion host, and nothing on the
page says so.

The Consent-Mode stub before the loader tag is an inline script, and a policy
without `'unsafe-inline'` has to admit it too. If it doesn't, the browser blocks the
stub without a word, and a Google tag from a host you allow then runs as if the
visitor had consented. There are two ways to admit it.

Pass a nonce to `@compleno` when your policy uses one. The directive places it on
both the Consent-Mode stub and the loader script. The banner needs no `style-src`
entry in current browsers, which take its styles as a constructed stylesheet.
Safari before 16.4 falls back to a `<style>` element that carries the nonce of the
loader tag, so a `style-src` naming the same nonce styles the banner there as well.

If your policy works without nonces, add the stub's hash to `script-src` instead:

```text
script-src  https://cdn.compleno.com 'sha256-XnNSbsH6URXCox9Go3xcAu4ypaTlQXkp6lwHqEniIR0=' ;
```

The stub is the same on every page and for every visitor, so its hash is fixed. It
changes only when a release of this package changes the stub, and this section always
names the current one.

### 5. Verifying a signed cookie

The loader writes the visitor's choice as plain JSON straight away, so it stands
even offline, and replaces it with a signed token once the consent-capture server
has signed it. The package reads a signed token only when its signature verifies,
so server-side gating needs that server's public key whichever mode you run in.
The server publishes it at `/cmp/consent-key.pub`, as one line of base64:

```dotenv
COMPLENO_SIGNATURE_PUBLIC_KEY=<the line from /cmp/consent-key.pub>
COMPLENO_SIGNATURE_KEY_ID=<the key id, where the server names one>
```

Without the key, a visitor's consent drops out of the server's view as soon as the
loader upgrades the cookie.

The server can give its key an id, and the token it signs then names that id as its
`kid`. Such a token is verified with the entry of that id only, never with
`default`, so set `COMPLENO_SIGNATURE_KEY_ID` to the id: the key then stands under
`default` and under the id. The id is the name the JSON answer of
`/cmp/consent-key.pub` lists the key under (see the end of “Rotating keys” below).
Without it, a token that names an id finds no key, and the consent it holds doesn't
count on the server. A `public_keys` map in a published config file still counts
alone, so where yours doesn't read this variable, add the id to the map as an entry
of its own, with the key as its value.

`signature.required` decides whether an unsigned cookie counts as well. It's off
by default, so the plain JSON cookie is read until the signed token replaces it.
Set `COMPLENO_SIGNATURE_REQUIRED=true` to trust only a verified signature; a
missing, tampered, or unknown-key signature then counts as no consent
(fail-closed default-deny).

**Know what you trade before you turn it on.** There is always an unsigned
window, and for a visitor whose signing call never succeeds it never closes. With
`required = true` those visitors are treated as undecided, even though they
consented. Turn it on when the signer is reliably reachable for your traffic; the
setting buys proof, and it pays for it with the consent of everyone the signer
could not reach.

Two signed shapes are accepted, and they sign **different bytes** — which is why
each has its own verification path:

| Cookie value | Signature covers | Key |
| --- | --- | --- |
| `v1.<payload>.<signature>` | the raw JSON payload | the payload's `kid`, or `default` without one |
| `<payload>.<signature>` | the base64url payload **segment** | the payload's `kid` (required) |

The first is what the consent-capture server issues today. It names the site in every
token it signs, so a `v1.` token without a `site_id` counts as none. Its key goes into
`COMPLENO_SIGNATURE_PUBLIC_KEY`, which fills `default`, and where the server names
a key id, `COMPLENO_SIGNATURE_KEY_ID` files the key under that id too.

#### Rotating keys

`config('compleno.signature.public_keys')` maps `kid` → base64 public key, and a
token that names a `kid` is verified with that entry. **Add entries rather than
replacing `default`**, so cookies signed under the previous key keep verifying
through the rollover — replacing it is a cut, and a cut resets every visitor who
had already decided back to undecided.

```php
'public_keys' => [
    'default' => env('COMPLENO_SIGNATURE_PUBLIC_KEY'),  // kid-less tokens resolve here
    '2026-02' => '<the outgoing key, base64>',
    '2026-08' => '<the incoming key, base64>',
],
```

A published `public_keys` map is the whole map: a key you take out of it stays
out, `default` included, even while `COMPLENO_SIGNATURE_PUBLIC_KEY` is still set.
Without a `public_keys` entry in your published file, the package default
applies, and it reads that variable and `COMPLENO_SIGNATURE_KEY_ID`.

Both signed shapes take part: this package's own `<payload>.<signature>` form
requires a `kid`, and the control plane's `v1.…` token carries one once a key id
is set there, with a single key as during a rollover. Without one it resolves to
`default`.

The consent-capture server publishes the keys it currently considers valid. Ask
its key endpoint for JSON and you get the whole map, including the outgoing key
for as long as the rollover keeps it alive:

```bash
curl -H 'Accept: application/json' https://<consent-capture-host>/cmp/consent-key.pub
# {"2026-02":"<base64>","2026-08":"<base64>"}
```

Without the header the same endpoint answers with the bare active key and without
its id. That is all you need where the server gives its key no id. Where it gives
one, take the id from the JSON answer: it's the name of the entry that holds the
same key as the plain answer.

A token whose version prefix is not `v1` is rejected: the prefix is a contract
marker, and a payload signed under rules this package does not know is not one it
should verify.

### 6. The embed contract

Useful when you render the embed yourself, front it with a CDN, or debug why the
loader does not start. `@compleno` emits two elements for the `<head>`, in this
order, and `@complenoNoscript` one for the start of the `<body>`:

```html
<script>…gtag('consent','default',{…denied…})…uetq.push('consent','default',{…denied…})</script>
<script src="<loader base>/loader.js?site=<site id>" data-compleno-site="<site id>"></script>

<noscript>…localized fallback message…</noscript>
```

An application that writes the loader tag itself needs `COMPLENO_SITE_ID` or
`Compleno::resolveSiteUsing()` as well: without one, the server counts no consent
cookie that names a site.

Five properties are load-bearing rather than stylistic:

- **Order.** The Consent-Mode defaults must be `denied` *before* any tag can
  load, so the stub is emitted first. Swapping the two is a compliance defect,
  not a formatting choice.
- **No `async`.** The loader tag carries neither `async` nor `defer`, so the
  loader runs at its place in the `<head>`, before the tags that follow it, and
  can hold back the ones the visitor hasn't consented to. An `async` script runs
  whenever it has loaded: a tag manager's inline snippet after it always runs
  first, and another script often does. The price is that the tag blocks parsing
  until the loader has loaded, which is why `@compleno` belongs above every other
  script in the `<head>`.
- **`data-compleno-site`.** The loader locates its own tag by this attribute and
  reads the site id from it, then resolves the configuration bundle from it. A
  different attribute name, or the id passed as a query parameter alone, means the
  loader never starts.
- **`?site=`.** The loader that updates itself is requested as
  `loader.js?site=<site id>`, with the id URL-encoded. At that address Compleno
  serves the loader together with the property's configuration, so a known tracker
  written into the HTML does not run before consent. The browser may still request
  the tracker's file. A server that doesn't know the parameter serves the loader as
  before, and the loader fetches the configuration itself. A pinned build,
  `loader.<hash>.js`, is requested without it, because its content never changes.
- **The nonce goes on the tag, not only in the CSP header.** The loader reads its
  own `nonce` property and copies it onto the scripts and styles it activates, so
  they pass a strict, nonce-based policy. Browsers hide the nonce *attribute*
  after parsing, so it has to be present at parse time — which is what passing a
  nonce to `@compleno` does.

### 7. Testing your gated routes and views

To test a route behind `consent:` or a page with a `@consent` block, send the
consent cookie the way the loader writes it, and send it unencrypted:

```php
$this->get('/reports')->assertForbidden();

$this->withUnencryptedCookie('compleno_consent', json_encode([
    'material_hash' => 'test',
    'categories' => ['statistics' => true],
    'refused' => false,
    'ts' => now()->getTimestampMs(),
], JSON_THROW_ON_ERROR))->get('/reports')->assertOk();
```

The cookie stays on the test case for every request after it, so check the
refusal first. A `@consent` block is tested the same way, with `assertSee()` and
`assertDontSee()` on the gated markup.

Use `withUnencryptedCookie()`, not `withCookie()`. Laravel's test client encrypts
every cookie given to `withCookie()`, and since the package keeps the consent cookie
out of `EncryptCookies`, nothing decrypts it again. The request reads as having no
decision, and the route answers 403. A payload without `material_hash` or `ts`
reads the same way, and so does one whose `ts` lies further back than
`cookie.max_age_days`, so send the current time, as the example does. A payload that
names a `site_id` counts only where the request has that Site-ID. If you renamed the
cookie in `compleno.cookie.name`, send it under that name.

With `COMPLENO_SIGNATURE_REQUIRED` on, an unsigned cookie doesn't count in a test
either. Turn the setting off for the test run, in `phpunit.xml` with
`<env name="COMPLENO_SIGNATURE_REQUIRED" value="false"/>`, or in a single test with
`config(['compleno.signature.required' => false])`.

To keep verification on instead, let `Compleno\Testing\SignedConsent` sign the cookie:

```php
use Compleno\Testing\SignedConsent;

config([
    'compleno.signature.required' => true,
    'compleno.site_id' => 'site-id-of-the-test',
]);

$this->get('/reports')->assertForbidden();

$this->withUnencryptedCookie('compleno_consent', SignedConsent::token('site-id-of-the-test', [
    'statistics' => true,
]))->get('/reports')->assertOk();
```

`SignedConsent::token()` returns the cookie value in the form Compleno issues, and adds
the matching public key to `compleno.signature.public_keys`, under `default` or under
the `keyId` you pass. The other entries stay, and so do `signature.required` and the
Site-ID. Pass the Site-ID the application has for the request, each category with whether
the visitor allowed it, and `decidedAt` where the decision is not from now. The token says
refused where no category but `essential` is allowed, unless you pass `refused`: `false`
stands for a saved selection with every category off, which is a decision and no refusal.
The signing key is made for the test process and is none of Compleno's, so use the class
in tests only.

Mocking the facade is no shortcut here: `Compleno::shouldReceive()` throws, because
the class behind the facade is final and Mockery can't replace the methods of a final
class. The cookie also tests what a mock would skip, the parser, the middleware and the
directives together.

## Testing

The test suite is not part of the published package: the tests and their PHPUnit
configuration stay in the development repository, so a clone of this repository has no
`composer test`. [CONTRIBUTING.md](https://github.com/pushery/compleno-for-laravel/blob/main/CONTRIBUTING.md) says how a change is tested on its way in.

## Security

Please review the [security policy](SECURITY.md) and report vulnerabilities
privately rather than opening a public issue.

## Built by PUSHERY

This package is built and maintained by [PUSHERY](https://www.pushery.com) — a
Berlin-based studio building Laravel applications, SaaS products, and open-source
tools.

Building a Laravel UI? [WireKit](https://www.wirekit.app) is PUSHERY's open-source
Livewire component kit.
Browse the rest of our work at [pushery.com](https://www.pushery.com).

## License

The MIT License (MIT). See [LICENSE](LICENSE) for details.
