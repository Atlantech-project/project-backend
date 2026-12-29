<?php

namespace App\Modules\Execution\Listeners;

use App\Modules\Execution\Events\TaskChanged;
use App\Modules\Realtime\Mobile\MobileEvent;
use App\Modules\Realtime\Mobile\MobilePublisher;

/**
 * `TASK_UPDATED` to the tablets of the task's user (CT-06 §2). A failed send is only logged: the task comes with the next
 * `GET /sync/changes`.
 */
class PublishTaskUpdated
{
    public function __construct(private readonly MobilePublisher $publisher) {}

    public function handle(TaskChanged $event): void
    {
        $this->publisher->publish(MobileEvent::taskUpdated($event->userId, $event->planComponentId));
    }
}
