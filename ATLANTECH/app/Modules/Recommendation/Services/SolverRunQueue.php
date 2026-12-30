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
 * Queues a port-wide Part 2 solve, one at a time: no second solve while one is QUEUED or RUNNING (CT-10). Only
 * `Part2TriggerInbox` queues, and holds the triggers that arrive meanwhile. The new run is audited (FR-GL-02), with the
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
        $version = $this->lockVersion();

        if ($this->hasActiveRun()) {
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

    /**
     * Keep every new solve out until the caller's transaction ends, without locking the runs. Call it before any other
     * lock: a caller that already holds a request could deadlock (P4-K1 F1).
     *
     * @throws LogicException Without an open transaction, or when the `solver_version` setting is not seeded.
     */
    public function lock(): void
    {
        $this->lockVersion();
    }

    /**
     * Lock the queue until the caller's transaction ends, and say whether a solve can be queued now.
     *
     * @throws LogicException Without an open transaction, or when the `solver_version` setting is not seeded.
     */
    public function lockIfIdle(): bool
    {
        $this->lockVersion();

        return ! $this->hasActiveRun();
    }

    private function lockVersion(): PortSetting
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('The solve queue is locked in the transaction that creates the run row.');
        }

        return PortSetting::query()->where('setting_key', self::VERSION_SETTING_KEY)->lockForUpdate()->first()
            ?? throw new LogicException('The solver_version port setting is not seeded.');
    }

    private function hasActiveRun(): bool
    {
        return SolverRun::query()
            ->whereIn('status', [SolverRunStatus::Queued, SolverRunStatus::Running])
            ->lockForUpdate()
            ->first(['id']) !== null;
    }
}
