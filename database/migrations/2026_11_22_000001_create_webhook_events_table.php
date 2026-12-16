<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Table webhook_events : idempotence des webhooks Campay
 * (WebhookController : lecture par event_id + verrou, insert event_id/payload/processed_at).
 *
 * Manque corrige (mission fusion, Phase 6) : la migration
 * 2026_11_23_000001_add_unique_event_id_to_webhook_events_table alterait une table
 * jamais creee par aucune migration — `migrate:fresh` sur une base vierge echouait
 * ("no such table: main.webhook_events") et PaymentWebhookTest assertait dessus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('webhook_events')) {
            return;
        }

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->index();
            $table->longText('payload');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
