<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Photos the customer app shows, set by staff in Admin → App Images.
     * One row per place: a fixed screen ("login_background", "type_unit"…),
     * a warehouse ("warehouse:62") or a floor ("floor:5").
     */
    public function up()
    {
        if (!Schema::hasTable('app_images')) {
            Schema::create('app_images', function (Blueprint $table) {
                $table->id();
                $table->string('slot', 64)->unique();
                $table->string('path');
                $table->timestamps();
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('app_images');
    }
};
