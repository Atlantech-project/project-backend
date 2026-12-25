<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P5-O2 (DEC-63, CT-07 section 5): every event `POST /sync/events` answers, with its first result, kept 12 months.
 * Backend-only: no worker grant.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sync_event_logs', function (Blueprint $table) {
            $table->id();
            $table->char('client_event_id', 36);
            $table->unsignedBigInteger('user_id');
            $table->string('type', 40)->nullable()->comment('As sent; may be invalid on a rejected event');
            $table->json('payload')->nullable()->comment('As sent');
            $table->enum('result', ['APPLIED', 'DUPLICATE', 'REJECTED']);
            $table->enum('reason_code', ['PLAN_CANCELLED', 'ILLEGAL_TRANSITION', 'NOT_ASSIGNED', 'NOT_FOUND', 'INVALID_EVENT'])->nullable();
            $table->dateTime('reported_at', 6)->nullable()->comment('UTC, device time; NULL when it could not be read');
            $table->dateTime('client_sent_at', 6)->nullable();
            $table->dateTime('received_at', 6);
            $table->string('sync_source', 10)->nullable();

            $table->unique('client_event_id', 'uq_sel_event');
            $table->index(['user_id', 'reported_at'], 'idx_sel_user_reported');
            $table->index(['received_at'], 'idx_sel_received');
            $table->foreign('user_id', 'fk_sel_user')->references('id')->on('users');

            $table->comment('Mobile sync events and their first result (DEC-63). Backend only; purged after 12 months.');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_event_logs');
    }
};
