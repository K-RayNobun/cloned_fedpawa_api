<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ContractSigningRequest;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Contrôleur de signature électronique (chaîne complète côté serveur).
 *
 * Implémente les endpoints attendus par le frontend (lib/signature.ts) :
 *   POST   /api/v1/signature/dossier       — créer un dossier de signature (403 si KYC non approuvé)
 *   POST   /api/v1/signature/signer        — signer le dossier (canvas + consentement, SANS OTP)
 *   GET    /api/v1/signature/dossier/{id}  — état du dossier
 *   GET    /api/v1/signature/dossier/{id}/contrat.pdf — télécharger le contrat scellé
 *   GET    /api/v1/signature/dossier/{id}/preuve.pdf   — télécharger le dossier de preuve
 *
 * Garde : client connecté requis (sanctum).
 *
 * C3 (audit 2026-12-27) : l'OTP de signature a été complètement retiré
 * (endpoint /signature/otp supprimé) — il n'était jamais réellement
 * délivré et constituait un tracas inutile. La signature repose sur :
 * compte authentifié Sanctum + consentement explicite + signature dessinée.
 *
 * M7 : les téléchargements ne sont plus des PDF factices — le contrat
 * scellé est généré avec la signature du client, la preuve reprend les
 * métadonnées réelles (empreinte, IP, horodatage).
 */
class SignatureController extends Controller
{
    public function __construct() {}

    /**
     * Créer un dossier de signature.
     * Corps attendu : { contrat_id?: number, abonnement_id?: number }
     */
    public function createDossier(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'error' => 'Authentification requise.'], 401);
        }

        // C4 : résoudre le client par E-MAIL — jamais par identifiant numérique
        // (Client::find($user->id) chargeait le dossier d'un AUTRE client en
        // cas de collision users.id / clients.id).
        $client = Client::where('email', $user->email)->first();
        if (!$client) {
            return response()->json(['success' => false, 'error' => 'Client introuvable.'], 404);
        }

        // M7 : le statut KYC vit dans la table `kyc` (colonne `statuts`,
        // valeurs 'en_cours' / 'approuvé' / 'rejeté') — l'ancienne lecture
        // $client->kyc_status (colonne inexistante) renvoyait TOUJOURS null
        // et l'endpoint répondait 403 systématiquement.
        $kyc = DB::table('kyc')->where('client_id', $client->id)->orderByDesc('id')->first();
        $kycStatus = (string) ($kyc->statuts ?? '');
        if ($kycStatus !== 'approuvé' && $kycStatus !== 'approuve') {
            return response()->json([
                'success' => false,
                'error' => 'Vérification d\'identité requise avant signature (KYC non approuvé).',
            ], 403);
        }

        $validated = $request->validate([
            'contrat_id' => 'nullable|integer|exists:contrats,id',
            'abonnement_id' => 'nullable|integer|exists:abonnements,id',
        ]);

        $dossier = ContractSigningRequest::create([
            'request_id' => 'DS-' . strtoupper(uniqid()),
            'source_contract_id' => $validated['contrat_id'] ?? null,
            'title' => 'Contrat électronique',
            'signer_email' => $user->email,
            'signer_name' => $user->name ?? $client->nom ?? '',
            'sender_email' => $user->email,
            'sender_name' => $user->name ?? $client->nom ?? '',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'status' => 'pending',
            'api_response' => json_encode([]),
        ]);

        Log::info('Dossier de signature créé', [
            'dossier_id' => $dossier->id,
            'client_id' => $client->id,
            'contrat_id' => $validated['contrat_id'] ?? null,
            'abonnement_id' => $validated['abonnement_id'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'dossier_id' => $dossier->id,
            'request_id' => $dossier->request_id,
            'status' => 'pending',
        ], 201);
    }

    /**
     * Vérifier le consentement et signer le dossier (SANS OTP — C3).
     * Corps attendu : { dossier_id: number, consentement: boolean, signature_image_base64: string }
     */
    public function signer(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'error' => 'Authentification requise.'], 401);
        }

        $validated = $request->validate([
            'dossier_id' => 'required|integer|exists:contract_signing_requests,id',
            'consentement' => 'required|boolean',
            'signature_image_base64' => 'required|string',
        ]);

        if (!$validated['consentement']) {
            return response()->json([
                'success' => false,
                'error' => 'Le consentement est requis pour signer.',
            ], 400);
        }

        $dossier = ContractSigningRequest::find($validated['dossier_id']);
        if (!$dossier) {
            return response()->json(['success' => false, 'error' => 'Dossier introuvable.'], 404);
        }

        if ($dossier->signer_email !== $user->email) {
            return response()->json([
                'success' => false,
                'error' => 'Vous n\'êtes pas le signataire de ce dossier.',
            ], 403);
        }

        if ($dossier->status === 'scelle' || $dossier->status === 'signe') {
            return response()->json([
                'success' => false,
                'error' => 'Ce dossier est déjà scellé.',
            ], 400);
        }

        // Génération de l'empreinte SHA-256
        $sha256 = hash('sha256', $dossier->request_id . $user->id . now()->toIso8601String());

        // M7 : génération du VRAI contrat scellé (PDF avec la signature du
        // client embarquée) — l'ancien code ne stockait aucune pièce.
        $signedPdf = $this->renderSignedContractPdf($dossier, $user, (string) $validated['signature_image_base64']);
        $signedPath = 'signature/dossier_' . $dossier->id . '_scelle.pdf';
        Storage::disk('local')->put($signedPath, $signedPdf);

        // Mise à jour du dossier
        $dossier->update([
            'status' => 'scelle',
            'signed_pdf_url' => $signedPath,
            'source_document_hash' => $sha256,
            'api_response' => json_encode(array_merge(
                json_decode($dossier->api_response ?? '[]', true) ?? [],
                ['signed_at' => now()->toIso8601String(), 'signed_by' => $user->id]
            )),
        ]);

        Log::info('Dossier signé et scellé', [
            'dossier_id' => $dossier->id,
            'client_id' => $user->id,
            'sha256' => $sha256,
        ]);

        return response()->json([
            'success' => true,
            'dossier_id' => $dossier->id,
            'statut' => $dossier->status,
            'sha256_signe' => $sha256,
            'certificat_empreinte' => hash('sha256', $sha256 . 'certificat'),
            'scelle_le' => now()->toIso8601String(),
        ]);
    }

    /**
     * État d'un dossier de signature.
     * GET /api/v1/signature/dossier/{id}
     */
    public function getDossierState(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'error' => 'Authentification requise.'], 401);
        }

        $dossier = ContractSigningRequest::find($id);
        if (!$dossier) {
            return response()->json(['success' => false, 'error' => 'Dossier introuvable.'], 404);
        }

        if ($dossier->signer_email !== $user->email) {
            return response()->json([
                'success' => false,
                'error' => 'Accès non autorisé à ce dossier.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'dossier' => [
                'id' => $dossier->id,
                'request_id' => $dossier->request_id,
                'statut' => $dossier->status,
                'contrat_id' => $dossier->source_contract_id,
                'sha256_signe' => $dossier->source_document_hash,
                'certificat_empreinte' => null,
                'scelle_le' => $dossier->updated_at,
                'ip' => $dossier->ip_address,
                'user_agent' => $dossier->user_agent,
            ],
        ]);
    }

    /**
     * Télécharger le contrat scellé (PDF réel avec signature — M7).
     * GET /api/v1/signature/dossier/{id}/contrat.pdf
     */
    public function downloadSignedContract(Request $request, int $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'error' => 'Authentification requise.'], 401);
        }

        $dossier = ContractSigningRequest::find($id);
        if (!$dossier) {
            return response()->json(['success' => false, 'error' => 'Dossier introuvable.'], 404);
        }

        if ($dossier->signer_email !== $user->email) {
            return response()->json([
                'success' => false,
                'error' => 'Accès non autorisé à ce document.',
            ], 403);
        }

        if ($dossier->status !== 'scelle' && $dossier->status !== 'signe') {
            return response()->json([
                'success' => false,
                'error' => 'Le contrat n\'est pas encore scellé.',
            ], 400);
        }

        $stored = (string) ($dossier->signed_pdf_url ?? '');
        if ($stored === '' || !Storage::disk('local')->exists($stored)) {
            // Dossiers scellés avant le correctif M7 (aucun PDF n'était
            // stocké) : regénérer une pièce honnête à partir des
            // métadonnées, sans la signature image (non conservée alors).
            $pdfContent = $this->renderSignedContractPdf($dossier, $user, null);
        } else {
            $pdfContent = Storage::disk('local')->get($stored);
        }

        return response()->make($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="contrat_signe_' . $id . '.pdf"',
            'X-Document-Hash' => $dossier->source_document_hash ?? '',
        ]);
    }

    /**
     * Télécharger le dossier de preuve (PDF réel — M7).
     * GET /api/v1/signature/dossier/{id}/preuve.pdf
     */
    public function downloadProof(Request $request, int $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'error' => 'Authentification requise.'], 401);
        }

        $dossier = ContractSigningRequest::find($id);
        if (!$dossier) {
            return response()->json(['success' => false, 'error' => 'Dossier introuvable.'], 404);
        }

        if ($dossier->signer_email !== $user->email) {
            return response()->json([
                'success' => false,
                'error' => 'Accès non autorisé à ce document.',
            ], 403);
        }

        if ($dossier->status !== 'scelle' && $dossier->status !== 'signe') {
            return response()->json([
                'success' => false,
                'error' => 'Le dossier de preuve n\'est pas encore disponible.',
            ], 400);
        }

        $proofContent = $this->renderProofPdf($dossier);

        return response()->make($proofContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="preuve_signature_' . $id . '.pdf"',
        ]);
    }

    // ------------------------------------------------------------------
    // Génération des pièces PDF (Dompdf, parité PdfService)
    // ------------------------------------------------------------------

    /** Contrat scellé : identité du dossier + signature embarquée. */
    private function renderSignedContractPdf(ContractSigningRequest $dossier, $user, ?string $signatureBase64): string
    {
        $signatureImg = '';
        if ($signatureBase64 !== null && $signatureBase64 !== '') {
            $signatureImg = '<div style="margin-top:24px"><strong>Signature du signataire :</strong></div>'
                . '<img src="' . e($signatureBase64) . '" style="height:70px" />';
        }

        $html = '<h1 style="font-family:Helvetica">Contrat scellé — FEDPAWA</h1>'
            . '<p><strong>Référence du dossier :</strong> ' . e($dossier->request_id) . '</p>'
            . '<p><strong>Signataire :</strong> ' . e($dossier->signer_name) . ' (' . e($dossier->signer_email) . ')</p>'
            . '<p><strong>Contrat lié :</strong> ' . ($dossier->source_contract_id !== null ? 'n°' . $dossier->source_contract_id : '—') . '</p>'
            . '<p><strong>Statut :</strong> scellé électroniquement</p>'
            . $signatureImg
            . '<p style="margin-top:24px"><strong>Empreinte SHA-256 :</strong> ' . e((string) ($dossier->source_document_hash ?? '')) . '</p>';

        return $this->renderPdf($html);
    }

    /** Fiche de preuve : métadonnées complètes de la signature. */
    private function renderProofPdf(ContractSigningRequest $dossier): string
    {
        $html = '<h1 style="font-family:Helvetica">Dossier de preuve de signature — FEDPAWA</h1>'
            . '<p><strong>Référence du dossier :</strong> ' . e($dossier->request_id) . '</p>'
            . '<p><strong>Signataire :</strong> ' . e($dossier->signer_name) . ' (' . e($dossier->signer_email) . ')</p>'
            . '<p><strong>Statut :</strong> ' . e($dossier->status) . '</p>'
            . '<p><strong>Empreinte SHA-256 :</strong> ' . e((string) ($dossier->source_document_hash ?? '—')) . '</p>'
            . '<p><strong>Adresse IP d\'émission :</strong> ' . e((string) ($dossier->ip_address ?? '—')) . '</p>'
            . '<p><strong>Navigateur (user-agent) :</strong> ' . e((string) ($dossier->user_agent ?? '—')) . '</p>'
            . '<p><strong>Scellé le :</strong> ' . e((string) $dossier->updated_at) . '</p>';

        return $this->renderPdf($html);
    }

    private function renderPdf(string $html): string
    {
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
}
