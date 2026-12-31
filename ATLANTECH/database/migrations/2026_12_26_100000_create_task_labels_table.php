<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P5-O1 (DEC-58): the `system_label` of a task, which belongs to the user and not to the component: a re-assigned task
 * keeps its label for the old user. `CANCELLED` is not written, it follows from the plan. Backend-only, like
 * `ai_job_dispatches`: no worker grant.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('task_labels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('plan_component_id');
            $table->unsignedBigInteger('user_id');
            $table->enum('label', ['UPDATED', 'OVERRIDDEN', 'CANCELLED'])->nullable()->comment('NULL = cleared; the row stays so the tablet learns it. CANCELLED follows from the plan and is not written');
            $table->dateTime('set_at', 6)->comment('UTC. An OVERRIDDEN task leaves the list 24 hours later');
            $table->dateTime('updated_at', 6);

            $table->unique(['plan_component_id', 'user_id'], 'uq_tl_component_user');
            $table->index(['user_id', 'updated_at'], 'idx_tl_user');
            $table->foreign('plan_component_id', 'fk_tl_component')->references('id')->on('plan_components')->cascadeOnDelete();
            $table->foreign('user_id', 'fk_tl_user')->references('id')->on('users');

            $table->comment('system_label of a field task per user (P5-O1). Backend only; no worker grant.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('task_labels');
    }
};
