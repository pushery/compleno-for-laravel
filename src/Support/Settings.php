<?php

declare(strict_types=1);

namespace Compleno\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Reads a setting at the moment it is needed.
 *
 * No object that reads through this class holds the configuration. Laravel Octane builds the
 * application once and hands each request a clone with its own copy of it, while an object built
 * before that, as the consent manager is when the application uses the facade in `boot()`, would
 * keep reading the copy it was built with.
 *
 * @internal
 */
final class Settings
{
    /**
     * @param  mixed  $default  the answer for a key the configuration lacks, of any type a setting can have
     * @return mixed whatever the application wrote under the key; the caller narrows it
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return Container::getInstance()->make(Config::class)->get($key, $default);
    }
}
