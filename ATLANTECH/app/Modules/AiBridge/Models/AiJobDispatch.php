<?php

namespace App\Modules\AiBridge\Models;

use App\Modules\AiBridge\Enums\RunJobType;
use Database\Factories\AiBridge\AiJobDispatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The `ai_job_dispatches` table: the outbox of the AI jobs (P3-I2). One row per run, written in the run row's transaction;
 * `AiRunDispatcher` sends it after commit and the sweeper sends it again while the run is still QUEUED. Backend only.
 */
#[Table(name: 'ai_job_dispatches', timestamps: false)]
#[Fillable(['job_type', 'run_id', 'triggered_by_user_id', 'payload'])]
#[UseFactory(AiJobDispatchFactory::class)]
class AiJobDispatch extends Model
{
    /** @use HasFactory<AiJobDispatchFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'job_type' => RunJobType::class,
            'payload' => 'array',
            'last_sent_at' => 'datetime',
            'abandoned_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
