<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use Illuminate\Foundation\Http\FormRequest;

class StoreEventRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    protected function prepareForValidation(): void
    {
        if (! $this->filled('title') && $this->filled('name')) {
            $this->merge(['title' => $this->input('name')]);
        }

        if ($this->filled('starts_at')) {
            $this->merge(['starts_at' => \App\Support\EventWallClock::toWallClock($this->input('starts_at'))]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:255'],
            'game_type_id' => ['required', 'exists:game_types,id'],
            'location' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'community_name' => ['nullable', 'string', 'max:255'],
            'borough' => ['nullable', 'string', 'max:255'],
            'starts_at' => ['required', 'date', new \App\Rules\EventStartsAtInFuture],
            'skill_level' => ['required', 'integer', 'min:1', 'max:3'],
            'max_participants' => ['nullable', 'integer', 'min:1', 'max:50'],
            'waiting_list_enabled' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'venue_booked' => ['boolean'],
        ];
    }
}
