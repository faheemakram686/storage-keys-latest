<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * For the automatic punch-out when an employee leaves the work location:
     * - first_outside_at: when the employee first left the site during this
     *   open punch (UTC); cleared when they come back or punch out.
     * - location_state: the last location event and its answer, so a repeated
     *   event gets the same answer.
     * - auto_reviewed_at: when a manager reviewed an automatic punch-out.
     */
    public function up()
    {
        Schema::table('attendance_details', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_details', 'first_outside_at')) {
                $table->timestamp('first_outside_at')->nullable()->index();
            }
            if (!Schema::hasColumn('attendance_details', 'location_state')) {
                $table->text('location_state')->nullable();
            }
            if (!Schema::hasColumn('attendance_details', 'auto_reviewed_at')) {
                $table->timestamp('auto_reviewed_at')->nullable();
            }
        });
    }

    public function down()
    {
        Schema::table('attendance_details', function (Blueprint $table) {
            foreach (['first_outside_at', 'location_state', 'auto_reviewed_at'] as $column) {
                if (Schema::hasColumn('attendance_details', $column)) {
                    if ($column === 'first_outside_at') {
                        $table->dropIndex(['first_outside_at']);
                    }
                    $table->dropColumn($column);
                }
            }
        });
    }
};
