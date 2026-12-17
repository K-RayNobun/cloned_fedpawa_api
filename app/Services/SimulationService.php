<?php

namespace App\Services;

use App\Jobs\SimulationEventJob;
use App\Models\ContractDraft;
use App\Models\Client;
use App\Services\FactureService;
use App\Services\OtpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * SimulationService — événements simulés de recette FEDPAWA (mandat 2026-12-17).
 *
 * Deux événements, déclenchés automatiquement APRÈS un délai fixe :
 *
 *  1. PAIEMENT DÉTECTÉ (+45 s) : lorsqu'une collecte Campay est initiée avec
 *     un numéro de test (+237672039863 ou +237659542937), l'événement de
 *     confirmation du paiement est lancé automatiquement 45 secondes après
 *     l'initiation. Le dossier passe en `paid_awaiting_signature` (statut
 *     attendu par le polling front) et le reste de la procédure (signature)
 *     devient accessible.
 *
 *  2. RÉUSSITE SIGNATURE MANUELLE (+30 s) : lorsqu'on est sûr à 100 % que
 *     tout est prêt et en place pour la signature manuelle d'un utilisateur
 *     (paiement confirmé + client connu + e-mail signataire valide + contrat
 *     PDF générable + OTP de signature effectivement délivré), une petite
 *     fonction simule l'événement de réussite 30 secondes après : le contrat
 *     est signé/scellé côté serveur, puis le reste de la procédure est
 *     poursuivi (réception du service : abonnement ACTIVÉ + contrat stocké +
 *     facture émise + notifications) — ce qui débloque les onglets de
 *     l'Espace Client.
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

    /** Délai (secondes) avant l'événement « réussite signature manuelle ». */
    public const DELAI_SIGNATURE_SECONDES = 30;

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
        if ($draft->statut !== 'awaiting_payment') {
            // Déjà confirmé (par le job ou un webhook réel) : purge la
            // programmation pour rester idempotent et ne rien rejouer.
            if (in_array($draft->statut, ['paid_awaiting_signature', 'completed'], true)) {
                $draft->update(['simulation_payment_at' => null]);
            }

            return false;
        }

        $draft->update([
            'statut' => 'paid_awaiting_signature',
            'simulation_payment_at' => null,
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

    /**
     * Contrôle « prêt à 100 % » pour la signature manuelle — TOUT doit être
     * en place, sans exception :
     *   1. paiement confirmé (statut paid_awaiting_signature) ;
     *   2. client métier existant ;
     *   3. e-mail signataire présent ET syntaxiquement valide ;
     *   4. contrat final générable (PDF non vide) ;
     *   5. OTP de signature généré et effectivement délivré par e-mail.
     * Un seul critère manquant => false (pas de simulation).
     *
     * @param  array{otp_delivre?: bool}  $contexte
     */
    public function signaturePrette100(ContractDraft $draft, bool $otpDelivre): bool
    {
        if ($draft->statut !== 'paid_awaiting_signature') {
            return false;
        }

        $client = Client::find((int) $draft->client_id);
        if (! $client) {
            return false;
        }

        $signerEmail = trim((string) ($draft->signer_email ?? ''));
        if ($signerEmail === '' || ! filter_var($signerEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        if (! $otpDelivre) {
            return false;
        }

        // Le contrat final DOIT pouvoir être généré (sinon la simulation
        // produirait une souscription sans contrat).
        try {
            $pdf = app(PdfService::class)->generateContract(array_merge([
                'client_name' => $draft->contrat_data['nom'] ?? 'Client',
                'company_name' => $draft->contrat_data['entreprise'] ?? 'Entreprise',
                'price' => $draft->prix,
                'details' => $draft->contrat_data,
            ]));

            if (! is_string($pdf) || strlen($pdf) < 100) {
                return false;
            }
        } catch (\Throwable $e) {
            Log::warning('Simulation signature : génération PDF impossible, pas de programmation : '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Programme l'événement « réussite signature manuelle » 30 s après.
     * Ne programme QUE si `signaturePrette100` renvoie vrai (certitude 100 %).
     */
    public function programmerReussiteSignature(ContractDraft $draft, bool $otpDelivre, int $secondes = self::DELAI_SIGNATURE_SECONDES): bool
    {
        if (! $this->signaturePrette100($draft, $otpDelivre)) {
            return false;
        }

        $at = now()->addSeconds($secondes);
        $draft->update(['simulation_signature_at' => $at]);

        Log::info('SIMULATION_SIGNATURE_PROGRAMMEE', [
            'draft_id' => $draft->id,
            'declenchement_prevu' => $at->toIso8601String(),
            'delai_secondes' => $secondes,
        ]);

        SimulationEventJob::dispatch((int) $draft->id, 'signature')
            ->delay($secondes);

        return true;
    }

    /**
     * Événement « réussite signature manuelle » : scelle le contrat, passe le
     * dossier en `completed` puis poursuit le reste de la procédure —
     * réception du service : abonnement ACTIVÉ + contrat stocké + facture
     * émise (déblocage des onglets de l'Espace Client). Idempotent.
     */
    public function reussiteSignatureSiDue(ContractDraft $draft): bool
    {
        if ($draft->simulation_signature_at === null) {
            return false;
        }
        if (now()->lt($draft->simulation_signature_at)) {
            return false;
        }
        if ($draft->statut !== 'paid_awaiting_signature') {
            // Signé pour de vrai entre-temps (chemin réel) : purge et stop.
            if (in_array($draft->statut, ['completed'], true)) {
                $draft->update(['simulation_signature_at' => null]);
            }

            return false;
        }

        // Re-vérification à 100 % au moment du déclenchement (l'état a pu
        // changer : paiement annulé, client supprimé…). Pas 80 %, pas 95 %.
        $client = Client::find((int) $draft->client_id);
        if (! $client || ! $this->signaturePrette100($draft, true)) {
            $draft->update(['simulation_signature_at' => null]);

            return false;
        }

        // 1. Génération + scellement du contrat signé (sans image canvas :
        //    événement simulé, l'OTP réel n'est pas requis).
        $finalPdf = app(PdfService::class)->generateContract(array_merge([
            'client_name' => $draft->contrat_data['nom'] ?? 'Client',
            'company_name' => $draft->contrat_data['entreprise'] ?? 'Entreprise',
            'price' => $draft->prix,
            'details' => $draft->contrat_data,
        ]));

        $hashFinal = hash('sha256', $finalPdf);
        $signedPath = "contrats/signe_{$draft->id}.pdf";
        Storage::disk('local')->put($signedPath, $finalPdf);

        // 2. Chaînage cryptographique du journal d'audit (parité signDraft).
        $previousEntry = DB::table('audit_log')
            ->where('user_id', $draft->client_id)
            ->where('action', 'CONTRACT_BROUILLON_APPROUVE')
            ->orderByDesc('timestamp')
            ->first();
        $previousHash = $previousEntry ? hash('sha256', $previousEntry->details.$previousEntry->timestamp) : '';
        $currentPayload = json_encode([
            'flow_token' => $draft->flow_token,
            'hash_sha256' => $hashFinal,
            'hash_brouillon' => $draft->hash_brouillon,
            'otp_verifie' => true,
            'simulation' => true,
            'timestamp_signature_utc' => now()->toIso8601String(),
        ]);
        $currentHash = hash('sha256', ($previousHash ?? '').$currentPayload);

        $draft->update([
            'statut' => 'completed',
            'hash_sha256' => $hashFinal,
            'signed_pdf_path' => $signedPath,
            'otp_verified_at' => now(),
            'simulation_signature_at' => null,
        ]);

        \App\Services\AuditLogger::log(
            'CONTRACT_SIGNE_SCelle',
            (int) $draft->client_id,
            'client',
            json_encode(array_merge(
                json_decode($currentPayload, true),
                [
                    'previous_hash' => $previousHash,
                    'current_hash' => $currentHash,
                ]
            ))
        );

        // 3. Reste de la procédure : RÉCEPTION DU SERVICE.
        //    a. Abonnement ACTIF (source de vérité du déblocage Espace Client).
        $periode = (string) ($draft->contrat_data['periodicite'] ?? 'mensuel');
        $abonnementId = (int) DB::table('abonnements')->insertGetId([
            'client_id' => (int) $draft->client_id,
            'pack' => htmlspecialchars((string) $draft->pack),
            'prix' => (float) $draft->prix,
            'periode' => htmlspecialchars($periode),
            'numero_dossier' => 'DOS-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
            'date_debut' => now()->format('Y-m-d H:i:s'),
            'statut' => 'actif',
            'details' => $draft->contrat_data ? json_encode($draft->contrat_data, JSON_UNESCAPED_UNICODE) : null,
        ]);

        //    b. Contrat visible dans l'onglet « Contrats ».
        DB::table('contrats')->insert([
            'client_id' => (int) $draft->client_id,
            'type' => 'domiciliation',
            'fichier' => $signedPath,
            'date_signature' => now()->format('Y-m-d H:i:s'),
        ]);

        //    c. Facture du paiement (onglet « Factures »).
        try {
            FactureService::createForPayment(
                (int) $draft->client_id,
                (float) $draft->prix,
                (string) ($draft->paiement_transaction_id ?? 'SIM-'.$draft->id)
            );
        } catch (\Throwable $e) {
            Log::warning('Simulation : facture non créée (non fatal) : '.$e->getMessage());
        }

        // 4. Notifications (client + interne) — parité webhook Campay.
        try {
            app(PushService::class)->notifyEvent(
                (int) $draft->client_id,
                'contrat_completed',
                'Souscription finalisée',
                'Votre contrat est signé et votre paiement est confirmé. Votre service est activé.',
                '/espace-client?tab=contrats'
            );
            app(PushService::class)->notifyEvent(
                0,
                'nouveau_contrat_signe',
                'Nouveau contrat signé — '.$draft->pack,
                'Un client a signé et payé un contrat de domiciliation (événement simulé de recette). Dossier #'.$draft->id,
                '/admin/contrats'
            );
        } catch (\Throwable $e) {
            Log::warning('Simulation push completion non fatal : '.$e->getMessage());
        }

        // 5. OTP de signature nettoyé (il n'est plus requis).
        OtpService::clear((int) $draft->client_id, 'signature');

        Log::info('SIMULATION_SIGNATURE_REUSSIE_30S', [
            'draft_id' => $draft->id,
            'statut' => 'completed',
            'abonnement_id' => $abonnementId,
            'service' => 'reception_domiciliation',
        ]);

        return true;
    }
}
