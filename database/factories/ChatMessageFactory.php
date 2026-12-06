<?php

namespace Database\Factories;

use App\Models\MeetingParticipant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class ChatMessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'participant_id' => MeetingParticipant::factory(),
            'meeting_id' => fn (array $attributes) => MeetingParticipant::findOrFail($attributes['participant_id'])->meeting_id,
            'client_id' => (string) Str::uuid(),
            'body' => fake()->sentence(),
        ];
    }
}
