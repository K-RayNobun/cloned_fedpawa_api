<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotent : l'index est deja pose par 2026_10_31_100002_create_login_devices_table
        // ($table->unique(['client_id', 'ua_hash']) a la creation) — migrate:fresh
        // echouait ("index already exists") sur une base vierge sans ce garde.
        if (Schema::hasIndex('login_devices', ['client_id', 'ua_hash'], 'unique')) {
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
