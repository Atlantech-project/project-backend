<?php

use App\Modules\AiBridge\Completion\CompletionMessage;
use App\Modules\AiBridge\Completion\CompletionRouter;
use App\Modules\AiBridge\Enums\RunJobType;
use App\Modules\AiBridge\Services\StaleRunSweeper;
use App\Modules\Shared\Enums\RunStatus;
use App\Modules\Shared\Models\AuditLog;
use App\Modules\Yard\Enums\TerminalRecommendationLifecycleStatus as Lifecycle;
use App\Modules\Yard\Models\TerminalRecommendation;
use App\Modules\Yard\Models\YardRun;
use Illuminate\Support\Facades\DB;

/*
 * P3-I3 (Q10): a yard run the stale sweep failed leaves its recommendation YARD_REC_REQUESTED; the Backend moves it to
 * GENERATION_FAILED so staff get "Regenerate" (CT-11).
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    config(['ai.run_stale_after_seconds' => 1800]);
});

afterEach(function () {
    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    DB::rollBack();
    DB::disconnect();
});

function yardRecommendation(Lifecycle $lifecycle): TerminalRecommendation
{
    $recommendation = TerminalRecommendation::factory()->create();
    $recommendation->forceFill(['lifecycle_status' => $lifecycle])->save();

    return $recommendation;
}

function routeYard(YardRun $run): void
{
    app(CompletionRouter::class)->route(CompletionMessage::forRun(RunJobType::YardPlacement, $run->id));
}

it('moves the recommendation of a run failed by the stale sweep to GENERATION_FAILED, audited', function () {
    $recommendation = yardRecommendation(Lifecycle::YardRecRequested);
    $run = YardRun::factory()->create(['terminal_recommendation_id' => $recommendation->id, 'status' => RunStatus::Running, 'started_at' => now()->subSeconds(1801)]);
    app(StaleRunSweeper::class)->sweep();

    routeYard($run);

    $recommendation->refresh();
    expect($recommendation->lifecycle_status)->toBe(Lifecycle::GenerationFailed)
        ->and($recommendation->failure_reason)->toStartWith('TIMEOUT: ')
        ->and(AuditLog::query()->where('entity_type', 'terminal_recommendations')->where('entity_id', $recommendation->id)->sole()->after_state['lifecycle_status'])->toBe('GENERATION_FAILED');
});

it('leaves the recommendation alone when the worker wrote the result, or a newer run owns it', function (string $case) {
    $recommendation = yardRecommendation($case === 'worker failed' ? Lifecycle::GenerationFailed : Lifecycle::YardRecRequested);
    $status = $case === 'done' ? ['status' => RunStatus::Done, 'outcome' => 'YARD_REC_GENERATED'] : ['status' => RunStatus::Failed, 'outcome' => 'GENERATION_FAILED', 'error_category' => 'TIMEOUT'];
    $run = YardRun::factory()->create(['terminal_recommendation_id' => $recommendation->id, 'finished_at' => now()] + $status);

    if ($case === 'newer run') {
        YardRun::factory()->create(['terminal_recommendation_id' => $recommendation->id]);
    }

    $before = $recommendation->lifecycle_status;
    routeYard($run);

    expect($recommendation->fresh()->lifecycle_status)->toBe($case === 'done' ? Lifecycle::YardRecRequested : $before)
        ->and($recommendation->fresh()->failure_reason)->toBeNull();
})->with(['worker failed', 'newer run', 'done']);
