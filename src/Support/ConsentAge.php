<?php

declare(strict_types=1);

namespace Compleno\Support;

use Carbon\CarbonImmutable;

/**
 * Says whether a decision made at a given moment still counts today, by the value
 * `compleno.cookie.max_age_days` holds.
 *
 * The banner asks a visitor again after 180 days at the latest, so by default a decision older than
 * that counts as none on the server either. A decision of exactly the maximum age still counts.
 *
 * A decision dated more than 24 hours ahead does not count. The allowance is that wide on purpose:
 * the browser writes the unsigned cookie with the clock of the device, which can be off by a time
 * zone, while a signed cookie carries the clock of the server that captured the consent.
 *
 * A whole number from 1 in its plain spelling sets the days, also as text and with whitespace around it. Any
 * other value means 180, as does a config published before the key existed, and no value turns the
 * check off.
 */
final class ConsentAge
{
    private const int FALLBACK_DAYS = 180;

    private const int MILLISECONDS_PER_DAY = 86_400_000;

    /**
     * @param  int  $ts  the moment of the decision, in milliseconds since the Unix epoch
     * @param  mixed  $configured  what the configuration holds under compleno.cookie.max_age_days
     */
    public static function counts(int $ts, mixed $configured): bool
    {
        $age = CarbonImmutable::now()->getTimestampMs() - $ts;

        return $age >= -self::MILLISECONDS_PER_DAY
            && $age <= self::days($configured) * self::MILLISECONDS_PER_DAY;
    }

    /**
     * @param  mixed  $configured  what the configuration holds under compleno.cookie.max_age_days
     */
    private static function days(mixed $configured): int
    {
        // A boolean or a float is no number of days, although `(string) true` gives "1".
        if (! is_int($configured) && ! is_string($configured)) {
            return self::FALLBACK_DAYS;
        }

        $text = trim((string) $configured);
        $days = (int) $text;

        // Only the plain spelling of a whole number counts: no sign, no leading zero, no fraction.
        return $days >= 1 && (string) $days === $text ? $days : self::FALLBACK_DAYS;
    }
}
