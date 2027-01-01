<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ContractDraft;
use App\Services\CampayService;
use App\Services\FedpawaConfig;
use App\Services\SimulationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Response;

class PaymentLinkController extends Controller
{
    public function __construct(
        private CampayService $campay,
        private SimulationService $simulation,
    ) {}

    /** GET /payment/{token} — Page de paiement associée au token (publique, pas d'auth:sanctum) */
    public function show(string $token)
    {
        // Le draft est retrouvé via le token dans les champs de contract_drafts
        $draft = ContractDraft::where('payment_token', $token)->first();
        if (!$draft) {
            abort(404, 'Lien de paiement invalide.');
        }
        if ($draft->payment_expires_at && $draft->payment_expires_at->isPast()) {
            return response()->view('errors.payment-expired', [], 410);
        }

        // Détecter si le paiement est déjà CONFIRMÉ (bug phase 2 2026-12-30 :
        // paiement_transaction_id est posé dès l'INITIATION, pas la
        // confirmation — c'est le statut du dossier qui fait foi).
        $paymentConfirmed = in_array($draft->statut, ['completed', 'paid_awaiting_signature', 'paid'], true);
        $paymentStepState = $paymentConfirmed ? 'sent' : 'idle';

        // Récupérer le prix : si le draft a prix = 0 mais qu'un pack est connu, on recalcule
        $prix = $draft->prix;
        $pack = strtolower(trim($draft->contrat_data['pack'] ?? $draft->pack ?? ''));
        if ($prix <= 0 && $pack) {
            $prix = $this->prixPourPack($pack);
            if ($prix > 0) {
                $draft->update(['prix' => $prix]);
            }
        }

        return view('payment-link', [
            'draft' => $draft,
            'token' => $token,
            'montant' => number_format($prix, 0, ',', ' ') . ' FCFA',
            'paymentConfirmed' => $paymentConfirmed,
            'paymentStepState' => $paymentStepState,
            'paymentTransactionId' => $draft->paiement_transaction_id,
            'flowToken' => $draft->flow_token,
        ]);
    }

    /** POST /payment/{token}/pay — Initier le paiement Campay */
    public function pay(Request $request, string $token)
    {
        $draft = ContractDraft::where('payment_token', $token)->first();
        if (!$draft || ($draft->payment_expires_at && $draft->payment_expires_at->isPast())) {
            return response()->json(['error' => 'Lien de paiement invalide ou expiré.'], 400);
        }

        // BUG phase 2 (2026-12-30) : les services SANS contrat n'ont pas
        // d'étape d'approbation — un dossier « draft » de ces services est
        // légitimement payable.
        $payable = $draft->statut === 'awaiting_payment'
            || ($draft->statut === 'draft' && \App\Services\SouscriptionReceptionService::packSansContrat($draft->pack));
        if (!$payable) {
            return response()->json(['error' => 'Le dossier n\'est pas en attente de paiement.'], 400);
        }

        // Récupérer le prix effectif : recalculer si 0 mais pack connu
        $prix = $draft->prix;
        $pack = strtolower(trim($draft->contrat_data['pack'] ?? $draft->pack ?? ''));
        if ($prix <= 0 && $pack) {
            $prix = $this->prixPourPack($pack);
            if ($prix > 0) {
                $draft->update(['prix' => $prix]);
            }
        }

        $campayEnabled = FedpawaConfig::bool('CAMPAY_ENABLED', true);
        $transactionId = null;

        // Numéro saisi par le client (le front envoie 'telephone' et/ou
        // 'phone' — les deux sont acceptés ; fallback : téléphone du dossier).
        $phone = (string) ($request->input('phone')
            ?? $request->input('telephone')
            ?? ($draft->contrat_data['telephone'] ?? ''));
        $normalizedPhone = $this->normalizePhoneNumber($phone);
        // DÉCISION CLIENT (audit 2026-12-27, C1) : pendant la période de test
        // en production, le numéro de test ne paie qu'un montant réduit
        // (1 000 FCFA) sur cette route publique — mécanisme de recette
        // volontairement conservé jusqu'à la fin de la période de test.
        // Au passage en réel : remplacer par `$effectiveAmount = (float) $prix;`.
        $isTestNumber = CampayService::isSimulatedPhone($normalizedPhone);
        $effectiveAmount = $isTestNumber ? 1000 : (float) $prix;

        if ($campayEnabled && $effectiveAmount > 0) {
            try {
                $client = Client::find((int) $draft->client_id);
                $payment = $this->campay->collect($effectiveAmount, (string) $normalizedPhone, 'DRAFT_' . $draft->id);
                $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;
                $collecteReussie = strtoupper((string) ($payment['status'] ?? '')) === 'SUCCESSFUL';

                // Correction prod 2026-12-31 (#5-C2, parité pay/resume) :
                // FAILED honnête en 502, draft non modifié.
                if (strtoupper((string) ($payment['status'] ?? '')) === 'FAILED') {
                    Log::warning('Campay collect FAILED (payment-link)', [
                        'draft_id' => $draft->id,
                        'reference' => $transactionId,
                        'telephone' => '********' . substr((string) preg_replace('/[^0-9]/', '', (string) $normalizedPhone), -4),
                    ]);

                    return response()->json([
                        'error' => 'Le service Mobile Money a refusé l\'invitation de paiement (solde ou plafond insuffisant). Réessayez ou contactez le support.',
                    ], 502);
                }
            } catch (\Exception $e) {
                Log::error('Campay initiation error: ' . $e->getMessage());
                return response()->json(['error' => 'Impossible d\'initier le paiement.'], 502);
            }
        } elseif (!$campayEnabled) {
            $transactionId = 'DEMO-DRAFT-' . $draft->id;
        }

        // Traçabilité : numéro demandeur + horodatage (parité avec
        // SouscriptionNouveauFluxController::processPayment) pour
        // l'appariement webhook souscription ↔ numéro ↔ transaction.
        $contratData = is_array($draft->contrat_data) ? $draft->contrat_data : [];
        if ($normalizedPhone !== '') {
            $contratData['telephone_paiement'] = $normalizedPhone;
        }
        $contratData['paiement_initie_le'] = now()->toIso8601String();

        $draft->update([
            'paiement_transaction_id' => $transactionId,
            'contrat_data' => $contratData,
        ]);

        // Événement simulé « paiement détecté » : avec un numéro de test, la
        // confirmation est lancée automatiquement 45 s après l'initiation
        // (parité avec le flux intégré SouscriptionNouveauFluxController::pay).
        $simulationProgrammee = $this->simulation->programmerConfirmationPaiement($draft->refresh(), $collecteReussie ?? false, SimulationService::DELAI_PAIEMENT_SECONDES, $normalizedPhone);

        Log::info('CONTRACT_PAIEMENT_INITIE', [
            'draft_id' => $draft->id,
            'client_id' => (int) $draft->client_id,
            'transaction_id' => $transactionId,
            'montant' => $effectiveAmount,
            'montant_original' => (float) $draft->prix,
            'test_number' => $isTestNumber,
            'ip' => $request->ip(),
            'timestamp_utc' => now()->toIso8601String(),
        ]);

        return response()->json([
            'status' => 'payment_initiated',
            'transaction_id' => $transactionId,
            'montant' => $effectiveAmount,
            // Correction prod 2026-12-31 (#5-C4, parité pay) : repli USSD.
            'ussd_code' => $payment['ussd_code'] ?? null,
            'operateur' => $payment['operator'] ?? null,
            'simulation' => $simulationProgrammee ? [
                'paiement_confirme_apres_secondes' => SimulationService::DELAI_PAIEMENT_SECONDES,
            ] : null,
        ]);
    }

    /**
     * POST /api/v1/souscription/payment-link/consume — Consomme le jeton du
     * lien de paiement reçu par e-mail (sans auth, jeton à usage unique de
     * 24 heures (TTL fixé à la génération du lien)). Contrat attendu par PaiementDynamiqueClient :
     * { status, draft_id, flow_token, montant, message }.
     * BUG-009 : cette route n'existait pas côté backend — la page de
     * paiement du lien e-mail renvoyait 404 sur le consume.
     */
    public function consume(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string',
        ]);

        $draft = ContractDraft::where('payment_token', $data['token'])->first();
        if (! $draft || ($draft->payment_expires_at && $draft->payment_expires_at->isPast())) {
            return response()->json(['error' => 'Lien de paiement invalide ou expiré.'], 400);
        }

        // Sécurité (mandat 2026-12-21) : le front exige désormais que le
        // porteur du lien soit AUTHENTIFIÉ et que ce soit LE BON COMPTE avant
        // d'afficher la facture (le lien peut être ouvert sur un autre
        // appareil). On renvoie le compte attendu du dossier + une trace
        // d'audit de consommation pour suivre l'étape suivante du parcours.
        try {
            \App\Services\AuditLogger::log(
                'PAYMENT_LINK_CONSUME',
                (int) $draft->client_id,
                'client',
                json_encode([
                    'draft_id' => $draft->id,
                    'payment_token' => hash('sha256', (string) $data['token']),
                    'compte_attendu' => $draft->payer_email ?? $draft->signer_email,
                    'deja_paye' => in_array($draft->statut, ['completed', 'paid_awaiting_signature', 'paid'], true),
                    'timestamp_utc' => now()->toIso8601String(),
                ])
            );
        } catch (\Throwable $e) {
            // audit non bloquant
        }

        return response()->json([
            'status' => 'ok',
            'draft_id' => $draft->id,
            'flow_token' => $draft->flow_token,
            'montant' => (float) $draft->prix,
            // Compte attendu du dossier : le front confronte la session
            // connectée à ce compte avant de poursuivre vers la facture
            // (mesure anti-ouverture du lien par un tiers).
            'client_id' => (int) $draft->client_id,
            'client_email' => (string) ($draft->payer_email ?? $draft->signer_email ?? ''),
            // Facture 2.B : pack réel du dossier + client/entreprise + état
            // de paiement (page dynamique de paiement, mandat phase 2).
            // BUG phase 2 : initiation ≠ confirmation — statut uniquement.
            'pack' => $draft->pack,
            'client_nom' => $draft->contrat_data['nomComplet']
                ?? $draft->contrat_data['representant']
                ?? $draft->contrat_data['nom']
                ?? '',
            'entreprise' => $draft->contrat_data['entreprise']
                ?? $draft->contrat_data['denomination']
                ?? '',
            'deja_paye' => in_array($draft->statut, ['completed', 'paid_awaiting_signature', 'paid'], true),
            'message' => 'Facture chargée.',
        ]);
    }

    /**
     * Récupère le prix d'un pack depuis le catalogue serveur.
     * SOURCE UNIQUE : config/tarifs.php (miroir front lib/tarifs.ts).
     */
    private function prixPourPack(string $pack): float
    {
        return (float) (config('tarifs.packs')[$pack] ?? 0);
    }

    /**
     * Normalise un numéro de téléphone camerounais au format international +237XXXXXXXX.
     * Délègue à CampayService::normalizePhone (source unique de vérité) :
     * accepte +237XXXXXXXX, 237XXXXXXXX, 00237XXXXXXXX, 0XXXXXXXX, XXXXXXXX,
     * avec ou sans espaces, tirets, points, parenthèses.
     */
    private function normalizePhoneNumber(string $phone): string
    {
        return CampayService::normalizePhone($phone);
    }

    /** GET /payment/{token}/download-invoice — Télécharger le PDF de la facture (public, lié au token de paiement) */
    public function downloadInvoice(string $token): Response
    {
        $draft = ContractDraft::where('payment_token', $token)->first();
        if (!$draft) {
            return response(['error' => 'Lien de paiement invalide.'], 404);
        }

        $paymentConfirmed = in_array($draft->statut, ['completed', 'paid_awaiting_signature', 'paid'], true);
        if (!$paymentConfirmed) {
            return response(['error' => 'Paiement non confirmé.'], 400);
        }

        // Retrouver la facture la plus récente du client avec un PDF disponible
        $clientId = (int) $draft->client_id;
        $facture = DB::table('factures')
            ->where('client_id', $clientId)
            ->whereNotNull('lien_pdf')
            ->orderByDesc('id')
            ->first();

        if (!$facture) {
            return response(['error' => 'Facture introuvable.'], 404);
        }

        if (!Storage::disk('local')->exists($facture->lien_pdf)) {
            return response(['error' => 'PDF indisponible.'], 404);
        }

        $pdf = Storage::disk('local')->get($facture->lien_pdf);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="facture_'.$facture->numero.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
