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
