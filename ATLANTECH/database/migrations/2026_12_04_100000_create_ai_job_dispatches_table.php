<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P3-I2 (Q1): the outbox of the AI jobs. One row per run, written in the same transaction as the run row, so the sweeper
 * can send the same job again when its message never reached a worker (CT-08 §5, DEC-11). Backend-only, like the
 * framework tables of CT-17 §3: no worker grant.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ai_job_dispatches', function (Blueprint $table) {
            $table->id();
            $table->enum('job_type', ['PART1_RUN', 'PART2_SOLVE', 'YARD_PLACEMENT', 'BAPLIE_PARSE'])->comment('Names the run table; VALIDATION has no run row');
            $table->unsignedBigInteger('run_id')->comment('The QUEUED run row the job is for');
            $table->unsignedBigInteger('triggered_by_user_id')->nullable()->comment('As sent in the envelope (CT-08 §3)');
            $table->json('payload')->comment('The payload as built for C-01 to C-04, sent again as it is');
            $table->char('last_job_id', 36)->nullable()->comment('job_id of the last message sent');
            $table->text('last_envelope')->nullable()->comment('The exact last message (TEXT, not JSON: LPOS needs the same bytes)');
            $table->unsignedSmallInteger('send_count')->default(0);
            $table->dateTime('last_sent_at', 6)->nullable()->comment('Last send, or the sweep that took the row to send it; NULL = never');
            $table->string('last_error', 500)->nullable();
            $table->dateTime('abandoned_at')->nullable()->comment('The message failed envelope validation: never sent again');
            $table->dateTime('created_at', 6)->useCurrent();

            $table->unique(['job_type', 'run_id'], 'uq_ajd_run');
            $table->index(['abandoned_at', 'last_sent_at'], 'idx_ajd_sweep');
            $table->foreign('triggered_by_user_id', 'fk_ajd_user')->references('id')->on('users');

            $table->comment('Outbox of the AI jobs (P3-I2). Backend only; no worker grant.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_job_dispatches');
    }
};
