<?php

namespace App\Services;

use App\Jobs\SimulationEventJob;
use App\Models\ContractDraft;
use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * SimulationService — événement simulé de recette FEDPAWA : PAIEMENT DÉTECTÉ.
 *
 * CONSERVÉ VOLONTAIREMENT en production pendant la période de test
 * (décision client, audit 2026-12-27, défaillance C1) :
 *
 *  1. PAIEMENT DÉTECTÉ (+45 s) : lorsqu'une collecte Campay est initiée avec
 *     un numéro de test (+237672039863 ou +237659542937), l'événement de
 *     confirmation du paiement est lancé automatiquement 45 secondes après
 *     l'initiation. Le dossier passe en `paid_awaiting_signature` (statut
 *     attendu par le polling front) et le reste de la procédure (signature)
 *     devient accessible.
 *
 *  RETIRÉ (audit 2026-12-27, C6) : l'événement « réussite signature
 *  manuelle » (+30 s) qui scellait le contrat pour TOUS les clients sans
 *  condition. La signature est désormais réelle (canvas, sans OTP) et la
 *  réception du service est assurée par SouscriptionReceptionService via
 *  signDraft — chemin réel et recette suivent la même route.
 *
 * Garanties :
 *  - Idempotence : chaque événement ne s'exécute qu'une fois (gardes sur le
 *    statut + horodatage planifié remis à null après exécution).
 *  - Prêt à 100 % seulement : `scheduleSignatureSuccess` vérifie la chaîne
 *    complète AVANT de programmer (pas 80 %, pas 95 %) ; sinon rien n'est
 *    programmé et le parcours réel (OTP + signature utilisateur) s'applique.
 *  - Double mécanisme : job en file (délai exact) + filet de sécurité au
 *    polling (`confirmPaymentIfDue` / `completeSignatureIfDue` appelés par
 *    getDraft / paymentStatus) — l'événement ne peut pas être manqué même
 *    sans worker de queue actif.
 */
class SimulationService
{
    /** Délai (secondes) avant l'événement « paiement détecté ». */
    public const DELAI_PAIEMENT_SECONDES = 45;

    /** Le paiement a-t-il été initié avec un numéro de test simulé ?
     *  BUG-010 : utiliser le numéro RÉELLEMENT payé (saisi à l'étape
     *  paiement), pas le téléphone du formulaire — sinon la simulation
     *  45 s ne se déclenche jamais quand le client paie avec un numéro
     *  de test différent de celui du dossier. */
    public function paiementSimule(ContractDraft $draft, ?string $phonePaiement = null): bool
    {
        if ($phonePaiement !== null && $phonePaiement !== '') {
            return CampayService::isSimulatedPhone((string) $phonePaiement);
        }

        $phone = $draft->contrat_data['telephone'] ?? '';

        return CampayService::isSimulatedPhone((string) $phone);
    }

    /**
     * Programme l'événement « paiement détecté » 45 s après l'initiation.
     * Ne programme QUE si la collecte a réellement abouti côté Campay
     * (collecte simulée = réponse SUCCESSFUL), jamais sur une initiation
     * en échec : sinon on ne serait pas « sûr à 100 % ».
     */
    public function programmerConfirmationPaiement(ContractDraft $draft, bool $collecteReussie, int $secondes = self::DELAI_PAIEMENT_SECONDES, ?string $phonePaiement = null): bool
    {
        if (! $collecteReussie || ! $this->paiementSimule($draft, $phonePaiement)) {
            return false;
        }

        $at = now()->addSeconds($secondes);
        $draft->update(['simulation_payment_at' => $at]);

        Log::info('SIMULATION_PAIEMENT_PROGRAMMEE', [
            'draft_id' => $draft->id,
            'declenchement_prevu' => $at->toIso8601String(),
            'delai_secondes' => $secondes,
        ]);

        // Déclenchement exact via queue (worker) — le filet de sécurité
        // polling couvre le cas où aucun worker n'est actif.
        SimulationEventJob::dispatch((int) $draft->id, 'paiement')
            ->delay($secondes);

        return true;
    }

    /**
     * Événement « paiement détecté » : exécuté si l'horodatage planifié est
     * atteint. Idempotent, ne s'applique qu'aux dossiers effectivement
     * programmés et encore en attente de paiement.
     */
    public function confirmationPaiementSiDue(ContractDraft $draft): bool
    {
        if ($draft->simulation_payment_at === null) {
            return false;
        }
        if (now()->lt($draft->simulation_payment_at)) {
            return false;
        }

        // BUG phase 2 (2026-12-30) : les services SANS contrat n'ont pas de
        // signature — un dossier « draft » de ces services (créé avant la
        // correction du createDraft) reste légitimement payable, et la
        // confirmation termine le dossier (completed + réception du service)
        // au lieu de le laisser attendre une signature qui n'existe pas.
        $sansContrat = SouscriptionReceptionService::packSansContrat($draft->pack);
        $payable = $draft->statut === 'awaiting_payment'
            || ($draft->statut === 'draft' && $sansContrat);

        if (!$payable) {
            // Déjà confirmé (par le job ou un webhook réel) : purge la
            // programmation pour rester idempotent et ne rien rejouer.
            if (in_array($draft->statut, ['paid_awaiting_signature', 'completed'], true)) {
                $draft->update(['simulation_payment_at' => null]);
            }

            return false;
        }

        $draft->update([
            'simulation_payment_at' => null,
        ]);

        if ($sansContrat) {
            // Réception immédiate (dossier completed + abonnement actif +
            // facture + e-mail + push) — c'est finaliserReceptionSansContrat
            // qui fait passer le statut en completed.
            \App\Services\AuditLogger::log(
                'CONTRACT_PAIEMENT_CONFIRME',
                (int) $draft->client_id,
                'client',
                json_encode([
                    'flow_token' => $draft->flow_token,
                    'transaction_id' => $draft->paiement_transaction_id,
                    'montant' => $draft->prix,
                    'statut_final' => 'completed',
                    'simulation' => true,
                    'delai_secondes' => self::DELAI_PAIEMENT_SECONDES,
                    'timestamp_utc' => now()->toIso8601String(),
                ])
            );

            Log::info('SIMULATION_PAIEMENT_DETECTE_45S', [
                'draft_id' => $draft->id,
                'nouveau_statut' => 'completed',
                'service' => SouscriptionReceptionService::serviceDepuisPack($draft->pack),
            ]);

            try {
                app(SouscriptionReceptionService::class)
                    ->finaliserReceptionSansContrat($draft->refresh(), 'simulation', true);
            } catch (\Throwable $e) {
                Log::warning('Simulation : réception (sans contrat) non fatale : '.$e->getMessage());
            }

            return true;
        }

        $draft->update([
            'statut' => 'paid_awaiting_signature',
        ]);

        \App\Services\AuditLogger::log(
            'CONTRACT_PAIEMENT_CONFIRME',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'transaction_id' => $draft->paiement_transaction_id,
                'montant' => $draft->prix,
                'statut_final' => 'paid_awaiting_signature',
                'simulation' => true,
                'delai_secondes' => self::DELAI_PAIEMENT_SECONDES,
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        Log::info('SIMULATION_PAIEMENT_DETECTE_45S', [
            'draft_id' => $draft->id,
            'nouveau_statut' => 'paid_awaiting_signature',
        ]);

        // Notification client : le paiement est confirmé, la signature est
        // accessible (le reste de la procédure peut poursuivre).
        try {
            app(PushService::class)->notifyEvent(
                (int) $draft->client_id,
                'paiement_confirme',
                'Paiement confirmé',
                'Votre paiement est confirmé. Vous pouvez maintenant signer votre contrat.',
                '/souscription-nouveau-flux'
            );
        } catch (\Throwable $e) {
            Log::warning('Simulation push paiement non fatal : '.$e->getMessage());
        }

        return true;
    }

}

/*
 * C6 (audit 2026-12-27) : l'événement « réussite signature manuelle »
 * (+30 s, signaturePrette100 / programmerReussiteSignature /
 * reussiteSignatureSiDue) a été RETIRÉ : la signature est désormais
 * réelle (canvas, sans OTP) et la réception du service est assurée par
 * SouscriptionReceptionService::finaliserReception via signDraft.
 * Seul l'événement « paiement détecté » (+45 s, numéros de test) est
 * conservé jusqu'à la fin de la période de test en production (C1).
 */
