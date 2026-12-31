<?php

declare(strict_types=1);

namespace Compleno;

use Compleno\Cookie\ConsentCookieParser;
use Compleno\Cookie\ConsentPayload;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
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
        private readonly Config $config,
    ) {
        $this->cache = new WeakMap;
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
        $configured = $this->config->get('compleno.essential_categories', []);

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter($configured, is_string(...)));
    }
}
