<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P4-K1 (Q1, Q10): the Part 2 triggers received and not sent yet. A trigger is stored in the transaction of the change that
 * causes it and deleted when a solve takes it, so none is lost while another solve is QUEUED or RUNNING (CT-10). Backend
 * only, like `ai_job_dispatches`: no worker grant.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('part2_held_triggers', function (Blueprint $table) {
            $table->id()->comment('The order received: the last MANUAL user goes in the envelope (CT-10)');
            $table->enum('trigger_type', ['NEW_REQUEST', 'REPLAN', 'RESOURCE_CHANGE', 'MANUAL']);
            $table->json('berthing_request_ids')->comment('At least one id');
            $table->unsignedBigInteger('requested_by_user_id')->nullable()->comment('MANUAL only');
            $table->json('changed_resources')->nullable()->comment('RESOURCE_CHANGE only: [{type, id}]');
            $table->unsignedBigInteger('operational_plan_id')->nullable()->comment('REPLAN only');
            $table->string('context_note', 500)->nullable();
            $table->dateTime('created_at', 6)->useCurrent();

            $table->foreign('requested_by_user_id', 'fk_pht_user')->references('id')->on('users');
            $table->foreign('operational_plan_id', 'fk_pht_plan')->references('id')->on('operational_plans');

            $table->comment('Part 2 triggers waiting for the next solve (P4-K1). Backend only; no worker grant.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('part2_held_triggers');
    }
};
