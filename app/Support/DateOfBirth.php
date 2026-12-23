<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\Carbon;

class DateOfBirth
{
    public static function from(array $input): ?string
    {
        $candidates = [
            $input['date_of_birth'] ?? null,
            $input['dateOfBirth'] ?? null,
            data_get($input, 'profile.date_of_birth'),
            data_get($input, 'profile.dateOfBirth'),
        ];

        foreach ($candidates as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    public static function parse(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function isAtLeastMinimumAge(?string $value, int $minimumAge = 13): bool
    {
        $date = self::parse($value);
        if (! $date) {
            return false;
        }

        return $date->lte(now()->subYears($minimumAge)->startOfDay())
            && $date->gt(Carbon::parse('1900-01-01')->startOfDay());
    }

    /**
     * @return array{ok: bool, status: int, message: string, errors: array<string, array<int, string>>, requires_date_of_birth: bool}
     */
    public static function validateForNewAccount(?string $value): array
    {
        if (! $value) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Date of birth is required to create an account.',
                'errors' => [
                    'date_of_birth' => ['Date of birth is required to create an account.'],
                ],
                'requires_date_of_birth' => true,
            ];
        }

        if (! self::parse($value)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Date of birth must be a valid date.',
                'errors' => [
                    'date_of_birth' => ['Date of birth must be a valid date.'],
                ],
                'requires_date_of_birth' => true,
            ];
        }

        if (! self::isAtLeastMinimumAge($value)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'You must be at least 13 years old to create an account.',
                'errors' => [
                    'date_of_birth' => ['You must be at least 13 years old.'],
                ],
                'requires_date_of_birth' => false,
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'message' => '',
            'errors' => [],
            'requires_date_of_birth' => false,
        ];
    }
}
