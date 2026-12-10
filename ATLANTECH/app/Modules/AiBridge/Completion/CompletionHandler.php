<?php

namespace App\Modules\AiBridge\Completion;

/**
 * The Backend's reaction to one finished job type (CT-14 "What the Backend does on receipt"). A domain module implements it
 * and registers it in `CompletionHandlers` from its service provider (P4-J2, P4-K1, P6-P2, P6-R2 …).
 *
 * `handle()` runs inside the router's transaction, after the run was claimed: write and audit here, and dispatch only
 * `ShouldDispatchAfterCommit` events. Never push to Redis or send SSE directly: a rollback must leave nothing behind.
 */
interface CompletionHandler
{
    /**
     * @param  RunOutcome|null  $outcome  Null for VALIDATION and PART3_EVALUATION, which have no run row.
     */
    public function handle(CompletionMessage $completion, ?RunOutcome $outcome): void;
}
