<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Auto-optimize: per-server toggle and what was changed, so it can be rolled
 * back if the first boot afterwards crashes.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('dacatz_optimize_servers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->boolean('enabled')->default(true);
            // pending | running | awaiting_boot | done | rolled_back | failed | skipped
            $table->string('status', 16)->default('pending');
            $table->string('trigger', 16)->nullable(); // created | modpack | manual
            $table->string('loader', 16)->nullable();
            $table->string('minecraft', 32)->nullable();
            $table->json('added')->nullable();    // [{file, dir, slug, title, version_id}]
            $table->json('skipped')->nullable();  // [{slug, title, reason}]
            $table->json('changes')->nullable();  // what else was tuned
            $table->text('original_startup')->nullable();
            $table->text('notice')->nullable();
            $table->boolean('notice_dismissed')->default(false);
            $table->timestamp('optimized_at')->nullable();
            $table->timestamp('boot_started_at')->nullable();
            $table->unsignedSmallInteger('boot_checks')->default(0);
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dacatz_optimize_servers');
    }
};
