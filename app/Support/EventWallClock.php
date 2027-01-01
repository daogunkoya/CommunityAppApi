<?php

declare(strict_types=1);

namespace App\Support;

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
}
