<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotent : l'index peut déjà exister selon la base de départ.
        $exists = (bool) DB::selectOne(
            "SELECT 1 FROM sqlite_master WHERE type='index' AND name='login_devices_client_id_ua_hash_unique'"
        );
        if ($exists) {
            return;
        }

        Schema::table('login_devices', function (Blueprint $table) {
            $table->unique(['client_id', 'ua_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('login_devices', function (Blueprint $table) {
            $table->dropUnique(['client_id', 'ua_hash']);
        });
    }
};
