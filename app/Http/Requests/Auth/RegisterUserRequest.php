<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RegisterUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        $fullName = $this->input('fullName');
        if (! $fullName && $this->filled('first_name')) {
            $fullName = trim($this->input('first_name').' '.$this->input('last_name', ''));
            $merge['fullName'] = $fullName;
        }

        if (is_string($fullName) && trim($fullName) !== '' && ! $this->filled('first_name')) {
            $parts = preg_split('/\s+/', trim($fullName), 2) ?: [];
            $merge['first_name'] = $parts[0] ?? '';
            $merge['last_name'] = $parts[1] ?? ($parts[0] ?? '');
        }

        if (! $this->filled('dateOfBirth') && $this->filled('date_of_birth')) {
            $merge['dateOfBirth'] = $this->input('date_of_birth');
        }

        $dateOfBirth = $merge['dateOfBirth'] ?? $this->input('dateOfBirth');
        if ($dateOfBirth && ! $this->filled('date_of_birth')) {
            $merge['date_of_birth'] = $dateOfBirth;
        }

        if (! $this->filled('mainGoal') && $this->filled('main_goal')) {
            $merge['mainGoal'] = $this->input('main_goal');
        }

        if (! $this->filled('authProvider') && $this->filled('auth_provider')) {
            $merge['authProvider'] = $this->input('auth_provider');
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'fullName' => ['required', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'dateOfBirth' => ['required', 'date', 'before_or_equal:'.now()->subYears(13)->toDateString(), 'after:1900-01-01'],
            'date_of_birth' => ['required', 'date', 'before_or_equal:'.now()->subYears(13)->toDateString(), 'after:1900-01-01'],
            'gender' => ['nullable', 'in:male,female,prefer-not-to-say,prefer_not_to_say'],
            'location' => ['nullable', 'string'],
            'radius' => ['integer', 'min:1', 'max:50'],
            'selectedSports' => ['required', 'array', 'min:1'],
            'selectedSports.*' => ['exists:game_types,id'],
            'skillLevels' => ['required', 'array'],
            'skillLevels.*' => ['string', 'in:beginner,intermediate,advanced,expert'],
            'mainGoal' => ['required', 'string'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required_if:authProvider,email', 'nullable', 'string', 'min:8', 'confirmed'],
            'authProvider' => ['required', 'in:email,facebook,google,apple'],
            'authProviderId' => ['nullable', 'string'],
        ];
    }
}
