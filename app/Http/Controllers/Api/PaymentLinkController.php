<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ContractDraft;
use App\Services\CampayService;
use App\Services\FedpawaConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentLinkController extends Controller
{
    public function __construct(
        private CampayService $campay,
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

        // Détecter si le paiement est déjà confirmé
        $paymentConfirmed = $draft->statut === 'completed' || (bool) $draft->paiement_transaction_id;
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
        ]);
    }

    /** POST /payment/{token}/pay — Initier le paiement Campay */
    public function pay(Request $request, string $token)
    {
        $draft = ContractDraft::where('payment_token', $token)->first();
        if (!$draft || ($draft->payment_expires_at && $draft->payment_expires_at->isPast())) {
            return response()->json(['error' => 'Lien de paiement invalide ou expiré.'], 400);
        }

        if ($draft->statut !== 'awaiting_payment') {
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

        // Déterminer le montant effectif : mode test pour le numéro +237****9863
        $phone = $draft->contrat_data['telephone'] ?? ($client?->telephone ?? '');
        $normalizedPhone = preg_replace('/\s+/', '', $phone);
        $isTestNumber = $normalizedPhone === '+237672039863';
        $effectiveAmount = $isTestNumber ? 88 : (float) $prix;

        if ($campayEnabled && $effectiveAmount > 0) {
            try {
                $client = Client::find((int) $draft->client_id);
                $payment = $this->campay->collect($effectiveAmount, (string) $normalizedPhone, 'DRAFT_' . $draft->id);
                $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;
            } catch (\Exception $e) {
                Log::error('Campay initiation error: ' . $e->getMessage());
                return response()->json(['error' => 'Impossible d\'initier le paiement.'], 502);
            }
        } elseif (!$campayEnabled) {
            $transactionId = 'DEMO-DRAFT-' . $draft->id;
        }

        $draft->update([
            'paiement_transaction_id' => $transactionId,
        ]);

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
        ]);
    }

    /**
     * Récupère le prix d'un pack depuis le catalogue serveur.
     * Doit rester synchronisé avec SouscriptionNouveauFluxController::PACKS_SERVER.
     */
    private function prixPourPack(string $pack): float
    {
        $packs = [
            'national-basic' => 25000,
            'national-pro' => 45000,
            'national-premium' => 75000,
            'international-basic' => 120000,
            'international-pro' => 200000,
            'national-essential' => 25000,
            'national-business' => 45000,
            'international-essential' => 50000,
            'international-business' => 110000,
        ];
        return (float) ($packs[$pack] ?? 0);
    }
}
