<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_applications', function (Blueprint $table) {
            $table->string('officer_decision')->nullable()->after('officer_reviewed_at');
        });

        // A reviewed file is only "returned" or "assigned" again if the officer sent it back.
        $reviewed = fn () => DB::table('site_applications')->whereNotNull('officer_reviewed_at');
        $reviewed()->whereIn('status', ['returned', 'assigned'])->update(['officer_decision' => 'reject']);
        $reviewed()->whereNull('officer_decision')->update(['officer_decision' => 'approve']);
    }

    public function down(): void
    {
        Schema::table('site_applications', function (Blueprint $table) {
            $table->dropColumn('officer_decision');
        });
    }
};
