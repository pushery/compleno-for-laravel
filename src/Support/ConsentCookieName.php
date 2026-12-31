<?php

declare(strict_types=1);

namespace Compleno\Support;

/**
 * Reads the name of the consent cookie from the value `compleno.cookie.name` holds.
 *
 * Two places read the name: the cookie parser, to find the cookie, and the service provider, to keep
 * it out of Laravel's EncryptCookies. They have to agree, or the parser reads a cookie the middleware
 * has already turned into null. The env helper gives an empty string for `COMPLENO_COOKIE_NAME=` and
 * null for `COMPLENO_COOKIE_NAME=null`. Neither names a cookie, so both mean the shipped name.
 *
 * A cookie name holds no whitespace, so the whitespace around the configured value is taken off: a
 * quoted value in .env keeps a stray space or line break that no editor shows. A value of whitespace
 * alone names no cookie either and means the shipped name.
 */
final class ConsentCookieName
{
    public const string FALLBACK = 'compleno_consent';

    /**
     * @param  mixed  $configured  what the configuration holds under compleno.cookie.name
     */
    public static function read(mixed $configured): string
    {
        $name = is_string($configured) ? trim($configured) : '';

        return $name !== '' ? $name : self::FALLBACK;
    }
}
