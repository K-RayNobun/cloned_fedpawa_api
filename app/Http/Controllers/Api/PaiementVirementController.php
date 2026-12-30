<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContractDraft;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PaiementVirementController extends Controller
{
    /** Résout le client métier de l'utilisateur Sanctum connecté (C4,
     *  audit 2026-12-27 : la jointure fiable users <-> clients est
     *  l'E-MAIL — paiements_virements.client_id doit contenir clients.id,
     *  pas users.id). */
    private function clientForUser(\Illuminate\Contracts\Auth\Authenticatable|null $user): ?object
    {
        if (!$user || empty($user->email)) {
            return null;
        }

        return DB::table('clients')->where('email', $user->email)->first();
    }
    /** POST /api/v1/souscription/{draftId}/paiement-virement/init
     * Initialise un paiement par virement bancaire.
     * Retourne les infos bancaires du compte destinataire.
     */
    public function init(Request $request, int $draftId): JsonResponse
    {
        $user = $request->user();

        // Audit 2026-12-24 (IDOR) : le virement n'est initié que par le
        // propriétaire du dossier (ou un admin). C4 (2026-12-27) : le
        // propriétaire est résolu PAR E-MAIL (client métier), pas par
        // identifiant numérique users.id.
        $draft = ContractDraft::find($draftId);
        if (!$draft) {
            return response()->json(['error' => 'Dossier introuvable.'], 404);
        }
        $client = $this->clientForUser($user);
        $proprietaire = ($client !== null && (int) $draft->client_id === (int) $client->id)
            || (!empty($draft->signer_email) && strcasecmp((string) $draft->signer_email, (string) ($user->email ?? '')) === 0);
        if (! $proprietaire
            && ! DB::table('admins')->where('email', $user->email)->exists()) {
            return response()->json(['error' => 'Non autorisé sur ce dossier.'], 403);
        }

        // Audit 2026-12-24 : le MONTANT fait autorité côté serveur (prix du
        // dossier) — la valeur cliente est ignorée (validation indicative).
        $request->validate([
            'montant' => ['nullable', 'numeric', 'min:0'],
            'devise' => ['nullable', 'string', 'size:3'],
        ]);
        $montant = $draft->prix;
        $devise = 'XAF';

        $infos = DB::table('infos_bancaires')
            ->where('est_active', true)
            ->orderByDesc('id')
            ->first();

        if (!$infos) {
            return response()->json([
                'error' => 'Aucune information bancaire configurée.',
            ], 500);
        }

        // Créer l'enregistrement de paiement virement en attente.
        // C4 : on stocke clients.id (identifiant métier) — la liste admin
        // jointe sur clients.id retrouvait le MAUVAIS client (users.id
        // stocké auparavant).
        $paiementId = DB::table('paiements_virements')->insertGetId([
            'client_id' => (int) ($client?->id ?? $user->id),
            'draft_id' => $draftId,
            'montant' => $montant,
            'devise' => $devise,
            'titulaire_compte' => '',
            'banque_origine' => '',
            'derniers_chiffres_compte' => '',
            'reference_transaction' => '',
            'preuve_path' => '',
            'statut' => 'en_attente',
            'date_soumission' => now(),
        ]);

        return response()->json([
            'status' => 'virement_initialise',
            'paiement_id' => $paiementId,
            'infos_bancaires' => [
                'nom_titulaire' => $infos->nom_titulaire,
                'numero_compte' => $infos->numero_compte,
                'iban' => $infos->iban,
                'bic_swift' => $infos->bic_swift,
                'nom_banque' => $infos->nom_banque,
                'devise' => $infos->devise,
            ],
            'montant' => $montant,
            'message' => 'Veuillez effectuer le virement bancaire puis uploader votre preuve de paiement.',
        ]);
    }

    /** POST /api/v1/souscription/{draftId}/paiement-virement/preuve
     * Upload de la preuve de virement + infos d'authentification.
     */
    public function uploadPreuve(Request $request, int $draftId): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            // Audit 2026-12-24 : whitelist de types (avant : n'importe quel
            // fichier, y compris exécutable) et disque PRIVÉ (avant :
            // 'public' => la preuve contenait RIB/relevés servis sans auth).
            'preuve' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
            'titulaire_compte' => ['required', 'string', 'max:255'],
            'banque_origine' => ['required', 'string', 'max:255'],
            'derniers_chiffres_compte' => ['required', 'string', 'max:50'],
            'reference_transaction' => ['required', 'string', 'max:255'],
        ]);

        // Récupérer le paiement virement en attente pour ce client/draft.
        // C4 : correspondance sur clients.id, avec repli sur l'ancien
        // users.id pour les paiements créés avant le correctif.
        $client = $this->clientForUser($user);
        $paiement = DB::table('paiements_virements')
            ->where('draft_id', $draftId)
            ->where('statut', 'en_attente')
            ->where(function ($q) use ($client, $user) {
                if ($client) {
                    $q->where('client_id', (int) $client->id);
                }
                if (!empty($user->id)) {
                    $q->orWhere('client_id', (int) $user->id);
                }
            })
            ->orderByDesc('id')
            ->first();

        if (!$paiement) {
            return response()->json([
                'error' => 'Aucun paiement virement en attente trouvé.',
            ], 404);
        }

        // Uploader le fichier preuve
        $fichier = $request->file('preuve');
        $nomOriginal = $fichier->getClientOriginalName();
        $nomStockage = 'pv_' . uniqid() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $nomOriginal);
        $chemin = $fichier->storeAs('paiements-virements', $nomStockage, 'local'); // disque privé
        $url = $chemin; // chemin relatif privé — servi via l'endpoint admin authentifié

        // Mettre à jour l'enregistrement
        DB::table('paiements_virements')
            ->where('id', $paiement->id)
            ->update([
                'titulaire_compte' => $request->string('titulaire_compte'),
                'banque_origine' => $request->string('banque_origine'),
                'derniers_chiffres_compte' => $request->string('derniers_chiffres_compte'),
                'reference_transaction' => $request->string('reference_transaction'),
                'preuve_path' => $chemin,
                'date_soumission' => now(),
            ]);

        try {
            AuditLogger::log('PAIEMENT_VIREMENT_PREUVE', $user->id, 'client', 'Preuve virement uploadée pour draft #' . $draftId);
        } catch (\Throwable $e) {
            // L'audit est non bloquant
        }

        return response()->json([
            'status' => 'preuve_upload',
            'paiement_id' => $paiement->id,
            'preuve_path' => $url,
            'message' => 'Votre preuve de virement a été envoyée. Elle sera vérifiée par notre équipe.',
        ], 201);
    }

    /** GET /api/v1/admin/paiements-virements/en-attente
     * Liste les virements en attente pour validation admin.
     */
    public function listeEnAttente(Request $request): JsonResponse
    {
        $user = $request->user();

        // Vérifier que c'est un admin
        $isAdmin = DB::table('admins')->where('email', $user->email)->exists()
            || DB::table('clients')->where('email', $user->email)->where('role', 'admin')->exists();

        if (!$isAdmin) {
            return response()->json(['error' => 'Accès administrateur requis.'], 403);
        }

        // M9 (audit 2026-12-27) : filtre par défaut sur le statut
        // 'en_attente' — la liste renvoyait TOUS les virements, y compris
        // déjà traités ; ?statut=all|valide|rejete permet l'historique.
        // Jointure LEFT JOIN (C4) : les paiements antérieurs au correctif
        // (client_id = users.id) restent visibles avec champs client à null
        // plutôt que de disparaître de la liste admin.
        $statutFiltre = (string) $request->query('statut', 'en_attente');
        $requete = DB::table('paiements_virements as pv')
            ->leftJoin('clients as c', 'c.id', '=', 'pv.client_id')
            ->select(
                'pv.id',
                'pv.client_id',
                'c.nom as client_nom',
                'c.email as client_email',
                'c.entreprise',
                'pv.montant',
                'pv.devise',
                'pv.titulaire_compte',
                'pv.banque_origine',
                'pv.derniers_chiffres_compte',
                'pv.reference_transaction',
                'pv.preuve_path',
                'pv.statut',
                'pv.date_soumission',
                'pv.date_validation',
                'pv.motif_rejet',
                'pv.draft_id',
            );
        if ($statutFiltre !== 'all' && $statutFiltre !== '') {
            $requete->where('pv.statut', $statutFiltre);
        }
        $virements = $requete->orderByDesc('pv.date_soumission')->get();

        return response()->json([
            'virements' => $virements,
        ]);
    }

    /** GET /api/v1/admin/paiements-virements/{id}/detail
     * Détail complet d'un virement avec sa preuve.
     */
    public function detail(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $isAdmin = DB::table('admins')->where('email', $user->email)->exists()
            || DB::table('clients')->where('email', $user->email)->where('role', 'admin')->exists();

        if (!$isAdmin) {
            return response()->json(['error' => 'Accès administrateur requis.'], 403);
        }

        $virement = DB::table('paiements_virements as pv')
            ->leftJoin('clients as c', 'c.id', '=', 'pv.client_id')
            ->select(
                'pv.id',
                'pv.client_id',
                'c.nom as client_nom',
                'c.email as client_email',
                'c.entreprise',
                'pv.montant',
                'pv.devise',
                'pv.titulaire_compte',
                'pv.banque_origine',
                'pv.derniers_chiffres_compte',
                'pv.reference_transaction',
                'pv.preuve_path',
                'pv.statut',
                'pv.date_soumission',
                'pv.date_validation',
                'pv.motif_rejet',
                'pv.valide_par',
            )
            ->where('pv.id', $id)
            ->first();

        if (!$virement) {
            return response()->json(['error' => 'Paiement introuvable.'], 404);
        }

        // Récupérer l'URL complète de la preuve
        $preuveUrl = null;
        if ($virement->preuve_path) {
            $preuveUrl = Storage::url($virement->preuve_path);
        }

        return response()->json([
            'virement' => [
                'id' => $virement->id,
                'client_id' => $virement->client_id,
                'client_nom' => $virement->client_nom,
                'client_email' => $virement->client_email,
                'client_entreprise' => $virement->entreprise,
                'montant' => $virement->montant,
                'devise' => $virement->devise,
                'titulaire_compte' => $virement->titulaire_compte,
                'banque_origine' => $virement->banque_origine,
                'derniers_chiffres_compte' => $virement->derniers_chiffres_compte,
                'reference_transaction' => $virement->reference_transaction,
                'preuve_path' => $virement->preuve_path,
                'preuve_url' => $preuveUrl,
                'statut' => $virement->statut,
                'date_soumission' => $virement->date_soumission,
                'date_validation' => $virement->date_validation,
                'motif_rejet' => $virement->motif_rejet,
                'valide_par' => $virement->valide_par,
                'draft_id' => $virement->draft_id,
            ],
        ]);
    }

    /** POST /api/v1/admin/paiements-virements/{id}/valider
     * Valide un virement bancaire (admin).
     */
    public function valider(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $isAdmin = DB::table('admins')->where('email', $user->email)->exists()
            || DB::table('clients')->where('email', $user->email)->where('role', 'admin')->exists();

        if (!$isAdmin) {
            return response()->json(['error' => 'Accès administrateur requis.'], 403);
        }

        $paiement = DB::table('paiements_virements')->where('id', $id)->first();
        if (!$paiement) {
            return response()->json(['error' => 'Paiement introuvable.'], 404);
        }

        if ($paiement->statut !== 'en_attente') {
            return response()->json(['error' => 'Ce paiement a déjà été traité.'], 400);
        }

        DB::table('paiements_virements')
            ->where('id', $id)
            ->update([
                'statut' => 'valide',
                'date_validation' => now(),
                'valide_par' => $user->id,
            ]);

        // Fix BUG-006 : la validation admin d'un virement doit faire avancer
        // le dossier — sans cela le draft restait « awaiting_payment », le
        // polling front ne voyait jamais paid_awaiting_signature et le client
        // était bloqué à l'étape paiement (parcours virement mort).
        // BUG phase 2 (2026-12-30) : pour les services SANS contrat, le dossier
        // peut être « draft » (anciens dossiers créés avant la correction) et
        // il n'y a pas de signature — la validation admin termine le dossier
        // et déclenche la réception du service.
        $draftIdDuPaiement = (int) ($paiement->draft_id ?? 0);
        if ($draftIdDuPaiement > 0) {
            $draftLie = ContractDraft::find($draftIdDuPaiement);
            $sansContrat = $draftLie && \App\Services\SouscriptionReceptionService::packSansContrat($draftLie->pack);
            $avancable = $draftLie && (
                $draftLie->statut === 'awaiting_payment'
                || ($draftLie->statut === 'draft' && $sansContrat)
            );
            if ($avancable) {
                if ($sansContrat) {
                    // Pas de signature pour ces services : réception immédiate
                    // (c'est finaliserReceptionSansContrat qui passe le dossier
                    // en completed + abonnement actif + facture + e-mail).
                    $draftLie->update([
                        'paiement_transaction_id' => $draftLie->paiement_transaction_id ?: ('VIR-'.$paiement->id),
                    ]);
                    try {
                        app(\App\Services\SouscriptionReceptionService::class)
                            ->finaliserReceptionSansContrat($draftLie->refresh(), 'virement');
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Réception (sans contrat) virement non fatale : '.$e->getMessage());
                    }
                } else {
                    $draftLie->update([
                        'statut' => 'paid_awaiting_signature',
                        'paiement_transaction_id' => $draftLie->paiement_transaction_id ?: ('VIR-'.$paiement->id),
                    ]);
                }

                try {
                    AuditLogger::log(
                        'CONTRACT_PAIEMENT_CONFIRME',
                        (int) $draftLie->client_id,
                        'client',
                        json_encode([
                            'flow_token' => $draftLie->flow_token,
                            'transaction_id' => $draftLie->paiement_transaction_id,
                            'montant' => $draftLie->prix,
                            'statut_final' => $sansContrat ? 'completed' : 'paid_awaiting_signature',
                            'mode' => 'virement',
                            'virement_id' => $id,
                            'timestamp_utc' => now()->toIso8601String(),
                        ])
                    );
                } catch (\Throwable $e) {
                    // Audit non bloquant
                }
            }
        }

        try {
            AuditLogger::log('PAIEMENT_VIREMENT_VALIDE', $user->id, 'admin', 'Virement #' . $id . ' validé');
        } catch (\Throwable $e) {
            // L'audit est non bloquant
        }

        return response()->json([
            'status' => 'valide',
            'message' => 'Virement validé avec succès.',
        ]);
    }

    /** POST /api/v1/admin/paiements-virements/{id}/rejeter
     * Rejette un virement bancaire (admin).
     */
    public function rejeter(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $isAdmin = DB::table('admins')->where('email', $user->email)->exists()
            || DB::table('clients')->where('email', $user->email)->where('role', 'admin')->exists();

        if (!$isAdmin) {
            return response()->json(['error' => 'Accès administrateur requis.'], 403);
        }

        $request->validate([
            'motif_rejet' => ['required', 'string', 'max:500'],
        ]);

        $paiement = DB::table('paiements_virements')->where('id', $id)->first();
        if (!$paiement) {
            return response()->json(['error' => 'Paiement introuvable.'], 404);
        }

        if ($paiement->statut !== 'en_attente') {
            return response()->json(['error' => 'Ce paiement a déjà été traité.'], 400);
        }

        DB::table('paiements_virements')
            ->where('id', $id)
            ->update([
                'statut' => 'rejete',
                'date_validation' => now(),
                'valide_par' => $user->id,
                'motif_rejet' => $request->string('motif_rejet'),
            ]);

        try {
            AuditLogger::log('PAIEMENT_VIREMENT_REJETE', $user->id, 'admin', 'Virement #' . $id . ' rejeté');
        } catch (\Throwable $e) {
            // L'audit est non bloquant
        }

        return response()->json([
            'status' => 'rejete',
            'message' => 'Virement rejeté.',
        ]);
    }

    /** GET /api/v1/souscription/{draftId}/paiement-virement/status
     * Récupère le statut d'un virement bancaire pour un draft donné (client).
     */
    public function status(Request $request, int $draftId): JsonResponse
    {
        $user = $request->user();

        // C4 : recherche sur clients.id avec repli sur l'ancien users.id.
        $client = $this->clientForUser($user);
        $paiement = DB::table('paiements_virements')
            ->where('draft_id', $draftId)
            ->where(function ($q) use ($client, $user) {
                if ($client) {
                    $q->where('client_id', (int) $client->id);
                }
                if (!empty($user->id)) {
                    $q->orWhere('client_id', (int) $user->id);
                }
            })
            ->orderByDesc('id')
            ->first();

        if (!$paiement) {
            // 200 (et non 404) : l'absence de virement est un état NORMAL du
            // dossier (le client n'a simplement pas encore choisi ce mode).
            // L'ancien 404 polluait la console du navigateur à chaque visite
            // de l'étape paiement (« Failed to load resource: 404 ») alors
            // que le front gère ce cas par design.
            return response()->json([
                'status' => 'aucun',
                'statut' => 'aucun',
                'message' => 'Aucun virement initié pour ce dossier.',
            ]);
        }

        return response()->json([
            'status' => $paiement->statut,
            'statut' => $paiement->statut,
            'motif_rejet' => $paiement->motif_rejet ?? null,
            'date_validation' => $paiement->date_validation ?? null,
            'montant' => $paiement->montant ?? null,
            'devise' => $paiement->devise ?? null,
            'reference_transaction' => $paiement->reference_transaction ?? null,
            'preuve_path' => $paiement->preuve_path ?? null,
        ]);
    }

    /** GET /api/v1/admin/paiements-virements/{id}/preuve
     * Audit 2026-12-24 : sert la preuve depuis le disque PRIVÉ, réservé aux
     * administrateurs (avant : disque public => RIB/relevés accessibles par
     * URL devinable).
     */
    public function servePreuve(Request $request, int $id)
    {
        $user = $request->user();
        $isAdmin = DB::table('admins')->where('email', $user->email)->exists()
            || DB::table('clients')->where('email', $user->email)->where('role', 'admin')->exists();
        if (!$isAdmin) {
            return response()->json(['error' => 'Accès administrateur requis.'], 403);
        }

        $paiement = DB::table('paiements_virements')->where('id', $id)->first();
        if (!$paiement || !$paiement->preuve_path) {
            return response()->json(['error' => 'Preuve introuvable.'], 404);
        }

        $path = 'paiements-virements/' . basename($paiement->preuve_path);
        if (!Storage::disk('local')->exists($path)) {
            return response()->json(['error' => 'Fichier introuvable.'], 404);
        }

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => Storage::disk('local')->mimeType($path),
            'Content-Disposition' => 'inline; filename="' . basename($path) . '"',
        ]);
    }
}
