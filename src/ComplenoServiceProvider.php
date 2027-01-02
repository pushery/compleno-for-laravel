<?php

declare(strict_types=1);

namespace Compleno;

use Compleno\Console\InstallCommand;
use Compleno\Http\Middleware\RequiresConsent;
use Compleno\Loader\LoaderEmbed;
use Compleno\Signature\P384Verifier;
use Compleno\Signature\SignatureVerifier;
use Compleno\Support\ConsentCookieName;
use Compleno\Support\CurrentSite;
use Compleno\Support\LanguageFallbackLoader;
use Compleno\Support\SignatureConfiguration;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Override;

final class ComplenoServiceProvider extends ServiceProvider
{
    /**
     * The sections of the config that are catalogs, as dotted paths from the config key: maps whose
     * keys the host chooses, one entry per plan, per document or per signing key. A key that a
     * published catalog leaves out was removed by the host rather than added by a later release, so
     * the merge takes a published catalog as it stands. A catalog the host never published arrives
     * whole from the default. Here that is `signature.public_keys`, which maps a kid to the P-384
     * public key the host trusts for it.
     *
     * @var list<string>
     */
    private const array CATALOG_SECTIONS = [
        'compleno.signature.public_keys',
    ];

    /**
     * The host's cookie-encryption middleware, named by a string: see excludeTheConsentCookieFromEncryption().
     */
    private const string ENCRYPT_COOKIES = 'Illuminate\Cookie\Middleware\EncryptCookies';

    #[Override]
    public function register(): void
    {
        $this->mergeConfigRecursivelyFrom(__DIR__.'/../config/compleno.php', 'compleno');

        $this->app->singleton(SignatureVerifier::class, P384Verifier::class);

        // A singleton: an application names the function behind resolveSiteUsing() once, in boot(),
        // and it has to outlive the scoped instances below. It holds nothing of a request.
        $this->app->singleton(CurrentSite::class);

        // Scoped, not a singleton: the manager keeps the consent of the request it read. A
        // long-running worker forgets scoped instances between two requests or jobs, Octane after
        // each request and queue:work between two jobs, so the next one reads its own cookie. The
        // manager, the cookie parser and the loader tag read the configuration when they are called:
        // see Support\Settings.
        $this->app->scoped(ComplenoManager::class);

        // A regional locale reads this package's catalog of its language, `pt-BR` from `pt`, in this package's
        // namespace only. Registered here so it wraps the loader before the translator is built from it.
        $this->app->extend('translation.loader', static fn (Loader $loader): Loader => new LanguageFallbackLoader($loader, 'compleno'));
    }

    /**
     * Keep the consent cookie out of the host's cookie encryption.
     *
     * The loader writes the cookie in the browser, as plain text. Laravel's EncryptCookies decrypts
     * every cookie it is not told to leave alone, and one it cannot decrypt reaches the request as
     * null: without an exception the server would read no consent at all, and say nothing about it.
     * The exception is added each time the middleware is resolved, with the name the configuration
     * holds at that moment, so a host that renames the cookie changes nothing else. A subclass in the
     * host application is an EncryptCookies as well, and the container calls this for it too.
     *
     * illuminate/cookie is suggested rather than required: every Laravel application has it through
     * laravel/framework, and the components on their own run no EncryptCookies. So the class is named
     * by a string and asked for with class_exists(), and nothing here loads it otherwise.
     */
    private function excludeTheConsentCookieFromEncryption(): void
    {
        if (class_exists(self::ENCRYPT_COOKIES)) {
            $this->app->resolving(self::ENCRYPT_COOKIES, static function (object $middleware, Container $app): void {
                if (method_exists($middleware, 'disableFor')) {
                    $middleware->disableFor(ConsentCookieName::read($app->make(Repository::class)->get('compleno.cookie.name')));
                }
            });
        }
    }

    /**
     * Lay the shipped defaults under a published config file at every level, not only the top.
     *
     * Laravel's own `mergeConfigFrom()` is a single `array_merge` over the top-level keys. A host
     * that published this file has every top-level key, so a setting added inside one of those
     * sections by a later release would never reach them: the published section wins whole, and
     * the new key reads as null. Nothing errors when that happens, which is why the merge recurses.
     *
     * A list is a value, not a structure, so recursion stops at a list on either side and the
     * published value replaces the shipped one whole. `array_merge_recursive()` would concatenate the two and
     * `array_replace_recursive()` would merge them by index; both hand back an entry the host
     * deliberately removed, which on an allowlist is a widening rather than a merge. An empty array
     * is a list too, so a host that emptied one has said "none", and that stands.
     *
     * Recursion stops at a catalog as well, a section named in CATALOG_SECTIONS. Its keys are the
     * host's, so a key missing from the published catalog is one the host removed, and laying the
     * default under it would hand that entry back.
     *
     * A host with a cached config is not merged at runtime: the cache already holds the merge
     * `config:cache` did when it ran. A key a later release adds is missing from it until the host
     * caches again, so a read site that consults a nested key keeps a fallback equal to the shipped
     * default.
     */
    private function mergeConfigRecursivelyFrom(string $path, string $key): void
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $shipped = require $path;

        $repository = $this->app->make(Repository::class);
        $existing = $repository->get($key);

        $repository->set($key, $this->mergeConfigSections(
            is_array($shipped) ? $shipped : [],
            is_array($existing) ? $existing : [],
            $key.'.',
            self::CATALOG_SECTIONS,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $shipped
     * @param  array<array-key, mixed>  $published
     * @param  string  $path  the dotted path of the two maps, so a catalog is recognized at any depth
     * @param  list<string>  $catalogs  the dotted paths of the catalogs, which the merge takes as published
     * @return array<array-key, mixed>
     */
    private function mergeConfigSections(array $shipped, array $published, string $path = '', array $catalogs = []): array
    {
        foreach ($shipped as $key => $value) {
            if (! array_key_exists($key, $published)) {
                $published[$key] = $value;

                continue;
            }

            // Recurse only where both sides are maps and the section is no catalog. If either is a
            // list, or the published value is a scalar or an explicit null, what the host wrote
            // stands. An explicit null is a value like any other here, which keeps "write => null
            // to switch this off" working exactly as a shipped config file describes it.
            if (is_array($value) && is_array($published[$key]) && ! array_is_list($value) && ! array_is_list($published[$key]) && ! in_array($path.$key, $catalogs, true)) {
                $published[$key] = $this->mergeConfigSections($value, $published[$key], $path.$key.'.', $catalogs);
            }
        }

        return $published;
    }

    public function boot(): void
    {
        $this->excludeTheConsentCookieFromEncryption();
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'compleno');
        $this->registerBladeDirectives();
        $this->registerMiddlewareAlias();
        $this->warnWhenNoCookieCouldEverGrant();

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();
            $this->commands([InstallCommand::class]);
        }
    }

    /**
     * Register `consent` as the alias of the gate, unless the application already uses the name.
     *
     * The application's own aliases reach the router when the HTTP kernel is built. In a request
     * that happens before the providers boot, in a test after them, so taking the name in every
     * case would replace the application's middleware in production while its tests still ran
     * its own. Leaving an existing alias alone gives the name to the application in both. Such
     * an application gates with `RequiresConsent::class.':<category>'` instead.
     */
    private function registerMiddlewareAlias(): void
    {
        if (array_key_exists('consent', Route::getMiddleware())) {
            return;
        }

        Route::aliasMiddleware('consent', RequiresConsent::class);
    }

    /**
     * Say something when the settings can never grant consent to anyone.
     *
     * `required` on with no usable public key is a state with no valid interpretation:
     * a signed cookie resolves no key and an unsigned one is refused, so every visitor
     * is treated as having decided nothing. It fails in the safe direction, which is
     * why it is silent — and silence here is indistinguishable from "nobody has
     * consented yet".
     *
     * A warning, not an exception: a package does not get to take the host application
     * down over its own configuration. It is written once per boot, which under PHP-FPM
     * means with every request, since each request boots the application, and under
     * Octane once per worker. That is deliberate: nothing else points at a configuration
     * that switches all gating off, and throttling the line through the host's cache would
     * put a cache call, and its failures, on every boot.
     *
     * A value of `required` that names neither on nor off never reaches this question:
     * SignatureConfiguration::required() refuses it with an exception that names the
     * setting, the way the shipped config file refuses such a value of its variable,
     * because a host that wrote it meant one of the two.
     */
    private function warnWhenNoCookieCouldEverGrant(): void
    {
        $config = $this->app->make('config');

        if (! SignatureConfiguration::cannotEverGrant(
            $config->get('compleno.signature.required'),
            $config->get('compleno.signature.public_keys'),
        )) {
            return;
        }

        Log::warning(
            'compleno: signature.required is on but no usable public key is configured, so no '
            .'cookie can grant consent — every visitor is treated as having decided nothing. Set '
            .'COMPLENO_SIGNATURE_PUBLIC_KEY to the P-384 public key the consent server publishes, and '
            .'COMPLENO_SIGNATURE_KEY_ID to its key id where the server names one, or add entries to '
            .'compleno.signature.public_keys.'
        );
    }

    private function registerBladeDirectives(): void
    {
        // The emitted PHP resolves through the container rather than through `app()`.
        //
        // A directive returns the PHP it compiles to, as a string, so anything named here is a
        // call inside every consumer's compiled views rather than a call this package makes.
        // `app()` is declared only in laravel/framework's Foundation helpers, and this package
        // requires the slim illuminate/* components instead. On an installation without
        // Foundation, a compiled view calling `app()` fails at render time on an undefined
        // function — in the consumer's tree, naming a helper this package never declared.

        // @compleno or @compleno($nonce) — renders the loader embed in the <head>.
        // Blade hands a directive its expression already trimmed of the parentheses
        // and the whitespace inside them, so `@compleno( )` arrives here as ''.
        Blade::directive('compleno', static function (string $expression): string {
            $argument = $expression === '' ? 'null' : $expression;

            return '<?php echo \\'.Container::class.'::getInstance()->make(\\'.LoaderEmbed::class.'::class)->render('.$argument.'); ?>';
        });

        // @complenoNoscript — the localized <noscript> message, right after the opening <body>
        // tag. It is not part of @compleno: text inside a <noscript> in the <head> ends the head
        // for a parser that runs without scripting.
        Blade::directive('complenoNoscript', static fn (): string => '<?php echo \\'.Container::class.'::getInstance()->make(\\'.LoaderEmbed::class.'::class)->renderNoscript(); ?>');

        // @consent('marketing') … @elseconsent … @endconsent — server-side markup
        // gating. Fail-closed: the block is omitted unless the category is granted.
        Blade::directive('consent', static fn (string $expression): string => '<?php if (\\'.Container::class.'::getInstance()->make(\\'.ComplenoManager::class.'::class)->granted('.$expression.')): ?>');

        // @elseconsent('statistics') checks a further category, the way `Blade::if()` builds
        // `@else<name>()` as an elseif, and without a category it is the fallback. Blade hands every
        // directive the expression in its parentheses, so the branch checks the category it names
        // and stays empty for a visitor who allowed none.
        Blade::directive('elseconsent', static function (string $expression): string {
            if ($expression === '') {
                return '<?php else: ?>';
            }

            return '<?php elseif (\\'.Container::class.'::getInstance()->make(\\'.ComplenoManager::class.'::class)->granted('.$expression.')): ?>';
        });
        Blade::directive('endconsent', static fn (): string => '<?php endif; ?>');
    }

    private function registerPublishing(): void
    {
        // Every group carries its own tag and the umbrella tag, so `vendor:publish
        // --tag=compleno` publishes all of them. An unknown tag is not an error in Laravel,
        // so a missing umbrella tag makes that command publish nothing and still exit 0.
        //
        // The umbrella covers what a host adapts by editing a file: here, the config and the
        // translations. Two kinds of group stay out of it:
        //
        //   * Migration tags split per opt-in layer. A published migration runs, so a package
        //     that separates them does it so a host which enabled one layer never creates the
        //     other layers' tables. One umbrella command would undo that, and the effect shows
        //     up at the host's next `migrate` rather than at publish time. This package ships
        //     no migrations, so the case is moot here.
        //   * Groups that write to the same destination and are mutually exclusive, such as two
        //     variants of one view set of which the host picks one. Merged under a common tag,
        //     registration order decides which survives, which is undefined rather than wrong
        //     with a message.
        //
        // The two groups below write to two distinct destinations, so neither case applies.
        //
        // Paths come off the Application contract ($this->app) rather than the config_path()
        // and lang_path() globals: those are defined only in laravel/framework's Foundation
        // helpers, and this package declares slim illuminate/* components. configPath() and
        // langPath() are declared on Illuminate\Contracts\Foundation\Application, so this is
        // the same value from an interface the package already depends on.
        $this->publishes([
            __DIR__.'/../config/compleno.php' => $this->app->configPath('compleno.php'),
        ], ['compleno', 'compleno-config']);

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/compleno'),
        ], ['compleno', 'compleno-lang']);
    }
}
