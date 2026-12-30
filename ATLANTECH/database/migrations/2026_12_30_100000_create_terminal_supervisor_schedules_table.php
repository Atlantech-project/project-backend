<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P5-M5: who supervises the yard of a terminal on which shift. The terminal is kept on the row and is part of the key: the entries of
 * a supervisor who moves to another terminal stay as they were and do not block the new terminal. Backend-only, like `task_labels`: no worker grant.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('terminal_supervisor_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('terminal_id');
            $table->unsignedBigInteger('supervisor_user_id');
            $table->date('shift_date')->comment('Port local date the shift starts on');
            $table->unsignedBigInteger('port_shift_id');
            $table->unsignedBigInteger('created_by');

            $table->unique(['terminal_id', 'shift_date', 'port_shift_id', 'supervisor_user_id'], 'uq_terminal_supervisor_schedule');
            $table->index(['supervisor_user_id'], 'fk_tss_supervisor');
            $table->index(['port_shift_id'], 'fk_tss_shift');
            $table->index(['created_by'], 'fk_tss_created_by');

            $table->foreign('terminal_id', 'fk_tss_terminal')->references('id')->on('terminals');
            $table->foreign('supervisor_user_id', 'fk_tss_supervisor')->references('id')->on('users');
            $table->foreign('port_shift_id', 'fk_tss_shift')->references('id')->on('port_shifts');
            $table->foreign('created_by', 'fk_tss_created_by')->references('id')->on('users');

            $table->comment('Which yard supervisor works which fixed shift on which day (P5-M5). Backend only; no worker grant.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('terminal_supervisor_schedules');
    }
};
