<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When the contact proved by SMS code that the phone number is theirs. */
    public function up()
    {
        if (!Schema::hasColumn('contacts', 'phone_verified_at')) {
            Schema::table('contacts', function (Blueprint $table) {
                $table->timestamp('phone_verified_at')->nullable()->after('phone');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('contacts', 'phone_verified_at')) {
            Schema::table('contacts', function (Blueprint $table) {
                $table->dropColumn('phone_verified_at');
            });
        }
    }
};
