<?php

declare(strict_types=1);

namespace Compleno\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;

/**
 * Says which site a request belongs to, for the embed and for the consent cookie alike.
 *
 * An application with one site names it in `compleno.site_id`, and the Site-IDs it carried before a
 * rotation in `compleno.previous_site_ids`. An application with several names the site of each request
 * with `Compleno::resolveSiteUsing()`. While such a function is set, it alone answers: the
 * configuration is not read, also where it answers `null`, so a request without a site never takes
 * the site of another one.
 *
 * Bound as a singleton, unlike the consent manager: an application names its function once, in
 * `boot()`, and a worker that forgets scoped instances between two requests has to keep it. It holds
 * that function and nothing of a request.
 *
 * @internal
 */
final class CurrentSite
{
    /** @var (Closure(Request): (string|array<mixed>|null))|null */
    private ?Closure $resolver = null;

    /**
     * @param  (Closure(Request): (string|array<mixed>|null))|null  $resolver  null reads the configuration again
     */
    public function resolveUsing(?Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * The Site-ID of the request, followed by those it carried before a rotation, each with the
     * whitespace around it taken off. Empty when the request has no site: a current ID that is missing,
     * blank, not text or no UTF-8 names none, and the former ones then count for nothing. A former
     * entry of that kind is passed over.
     *
     * @param  Request|null  $request  the request the function is asked about, the container's by default
     * @return list<string>
     */
    public function ids(?Request $request = null): array
    {
        // The container is asked for a request only where a function is set, which alone needs one.
        $named = $this->resolver instanceof Closure
            ? $this->namedBy($this->resolver, $request ?? Container::getInstance()->make(Request::class))
            : $this->configured();

        $ids = array_map($this->readable(...), $named);

        return ($ids[0] ?? null) === null ? [] : array_values(array_filter($ids, is_string(...)));
    }

    /**
     * What the function names for a request: its Site-ID alone, or a list with the current one first.
     *
     * @param  Closure(Request): (string|array<mixed>|null)  $resolver
     * @return list<mixed>
     */
    private function namedBy(Closure $resolver, Request $request): array
    {
        $answer = $resolver($request);

        return match (true) {
            is_string($answer) => [$answer],
            is_array($answer) => array_values($answer),
            default => [],
        };
    }

    /**
     * What the configuration names: `compleno.site_id`, and after it the entries of
     * `compleno.previous_site_ids`, a comma-separated string as the environment gives it or a list in a
     * published config.
     *
     * @return list<mixed>
     */
    private function configured(): array
    {
        $former = Settings::get('compleno.previous_site_ids');

        return [
            Settings::get('compleno.site_id'),
            ...match (true) {
                is_string($former) => explode(',', $former),
                is_array($former) => array_values($former),
                default => [],
            },
        ];
    }

    /**
     * The Site-ID an entry names, or null when it names none.
     *
     * The whitespace around it is taken off, since a trailing newline in a .env value is invisible in
     * every editor. It has to be valid UTF-8, not merely filled: escaping replaces an undecodable byte
     * with U+FFFD, so the embed would carry an ID that nobody named and the loader could not resolve.
     *
     * @param  mixed  $id  an entry of the configuration or of the function's answer; this is the check that narrows it
     */
    private function readable(mixed $id): ?string
    {
        if (! is_string($id)) {
            return null;
        }

        $id = trim($id);

        return $id !== '' && mb_check_encoding($id, 'UTF-8') ? $id : null;
    }
}
