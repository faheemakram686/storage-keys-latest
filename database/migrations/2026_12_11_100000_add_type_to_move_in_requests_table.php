<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Move-in and move-out requests share one table. Until now the app's
 * move-out request was only told apart by the free-text note, so add a
 * real type column. Existing rows stay move_in unless their note says
 * move_out.
 */
return new class extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('move_in_requests', 'type')) {
            return;
        }

        Schema::table('move_in_requests', function (Blueprint $table) {
            $table->string('type', 20)->default('move_in')->after('contract_id')->index();
        });

        DB::table('move_in_requests')
            ->whereRaw("LOWER(TRIM(note)) IN ('move_out', 'move-out', 'moveout', 'move out')")
            ->update(['type' => 'move_out']);
    }

    public function down()
    {
        if (!Schema::hasColumn('move_in_requests', 'type')) {
            return;
        }

        Schema::table('move_in_requests', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropColumn('type');
        });
    }
};
