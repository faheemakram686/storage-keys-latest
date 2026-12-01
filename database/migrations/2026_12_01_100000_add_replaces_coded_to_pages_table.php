<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a CMS page as the replacement of a coded page. Existing rows stay false, so older DB
 * copies of coded pages never replace anything.
 */
return new class extends Migration {
    public function up()
    {
        if (!Schema::hasColumn('pages', 'replaces_coded')) {
            Schema::table('pages', function (Blueprint $table) {
                $table->boolean('replaces_coded')->default(false);
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('pages', 'replaces_coded')) {
            Schema::table('pages', function (Blueprint $table) {
                $table->dropColumn('replaces_coded');
            });
        }
    }
};
