<?php

use App\Support\TowerNameGenerator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gives every tower a permanent official ID in `name`. Its old code moves to `site_name`,
 * so letters printed before this change can still be matched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operators', fn (Blueprint $table) => $table->string('code', 3)->nullable()->after('name'));
        Schema::table('regions', fn (Blueprint $table) => $table->unsignedInteger('tower_sequence')->default(0));
        Schema::table('towers', fn (Blueprint $table) => $table->string('site_name')->nullable()->after('name'));

        DB::transaction(function () {
            $codes = [];

            foreach (DB::table('operators')->orderBy('id')->get() as $operator) {
                $codes[] = $code = TowerNameGenerator::operatorCode($operator->name, $codes);
                DB::table('operators')->where('id', $operator->id)->update(['code' => $code]);
            }

            foreach (DB::table('towers')->orderBy('created_at')->orderBy('id')->get() as $tower) {
                $name = TowerNameGenerator::generate($tower->operator_id, $tower->region_id);

                DB::table('towers')->where('id', $tower->id)->update(['name' => $name, 'site_name' => $tower->name]);
                DB::table('audit_logs')->insert([
                    'action' => 'updated',
                    'model_type' => 'App\Models\Tower',
                    'model_id' => $tower->id,
                    'changes' => json_encode(['before' => ['name' => $tower->name], 'after' => ['name' => $name]]),
                    'created_at' => now(),
                ]);
            }
        });

        Schema::table('operators', fn (Blueprint $table) => $table->unique('code'));
        Schema::table('towers', fn (Blueprint $table) => $table->unique('name'));
    }

    public function down(): void
    {
        Schema::table('towers', fn (Blueprint $table) => $table->dropUnique(['name']));
        Schema::table('operators', fn (Blueprint $table) => $table->dropUnique(['code']));

        DB::table('towers')->whereNotNull('site_name')->update(['name' => DB::raw('site_name')]);

        Schema::table('towers', fn (Blueprint $table) => $table->dropColumn('site_name'));
        Schema::table('regions', fn (Blueprint $table) => $table->dropColumn('tower_sequence'));
        Schema::table('operators', fn (Blueprint $table) => $table->dropColumn('code'));
    }
};
