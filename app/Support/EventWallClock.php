<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;

final class EventWallClock
{
    public static function timezone(): string
    {
        return (string) config('app.event_wall_clock_timezone', 'Europe/London');
    }

    public static function now(): CarbonInterface
    {
        return now(self::timezone());
    }

    public static function nowString(): string
    {
        return self::now()->format('Y-m-d H:i:s');
    }

    public static function hasExplicitOffset(string $value): bool
    {
        return (bool) preg_match('/(?:Z|[+-]\d{2}:?\d{2}|[+-]\d{4})$/i', trim($value));
    }

    /**
     * Convert an offset/Z timestamp to Europe/London wall-clock.
     * Zone-less values are returned unchanged.
     */
    public static function toWallClock(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return $value;
        }

        $raw = trim($value);
        if (! self::hasExplicitOffset($raw)) {
            return $raw;
        }

        return Carbon::parse($raw)->timezone(self::timezone())->format('Y-m-d H:i:s');
    }

    public static function isFuture(mixed $startsAt): bool
    {
        if (! $startsAt) {
            return false;
        }

        return Carbon::parse($startsAt)->format('Y-m-d H:i:s') > self::nowString();
    }

    public static function isPast(mixed $startsAt): bool
    {
        if (! $startsAt) {
            return false;
        }

        return Carbon::parse($startsAt)->format('Y-m-d H:i:s') < self::nowString();
    }
}
