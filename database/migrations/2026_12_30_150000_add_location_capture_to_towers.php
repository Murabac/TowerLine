<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('towers', function (Blueprint $table) {
            $table->string('location_source', 20)->nullable()->after('longitude');
            $table->unsignedInteger('location_accuracy_m')->nullable()->after('location_source');
        });
    }

    public function down(): void
    {
        Schema::table('towers', fn (Blueprint $table) => $table->dropColumn(['location_source', 'location_accuracy_m']));
    }
};
