<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Da Catz feature flags ("Extensions"). One row per fork addition, plus which
| user plans may use it when its scope is "plans".
|
| Fresh installs start with everything off. An install that already ran this
| fork (it has users plus fork data: plans, linked Discord accounts or Discord
| settings) keeps the features it already had turned on.
*/
return new class extends Migration
{
    /** Features that existed before the Extensions page. */
    private const EXISTING = ['players', 'modpacks', 'plans', 'wisard'];

    public function up(): void
    {
        Schema::create('dacatz_extensions', function (Blueprint $table) {
            $table->string('key', 32)->primary();
            $table->boolean('enabled')->default(false);
            $table->string('scope', 16)->default('everyone'); // everyone | plans
            $table->timestamps();
        });

        Schema::create('dacatz_extension_plan', function (Blueprint $table) {
            $table->string('extension', 32);
            $table->unsignedBigInteger('user_plan_id');
            $table->primary(['extension', 'user_plan_id']);

            $table->foreign('extension')->references('key')->on('dacatz_extensions')->onDelete('cascade');
            $table->foreign('user_plan_id')->references('id')->on('user_plans')->onDelete('cascade');
        });

        $existing = $this->isExistingDacatzInstall();
        $now = now();
        foreach (['players', 'modpacks', 'plans', 'cord', 'wisard', 'box_guard', 'auto_optimize', 'auto_sleep'] as $key) {
            DB::table('dacatz_extensions')->insert([
                'key' => $key,
                'enabled' => $existing && in_array($key, self::EXISTING, true),
                'scope' => 'everyone',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dacatz_extension_plan');
        Schema::dropIfExists('dacatz_extensions');
    }

    /**
     * A fresh install has no users when migrations run. An upstream install
     * switching to this fork has users but no fork data yet.
     */
    private function isExistingDacatzInstall(): bool
    {
        if (!DB::table('users')->exists()) {
            return false;
        }

        return DB::table('user_plans')->exists()
            || (Schema::hasColumn('users', 'discord_id') && DB::table('users')->whereNotNull('discord_id')->exists())
            || DB::table('settings')->where('key', 'like', 'settings::hydrodactyl:discord:%')->where('value', '!=', '')->exists();
    }
};
