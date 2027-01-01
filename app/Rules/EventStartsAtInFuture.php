<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\EventWallClock;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class EventStartsAtInFuture implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) && ! is_numeric($value)) {
            $fail('The '.$attribute.' field must be a date after now.');

            return;
        }

        $raw = trim((string) $value);

        try {
            if (EventWallClock::hasExplicitOffset($raw)) {
                $instant = Carbon::parse($raw);
                if ($instant->lte(now())) {
                    $fail('The '.$attribute.' field must be a date after now.');
                }

                return;
            }

            $wallClock = Carbon::parse($raw, EventWallClock::timezone());
            if ($wallClock->lte(EventWallClock::now())) {
                $fail('The '.$attribute.' field must be a date after now.');
            }
        } catch (\Throwable) {
            $fail('The '.$attribute.' field must be a valid date.');
        }
    }
}
