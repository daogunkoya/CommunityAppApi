<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use Illuminate\Foundation\Http\FormRequest;

class UpdateEventRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $event = $this->route('event');

        return $event && $event->organiser_id === $this->user()->id;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    protected function prepareForValidation(): void
    {
        if ($this->filled('starts_at')) {
            $this->merge(['starts_at' => \App\Support\EventWallClock::toWallClock($this->input('starts_at'))]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'game_type_id' => ['sometimes', 'exists:game_types,id'],
            'location' => ['sometimes', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'city' => ['sometimes', 'nullable', 'string', 'max:255'],
            'state' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'country' => ['sometimes', 'nullable', 'string', 'max:255'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'starts_at' => ['sometimes', 'date', new \App\Rules\EventStartsAtInFuture],
            'skill_level' => ['sometimes', 'integer', 'min:1', 'max:3'],
            'max_participants' => ['nullable', 'integer', 'min:1', 'max:50'],
            'waiting_list_enabled' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'venue_booked' => ['sometimes', 'boolean'],
        ];
    }
}
