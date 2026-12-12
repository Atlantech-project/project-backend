<?php

use App\Modules\AiBridge\Console\ConsumeAiResults;
use App\Modules\Recommendation\Models\Part1Run;
use App\Modules\Shared\Enums\RunStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/*
 * P3-I3: the completion consumer reads queue:ai-results with BLPOP (DEC-01) and never stops on a bad message.
 */

beforeEach(function () {
    useSchemaDatabase();
    useTestingTransactionManager();
    DB::beginTransaction();
    Redis::connection('ai')->del(ConsumeAiResults::QUEUE);
    config(['ai.consume_block_seconds' => 1]);
});

afterEach(function () {
    Redis::connection('ai')->del(ConsumeAiResults::QUEUE);
    DB::rollBack();
    DB::disconnect();
});

it('handles a pushed message and drops invalid ones without stopping', function () {
    Log::spy();
    $run = Part1Run::factory()->create(['status' => RunStatus::Done, 'outcome' => 'WINDOWS_FOUND', 'finished_at' => now()]);
    Redis::connection('ai')->rpush(ConsumeAiResults::QUEUE, '{not json', completionJson(['outcome' => 'PARSED']), completionJson(['run_id' => $run->id]));

    $this->artisan('ai:consume-results', ['--max-messages' => 3, '--max-time' => 30])
        ->expectsOutputToContain('Messages read: 3.')
        ->assertSuccessful();

    expect($run->fresh()->result_handled_at)->not->toBeNull()
        ->and(Redis::connection('ai')->llen(ConsumeAiResults::QUEUE))->toBe(0);
    Log::shouldHaveReceived('error')->twice();
});

it('exits after --max-time when nothing arrives, for the supervisor to restart it', function () {
    $this->artisan('ai:consume-results', ['--max-time' => 1])
        ->expectsOutputToContain('Messages read: 0.')
        ->assertSuccessful();
});
