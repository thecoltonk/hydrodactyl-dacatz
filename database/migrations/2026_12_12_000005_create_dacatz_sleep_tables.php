<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Auto-sleep: stop a server after X minutes with nobody online. Plans carry a
 * default; each server can follow it, opt in/out, or pick its own minutes.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('user_plans', function (Blueprint $table) {
            // null/0 = the plan doesn't put servers to sleep by default.
            $table->unsignedSmallInteger('sleep_minutes')->nullable()->after('limit_mode');
        });

        Schema::create('dacatz_sleep_servers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->boolean('enabled')->nullable(); // null = follow the plan
            $table->unsignedSmallInteger('minutes')->nullable(); // null = plan / admin default
            $table->timestamp('empty_since')->nullable();
            $table->boolean('sleeping')->default(false);
            $table->timestamp('slept_at')->nullable();
            $table->timestamp('woke_at')->nullable();
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dacatz_sleep_servers');
        Schema::table('user_plans', function (Blueprint $table) {
            $table->dropColumn('sleep_minutes');
        });
    }
};
