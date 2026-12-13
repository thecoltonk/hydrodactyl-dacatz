<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;

/*
| Da Catz round 3: the Minecraft version picker. On by default for existing
| installs (it fixes servers whose "latest" drifted; new panels get it too).
*/
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('dacatz_extensions') && !DB::table('dacatz_extensions')->where('key', 'minecraft_versions')->exists()) {
            DB::table('dacatz_extensions')->insert([
                'key' => 'minecraft_versions',
                'enabled' => true,
                'scope' => 'everyone',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('dacatz_extensions')->where('key', 'minecraft_versions')->delete();
    }
};
