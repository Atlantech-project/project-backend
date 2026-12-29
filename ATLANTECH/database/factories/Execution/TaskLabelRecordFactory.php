<?php

namespace Database\Factories\Execution;

use App\Modules\Access\Models\User;
use App\Modules\Execution\Enums\TaskLabel;
use App\Modules\Execution\Models\TaskLabelRecord;
use App\Modules\Plan\Models\PlanComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TaskLabelRecord>
 */
class TaskLabelRecordFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'plan_component_id' => PlanComponent::factory(),
            'user_id' => User::factory(),
            'label' => TaskLabel::Updated,
            'set_at' => now(),
        ];
    }
}
