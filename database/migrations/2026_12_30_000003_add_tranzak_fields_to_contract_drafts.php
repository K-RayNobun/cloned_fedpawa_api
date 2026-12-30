<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi des paiements bancaires Tranzak sur les dossiers de souscription
 * (contract_drafts) : requête de paiement, référence marchand et statut
 * synchronisé depuis l'API Tranzak.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contract_drafts')) {
            Schema::table('contract_drafts', function (Blueprint $table) {
                if (! Schema::hasColumn('contract_drafts', 'tranzak_request_id')) {
                    $table->string('tranzak_request_id', 64)->nullable();
                }
                if (! Schema::hasColumn('contract_drafts', 'tranzak_mch_ref')) {
                    $table->string('tranzak_mch_ref', 80)->nullable();
                }
                if (! Schema::hasColumn('contract_drafts', 'tranzak_status')) {
                    $table->string('tranzak_status', 40)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('contract_drafts')) {
            Schema::table('contract_drafts', function (Blueprint $table) {
                $table->dropColumn(['tranzak_request_id', 'tranzak_mch_ref', 'tranzak_status']);
            });
        }
    }
};
