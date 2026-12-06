<?php

namespace App\Modules\Recommendation\Services;

use App\Modules\AiBridge\Messages\Part2SolveMessage;
use App\Modules\AiBridge\Messages\Part2Trigger;
use App\Modules\AiBridge\Services\AiRunDispatcher;
use App\Modules\MasterData\Models\PortSetting;
use App\Modules\Recommendation\Enums\SolverRunStatus;
use App\Modules\Recommendation\Enums\SolverRunTriggerType;
use App\Modules\Recommendation\Models\SolverRun;
use App\Modules\Shared\Audit\AuditService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Queues a port-wide Part 2 solve, one at a time: no second solve while one is QUEUED or RUNNING (CT-10). Holding and
 * merging the triggers that arrive meanwhile is the caller's job (Phase 4). The new run is audited (FR-GL-02), with the
 * MANUAL user as the actor, or none for an automatic solve.
 */
class SolverRunQueue
{
    /**
     * The `port_settings` key with the version written on a new run (DEC-02). Its row is also the lock of this queue (Q12).
     */
    public const string VERSION_SETTING_KEY = 'solver_version';

    public function __construct(private readonly AiRunDispatcher $dispatcher, private readonly AuditService $audit) {}

    /**
     * @param  list<Part2Trigger>  $triggers  In the order they were received.
     * @return ?SolverRun Null, with nothing written, while another solve is QUEUED or RUNNING.
     *
     * @throws LogicException Without an open transaction, or when the `solver_version` setting is not seeded.
     */
    public function queue(array $triggers, CarbonInterface $horizonStart, CarbonInterface $horizonEnd): ?SolverRun
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A run row is created in the same transaction as the change that causes it.');
        }

        $version = PortSetting::query()->where('setting_key', self::VERSION_SETTING_KEY)->lockForUpdate()->first()
            ?? throw new LogicException('The solver_version port setting is not seeded.');

        $active = SolverRun::query()
            ->whereIn('status', [SolverRunStatus::Queued, SolverRunStatus::Running])
            ->lockForUpdate()
            ->first(['id']);

        if ($active !== null) {
            return null;
        }

        $preview = Part2SolveMessage::make(0, $triggers);

        $run = new SolverRun([
            'trigger_type' => SolverRunTriggerType::from($preview->payload['trigger_type']),
            'triggered_by' => $preview->triggeredByUserId,
            'horizon_start' => $horizonStart,
            'horizon_end' => $horizonEnd,
            'queued_at' => now(),
        ]);
        $run->forceFill(['status' => SolverRunStatus::Queued, 'solver_version' => $version->setting_value])->save();
        $this->audit->recordCreated($run->refresh(), $run->triggered_by);

        $this->dispatcher->queue(Part2SolveMessage::make($run->id, $triggers));

        return $run;
    }
}
