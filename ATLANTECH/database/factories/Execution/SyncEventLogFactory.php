<?php

namespace Database\Factories\Execution;

use App\Modules\Access\Models\User;
use App\Modules\Execution\Enums\SyncEventResult;
use App\Modules\Execution\Models\SyncEventLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SyncEventLog>
 */
class SyncEventLogFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_event_id' => fake()->uuid(),
            'user_id' => User::factory(),
            'type' => 'STATUS_UPDATE',
            'payload' => ['plan_component_id' => 1, 'new_status' => 'STARTED'],
            'result' => SyncEventResult::Applied,
            'reported_at' => now(),
            'received_at' => now(),
            'sync_source' => 'TABLET',
        ];
    }
}
