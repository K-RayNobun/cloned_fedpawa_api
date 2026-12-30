<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContractDraft;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\PushService;
use App\Services\SouscriptionReceptionService;
use App\Services\TranzakService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Paiement bancaire en ligne via l'API Tranzak (Collection API).
 *
 * Activé par l'administrateur (Paramètres → « Paiement par virement
 * bancaire » = API Tranzak, clé settings.bank_transfer_mode = 'tranzak')
 * et par les clés d'environnement TRANZAK_* (voir config/tranzak.php).
 *
 * - POST /api/v1/souscription/{draftId}/paiement-tranzak/init :
 *   crée la requête de paiement et renvoie l'URL d'autorisation
 *   (links.paymentAuthUrl) vers laquelle le client est redirigé ;
 * - GET  /api/v1/souscription/{draftId}/paiement-tranzak/status :
 *   interroge Tranzak (request/details) et, lorsque le paiement est
 *   SUCCESSFUL, fait avancer le dossier awaiting_payment →
 *   paid_awaiting_signature (même transition que la validation d'un
 *   virement manuel, cf. PaiementVirementController::valider).
 */
class PaiementTranzakController extends Controller
{
    public function __construct(
        private TranzakService $tranzak,
        private PushService $push,
        private SouscriptionReceptionService $reception,
    ) {}

    /** Le draft appartient-il au client connecté ? */
    private function ownedDraft(Request $request, int $draftId): ?ContractDraft
    {
        $draft = ContractDraft::find($draftId);
        if (! $draft) {
            return null;
        }

        $user = $request->user();
        $client = \App\Models\Client::where('email', $user->email)->first();
        if (! $client || (int) $client->id !== (int) $draft->client_id) {
            return null;
        }

        return $draft;
    }

    /** POST /api/v1/souscription/{draftId}/paiement-tranzak/init */
    public function init(Request $request, int $draftId): JsonResponse
    {
        $draft = $this->ownedDraft($request, $draftId);
        if (! $draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // BUG phase 2 (2026-12-30) : les services SANS contrat n'ont pas
        // d'étape d'approbation — un dossier « draft » de ces services est
        // légitimement payable (cf. SouscriptionNouveauFluxController::pay).
        $payable = $draft->statut === 'awaiting_payment'
            || ($draft->statut === 'draft' && SouscriptionReceptionService::packSansContrat($draft->pack));
        if (!$payable) {
            return response()->json(['error' => 'Le contrat doit être approuvé avant le paiement.'], 400);
        }

        if (Setting::bankTransferMode() !== 'tranzak') {
            return response()->json(['error' => 'Le paiement bancaire en ligne Tranzak est désactivé. Contactez le support.'], 400);
        }

        if (! $this->tranzak->isEnabled()) {
            return response()->json([
                'error' => 'La passerelle de paiement Tranzak n\'est pas configurée (TRANZAK_APP_ID / TRANZAK_APP_KEY). Contactez le support.',
            ], 503);
        }

        if ((float) $draft->prix <= 0.0) {
            return response()->json(['error' => 'Dossier sur devis personnalisé : aucun paiement en ligne requis.'], 400);
        }

        // Une requête Tranzak déjà initiée et toujours en attente est reprise
        // telle quelle (l'URL d'autorisation reste valide).
        if ($draft->tranzak_request_id && $draft->tranzak_status === 'en_attente') {
            $details = $this->tranzak->getRequestDetails($draft->tranzak_request_id);
            $statut = strtoupper((string) ($details['status'] ?? ''));
            if ($details && in_array($statut, ['PENDING', 'PAYMENT_IN_PROGRESS'], true)) {
                return response()->json([
                    'status' => 'ok',
                    'request_id' => $draft->tranzak_request_id,
                    'url' => (string) ($details['links']['paymentAuthUrl'] ?? ''),
                    'message' => 'Requête de paiement Tranzak reprise.',
                ]);
            }
        }

        $mchRef = 'FEDPAWA-DRAFT-' . $draft->id . '-' . time();
        $clientNom = (string) ($draft->contrat_data['nom'] ?? $draft->contrat_data['representant'] ?? 'Client');
        $description = 'FEDPAWA — Souscription dossier #' . $draft->id . ' (' . $clientNom . ')';

        // Retour : page de paiement du dossier (le token de restauration
        // permet de retrouver le contexte même depuis un autre navigateur).
        // BUG phase 2 : sans le paramètre service, la page de retour tombait
        // sur le tunnel DOMICILIATION par défaut (aperçu + signature) pour les
        // 4 autres services — on propage le service réel du pack.
        $returnUrl = rtrim((string) config('app.url'), '/')
            . '/souscription/signature-paiement?token=' . urlencode((string) $draft->restoration_token)
            . '&service=' . urlencode(SouscriptionReceptionService::serviceDepuisPack($draft->pack));

        $payment = $this->tranzak->createPaymentRequest((float) $draft->prix, $description, $mchRef, $returnUrl);
        if (! $payment) {
            return response()->json(['error' => 'Impossible de créer la requête de paiement Tranzak. Réessayez.'], 502);
        }

        $draft->update([
            'tranzak_request_id' => $payment['request_id'],
            'tranzak_mch_ref' => $mchRef,
            'tranzak_status' => 'en_attente',
        ]);

        try {
            AuditLogger::log(
                'CONTRACT_PAIEMENT_TRANZAK_INITIE',
                (int) $draft->client_id,
                'client',
                json_encode([
                    'flow_token' => $draft->flow_token,
                    'tranzak_request_id' => $payment['request_id'],
                    'montant' => $draft->prix,
                    'ip' => $request->ip(),
                    'timestamp_utc' => now()->toIso8601String(),
                ])
            );
        } catch (\Throwable $e) {
            // Audit non bloquant
        }

        return response()->json([
            'status' => 'ok',
            'request_id' => $payment['request_id'],
            'url' => $payment['url'],
            'message' => 'Requête de paiement créée. Redirection vers la page de paiement sécurisée Tranzak.',
        ]);
    }

    /** GET /api/v1/souscription/{draftId}/paiement-tranzak/status */
    public function status(Request $request, int $draftId): JsonResponse
    {
        $draft = $this->ownedDraft($request, $draftId);
        if (! $draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Paiement déjà confirmé (retour de Tranzak déjà traité) ?
        if (in_array($draft->statut, ['paid_awaiting_signature', 'completed'], true)) {
            return response()->json(['statut' => 'paye']);
        }

        if (! $draft->tranzak_request_id) {
            return response()->json(['statut' => 'aucun']);
        }

        $details = $this->tranzak->getRequestDetails($draft->tranzak_request_id);
        if (! $details) {
            // Tranzak injoignable : on reste sur l'état local (en_attente).
            return response()->json([
                'statut' => $draft->tranzak_status === 'en_attente' ? 'en_attente' : 'aucun',
            ]);
        }

        $statutTranzak = strtoupper((string) ($details['status'] ?? ''));

        if ($statutTranzak === 'SUCCESSFUL') {
            // Dossier déjà avancé par un appel concurrent ? (idempotence)
            $payable = $draft->statut === 'awaiting_payment'
                || ($draft->statut === 'draft' && SouscriptionReceptionService::packSansContrat($draft->pack));
            if ($payable) {
                $sansContrat = SouscriptionReceptionService::packSansContrat($draft->pack);

                if ($sansContrat) {
                    // Services SANS contrat (bug phase 2 2026-12-30) : aucune
                    // signature n'existe — le paiement confirmé termine le
                    // dossier. C'est finaliserReceptionSansContrat qui fait
                    // passer le statut en completed (garde d'idempotence).
                    $draft->update([
                        'tranzak_status' => 'paye',
                        'paiement_transaction_id' => $draft->paiement_transaction_id ?: ('TZK-' . $draft->tranzak_request_id),
                    ]);
                    try {
                        AuditLogger::log(
                            'CONTRACT_PAIEMENT_CONFIRME',
                            (int) $draft->client_id,
                            'client',
                            json_encode([
                                'flow_token' => $draft->flow_token,
                                'transaction_id' => $draft->paiement_transaction_id,
                                'montant' => $draft->prix,
                                'statut_final' => 'completed',
                                'mode' => 'tranzak',
                                'timestamp_utc' => now()->toIso8601String(),
                            ])
                        );
                    } catch (\Throwable $e) {
                        // Audit non bloquant
                    }

                    try {
                        $this->reception->finaliserReceptionSansContrat($draft->refresh(), 'tranzak');
                    } catch (\Throwable $e) {
                        Log::warning('Réception (sans contrat) Tranzak non fatale : ' . $e->getMessage());
                    }

                    return response()->json(['statut' => 'paye']);
                }

                $draft->update([
                    'statut' => 'paid_awaiting_signature',
                    'tranzak_status' => 'paye',
                    'paiement_transaction_id' => $draft->paiement_transaction_id ?: ('TZK-' . $draft->tranzak_request_id),
                ]);

                try {
                    AuditLogger::log(
                        'CONTRACT_PAIEMENT_CONFIRME',
                        (int) $draft->client_id,
                        'client',
                        json_encode([
                            'flow_token' => $draft->flow_token,
                            'transaction_id' => $draft->paiement_transaction_id,
                            'montant' => $draft->prix,
                            'statut_final' => 'paid_awaiting_signature',
                            'mode' => 'tranzak',
                            'timestamp_utc' => now()->toIso8601String(),
                        ])
                    );
                } catch (\Throwable $e) {
                    // Audit non bloquant
                }

                try {
                    $this->push->notifyEvent(
                        (int) $draft->client_id,
                        'paiement_recu',
                        'Paiement bancaire confirmé',
                        'Votre paiement bancaire a été confirmé. Vous pouvez finaliser la signature de votre contrat.',
                        '/espace-client?tab=paiements'
                    );
                } catch (\Throwable $e) {
                    Log::warning('Notification paiement Tranzak échouée : ' . $e->getMessage());
                }
            }

            return response()->json(['statut' => 'paye']);
        }

        if (in_array($statutTranzak, ['CANCELLED', 'CANCELLED_BY_PAYER', 'FAILED'], true)) {
            $draft->update(['tranzak_status' => 'annule']);

            return response()->json(['statut' => 'annule', 'message' => 'Le paiement a été annulé ou a échoué.']);
        }

        return response()->json([
            'statut' => 'en_attente',
            'url' => (string) ($details['links']['paymentAuthUrl'] ?? ''),
        ]);
    }
}
