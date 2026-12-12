<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * DEC-65 (INT-B7): the Part 3 worker records the SHA-256 of each model artefact in the database, so the hash cannot be
 * replaced together with the file. Nullable: seeded versions and rows written before this column stay valid; the worker
 * fills it on INSERT (grant in `database/grants/workers.sql`). ai-impact: CT-15 v1.3, CT-17 (`schema.sql`).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ml_model_versions', function (Blueprint $table) {
            $table->char('artifact_sha256', 64)->nullable()->after('artifact_path')->comment('SHA-256 of the artefact file, lower-case hex, written by the worker on INSERT (DEC-65)');
        });

        DB::statement('ALTER TABLE `ml_model_versions` ADD CONSTRAINT `chk_mlv_sha256` CHECK (((artifact_sha256 is null) or regexp_like(artifact_sha256, \'^[0-9a-f]{64}$\', \'c\')))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE `ml_model_versions` DROP CHECK `chk_mlv_sha256`');

        Schema::table('ml_model_versions', function (Blueprint $table) {
            $table->dropColumn('artifact_sha256');
        });
    }
};
