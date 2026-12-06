<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * DEC-64: a BAPLIE file finds its berthing request by the vessel (IMO number, else call sign) and the carrier voyage
 * number. `vessels.call_sign` becomes required and is searched, and the request keeps the voyage. The voyage stays
 * nullable for requests created before it; the API requires it on create. ai-impact: the BAPLIE worker no longer fills
 * `call_sign` (grant changed in `database/grants/workers.sql`, CT-12 and CT-15).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @throws RuntimeException When a vessel has no call sign: it must be entered first (DEC-64 Q1).
     */
    public function up(): void
    {
        $missing = DB::table('vessels')->whereNull('call_sign')->orderBy('id')->limit(20)->pluck('imo_number');

        if ($missing->isNotEmpty()) {
            throw new RuntimeException('DEC-64: enter a call sign for these vessels (IMO) before migrating: '.$missing->implode(', '));
        }

        Schema::table('vessels', function (Blueprint $table) {
            $table->string('call_sign', 10)->nullable(false)->comment('Required (DEC-64); the BAPLIE auto-match searches it when the file has no IMO number')->change();
            $table->index('call_sign', 'idx_vessel_call_sign');
        });

        Schema::table('berthing_requests', function (Blueprint $table) {
            $table->string('carrier_voyage_number', 17)->nullable()->after('external_reference')->comment('Carrier voyage number (EDIFACT an..17), trimmed and upper-case; required by the API on create; unique among the open requests of a vessel, checked in code (DEC-64)');
            $table->index(['vessel_id', 'carrier_voyage_number'], 'idx_br_vessel_voyage');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('berthing_requests', function (Blueprint $table) {
            $table->dropIndex('idx_br_vessel_voyage');
            $table->dropColumn('carrier_voyage_number');
        });

        Schema::table('vessels', function (Blueprint $table) {
            $table->dropIndex('idx_vessel_call_sign');
            $table->string('call_sign', 10)->nullable()->comment('Nullable')->change();
        });
    }
};
