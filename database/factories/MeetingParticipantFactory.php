<?php

namespace Database\Factories;

use App\Models\Meeting;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class MeetingParticipantFactory extends Factory
{
    public function definition(): array
    {
        return [
            'meeting_id' => Meeting::factory(),
            'user_id' => null,
            'identity' => (string) Str::uuid(),
            'display_name' => fake()->name(),
            'access_token_hash' => hash('sha256', Str::random(64)),
            'access_token_expires_at' => now()->addDay(),
        ];
    }
}
