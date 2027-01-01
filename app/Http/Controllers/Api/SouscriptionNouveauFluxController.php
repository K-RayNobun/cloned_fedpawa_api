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
use App\Services\PdfService;
use App\Services\PushService;
use App\Services\SimulationService;
use App\Services\SouscriptionReceptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class SouscriptionNouveauFluxController extends Controller
{
    /** Catalogue de packs côté serveur (prix mensuel en FCFA).
     * SOURCE UNIQUE : config/tarifs.php (miroir front lib/tarifs.ts).
     * Doit rester synchronisé avec fedpawa-next/components/souscription-generique/specs/domiciliation.json
     * et fedpawa-next/components/tunnel-souscription/plans.ts
     */
    private function grillePacks(): array
    {
        return config('tarifs.packs');
    }

    /** Multiplicateurs de périodicité. */
    private function periodesMois(): array
    {
        return config('tarifs.periodes_mois', ['mensuel' => 1, 'semestriel' => 6, 'annuel' => 12]);
    }

    public function __construct(
        private PdfService $pdfService,
        private CampayService $campay,
        private OpenSignService $opensign,
        private NotificationService $notifier,
        private PushService $push,
        private SimulationService $simulation,
        private SouscriptionReceptionService $reception,
    ) {}

    /** POST /api/v1/souscription-nouveau-flux/draft — Étape 1 : création du dossier DRAFT */
    public function createDraft(Request $request): JsonResponse
    {
        $input = $request->validate([
            'email' => 'required|email',
            'pack' => 'required|string|max:255',
            'periodicite' => 'nullable|string|in:mensuel,semestriel,annuel',
            'nom' => 'required|string|max:255',
            'entreprise' => 'nullable|string|max:255',
            'telephone' => 'nullable|string|max:32',
            'adresse' => 'nullable|string|max:500',
            'rccm' => 'nullable|string|max:255',
            'niu' => 'nullable|string|max:255',
            'representant' => 'nullable|string|max:255',
            'qualite' => 'nullable|string|max:255',
            // Grille officielle : détail tarifaire (honoraires vs frais
            // administratifs) évalué en phase 1 — repris par la facture.
            'frais_admin' => 'nullable|array',
            'frais_admin.lignes' => 'nullable|array',
            'frais_admin.lignes.*.label' => 'nullable|string|max:500',
            'frais_admin.lignes.*.detail' => 'nullable|string|max:500',
            'frais_admin.lignes.*.montantFCFA' => 'nullable|numeric',
            'frais_admin.honoraireLibelle' => 'nullable|string|max:500',
            'frais_admin.honoraireFCFA' => 'nullable|numeric',
            'frais_admin.note' => 'nullable|string|max:1000',
        ]);

        // Correction prod 2026-12-31 (#6) : divergence de la source de
        // l'e-mail — process() écrase l'e-mail avec le COMPTE CONNECTÉ
        // (« le client connecté prime »), mais createDraft() utilisait
        // l'e-mail du FORMULAIRE. Quand les deux différaient : souscription
        // OK sur le compte connecté, draft → « Client introuvable » (404) →
        // « la préparation de votre dossier a échoué » (retry infertile,
        // observé 2× en prod le 31/12). Parité process() : le compte
        // connecté prime AUSSI pour le draft.
        $user = $request->user();
        if ($user && ! empty($user->email)) {
            $input['email'] = $user->email;
        }

        $client = DB::table('clients')->where('email', $input['email'])->first();
        if (!$client) {
            // Parité SubscriptionService::store — « premier achat : le
            // compte API est le client » : la ligne clients du compte
            // connecté est créée si elle manque (le draft ne 404 plus).
            DB::table('clients')->insertGetId([
                'nom' => htmlspecialchars((string) $input['nom']),
                'entreprise' => htmlspecialchars((string) ($input['entreprise'] ?? '')),
                'email' => $input['email'],
                'mot_de_passe' => \Hash::make(bin2hex(random_bytes(16))),
                'date_inscription' => now()->format('Y-m-d H:i:s'),
                'statut' => 'actif',
                'role' => 'client',
            ]);
            $client = DB::table('clients')->where('email', $input['email'])->first();
        }

        // Audit 2026-12-24 : le dossier est créé pour le compte connecté —
        // un e-mail appartenant à un AUTRE client existant est refusé (avant,
        // on pouvait rattacher un dossier/contrat signé au compte d'un tiers).
        $user = $request->user();
        if ($user && (int) $client->id !== (int) $user->id
            && $client->email !== $user->email
            && ! DB::table('admins')->where('email', $user->email)->exists()) {
            return response()->json(['error' => 'Ce dossier doit être créé avec l\'adresse e-mail de votre compte.'], 403);
        }

        $packNormalise = strtolower(trim($input['pack']));
        // Mandat 2026-12-24 : la périodicité est transmise par le front — le
        // montant du dossier est mensuel × mois (avant : toujours mensuel,
        // d'où un écart entre la facture affichée et le montant prélevé).
        $periodicite = strtolower(trim($input['periodicite'] ?? 'mensuel'));
        $prix = $this->prixServeur($packNormalise, $periodicite);
        // Mandat 2027-01 (GRILLE FEDPAWA) : tout est encaissé via CamPay —
        // les frais administratifs officiels sont AJOUTÉS aux honoraires pour
        // que le montant du dossier = grand total (honoraires + frais admin).
        // Source : FraisAdminService (miroir serveur de lib/frais-admin.ts).
        $evalAdmin = \App\Services\FraisAdminService::evaluerParPack($input['pack'], $request->all());
        $adminSomme = 0;
        foreach ($evalAdmin['lignes_admin'] as $ligneAdmin) {
            if ($ligneAdmin['montant'] !== null) {
                $adminSomme += (int) $ligneAdmin['montant'];
            }
        }
        $prix += $adminSomme;
        $flowToken = bin2hex(random_bytes(16));
        $restorationToken = bin2hex(random_bytes(16));

        $contratData = [
            'nom' => $input['nom'],
            'entreprise' => $input['entreprise'] ?? '',
            'telephone' => $input['telephone'] ?? '',
            'adresse' => $input['adresse'] ?? '',
            'rccm' => $input['rccm'] ?? '',
            'niu' => $input['niu'] ?? '',
            'representant' => $input['representant'] ?? $input['nom'],
            'qualite' => $input['qualite'] ?? 'Représentant légal',
            'periodicite' => $periodicite,
        ];
        // Détail tarifaire de la grille officielle : version SERVEUR — la
        // facture de la phase 2 affiche exactement ce qui est encaissé
        // (honoraires + frais administratifs = montant du dossier).
        if (!empty($evalAdmin['lignes_admin'])) {
            $contratData['frais_admin'] = [
                'lignes' => array_map(static fn (array $l): array => [
                    'label' => $l['label'],
                    'detail' => $l['detail'] ?? null,
                    'montantFCFA' => $l['montant'] !== null ? (int) $l['montant'] : null,
                ], $evalAdmin['lignes_admin']),
                'honoraireLibelle' => $evalAdmin['honoraire_libelle'],
                // Part honoraires du grand total (= prixServeur) : la
                // facture phase 2 reconstitue le détail sans écart.
                'honoraireFCFA' => $prix - $adminSomme,
                'totalFCFA' => $prix,
            ];
        } elseif (!empty($input['frais_admin'])) {
            $input['frais_admin']['totalFCFA'] = $prix;
            $contratData['frais_admin'] = $input['frais_admin'];
        }

        $draft = ContractDraft::create([
            'client_id' => $client->id,
            'signer_email' => $input['email'],
            'payer_email' => $input['email'],
            'flow_token' => $flowToken,
            'restoration_token' => $restorationToken,
            'restoration_expires_at' => now()->addDays(7),
            // BUG phase 2 (2026-12-30, revue préventive) : les 4 services SANS
            // contrat (création, contrats, OAPI, conseil fiscal) n'ont PAS
            // d'étape d'approbation — le dossier démarrait « draft » et les
            // gardes de paiement (awaiting_payment) le refusaient à 400.
            // Ces dossiers démarrent donc directement « en attente de paiement ».
            'statut' => SouscriptionReceptionService::packSansContrat($input['pack']) ? 'awaiting_payment' : 'draft',
            'current_step' => SouscriptionReceptionService::packSansContrat($input['pack']) ? 'pay' : 'preview',
            'pack' => $input['pack'],
            'prix' => $prix,
            'contrat_data' => $contratData,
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
    public function getDraft(Request $request, int $draftId): JsonResponse
    {
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Garde anti-IDOR (audit 2026-12-24) : le dossier n'est lisible que
        // par son propriétaire (ou un admin) — avant, un utilisateur
        // authentifié pouvait énumérer les IDs et lire les données complètes
        // (PII + jetons) d'un autre client.
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
        }

        // Filet de sécurité de l'événement « paiement détecté » (+45 s,
        // numéros de test uniquement — C1 conservé pendant la période de
        // test en production) : exécution au premier passage après
        // l'échéance même si aucun worker de queue n'est actif. Idempotent.
        $this->simulation->confirmationPaiementSiDue($draft);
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
            // Audit 2026-12-24 : ip_address / user_agent / session_id retirés
            // des réponses — métadonnées inutiles côté client.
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

        // Vérification de propriété : l'utilisateur authentifié doit être le
        // client (résolu par e-mail) ou le signataire (C2/C4).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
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
            // Audit 2026-12-24 : ip_address / user_agent / session_id retirés
            // des réponses — métadonnées inutiles côté client.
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

        // C2/C4 : garde de propriété par e-mail (jamais users.id vs clients.id).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
        }

        // NIVEAU 2: Sécuriser l'accès à l'étape signature
        // On n'autorise la signature que si le paiement est confirmé. La
        // liste couvre TOUS les statuts « payé » du flux réel ET simulé :
        // 'paid' (webhook), 'paid_awaiting_signature' (simulation +45 s et
        // validation virement), 'payment_completed', 'completed', et
        // 'en_attente_validation_virement'. BUG remonté en production : la
        // simulation passe le dossier en paid_awaiting_signature puis le
        // front persiste step=sign -> 403 systématique (l'étape n'était
        // jamais sauvegardée, reprise de session cassée + erreur console).
        if ($input['current_step'] === 'sign' && !in_array($draft->statut, ['paid', 'paid_awaiting_signature', 'payment_completed', 'completed', 'en_attente_validation_virement'])) {
            return response()->json(['error' => 'L\'accès à la signature n\'est autorisée qu\'après un paiement confirmé ou en attente de validation virement.'], 403);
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
        // Mandat 2026-12-24 : réglage admin « lien de paiement par e-mail ».
        // Désactivé (défaut) : l'endpoint refuse l'envoi — le paiement se
        // fait directement sur la page de la phase 2 (le front ne propose
        // d'ailleurs plus la saisie d'e-mail dans ce mode).
        if (! \App\Models\Setting::paymentLinkEmailEnabled()) {
            return response()->json([
                'code' => 'payment_link_email_disabled',
                'error' => "L'envoi du lien de paiement par e-mail est désactivé. Le paiement se fait directement sur votre page de souscription.",
            ], 409);
        }

        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // C2/C4 : garde de propriété par e-mail.
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
        }

        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        // Générer token de paiement (utilisable plusieurs fois, valable 24h)
        $paymentToken = bin2hex(random_bytes(24));
        $expiresAt = now()->addHours(24);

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
                // Audit 2026-12-24 : le jeton n'est JAMAIS journalisé en clair
                // (valable 24 h sur route publique) — hash seulement.
                'token' => hash('sha256', $paymentToken),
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

        // Garde anti-IDOR (audit 2026-12-24) : seul le propriétaire (ou un
        // admin) peut agir sur ce dossier. CORRECTION 2026-12-27 : la garde
        // était insérée APRÈS le return dans le bloc if (!$draft) — elle
        // n'était JAMAIS exécutée (code mort, IDOR toujours ouvert).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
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

        // Garde anti-IDOR (audit 2026-12-24) : le PDF du contrat (PII) n'est
        // généré que pour le propriétaire du dossier (ou un admin).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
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

    /** Supprimé (mandat 2026-12-21) : requestSignatureOtp — l'OTP de
     * signature n'existe plus (aucun e-mail « code de signature », la
     * signature se fait directement dans le tunnel, canevas intégré). */

    /** POST /api/v1/souscription-nouveau-flux/{draftId}/sign — Étape 3 : signature OpenSign (sans OTP)
     *
     * Mandat 2026-12-21 : la signature n'exige PLUS de code OTP envoyé par
     * e-mail. L'authentification du signataire repose sur la session
     * auth:sanctum + le canevas de signature (OpenSign) intégré au site.
     * Le champ 'otp' reste accepté mais ignoré (tolérance des anciens
     * clients) : plus aucun e-mail « code de signature » n'est envoyé.
     */
    public function signDraft(Request $request, int $draftId): JsonResponse
    {
        $input = $request->validate([
            'otp' => 'nullable|string|max:32', // ignoré : plus d'OTP (compat anciens clients)
            'signature_image' => 'nullable|string',
            'signature_metadata' => 'nullable|array',
        ]);
        // Mandat 2026-12-21 : l'OTP de signature est ignoré (plus d'e-mail
        // « code de signature »). La signature repose sur la session
        // auth:sanctum + le canevas intégré + le scellement OpenSign.
        unset($input['otp']);

        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Garde anti-IDOR (audit 2026-12-24) : seul le propriétaire (ou un
        // admin) peut agir sur ce dossier. CORRECTION 2026-12-27 : la garde
        // était insérée APRÈS le return dans le bloc if (!$draft) — elle
        // n'était JAMAIS exécutée (code mort, IDOR toujours ouvert).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
        }

        // NIVEAU 2 + M5 (audit 2026-12-27) : le paiement doit être CONFIRMÉ
        // avant la signature. Statuts autorisés : 'paid' (webhook),
        // 'paid_awaiting_signature' (simulation +45 s / validation virement),
        // 'payment_completed', 'completed'. L'ancien statut 'awaiting_payment'
        // (contrat approuvé mais NON payé) a été retiré : il permettait de
        // sceller un contrat sans paiement (M5).
        if (!in_array($draft->statut, ['paid', 'paid_awaiting_signature', 'en_attente_validation_virement', 'completed', 'payment_completed'])) {
            return response()->json(['error' => 'La signature n\'est autorisée qu\' après confirmation du paiement.'], 403);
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
            'signature_canvas' => true,
            'timestamp_signature_utc' => now()->toIso8601String(),
        ]);
        $currentHash = hash('sha256', ($previousHash ?? '') . $currentPayload);

        $draft->update([
            'statut' => 'completed',
            'hash_sha256' => $hashFinal,
            'signed_pdf_path' => $signedPath,
            'otp_verified_at' => now(), // horodatage de la validation de la signature (canvas)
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

        // Réception du service (mandat 2026-12-21) : abonnement ACTIF +
        // contrat visible dans l'Espace Client + facture émise + e-mail avec
        // le contrat signé en pièce jointe + notifications. Auparavant, seule
        // la simulation de recette faisait tout cela : une signature réelle
        // laissait le client sans rien (défaut remonté par l'utilisateur).
        try {
            $this->reception->finaliserReception($draft->refresh(), (string) $signedPdf, false);
        } catch (\Throwable $e) {
            Log::warning('Réception du service après signature non fatale : '.$e->getMessage());
        }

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

        // Garde anti-IDOR (audit 2026-12-24) : seul le propriétaire (ou un
        // admin) peut agir sur ce dossier. CORRECTION 2026-12-27 : la garde
        // était insérée APRÈS le return dans le bloc if (!$draft) — elle
        // n'était JAMAIS exécutée (code mort, IDOR toujours ouvert).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
        }

        // Garde : le paiement n'est possible qu'après approbation du contrat
        // (domiciliation). BUG phase 2 (2026-12-30) : pour les services SANS
        // contrat, il n'existe aucune étape d'approbation — un dossier « draft »
        // de ces services est légitimement payable (les nouveaux dossiers
        // démarrent awaiting_payment, les anciens restaient bloqués « draft »).
        $payable = $draft->statut === 'awaiting_payment'
            || ($draft->statut === 'draft' && SouscriptionReceptionService::packSansContrat($draft->pack));
        if (!$payable) {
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
                // Normalisation +237XXXXXXXX (formats variés acceptés) —
                // CampayService::normalizePhone, canonique partout.
                $phone = CampayService::normalizePhone(
                    $request->input('phone')
                        ?: ($request->input('telephone')
                            ?: ($draft->contrat_data['telephone'] ?? ($client?->telephone ?? '')))
                );
                $payment = $this->campay->collect((float) $draft->prix, (string) $phone, 'DRAFT_' . $draft->id);
                $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;
                $collecteReussie = strtoupper((string) ($payment['status'] ?? '')) === 'SUCCESSFUL';

                // Correction prod 2026-12-31 (#5-C2) : CamPay peut répondre
                // HTTP 200 + {"status":"FAILED"} (solde insuffisant, plafond
                // payeur…) — avant, le front croyait la requête partie. Refus
                // honnête en 502, SANS modifier le draft (retry possible).
                if (strtoupper((string) ($payment['status'] ?? '')) === 'FAILED') {
                    Log::warning('Campay collect FAILED (pay)', [
                        'draft_id' => $draft->id,
                        'reference' => $transactionId,
                        'telephone' => '********' . substr((string) preg_replace('/[^0-9]/', '', (string) $phone), -4),
                    ]);

                    return response()->json([
                        'error' => 'Le service Mobile Money a refusé l\'invitation de paiement (solde ou plafond insuffisant). Réessayez ou contactez le support.',
                    ], 502);
                }
            } catch (\Exception $e) {
                Log::error('Campay initiation error: ' . $e->getMessage());
                return response()->json([
                    'error' => 'Impossible d\'initier le paiement. Réessayez.',
                ], 502);
            }
        } elseif (!$campayEnabled) {
            $transactionId = 'DEMO-DRAFT-' . $draft->id;
        }

        // Traçabilité du paiement (mandat client) : on mémorise dans le
        // dossier le numéro Mobile Money QUI a demandé le retrait + l'horodatage.
        // Le webhook de confirmation pourra alors vérifier la cohérence
        // numéro ↔ souscription et l'audit retrace l'appariement exact
        // (souscription ↔ numéro ↔ transaction), sans confusion avec les
        // autres demandes reçues dans la même fenêtre de temps.
        $contratData = is_array($draft->contrat_data) ? $draft->contrat_data : [];
        if ($phone !== '') {
            $contratData['telephone_paiement'] = $phone;
        }
        $contratData['paiement_initie_le'] = now()->toIso8601String();

        $draft->update([
            'paiement_transaction_id' => $transactionId,
            'contrat_data' => $contratData,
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

        // Correction prod 2026-12-31 (#5-C4) : transmettre le code USSD de
        // repli + l'opérateur détectés par CamPay — le front peut alors
        // afficher « Invite non reçue ? Composez #150*50# … ».
        $ussdCode = $payment['ussd_code'] ?? null;
        $operateur = $payment['operator'] ?? null;

        return response()->json([
            'status' => 'payment_initiated',
            'statut' => 'signed_awaiting_payment',
            'transaction_id' => $transactionId,
            'montant' => $draft->prix,
            'ussd_code' => $ussdCode,
            'operateur' => $operateur,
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

        if (!$this->verifyCampayHmac($request, $hmac)) {
            return response()->json(['error' => 'Signature HMAC invalide.'], 401);
        }

        $flowToken = $payload['flow_token'] ?? ($payload['metadata'] ?? null);
        $transactionId = $payload['transaction_id'] ?? $payload['reference'] ?? null;
        $statut = $payload['statut'] ?? $payload['status'] ?? 'pending';

        $draft = null;
        if ($flowToken) {
            $draft = ContractDraft::where('flow_token', $flowToken)->first();
        }

        // Repli (bug phase 2, 2026-12-30) : Campay ne connaît PAS le
        // flow_token (jamais transmis lors de la collecte — seule la référence
        // externe « DRAFT_{id}» l'est). Un webhook réel sans flow_token mais
        // avec external_reference doit pouvoir apparier le dossier.
        if (!$draft && empty($flowToken)) {
            $externalRef = (string) ($payload['external_reference'] ?? $payload['externalReference'] ?? '');
            // DRAFT_{id} (initiation) et RESUME_DRAFT_{id} (reprise de
            // paiement) : les deux références externes identifient la
            // souscription de façon UNIQUE — c'est la clé d'appariement
            // officielle entre le paiement reçu et le dossier client.
            if (preg_match('/DRAFT_(\d+)/', $externalRef, $m)) {
                // Correction prod 2026-12-31 (#5-C3) : la référence externe
                // porte désormais un suffixe aléatoire (anti-déduplication
                // CamPay) et peut être préfixée « RESUME_ » — l'ancienne
                // regex ancrée « /^(?:RESUME_)?DRAFT_(\d+)$/ » ne matchait
                // plus rien. Appariement tolérant suffixe + préfixe.
                $draft = ContractDraft::find((int) $m[1]);
            }
        }

        if (!$draft) {
            return response()->json(['error' => empty($flowToken) && empty($payload['external_reference'] ?? null) ? 'flow_token manquant.' : 'Dossier introuvable.'], empty($flowToken) && empty($payload['external_reference'] ?? null) ? 400 : 404);
        }

        if ($statut === 'SUCCESSFUL' || $statut === 'recu' || $statut === 'paid') {
            // Appariement numéro ↔ souscription (mandat client) : la RÉFÉRENCE
            // EXTERNE (DRAFT_{id}/RESUME_DRAFT_{id}) reste l'autorité — chaque
            // demande de paiement transporte la référence de SA souscription,
            // donc aucune confusion possible entre deux demandes reçues dans
            // la même fenêtre de temps. On journalise en audit le numéro payeur
            // rapporté par Campay (payload « from »/« phone ») comparé au
            // numéro mémorisé à l'initiation (contrat_data.telephone_paiement).
            $phonePayeur = (string) ($payload['from'] ?? ($payload['phone'] ?? ($payload['payer'] ?? '')));
            $telInitie = (string) ((is_array($draft->contrat_data) ? ($draft->contrat_data['telephone_paiement'] ?? '') : ''));
            try {
                AuditLogger::log(
                    'CAMPAY_PAIEMENT_APPARIE',
                    (int) $draft->client_id,
                    'system',
                    json_encode([
                        'draft_id' => $draft->id,
                        'pack' => $draft->pack,
                        'transaction_id' => $transactionId,
                        'telephone_initie' => $telInitie !== '' ? $telInitie : null,
                        'telephone_payeur' => $phonePayeur !== '' ? CampayService::normalizePhone($phonePayeur) : null,
                        'coherence_numero' => ($phonePayeur === '' || $telInitie === '')
                            ? null
                            : (CampayService::normalizePhone($phonePayeur) === $telInitie),
                        'timestamp_utc' => now()->toIso8601String(),
                    ])
                );
            } catch (\Throwable $ae) {
                Log::warning('Audit CAMPAY_PAIEMENT_APPARIE non fatal : '.$ae->getMessage());
            }

            // Dossier déjà finalisé (webhook rejoué) ? → réponse idempotente.
            $dejaComplete = $draft->statut === 'completed';
            $sansContrat = !$dejaComplete && SouscriptionReceptionService::packSansContrat($draft->pack);

            if ($sansContrat) {
                // Services SANS contrat (création, contrats, OAPI, conseil fiscal
                // — bug phase 2 2026-12-30) : aucune signature n'existe, la
                // réception (dossier completed + abonnement actif + facture +
                // e-mail + push) se fait ICI, à la confirmation du paiement.
                // NOTE : c'est finaliserReceptionSansContrat qui fait passer le
                // dossier en completed (sa garde d'idempotence l'exige).
                // Webhook tardif : ne pas écraser la transaction déjà confirmée
                // par une transaction plus ancienne (relance de paiement) —
                // l'appariement souscription ↔ numéro ↔ transaction reste cohérent.
                if ($draft->statut !== 'completed' && $draft->paiement_transaction_id !== $transactionId) {
                    $draft->update(['paiement_transaction_id' => $transactionId]);
                }
                try {
                    $this->reception->finaliserReceptionSansContrat($draft->refresh(), 'campay');
                } catch (\Throwable $e) {
                    Log::warning('Réception (sans contrat) webhook non fatale : '.$e->getMessage());
                }

                return response()->json([
                    'status' => 'completed',
                    'message' => 'Paiement confirmé. Service activé.',
                ]);
            }

            // Webhook TARDIF : le dossier a déjà été finalisé avec une AUTRE
            // transaction (le client a relancé la demande). On conserve la
            // première transaction confirmée et on NE rejoue PAS les
            // notifications — réponse idempotente.
            if ($dejaComplete) {
                Log::info('CONFIRM_PAIEMENT_WEBHOOK_TARDIF', [
                    'draft_id' => $draft->id,
                    'transaction_id_recue' => $transactionId,
                    'transaction_id_conservee' => $draft->paiement_transaction_id,
                ]);
                return response()->json([
                    'status' => 'completed',
                    'message' => 'Paiement confirmé (déjà traité).',
                ]);
            }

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

            // NOTE (mandat 2026-12-21) : dans le flux nominal Paiement →
            // Signature, le paiement est confirmé AVANT la signature. L'e-mail
            // « contrat signé » + la réception du service sont désormais gérés
            // après la SIGNATURE (SouscriptionReceptionService), pas ici.
            try {
                $this->push->notifyEvent(
                    (int) $draft->client_id,
                    'paiement_confirme',
                    'Paiement confirmé',
                    'Votre paiement est confirmé. Poursuivez vers la signature de votre contrat.',
                    '/souscription/signature-paiement'
                );
                $this->push->notifyEvent(
                    0,
                    'nouveau_paiement_recu',
                    'Paiement reçu — dossier #'.$draft->id,
                    'Un paiement de '.number_format((float) $draft->prix, 0, ',', ' ').' FCFA a été confirmé pour le dossier #'.$draft->id.' (pack '.$draft->pack.').',
                    '/admin/contrats'
                );
            } catch (\Throwable $e) {
                Log::warning('Push confirmation paiement non fatal : '.$e->getMessage());
            }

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
    public function paymentStatus(Request $request, int $draftId): JsonResponse
    {
        $draftGuard = ContractDraft::find($draftId);
        if ($draftGuard) {
            $forbidden = $this->forbiddenSiNonProprietaire($request, $draftGuard);
            if ($forbidden) {
                return $forbidden;
            }
        }
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }

        // Filet de sécurité événement « paiement détecté » (+45 s).
        $this->simulation->confirmationPaiementSiDue($draft);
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
    public function resumePayment(Request $request, int $draftId): JsonResponse
    {
        $draftGuard = ContractDraft::find($draftId);
        if ($draftGuard) {
            $forbidden = $this->forbiddenSiNonProprietaire($request, $draftGuard);
            if ($forbidden) {
                return $forbidden;
            }
        }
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
                $phone = CampayService::normalizePhone(
                    (string) ($draft->contrat_data['telephone'] ?? ($client?->telephone ?? ''))
                );
                $payment = $this->campay->collect((float) $draft->prix, (string) $phone, 'RESUME_DRAFT_' . $draft->id);
                $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;

                // Correction prod 2026-12-31 (#5-C2, parité pay) : FAILED
                // honnête en 502, draft non modifié.
                if (strtoupper((string) ($payment['status'] ?? '')) === 'FAILED') {
                    Log::warning('Campay collect FAILED (resume)', [
                        'draft_id' => $draft->id,
                        'reference' => $transactionId,
                        'telephone' => '********' . substr((string) preg_replace('/[^0-9]/', '', (string) $phone), -4),
                    ]);

                    return response()->json([
                        'error' => 'Le service Mobile Money a refusé l\'invitation de paiement (solde ou plafond insuffisant). Réessayez ou contactez le support.',
                    ], 502);
                }
            } catch (\Exception $e) {
                return response()->json(['error' => 'Impossible de reprendre le paiement.'], 502);
            }
        } elseif (!$campayEnabled) {
            $transactionId = 'DEMO-RESUME-' . $draft->id;
        }

        // Traçabilité : numéro demandeur + horodatage (parité avec
        // processPayment) pour l'appariement webhook souscription ↔ numéro.
        $contratData = is_array($draft->contrat_data) ? $draft->contrat_data : [];
        if (isset($phone) && $phone !== '') {
            $contratData['telephone_paiement'] = $phone;
        }
        $contratData['paiement_initie_le'] = now()->toIso8601String();

        $draft->update([
            'paiement_transaction_id' => $transactionId,
            'contrat_data' => $contratData,
        ]);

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
            // Correction prod 2026-12-31 (#5-C4, parité pay) : repli USSD.
            'ussd_code' => $payment['ussd_code'] ?? null,
            'operateur' => $payment['operator'] ?? null,
            'message' => 'Lien de reprise généré. Procédez au paiement.',
        ]);
    }

    /** Recalcule le prix officiel côté serveur. */
    /**
     * Garde anti-IDOR (audit 2026-12-24, CRITIQUE) : un dossier du tunnel
     * n'est accessible qu'à son propriétaire — client_id OU signer_email —
     * ou à un administrateur (support). Retourne la réponse 403 à renvoyer,
     * ou null si l'accès est autorisé (propriétaire par e-mail, signataire
     * ou admin). $user null => refus (routes auth:sanctum, défense en
     * profondeur).
     */
    private function forbiddenSiNonProprietaire(Request $request, ContractDraft $draft): ?JsonResponse
    {
        // C4 (audit 2026-12-27) : contract_drafts.client_id stocke clients.id,
        // pas users.id — les deux auto-incréments sont indépendants et leur
        // comparaison directe accordait l'accès en cas de collision. La
        // jointure fiable entre users et clients est l'E-MAIL : on résout le
        // client métier par l'e-mail du jeton Sanctum.
        $user = $request->user();
        if (!$user) {
            // Routes derrière auth:sanctum : l'utilisateur est toujours
            // présent ; par défaut on refuse plutôt que d'autoriser.
            return response()->json(['error' => 'Authentification requise.'], 401);
        }

        $client = \App\Models\Client::where('email', $user->email)->first();
        if ($client !== null && (int) $draft->client_id === (int) $client->id) {
            return null;
        }
        if (!empty($draft->signer_email)
            && strcasecmp((string) $draft->signer_email, (string) $user->email) === 0) {
            return null;
        }

        $estAdmin = DB::table('admins')->where('email', $user->email)->exists()
            || DB::table('clients')->where('email', $user->email)->where('role', 'admin')->exists();
        if ($estAdmin) {
            return null;
        }

        return response()->json(['error' => 'Non autorisé sur ce dossier.'], 403);
    }

    private function prixServeur(string $pack, ?string $periodicite = null): float
    {
        $prixMensuel = $this->grillePacks()[strtolower(trim($pack))] ?? 0.0;
        $mois = $this->periodesMois()[$periodicite ?? 'mensuel'] ?? 1;
        return (float) $prixMensuel * (float) $mois;
    }

    /** Vérification HMAC Campay (best-effort). */
    /**
     * Vérification HMAC du webhook Campay (audit 2026-12-24, CRITIQUE) :
     * - FAIL-CLOSED : sans secret configuré, le webhook est REFUSÉ (avant :
     * accepté silencieusement — n'importe qui pouvait marquer un dossier
     * payé). Parité avec WebhookController (Campay legacy).
     * - HMAC calculé sur le CORPS BRUT ($request->getContent()), pas sur un
     * json_encode($payload) ré-encodé dont l'ordre des clés ne correspond
     * jamais à l'octet-stream envoyé par Campay.
     */
    private function verifyCampayHmac(Request $request, ?string $hmac): bool
    {
        if (!$hmac) {
            return false;
        }
        $secret = FedpawaConfig::get('CAMPAY_APP_SECRET', '');
        if (!$secret) {
            Log::warning('Webhook Campay refusé : CAMPAY_APP_SECRET non configuré (fail-closed).');
            return false;
        }
        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        // Campay envoie « sha256=<hmac> » (parité WebhookController) ; le
        // HMAC nu est accepté pour compatibilité avec un émetteur configuré
        // sans préfixe.
        return hash_equals('sha256=' . $expected, (string) $hmac)
            || hash_equals($expected, (string) $hmac);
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

        // Garde anti-IDOR (audit 2026-12-24) : seul le propriétaire (ou un
        // admin) peut agir sur ce dossier. CORRECTION 2026-12-27 : la garde
        // était insérée APRÈS le return dans le bloc if (!$draft) — elle
        // n'était JAMAIS exécutée (code mort, IDOR toujours ouvert).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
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

        // Garde anti-IDOR (audit 2026-12-24) : seul le propriétaire (ou un
        // admin) peut agir sur ce dossier. CORRECTION 2026-12-27 : la garde
        // était insérée APRÈS le return dans le bloc if (!$draft) — elle
        // n'était JAMAIS exécutée (code mort, IDOR toujours ouvert).
        $forbidden = $this->forbiddenSiNonProprietaire($request, $draft);
        if ($forbidden) {
            return $forbidden;
        }

        if ($draft->statut !== 'awaiting_payment') {
            return response()->json(['error' => 'Le contrat doit être approuvé avant l\'envoi du lien de paiement.'], 400);
        }

        // Générer un jeton de paiement (utilisable plusieurs fois, valable 24h)
        $paymentToken = bin2hex(random_bytes(24));
        $expiresAt = now()->addHours(24);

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
            'message' => 'Lien de paiement généré. Valable 24 heures.',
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
