<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Événements simulés de recette (mandat 2026-12-17) :
 *  - simulation_payment_at    : horodatage DU DÉCLENCHEMENT prévu de
 *    l'événement « paiement détecté » (+45 s après initiation avec un
 *    numéro de test +237672039863 / +237659542937) ;
 *  - simulation_signature_at  : horodatage DU DÉCLENCHEMENT prévu de
 *    l'événement « réussite signature manuelle » (+30 s après confirmation
 *    que tout est prêt à 100 %).
 *
 * Ces colonnes ne portent QUE des horodatages planifiés : l'événement réel
 * est exécuté par SimulationService (job en file + filet de sécurité au
 * polling), jamais par la présence de la colonne seule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table): void {
            $table->timestamp('simulation_payment_at')->nullable()->after('payment_expires_at');
            $table->timestamp('simulation_signature_at')->nullable()->after('simulation_payment_at');
            $table->index('simulation_payment_at');
            $table->index('simulation_signature_at');
        });
    }

    public function down(): void
    {
        Schema::table('contract_drafts', function (Blueprint $table): void {
            $table->dropIndex(['simulation_signature_at']);
            $table->dropIndex(['simulation_payment_at']);
            $table->dropColumn(['simulation_signature_at', 'simulation_payment_at']);
        });
    }
};
