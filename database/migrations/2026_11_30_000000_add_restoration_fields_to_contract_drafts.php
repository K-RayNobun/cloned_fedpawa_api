<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table): void {
            $table->string('current_step')->default('preview')->after('statut');
            $table->string('restoration_token')->nullable()->unique()->after('current_step');
            $table->timestamp('restoration_expires_at')->nullable()->after('restoration_token');

            $table->index('restoration_token');
            $table->index('current_step');
        });
    }

    public function down(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table): void {
            $table->dropIndex(['restoration_token']);
            $table->dropIndex(['current_step']);
            $table->dropColumn(['current_step', 'restoration_token', 'restoration_expires_at']);
        });
    }
};
