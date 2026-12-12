<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

/**
 * Cord (Minecraft <-> Discord via Simple Discord Link): one row per server
 * that has (or had) Cord turned on.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('dacatz_cord_servers', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('server_id')->unique();
            $table->boolean('enabled')->default(false);
            // Per-server overrides of the admin defaults (null = use the default).
            $table->string('channel_id', 32)->nullable();
            $table->string('server_name', 64)->nullable();
            // installing | active | removing | off | failed
            $table->string('status', 16)->default('off');
            $table->string('jar', 191)->nullable();
            $table->string('loader', 16)->nullable();
            $table->string('minecraft', 32)->nullable();
            $table->string('version_id', 64)->nullable();
            $table->text('error')->nullable();
            $table->timestamps();

            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dacatz_cord_servers');
    }
};
