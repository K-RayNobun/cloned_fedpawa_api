<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // La table webhook_events n'a jamais eu de migration de création :
        // on la crée ici si elle est absente (idempotent).
        if (! Schema::hasTable('webhook_events')) {
            Schema::create('webhook_events', function (Blueprint $table) {
                $table->id();
                $table->string('event_id')->nullable();
                $table->string('type')->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();
            });
        }

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->unique('event_id');
        });
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropUnique(['event_id']);
        });
    }
};
