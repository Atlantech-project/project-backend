<?php

namespace Database\Factories\AiBridge;

use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Models\AiJobDispatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A dispatch that was never sent. Tests that need a run row create it and pass its id as `run_id`.
 *
 * @extends Factory<AiJobDispatch>
 */
class AiJobDispatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'job_type' => RunJobType::Part1Run,
            'run_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'triggered_by_user_id' => null,
            'payload' => ['berthing_request_id' => 1, 'reason' => 'CUSTOMS_APPROVAL'],
            'last_job_id' => null,
            'last_envelope' => null,
            'send_count' => 0,
            'last_sent_at' => null,
            'last_error' => null,
            'abandoned_at' => null,
            'created_at' => now(),
        ];
    }
}
