<?php

declare(strict_types=1);

namespace Compleno\Http\Middleware;

use Closure;
use Compleno\ComplenoManager;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Route middleware that gates a route on consent for a category. Register as
 * `consent:<category>` to abort with 403 when consent is absent, or
 * `consent:<category>,redirect` to redirect to config('compleno.gate.redirect_to').
 * A request that expects JSON gets the 403 in redirect mode as well.
 * It takes one category; a route that needs several takes one `consent:` entry per
 * category. Any other second parameter, or a third, is refused with an exception, and so
 * is a redirect target that is neither a path from the root nor a URL.
 *
 * Consent is not security — this gates non-essential server-side behavior and
 * never replaces authentication or authorization.
 */
final readonly class RequiresConsent
{
    /**
     * The scheme at the start of an absolute URL, as RFC 3986 writes it.
     */
    private const string SCHEME = '#^[a-z][a-z0-9+.\-]*:#i';

    public function __construct(
        private ComplenoManager $manager,
        private Config $config,
        private Translator $translator,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $category, string $mode = 'abort', string ...$more): Response
    {
        // Laravel hands route middleware its parameters as written, spaces included. Read that way,
        // `consent: statistics` would gate on a key no cookie holds and refuse every visitor, and
        // `consent:statistics, redirect` would name no mode. So a space fails as loudly as a misread
        // parameter list, and before the check below, whose message is about another mistake.
        $given = [$category, $mode, ...$more];

        foreach ($given as $parameter) {
            if ($parameter !== trim($parameter)) {
                throw new InvalidArgumentException(
                    "The consent middleware reads its parameters as Laravel hands them over, spaces included, so '{$parameter}' "
                    .'would never match: write consent:'.implode(',', array_map(trim(...), $given)).' without spaces.'
                );
            }
        }

        // Checked before the consent, so a misread parameter list fails for every visitor. Read
        // as a second category, `consent:statistics,marketing` would otherwise gate on statistics
        // alone, and a visitor who granted it would reach the route without marketing.
        if (! in_array($mode, ['abort', 'redirect'], true) || $more !== []) {
            throw new InvalidArgumentException(
                'The consent middleware takes one category and an optional mode, abort or redirect: '
                .'consent:'.implode(',', [$category, $mode, ...$more]).' would gate on '.$category.' alone. '
                .'Give a route that needs several categories one consent: entry per category.'
            );
        }

        // Redirect mode needs a target. With none configured it falls through to the abort
        // below, as the published config file says ("Null disables redirect mode"). A default
        // target such as `/` would loop on a route gated at `/` itself, and on any other route
        // it would hide the refusal behind an ordinary-looking navigation. A target that is the
        // page being requested falls through as well, since the redirect would meet this same
        // refusal again.
        //
        // The whitespace around the target is taken off first. A browser ignores it in a Location
        // header, so a target of whitespace alone would lead back to the page being requested, and
        // one with a space in front would not be recognized as that page. Both count as written
        // without it, and nothing left means no target.
        $to = $this->config->get('compleno.gate.redirect_to');
        $to = is_string($to) ? trim($to) : '';

        // The form of the target is checked before the consent as well, for the reason the
        // parameters are: the redirect reaches only a visitor without consent, so whoever tries the
        // route after consenting would never see a target that does not work. A browser reads a
        // value that is neither a path from the root nor a URL against the page being requested. A
        // route name or a path without its leading slash then leads to a page below the gated one,
        // and a query, a fragment or the last segment of the gated path leads back to that page,
        // which isThePageRequested() cannot tell, so the visitor would loop until the browser gives up.
        if ($mode === 'redirect' && $to !== '' && ! $this->isAPathFromTheRootOrAUrl($to)) {
            throw new InvalidArgumentException(
                "compleno.gate.redirect_to takes a path from the root of the host, such as /consent, or an absolute URL, so '{$to}' "
                .'would be read by the browser against the page being requested. A route name does not work here: write the path of its page.'
            );
        }

        if ($this->manager->for($request)->granted($category)) {
            return $next($request);
        }

        // Constructed directly rather than via redirect() or abort(): both are
        // laravel/framework Foundation helpers, and this package declares slim
        // illuminate/* components. `abort(403)` would throw this same HttpException,
        // since Application::abort() does so for any non-404 status, and the redirect
        // needs no session flashing.
        //
        // A request that expects JSON gets the 403 even in redirect mode, as Laravel's `verified`
        // middleware answers one: its Accept header asks for JSON first, or it carries
        // X-Requested-With, as axios sends it. A client that follows the redirect would receive
        // the target page with a 200 and read the refusal as success.
        if ($mode === 'redirect' && ! $request->expectsJson() && $to !== '' && ! $this->isThePageRequested($request, $to)) {
            return new RedirectResponse($to);
        }

        // The message is what a visitor reads: Laravel's 403 page prints it through __(). It comes
        // from this package's catalogs, like the <noscript> text, so it follows the application's
        // locale rather than reaching every visitor in English.
        throw new HttpException(403, $this->refusal());
    }

    /**
     * Whether the redirect target has one of the two forms the config names: a path from the root of
     * the host, which a scheme-relative URL starts like as well, or an absolute URL with its scheme.
     */
    private function isAPathFromTheRootOrAUrl(string $to): bool
    {
        return str_starts_with($to, '/') || preg_match(self::SCHEME, $to) === 1;
    }

    /**
     * Whether the redirect target names the page being requested, as a path from the root of the
     * host or as an absolute URL. Both are read the way the router reads a request, so every way of
     * writing the same page counts. A target on another scheme is the same page: behind a proxy the
     * application does not trust, a request made over https arrives as http.
     */
    private function isThePageRequested(Request $request, string $to): bool
    {
        $target = $to;

        if (str_starts_with($to, '/') && ! str_starts_with($to, '//')) {
            $target = $request->getSchemeAndHttpHost().$to;
        }

        return $this->hostAndPath($target) === $this->hostAndPath($request->url());
    }

    /**
     * A URL as `//host/path`: without its scheme, its query, its fragment and a trailing slash, with
     * the host in lower case and without port 80 or 443, and with the path percent-decoded. A browser
     * sends a character outside ASCII percent-encoded, and the router decodes it before matching.
     */
    private function hostAndPath(string $url): string
    {
        $url = (string) preg_replace([self::SCHEME, '/[?#].*/s'], '', $url);

        if (preg_match('#^//([^/]*)(.*)#s', $url, $parts) === 1) {
            $url = '//'.strtolower((string) preg_replace('/:(?:80|443)\z/', '', $parts[1])).$parts[2];
        }

        return rtrim(rawurldecode($url), '/');
    }

    private function refusal(): string
    {
        $message = $this->translator->get('compleno::messages.consent_required');

        return is_string($message) ? $message : '';
    }
}
