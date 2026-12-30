<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fil de discussion support (mandat 2026-12-31) :
 * les tickets support deviennent de vraies conversations. Le message
 * initial reste tickets_support.message (racine du fil) ; chaque réponse
 * (admin OU client) devient une ligne dans ticket_messages.
 *
 * in_reply_to_id (nullable) désigne le ticket_messages.id auquel la
 * réponse répond — null = réponse au message initial du ticket. Chaque
 * côté (admin / client) voit, AVANT le contenu de chaque réponse, le
 * message auquel elle répond.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ticket_messages')) {
            Schema::create('ticket_messages', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('ticket_id');
                // 'client' ou 'admin' — qui a écrit cette réponse.
                $table->string('sender_type', 16);
                $table->integer('sender_id')->nullable();
                $table->text('content');
                // null = répond au message initial du ticket
                // (tickets_support.message), sinon ticket_messages.id.
                $table->integer('in_reply_to_id')->nullable();
                $table->timestamp('created_at')->nullable()->useCurrent();

                $table->foreign('ticket_id')->references('id')->on('tickets_support');
                $table->index(['ticket_id', 'created_at']);
                $table->index('in_reply_to_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_messages');
    }
};
