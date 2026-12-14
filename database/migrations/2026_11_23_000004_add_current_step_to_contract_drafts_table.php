<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Étape courante du flux de souscription, persistée par le frontend
        // (POST /api/v1/souscription/{draftId}/step) pour la reprise après reconnexion.
        Schema::table('contract_drafts', function (Blueprint $table) {
            if (! Schema::hasColumn('contract_drafts', 'current_step')) {
                $table->string('current_step')->nullable()->after('otp_verified_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table) {
            if (Schema::hasColumn('contract_drafts', 'current_step')) {
                $table->dropColumn('current_step');
            }
        });
    }
};
