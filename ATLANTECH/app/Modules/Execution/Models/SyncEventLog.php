<?php

namespace App\Modules\Execution\Models;

use App\Modules\Execution\Enums\SyncEventReason;
use App\Modules\Execution\Enums\SyncEventResult;
use Database\Factories\Execution\SyncEventLogFactory;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The `sync_event_logs` table: one row per answered sync event (P5-O2).
 */
#[Table(name: 'sync_event_logs', timestamps: false)]
#[DateFormat('Y-m-d H:i:s.u')]
#[Fillable(['client_event_id', 'user_id', 'type', 'payload', 'result', 'reason_code', 'reported_at', 'client_sent_at', 'received_at', 'sync_source'])]
#[UseFactory(SyncEventLogFactory::class)]
class SyncEventLog extends Model
{
    /** @use HasFactory<SyncEventLogFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'result' => SyncEventResult::class,
            'reason_code' => SyncEventReason::class,
            'reported_at' => 'datetime',
            'client_sent_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }
}
