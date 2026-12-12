<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Plan limit modes. "allocated": every server the user owns counts against the
| plan. "concurrent": unlimited servers, but what's running at once must fit
| (disk still counts allocated).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_plans', function (Blueprint $table) {
            $table->string('limit_mode', 16)->default('allocated')->after('servers');
        });
    }

    public function down(): void
    {
        Schema::table('user_plans', function (Blueprint $table) {
            $table->dropColumn('limit_mode');
        });
    }
};
