<?php

namespace Database\Factories;

use App\Models\User;
use App\Services\MeetingCodeGenerator;
use Illuminate\Database\Eloquent\Factories\Factory;

class MeetingFactory extends Factory
{
    public function definition(): array
    {
        return ['host_id' => User::factory(), 'code' => app(MeetingCodeGenerator::class)->generate(), 'title' => fake()->sentence(3), 'status' => 'waiting'];
    }
}
