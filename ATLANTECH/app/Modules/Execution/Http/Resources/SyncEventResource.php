<?php

namespace App\Modules\Execution\Http\Resources;

use App\Modules\Execution\Models\SyncEventLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the event history (CT-07 section 5).
 *
 * @mixin SyncEventLog
 */
class SyncEventResource extends JsonResource
{
    /**
     * @param  array<string, mixed>|null  $task
     */
    public function __construct(mixed $resource, private readonly ?array $task = null)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'client_event_id' => $this->client_event_id,
            'type' => $this->type,
            'payload' => $this->payload,
            'result' => $this->result,
            'reason_code' => $this->reason_code,
            'reported_at' => $this->reported_at,
            'received_at' => $this->received_at,
            'sync_source' => $this->sync_source,
            'task' => $this->task,
        ];
    }
}
