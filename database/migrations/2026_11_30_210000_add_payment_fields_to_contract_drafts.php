<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table): void {
            $table->string('payment_email')->nullable()->after('statut');
            $table->string('payment_token')->nullable()->unique()->after('payment_email');
            $table->timestamp('payment_expires_at')->nullable()->after('payment_token');
            $table->index('payment_token');
        });
    }

    public function down(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table): void {
            $table->dropIndex(['payment_token']);
            $table->dropColumn(['payment_email', 'payment_token', 'payment_expires_at']);
        });
    }
};
