<?php

declare(strict_types=1);

namespace Compleno;

use Closure;
use Compleno\Cookie\ConsentCookieParser;
use Compleno\Cookie\ConsentPayload;
use Compleno\Loader\LoaderEmbed;
use Compleno\Support\CurrentSite;
use Compleno\Support\Settings;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;
use WeakMap;

/**
 * The public entry point for server-side consent. Resolves a request's consent
 * cookie into an immutable ConsentState once per request (a cookie is verified
 * a single time), and exposes the `Compleno::for($request)->granted(...)` API.
 */
final class ComplenoManager
{
    /** @var WeakMap<Request, ConsentState> */
    private WeakMap $cache;

    public function __construct(
        private readonly ConsentCookieParser $parser,
        private readonly LoaderEmbed $embed,
        private readonly CurrentSite $currentSite,
    ) {
        $this->cache = new WeakMap;
    }

    /**
     * Name the site of each request, in an application that serves several Compleno properties. Call
     * it once, in the `boot()` method of a service provider.
     *
     * The function receives the request and returns its Site-ID, or a list with the current one first
     * and the ones it carried before a rotation after it. `null`, an empty answer or one that is no
     * UTF-8 means the request has no site: the embed renders nothing there, and no cookie that names
     * a site counts. While a function is set, `compleno.site_id` and `compleno.previous_site_ids` are
     * not read. Passing `null` instead of a function reads them again.
     *
     * The function is asked more than once in a request, by the server-side check and by the embed,
     * so it should answer from memory or a cache rather than query the database each time.
     *
     * @param  (Closure(Request): (string|array<mixed>|null))|null  $resolver
     */
    public function resolveSiteUsing(?Closure $resolver): void
    {
        $this->currentSite->resolveUsing($resolver);
    }

    public function for(Request $request): ConsentState
    {
        $cached = $this->cache[$request] ?? null;

        if ($cached instanceof ConsentState) {
            return $cached;
        }

        return $this->cache[$request] = $this->resolve($request);
    }

    /**
     * Whether the current request carries consent for one category.
     *
     * One category only. The @consent directive compiles to this call with whatever it was given,
     * and PHP drops a surplus argument without a word, so @consent('statistics', 'marketing') would
     * open on statistics alone. A second argument is refused instead; nest @consent blocks to
     * require several categories.
     */
    public function granted(string $category): bool
    {
        if (func_num_args() > 1) {
            throw new InvalidArgumentException(
                'granted() and @consent check one category, and '.$category.' is the only one this call '
                .'would check. Nest @consent blocks, or call granted() once per category, to require several.'
            );
        }

        // The container, not `request()`: that helper ships only with
        // laravel/framework's Foundation helpers, and this package declares slim
        // illuminate/* components. `Illuminate\Http\Request` is a core container
        // alias for `request`, so this resolves the same instance.
        return $this->for(Container::getInstance()->make(Request::class))->granted($category);
    }

    /**
     * The sources the application's Content-Security-Policy has to allow for Compleno, by
     * directive. The package sets no header: the application adds these to its own policy. Both
     * lists are empty without a usable Site-ID.
     *
     * @return array{'script-src': list<string>, 'connect-src': list<string>}
     */
    public function contentSecurityPolicy(): array
    {
        return $this->embed->contentSecurityPolicy();
    }

    private function resolve(Request $request): ConsentState
    {
        $essential = $this->essentialCategories();
        $gpc = $request->header('Sec-GPC') === '1';
        $payload = $this->parser->parse($request);

        return $payload instanceof ConsentPayload
            ? ConsentState::fromPayload($payload, $essential, $gpc)
            : ConsentState::none($essential, $gpc);
    }

    /**
     * @return list<string>
     */
    private function essentialCategories(): array
    {
        $configured = Settings::get('compleno.essential_categories', []);

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter($configured, is_string(...)));
    }
}
