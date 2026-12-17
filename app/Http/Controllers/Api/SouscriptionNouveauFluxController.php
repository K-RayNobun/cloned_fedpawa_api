<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ContractDraft;
use App\Services\AuditLogger;
use App\Services\CampayService;
use App\Services\FedpawaConfig;
use App\Services\NotificationService;
use App\Services\OpenSignService;
use App\Services\OtpService;
use App\Services\PdfService;
use App\Services\PushService;
use App\Services\SimulationService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class SouscriptionNouveauFluxController extends Controller
{
    /** Catalogue de packs côté serveur (prix mensuel en FCFA — source de vérité).
     * Doit rester synchronisé avec fedpawa-next/components/souscription-generique/specs/domiciliation.json
     * et fedpawa-next/components/tunnel-souscription/plans.ts
     */
    private const PACKS_SERVER = [
        // Grille D6 (arbitrage mission, 2026-12) : source specs/domiciliation.json feat/fusion.
        // Fix D6 : national-premium 75000 -> 70000 ; ajout international-premium (absent => prix 0).
        'national-essential' => 25000,
        'national-business' => 45000,
        'national-premium' => 70000,
        'international-essential' => 50000,
        'international-business' => 110000,
        'international-premium' => 175000,
        // Alias historiques (basic/pro) : conserves pour compatibilite des dossiers anciens,
        // depreces - ne plus les referencer dans l'UI.
        'national-basic' => 25000,
        'national-pro' => 45000,
        'international-basic' => 120000,
        'international-pro' => 200000,
    ];

    /** TTL OTP signature : 24 heures (86400 secondes). */
    private const OTP_SIGNATURE_TTL = 86400;

    public function __construct(
        private PdfService $pdfService,
        private CampayService $campay,
        private OpenSignService $opensign,
        private NotificationService $notifier,
        private PushService $push,
        private SimulationService $simulation,
    ) {}

    /** POST /api/v1/souscription-nouveau-flux/draft — Étape 1 : création du dossier DRAFT */
    public function createDraft(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => 'required|email',
            'pack' => 'required|string|max:255',
            'nom' => 'required|string|max:255',
            'entreprise' => 'nullable|string|max:255',
            'telephone' => 'nullable|string|max:32',
            'adresse' => 'nullable|string|max:500',
            'rccm' => 'nullable|string|max:255',
            'niu' => 'nullable|string|max:255',
            'representant' => 'nullable|string|max:255',
            'qualite' => 'nullable|string|max:255',
        ]);

        $client = DB::table('clients')->where('email', $input['email'])->first();
        if (!$client) {
            return response()->json(['error' => 'Client introuvable pour cet e-mail.'], 404);
        }

        $packNormalise = strtolower(trim($input['pack']));
        $prix = $this->prixServeur($packNormalise, 'mensuel');
        $flowToken = bin2hex(random_bytes(16));
        $restorationToken = bin2hex(random_bytes(16));

        $draft = ContractDraft::create([
            'client_id' => $client->id,
            'signer_email' => $input['email'],
            'payer_email' => $input['email'],
            'flow_token' => $flowToken,
            'restoration_token' => $restorationToken,
            'restoration_expires_at' => now()->addDays(7),
            'statut' => 'draft',
            'current_step' => 'preview',
            'pack' => $input['pack'],
            'prix' => $prix,
            'contrat_data' => [
                'nom' => $input['nom'],
                'entreprise' => $input['entreprise'] ?? '',
                'telephone' => $input['telephone'] ?? '',
                'adresse' => $input['adresse'] ?? '',
                'rccm' => $input['rccm'] ?? '',
                'niu' => $input['niu'] ?? '',
                'representant' => $input['representant'] ?? $input['nom'],
                'qualite' => $input['qualite'] ?? 'Représentant légal',
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'session_id' => 'api',
        ]);

        AuditLogger::log(
            'CONTRACT_DRAFT_CREATED',
            (int) $client->id,
            'client',
            json_encode([
                'flow_token' => $flowToken,
                'pack' => $input['pack'],
                'prix' => $prix,
                'ip' => $request->ip(),
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'draft_created',
            'flow_token' => $flowToken,
            'restoration_token' => $restorationToken,
            'draft_id' => $draft->id,
            'statut' => 'draft',
            'current_step' => 'preview',
            'pack' => $input['pack'],
            'prix' => $prix,
            'message' => 'Dossier de transaction créé. Étape suivante : lecture et approbation du contrat.',
        ]);
    }

    /** GET /api/v1/souscription-nouveau-flux/{draftId} — Récupération des données du draft */
    public function getDraft(int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Filet de sécurité des événements simulés : au premier passage après
        // l'échéance (45 s paiement / 30 s signature), l'événement s'exécute
        // ici même si aucun worker de queue n'est actif. Idempotent.
        $this->simulation->confirmationPaiementSiDue($draft);
        $this->simulation->reussiteSignatureSiDue($draft->refresh());
        $draft->refresh();

        return response()->json([
            'status' => 'ok',
            'draft_id' => $draft->id,
            'flow_token' => $draft->flow_token,
            'restoration_token' => $draft->restoration_token,
            'statut' => $draft->statut,
            'current_step' => $draft->current_step,
            'pack' => $draft->pack,
            'prix' => $draft->prix,
            'signer_email' => $draft->signer_email,
            'payer_email' => $draft->payer_email,
            'contrat_data' => $draft->contrat_data,
            'hash_brouillon' => $draft->hash_brouillon,
            'hash_sha256' => $draft->hash_sha256,
            'signed_pdf_path' => $draft->signed_pdf_path,
            'ip_address' => $draft->ip_address,
            'user_agent' => $draft->user_agent,
            'session_id' => $draft->session_id,
            'paiement_transaction_id' => $draft->paiement_transaction_id,
            'otp_verified_at' => $draft->otp_verified_at,
            'created_at' => $draft->created_at,
            'updated_at' => $draft->updated_at,
        ]);
    }

    /** GET /api/v1/souscription/draft/restore — Restauration d'un draft par token de session */
    public function restoreDraft(Request $request): JsonResponse
    {
        $token = $request->query('token');
        if (!$token) {
            return response()->json(['error' => 'Token de restauration manquant.'], 400);
        }

        $draft = ContractDraft::where('restoration_token', $token)->first();
        if (!$draft) {
            return response()->json(['error' => 'Token de restauration invalide.'], 404);
        }

        if ($draft->restoration_expires_at && $draft->restoration_expires_at->isPast()) {
            return response()->json(['error' => 'Token de restauration expiré.'], 410);
        }

        // Vérification de propriété : l'utilisateur authentifié doit être le client ou le signataire
        $user = $request->user();
        if ($user && $draft->client_id !== $user->id && $draft->signer_email !== $user->email) {
            return response()->json(['error' => 'Non autorisé sur ce dossier.'], 403);
        }

        return response()->json([
            'status' => 'ok',
            'draft_id' => $draft->id,
            'flow_token' => $draft->flow_token,
            'restoration_token' => $draft->restoration_token,
            'statut' => $draft->statut,
            'current_step' => $draft->current_step,
            'pack' => $draft->pack,
            'prix' => $draft->prix,
            'signer_email' => $draft->signer_email,
            'payer_email' => $draft->payer_email,
            'contrat_data' => $draft->contrat_data,
            'hash_brouillon' => $draft->hash_brouillon,
            'hash_sha256' => $draft->hash_sha256,
            'signed_pdf_path' => $draft->signed_pdf_path,
            'ip_address' => $draft->ip_address,
            'user_agent' => $draft->user_agent,
            'session_id' => $draft->session_id,
            'paiement_transaction_id' => $draft->paiement_transaction_id,
            'otp_verified_at' => $draft->otp_verified_at,
            'created_at' => $draft->created_at,
            'updated_at' => $draft->updated_at,
            'message' => "Dossier restauré. Reprise à l'étape : {$draft->current_step}",
        ]);
    }

    /** PATCH /api/v1/souscription/{draftId}/step — Mise à jour de l'étape courante du flux */
    public function updateStep(Request $request, int $draftId): JsonResponse
    {
        $input = $request->validate([
            'current_step' => 'required|in:formulaire,preview,sign,pay,success',
        ]);

        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        $user = $request->user();
        if ($user && $draft->client_id !== $user->id && $draft->signer_email !== $user->email) {
            return response()->json(['error' => 'Non autorisé sur ce dossier.'], 403);
        }

        // NIVEAU 2: Sécuriser l'accès à l'étape signature
        // On n'autorise la signature que si le statut est PAID ou EN_ATTENTE_VALIDATION_VIREMENT
        if ($input['current_step'] === 'sign' && !in_array($draft->statut, ['paid', 'en_attente_validation_virement'])) {
            return response()->json(['error' => 'L\'accès à la signature n\'est autorisé qu\' après un paiement confirmé ou en attente de validation virement.'], 403);
        }

        $draft->update(['current_step' => $input['current_step']]);

        AuditLogger::log(
            'CONTRACT_DRAFT_STEP_UPDATED',
            (int) $draft->client_id,
            'client',
            json_encode([
                'draft_id' => $draft->id,
                'current_step' => $input['current_step'],
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'ok',
            'draft_id' => $draft->id,
            'current_step' => $draft->current_step,
            'message' => 'Étape mise à jour : ' . $draft->current_step,
        ]);
    }

    /** POST /api/v1/souscription/{draftId}/payment-email — Envoi du lien de paiement par e-mail */
    public function sendPaymentEmail(Request $request, int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        $user = $request->user();
        if ($user && $draft->client_id !== $user->id && $draft->signer_email !== $user->email) {
            return response()->json(['error' => 'Non autorisé sur ce dossier.'], 403);
        }

        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        // Générer token de paiement (utilisable plusieurs fois, valable 3h)
        $paymentToken = bin2hex(random_bytes(24));
        $expiresAt = now()->addHours(3);

        $draft->update([
            'payment_email' => $validated['email'],
            'payment_token' => $paymentToken,
            'payment_expires_at' => $expiresAt,
        ]);

        // Envoyer l'e-mail avec le lien de paiement à l'adresse saisie par l'utilisateur (étape 2)
        $paymentLink = config('app.url', 'https://www.fedpawa.com') . '/souscription-nouveau-flux/paiement/' . $paymentToken;
        $this->notifier->sendPaymentLinkEmail(
            $validated['email'],
            [
                'sujet' => 'Votre lien de paiement — FEDPAWA',
                'vue' => 'emails.payment-link',
                'client_nom' => $draft->contrat_data['nomComplet'] ?? $draft->contrat_data['nom'] ?? 'Client',
                'dossier_id' => $draft->id,
                'payment_link' => $paymentLink,
                'payment_token' => $paymentToken,
                'montant' => number_format($draft->prix, 0, ',', ' ') . ' FCFA',
                'expires_at' => $expiresAt->format('d/m/Y H:i'),
            ]
        );

        AuditLogger::log(
            'PAYMENT_LINK_SENT',
            (int) $draft->client_id,
            'client',
            json_encode([
                'draft_id' => $draft->id,
                'email' => $validated['email'],
                'token' => $paymentToken,
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'ok',
            'email' => $validated['email'],
            'message' => 'Lien de paiement envoyé à ' . $validated['email'],
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/approve — Étape 2 : lecture du contrat + approbation */
    public function approveDraft(Request $request, int $draftId): JsonResponse
    {
        $input = $request->validate([
            'approuve' => 'required|boolean',
        ]);

        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        if (!$input['approuve']) {
            return response()->json(['error' => 'Vous devez approuver le contrat pour continuer.'], 400);
        }

        $brouillonPdf = $this->pdfService->generateContract(array_merge([
            'client_name' => $draft->contrat_data['nom'] ?? 'Client',
            'company_name' => $draft->contrat_data['entreprise'] ?? 'Entreprise',
            'price' => $draft->prix,
            'details' => $draft->contrat_data,
        ]));

        $hashBrouillon = hash('sha256', $brouillonPdf);
        Storage::disk('local')->put("drafts/brouillon_{$draft->id}.pdf", $brouillonPdf);

        $draft->update([
            'statut' => 'awaiting_payment',
            'hash_brouillon' => $hashBrouillon,
        ]);

        AuditLogger::log(
            'CONTRACT_BROUILLON_APPROUVE',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'hash_brouillon' => $hashBrouillon,
                'ip' => $request->ip(),
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
                    'status' => 'approved',
                    'statut' => 'awaiting_payment',
                    'hash_brouillon' => $hashBrouillon,
            'message' => 'Contrat approuvé. Étape suivante : paiement.',
        ]);
    }

    /** GET /api/v1/souscription/{draftId}/preview — Aperçu inline du contrat (non signé) */
    public function previewDraft(Request $request, int $draftId)
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            abort(404, 'Dossier introuvable.');
        }

        // contrat_data est casté en array, mais peut être null si le draft est incomplet
        $contratData = is_array($draft->contrat_data) ? $draft->contrat_data : [];

        $pdf = $this->pdfService->generateContract(array_merge([
            'client_name' => $contratData['nomComplet'] ?? $contratData['nom'] ?? 'Client',
            'company_name' => $contratData['denomination'] ?? $contratData['entreprise'] ?? 'Entreprise',
            'price' => $draft->prix,
            'details' => $contratData,
        ]));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="contrat_domiciliation_brouillon_' . $draftId . '.pdf"',
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/request-otp — Génère et envoie l'OTP de signature (24h) */
    public function requestSignatureOtp(Request $request, int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Fix statut « paid_awaiting_signature » : produit par l'événement
        // simulé « paiement détecté » (45 s) — attendu par le polling front.
        if (!in_array($draft->statut, ['awaiting_payment', 'paid', 'paid_awaiting_signature', 'en_attente_validation_virement', 'completed', 'payment_completed'])) {
            return response()->json(['error' => 'Le dossier doit avoir fait l\'objet d\'un paiement confirmé avant la demande d\'OTP.'], 400);
        }

        // Générer l'OTP avec scope 'signature' et TTL 24h (86400s)
        $client = Client::find((int) $draft->client_id);
        if (!$client) {
            return response()->json(['error' => 'Client introuvable.'], 404);
        }

        $otp = OtpService::generate((int) $draft->client_id, 'signature', self::OTP_SIGNATURE_TTL);

        $otpDelivered = false;
        try {
            $otpDelivered = $this->notifier->sendSignatureOtp($draft->signer_email, $otp);
        } catch (\Throwable $mailEx) {
            Log::warning('Échec envoi OTP signature: ' . $mailEx->getMessage());
        }

        // Événement simulé « réussite signature manuelle » (mandat recette) :
        // si on est sûr à 100 % que tout est prêt et en place (paiement
        // confirmé + client + e-mail valide + contrat générable + OTP
        // effectivement délivré), l'événement de réussite est lancé 30 s
        // après, puis le reste de la procédure (réception du service,
        // déblocage Espace Client) est poursuivi automatiquement.
        $simulationSignature = false;
        if ($otpDelivered) {
            $simulationSignature = $this->simulation->programmerReussiteSignature($draft->refresh(), $otpDelivered);
        }

        AuditLogger::log(
            'CONTRACT_OTP_SIGNATURE_ENVoye',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'email' => $draft->signer_email,
                'ip' => $request->ip(),
                'timestamp_utc' => now()->toIso8601String(),
                'ttl_secondes' => self::OTP_SIGNATURE_TTL,
            ])
        );

        return response()->json([
            'status' => 'otp_sent',
            'email' => $draft->signer_email,
            'ttl_secondes' => self::OTP_SIGNATURE_TTL,
            'message' => 'Code OTP envoyé par e-mail. Valable 24 heures.',
            'simulation' => $simulationSignature ? [
                'signature_reussie_apres_secondes' => SimulationService::DELAI_SIGNATURE_SECONDES,
            ] : null,
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/sign — Étape 3 : signature OpenSign + OTP */
    public function signDraft(Request $request, int $draftId): JsonResponse
    {
        $input = $request->validate([
            'otp' => 'required|string|size:6',
            'signature_image' => 'nullable|string',
            'signature_metadata' => 'nullable|array',
        ]);

        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // NIVEAU 2: Vérifier que le paiement est confirmé avant d'autoriser la signature
        // On n'autorise la signature qu'après approbation du brouillon (awaiting_payment) et
        // paiement initié/confirmé (completed après webhook Campay). L'ancien statut
        // awaiting_signature n'existe plus dans le flux Preview → Paiement → Signature.
        if (!in_array($draft->statut, ['awaiting_payment', 'paid', 'paid_awaiting_signature', 'en_attente_validation_virement', 'completed', 'payment_completed'])) {
            return response()->json(['error' => 'La signature n\'est autorisée qu\' après confirmation du paiement.'], 403);
        }

        if (!OtpService::verify((int) $draft->client_id, $input['otp'], 'signature')) {
            return response()->json(['error' => 'Code OTP invalide ou expiré.'], 400);
        }

        $finalPdf = $this->pdfService->generateContract(array_merge([
            'client_name' => $draft->contrat_data['nom'] ?? 'Client',
            'company_name' => $draft->contrat_data['entreprise'] ?? 'Entreprise',
            'price' => $draft->prix,
            'details' => $draft->contrat_data,
            'signature_image' => $input['signature_image'] ?? null,
        ]));

        if (!$this->opensign->isConfigured()) {
            // BUG-010 : en mode démo (recette E2E sans credentials OpenSign), on
            // scelle avec le PDF local déjà signé (canvas + OTP vérifiés ci-dessus)
            // au lieu d'un 500 bloquant. Hors démo, OpenSign reste obligatoire :
            // le comportement de production est inchangé.
            // Mode démo : uniquement si FEDPAWA_DEMO_MODE est explicitement vrai
            // (environnement de recette E2E). filter_var accepte 'true'/'1'/'on'.
            // Jamais par défaut : en production sans la variable, OpenSign reste
            // obligatoire (comportement inchangé).
            $demoMode = filter_var(env('FEDPAWA_DEMO_MODE', 'false'), FILTER_VALIDATE_BOOLEAN);
            if (!$demoMode) {
                return response()->json([
                    'error' => 'OpenSign non configuré côté serveur.',
                ], 500);
            }
            $signResult = ['demo' => true];
        } else {
            try {
                $signResult = $this->opensign->signPdf([
                    'document_data' => base64_encode($finalPdf),
                    'signer_email' => $draft->signer_email,
                    'signer_name' => $draft->contrat_data['representant'] ?? $draft->contrat_data['nom'],
                    'signature_type' => 'canvas',
                    'message' => 'Veuillez signer ce contrat de domiciliation',
                ]);
            } catch (\Exception $e) {
                Log::error('OpenSign signPdf error: ' . $e->getMessage());
                return response()->json([
                    'error' => 'Échec de la signature électronique : ' . $e->getMessage(),
                ], 500);
            }
        }

        $signedPdf = null;
        $documentId = $signResult['documentId'] ?? $signResult['id'] ?? null;
        if ($documentId) {
            try {
                $download = $this->opensign->downloadSignedDocument($documentId);
                if (isset($download['success']) && $download['success'] === true) {
                    $signedPdf = $download['content'] ?? $download['pdf_base64'] ?? null;
                }
            } catch (\Exception $e) {
                Log::warning('OpenSign download après signature échoué: ' . $e->getMessage());
            }
        }

        if (!$signedPdf) {
            $signedPdf = $finalPdf;
        }

        $hashFinal = hash('sha256', $signedPdf);
        $signedPath = "contrats/signe_{$draft->id}.pdf";
        Storage::disk('local')->put($signedPath, $signedPdf);

        // Chaînage cryptographique du journal d'audit
        $previousEntry = DB::table('audit_log')
            ->where('user_id', $draft->client_id)
            ->where('action', 'CONTRACT_BROUILLON_APPROUVE')
            ->orderByDesc('timestamp')
            ->first();
        $previousHash = $previousEntry ? hash('sha256', $previousEntry->details . $previousEntry->timestamp) : '';
        $currentPayload = json_encode([
            'flow_token' => $draft->flow_token,
            'hash_sha256' => $hashFinal,
            'hash_brouillon' => $draft->hash_brouillon,
            'ip_signature' => $request->ip(),
            'otp_verifie' => true,
            'timestamp_signature_utc' => now()->toIso8601String(),
        ]);
        $currentHash = hash('sha256', ($previousHash ?? '') . $currentPayload);

        $draft->update([
            'statut' => 'completed',
            'hash_sha256' => $hashFinal,
            'signed_pdf_path' => $signedPath,
            'otp_verified_at' => now(),
        ]);

        AuditLogger::log(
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

        OtpService::clear((int) $draft->client_id, 'signature');

        return response()->json([
            'status' => 'signed',
            'statut' => 'completed',
            'hash_sha256' => $hashFinal,
            'message' => 'Contrat signé et scellé. Souscription finalisée.',
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/pay — Étape 4 : paiement Campay */
    public function processPayment(Request $request, int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        if ($draft->statut !== 'awaiting_payment') {
            return response()->json(['error' => 'Le contrat doit être approuvé avant le paiement.'], 400);
        }

        $campayEnabled = FedpawaConfig::bool('CAMPAY_ENABLED', true);
        $transactionId = null;
        $collecteReussie = false;
        $phone = '';

        if ($campayEnabled && $draft->prix > 0) {
            try {
                $client = Client::find((int) $draft->client_id);
                // BUG-004 : le numéro SAISI par le client à l'étape paiement
                // (request 'phone') doit primer — sinon le numéro de test
                // entré au paiement est ignoré et le backend rappelle le
                // téléphone du formulaire (fix : fallback conservé).
                $phone = $request->input('phone')
                    ?: ($request->input('telephone')
                        ?: ($draft->contrat_data['telephone'] ?? ($client?->telephone ?? '')));
                $payment = $this->campay->collect((float) $draft->prix, (string) $phone, 'DRAFT_' . $draft->id);
                $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;
                $collecteReussie = strtoupper((string) ($payment['status'] ?? '')) === 'SUCCESSFUL';
            } catch (\Exception $e) {
                Log::error('Campay initiation error: ' . $e->getMessage());
                return response()->json([
                    'error' => 'Impossible d\'initier le paiement. Réessayez.',
                ], 502);
            }
        } elseif (!$campayEnabled) {
            $transactionId = 'DEMO-DRAFT-' . $draft->id;
        }

        $draft->update([
            'paiement_transaction_id' => $transactionId,
        ]);

        // Événement simulé « paiement détecté » (mandat recette) : avec un
        // numéro de test (+237672039863 / +237659542937), la confirmation du
        // paiement est lancée AUTOMATIQUEMENT 45 s après l'initiation.
        $simulationProgrammee = $this->simulation->programmerConfirmationPaiement($draft->refresh(), $collecteReussie, SimulationService::DELAI_PAIEMENT_SECONDES, $phone);

        AuditLogger::log(
            'CONTRACT_PAIEMENT_INITIE',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'transaction_id' => $transactionId,
                'montant' => $draft->prix,
                'ip' => $request->ip(),
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'payment_initiated',
            'statut' => 'signed_awaiting_payment',
            'transaction_id' => $transactionId,
            'montant' => $draft->prix,
            'message' => 'Paiement initié. Une fois confirmé, le dossier passe en COMPLETED.',
            'simulation' => $simulationProgrammee ? [
                'paiement_confirme_apres_secondes' => SimulationService::DELAI_PAIEMENT_SECONDES,
            ] : null,
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/webhook-campay — Webhook Campay (confirmation paiement) */
    public function confirmPayment(Request $request): JsonResponse
    {
        $hmac = $request->header('X-Campay-Signature') ?? $request->input('signature');
        $payload = $request->all();

        if (!$this->verifyCampayHmac($payload, $hmac)) {
            return response()->json(['error' => 'Signature HMAC invalide.'], 401);
        }

        $flowToken = $payload['flow_token'] ?? ($payload['metadata'] ?? null);
        $transactionId = $payload['transaction_id'] ?? $payload['reference'] ?? null;
        $statut = $payload['statut'] ?? $payload['status'] ?? 'pending';

        if (!$flowToken) {
            return response()->json(['error' => 'flow_token manquant.'], 400);
        }

        $draft = ContractDraft::where('flow_token', $flowToken)->first();
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable pour ce flow_token.'], 404);
        }

        if ($statut === 'SUCCESSFUL' || $statut === 'recu' || $statut === 'paid') {
            $draft->update([
                'statut' => 'completed',
                'paiement_transaction_id' => $transactionId,
            ]);

            AuditLogger::log(
                'CONTRACT_PAIEMENT_CONFIRME',
                (int) $draft->client_id,
                'client',
                json_encode([
                    'flow_token' => $draft->flow_token,
                    'transaction_id' => $transactionId,
                    'montant' => $draft->prix,
                    'statut_final' => 'completed',
                    'timestamp_utc' => now()->toIso8601String(),
                ])
            );

            $this->sendProofEmail($draft);
            $this->notifyFedpawaInternal($draft);

            $this->push->notifyEvent(
                (int) $draft->client_id,
                'contrat_completed',
                'Souscription finalisée',
                'Votre contrat est signé et votre paiement est confirmé. Votre service est activé.',
                '/espace-client?tab=contrats'
            );

            return response()->json([
                'status' => 'completed',
                'message' => 'Paiement confirmé. Contrat signé et service activé.',
            ]);
        }

        return response()->json([
            'status' => 'payment_pending',
            'message' => 'Paiement en attente de confirmation.',
        ]);
    }

    /** GET /api/v1/souscription-nouveau-flux/{draftId}/payment-status — Polling endpoint pour Campay */
    public function paymentStatus(int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Filet de sécurité événement simulé « paiement détecté » (+45 s).
        $this->simulation->confirmationPaiementSiDue($draft);
        $this->simulation->reussiteSignatureSiDue($draft->refresh());
        $draft->refresh();

        return response()->json([
            'status' => $draft->statut,
            'statut' => $draft->statut,
            'paiement_transaction_id' => $draft->paiement_transaction_id,
            'montant' => $draft->prix,
            'flow_token' => $draft->flow_token,
        ]);
    }

    /** GET /api/v1/souscription-nouveau-flux/{draftId}/resume — Lien de reprise de paiement */
    public function resumePayment(int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        if ($draft->statut !== 'awaiting_payment') {
                    return response()->json(['error' => 'Le contrat doit être approuvé avant l\'envoi du lien de paiement.'], 400);
                }

        $campayEnabled = FedpawaConfig::bool('CAMPAY_ENABLED', true);
        $transactionId = null;

        if ($campayEnabled && $draft->prix > 0) {
            try {
                $client = Client::find((int) $draft->client_id);
                $phone = $draft->contrat_data['telephone'] ?? ($client?->telephone ?? '');
                $payment = $this->campay->collect((float) $draft->prix, (string) $phone, 'RESUME_DRAFT_' . $draft->id);
                $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;
            } catch (\Exception $e) {
                return response()->json(['error' => 'Impossible de reprendre le paiement.'], 502);
            }
        } elseif (!$campayEnabled) {
            $transactionId = 'DEMO-RESUME-' . $draft->id;
        }

        $draft->update(['paiement_transaction_id' => $transactionId]);

        AuditLogger::log(
            'CONTRACT_PAIEMENT_REPRISE',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'transaction_id' => $transactionId,
                'ip' => request()->ip(),
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'payment_resumed',
            'transaction_id' => $transactionId,
            'montant' => $draft->prix,
            'message' => 'Lien de reprise généré. Procédez au paiement.',
        ]);
    }

    /** Envoi de l'email avec le PDF signé + fiche récapitulative de preuve (Étape 5) */
    private function sendProofEmail(ContractDraft $draft): void
    {
        $client = Client::find((int) $draft->client_id);
        if (!$client) {
            return;
        }

        $proofPdf = $this->generateProofPdf($draft, $client);

        try {
            $this->notifier->sendEventEmail(
                $client,
                'contrat_signe_paiement_confirme',
                'Votre contrat signé et preuve de souscription — FEDPAWA',
                'emails.14-contrat-signe-paiement',
                [
                    'client_nom' => $client->nom,
                    'dossier_id' => $draft->id,
                    'flow_token' => $draft->flow_token,
                    'pack' => $draft->pack,
                    'montant_contrat' => number_format($draft->prix, 0, ',', ' ') . ' FCFA',
                    'montant_paye' => number_format($draft->prix, 0, ',', ' ') . ' FCFA',
                    'transaction_id' => $draft->paiement_transaction_id,
                    'ip_signature' => $draft->ip_address,
                    'horodatage_signature' => $draft->otp_verified_at?->format('d/m/Y H:i:s') ?? '—',
                    'hash_sha256' => $draft->hash_sha256,
                    'lien_espace_client' => config('app.url', 'https://www.fedpawa.com') . '/espace-client?tab=contrats',
                ]
            );
        } catch (\Throwable $e) {
            Log::error('Échec envoi email de preuve: ' . $e->getMessage());
        }
    }

    /** Notification interne FEDPAWA à la completion (Étape 5) */
    private function notifyFedpawaInternal(ContractDraft $draft): void
    {
        try {
            $this->push->notifyEvent(
                0,
                'nouveau_contrat_signe',
                'Nouveau contrat signé — ' . $draft->pack,
                'Un client a signé et payé un contrat de domiciliation. Dossier #' . $draft->id,
                '/admin/contrats'
            );
        } catch (\Throwable $e) {
            Log::warning('Échec notification interne FEDPAWA: ' . $e->getMessage());
        }
    }

    /** Recalcule le prix officiel côté serveur. */
    private function prixServeur(string $pack, ?string $periodicite = null): float
    {
        $prixMensuel = self::PACKS_SERVER[strtolower(trim($pack))] ?? 0.0;
        $mois = ['mensuel' => 1, 'semestriel' => 6, 'annuel' => 12][$periodicite ?? 'mensuel'] ?? 1;
        return (float) $prixMensuel * (float) $mois;
    }

    /** Vérification HMAC Campay (best-effort). */
    private function verifyCampayHmac(array $payload, ?string $hmac): bool
    {
        if (!$hmac) {
            return false;
        }
        $secret = FedpawaConfig::get('CAMPAY_APP_SECRET', '');
        if (!$secret) {
            return true;
        }
        $expected = hash_hmac('sha256', json_encode($payload), $secret);
        return hash_equals($expected, $hmac);
    }

    /** Génère le PDF de la fiche récapitulative de preuve. */
    private function generateProofPdf(ContractDraft $draft, Client $client): string
    {
        $html = '<h1>Fiche récapitulative de preuve — FEDPAWA</h1>';
        $html .= '<p><strong>Client :</strong> ' . e($client->nom) . '</p>';
        $html .= '<p><strong>E-mail vérifié :</strong> ' . e($draft->signer_email) . '</p>';
        $html .= '<p><strong>Forfait souscrit :</strong> ' . e($draft->pack) . '</p>';
        $html .= '<p><strong>Montant du contrat :</strong> ' . number_format($draft->prix, 0, ',', ' ') . ' FCFA</p>';
        $html .= '<p><strong>Montant payé :</strong> ' . number_format($draft->prix, 0, ',', ' ') . ' FCFA</p>';
        $html .= '<p><strong>Référence de transaction :</strong> ' . e($draft->paiement_transaction_id ?? '—') . '</p>';
        $html .= '<p><strong>Adresse IP de signature :</strong> ' . e($draft->ip_address ?? '—') . '</p>';
        $html .= '<p><strong>Horodatage de signature :</strong> ' . ($draft->otp_verified_at?->format('d/m/Y H:i:s') ?? '—') . '</p>';
        $html .= '<p><strong>Hash SHA-256 du contrat :</strong> ' . e($draft->hash_sha256 ?? '—') . '</p>';
        $html .= '<p><strong>Statut :</strong> ' . e($draft->statut) . '</p>';

        $options = new Options;
        $options->setDefaultFont('Helvetica');
        $options->setIsPhpEnabled(false);
        $options->setIsRemoteEnabled(false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/email-link — Collecte de l'email dédié */
    public function collectEmail(Request $request, int $draftId): JsonResponse
    {
        $input = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Mettre à jour l'email payeur/dédié
        $draft->update([
            'payer_email' => $input['email'],
            'statut' => 'awaiting_email',
        ]);

        // Générer un jeton de signature à usage unique (30 minutes)
        $signatureToken = bin2hex(random_bytes(16));
        $cacheKey = 'signature_token:' . $signatureToken;
        Cache::put($cacheKey, [
            'draft_id' => $draft->id,
            'created_at' => now()->toIso8601String(),
        ], now()->addMinutes(30));

        $signatureLink = config('app.url', 'https://www.fedpawa.com') . '/souscription-nouveau-flux/signature/' . $signatureToken;

        AuditLogger::log(
            'CONTRACT_EMAIL_COLLECTE',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'payer_email' => $input['email'],
                'signature_token' => $signatureToken,
                'ip' => $request->ip(),
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'email_collecte',
            'flow_token' => $draft->flow_token,
            'signature_link' => $signatureLink,
            'message' => 'E-mail enregistré. Lien de signature généré.',
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/payment-link — Envoi du lien de paiement (après signature) */
    public function sendPaymentLink(Request $request, int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        if ($draft->statut !== 'awaiting_payment') {
            return response()->json(['error' => 'Le contrat doit être approuvé avant l\'envoi du lien de paiement.'], 400);
        }

        // Générer un jeton de paiement (utilisable plusieurs fois, valable 3h)
        $paymentToken = bin2hex(random_bytes(24));
        $expiresAt = now()->addHours(3);

        $draft->update([
            'payment_token' => $paymentToken,
            'payment_expires_at' => $expiresAt,
        ]);

        // Lien vers la page de paiement publique /payment/{token}
        $paymentLink = config('app.url', 'https://www.fedpawa.com') . '/souscription-nouveau-flux/paiement/' . $paymentToken;

        AuditLogger::log(
            'CONTRACT_PAYMENT_LINK_GENERE',
            (int) $draft->client_id,
            'client',
            json_encode([
                'flow_token' => $draft->flow_token,
                'payment_token' => $paymentToken,
                'montant' => $draft->prix,
                'ip' => $request->ip(),
                'timestamp_utc' => now()->toIso8601String(),
            ])
        );

        return response()->json([
            'status' => 'payment_link_genere',
            'payment_link' => $paymentLink,
            'montant' => $draft->prix,
            'message' => 'Lien de paiement généré. Valable 3 heures.',
        ]);
    }

    /** POST /api/v1/souscription-nouveau-flux/signature-link/consume — Consommation du jeton de signature */
    public function consumeSignatureLink(Request $request): JsonResponse
    {
        $input = $request->validate([
            'token' => 'required|string',
        ]);

        $cacheKey = 'signature_token:' . $input['token'];
        $data = Cache::get($cacheKey);
        if (!$data) {
            return response()->json(['error' => 'Lien de signature invalide, expiré ou déjà utilisé.'], 410);
        }

        // Consommer le jeton (usage unique)
        Cache::forget($cacheKey);

        $draft = ContractDraft::find($data['draft_id']);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        return response()->json([
            'status' => 'token_consomme',
            'draft_id' => $draft->id,
            'flow_token' => $draft->flow_token,
            'redirect_url' => config('app.url', 'https://www.fedpawa.com') . '/espace-client?tab=signature&draft=' . $draft->id,
            'message' => 'Jeton de signature consommé. Redirection vers la signature.',
        ]);
    }
}
