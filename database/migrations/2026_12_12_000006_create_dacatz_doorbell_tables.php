<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Wake on join ("doorbell"): a daemon on each node holds the ports of servers
 * auto-sleep stopped and asks the panel to start them when a player joins.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('dacatz_doorbell_nodes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('node_id')->unique();
            $table->char('token_hash', 64)->unique(); // sha256 of the daemon's panel token
            $table->text('release_key'); // encrypted; the panel signs /release calls with it
            $table->unsignedSmallInteger('api_port')->nullable();
            $table->string('api_scheme', 8)->nullable();
            $table->string('version', 64)->nullable();
            $table->unsignedInteger('ports_held')->default(0);
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->foreign('node_id')->references('id')->on('nodes')->cascadeOnDelete();
        });

        Schema::table('dacatz_sleep_servers', function (Blueprint $table) {
            $table->boolean('wake_on_join')->nullable()->after('woke_at'); // null = plan / admin default
            $table->timestamp('doorbell_listed_at')->nullable()->after('wake_on_join');
            $table->timestamp('last_join_wake_at')->nullable()->after('doorbell_listed_at');
            $table->json('join_attempts')->nullable()->after('last_join_wake_at');
            $table->timestamp('doorbell_paused_until')->nullable()->after('join_attempts');
        });

        Schema::table('user_plans', function (Blueprint $table) {
            $table->boolean('wake_on_join')->nullable()->after('sleep_minutes'); // null = admin default
        });

        if (Schema::hasTable('dacatz_extensions') && !DB::table('dacatz_extensions')->where('key', 'doorbell')->exists()) {
            DB::table('dacatz_extensions')->insert([
                'key' => 'doorbell',
                'enabled' => false,
                'scope' => 'everyone',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('dacatz_extensions')->where('key', 'doorbell')->delete();
        Schema::table('user_plans', function (Blueprint $table) {
            $table->dropColumn('wake_on_join');
        });
        Schema::table('dacatz_sleep_servers', function (Blueprint $table) {
            $table->dropColumn(['wake_on_join', 'doorbell_listed_at', 'last_join_wake_at', 'join_attempts', 'doorbell_paused_until']);
        });
        Schema::dropIfExists('dacatz_doorbell_nodes');
    }
};
