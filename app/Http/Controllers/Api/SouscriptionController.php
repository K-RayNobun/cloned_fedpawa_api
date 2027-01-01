<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaiementVerifierRequest;
use App\Http\Requests\SignatureFinalizeRequest;
use App\Http\Requests\SouscriptionStoreRequest;
use App\Models\Client;
use App\Services\AuditLogger;
use App\Services\CampayService;
use App\Services\FactureService;
use App\Services\FedpawaConfig;
use App\Services\NotificationService;
use App\Services\PushService;
use App\Services\OtpService;
use App\Services\PdfService;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Parité de src/Controller/SubscriptionController.php :
 * process() / finalize() / verifyPayment() + L018 preview + L022 download.
 * Garde : client connecté requis (requireClient source) → sanctum + policy
 * de rôle (le client connecté prime : email/nom de session).
 */
class SouscriptionController extends Controller
{
    /** Catalogue de packs côté serveur — SOURCE UNIQUE : config/tarifs.php (miroir front lib/tarifs.ts). */
    private function grillePacks(): array
    {
        return config('tarifs.packs');
    }

    /** Multiplicateurs de périodicité. */
    private function periodesMois(): array
    {
        return config('tarifs.periodes_mois', ['mensuel' => 1, 'semestriel' => 6, 'annuel' => 12]);
    }

    /**
     * Recalcule le prix officiel côté serveur depuis le pack et la périodicité.
     *
     * @param  string  $pack  Code du pack (ex: 'national-essential')
     * @param  string|null  $periodicite  'mensuel', 'semestriel' ou 'annuel'
     * @return float Prix mensuel total en FCFA
     */
    private function prixServeur(string $pack, ?string $periodicite = null): float
    {
        $prixMensuel = $this->grillePacks()[$pack] ?? 0.0;
        $mois = $this->periodesMois()[$periodicite ?? 'mensuel'] ?? 1;

        return (float) $prixMensuel * (float) $mois;
    }
    public function __construct(
        private SubscriptionService $subService,
        private PdfService $pdfService,
        private CampayService $campay,
        private NotificationService $notifier,
        private PushService $push,
    ) {}

    /**
     * Mode démo explicite : l'OTP n'est exposé dans la réponse JSON QUE si
     * APP_DEBUG est actif ET FEDPAWA_DEMO_MODE=true (tests e2e). Le mode
     * reste opt-in via la config : config('fedpawa.FEDPAWA_DEMO_MODE') ou
     * env FEDPAWA_DEMO_MODE prévalent sur l'env brut.
     */
    private static function demoMode(): bool
    {
        return (bool) config('app.debug')
            && FedpawaConfig::bool('FEDPAWA_DEMO_MODE', false);
    }

    /** POST /api/v1/souscription — initialise souscription + paiement Campay. */
    public function process(SouscriptionStoreRequest $request): JsonResponse
    {
        $user = $request->user();
        $input = $request->all();

        try {
            // Lane #4 : le client connecté prime — on rattache la souscription à son compte
            $sessionClient = DB::table('clients')->where('email', $user->email)->first();
            if ($sessionClient) {
                $input['email'] = $sessionClient->email;
                $input['nom'] = $input['nom'] ?? $input['nomComplet'] ?? $sessionClient->nom;
            } else {
                // Premier achat : le compte API est le client (parité session client_id)
                $input['email'] = $user->email;
                $input['nom'] = $input['nom'] ?? $input['nomComplet'] ?? $user->name;
            }

            // 1. Recalcule du prix côté serveur depuis le pack et la périodicité (source de vérité).
            // Le prix envoyé par le client est ignoré : seul le catalogue serveur fait foi.
            // Grille officielle : libellés des 8 types de titres OAPI (+ alias legacy).
            $typeActifToPack = [
                'Marque' => 'oapi-marque',
                'Logo' => 'oapi-marque',
                'Nom commercial' => 'oapi-nom-commercial',
                'Droit d\'auteur (logiciel & application)' => 'oapi-droits-auteur',
                'Logiciel' => 'oapi-droits-auteur',
                'Dessin et modèle esthétique' => 'oapi-dessins-modeles',
                'Dessin et Modèle' => 'oapi-dessins-modeles',
                'Modèle d\'utilité' => 'oapi-modele-utilite',
                'Indication géographique' => 'oapi-indications-geographiques',
                'Obtention végétale' => 'oapi-obtentions-vegetales',
                'Invention (brevet)' => 'oapi-brevets',
                'Brevet' => 'oapi-brevets',
            ];
            // Correction prod 2026-12-31 (#1) : « ?? » ne traite pas la chaîne
            // vide « "" » (non-null) — le front envoyait pack="" → garde D6
            // « Pack inconnu » → 500. « !empty() » couvre "", " ", null, false.
            $input['pack'] = (string) (! empty($input['pack']) ? $input['pack'] : ($typeActifToPack[$input['typeActif'] ?? ''] ?? 'oapi-standard'));
            // Audit 2026-12-24 : normalisation AVANT calcul — le front peut
            // envoyer « Mensuel »/« Annuel » (casse d'affichage) : sans
            // strtolower, periodesMois()['Annuel'] ?? 1 => toujours x1.
            $input['periodicite'] = strtolower(trim((string) ($input['periodicite'] ?? 'mensuel')));

            // Garde D6 (jamais de prix 0 silencieux) : un pack inconnu du catalogue
            // serveur est un 422 de validation explicite — sinon prixServeur() => 0.0
            // remontait en exception fatale « Prix invalide » (500 opaque, SouscriptionService:34).
            if (! array_key_exists($input['pack'], $this->grillePacks())) {
                return response()->json([
                    'message' => 'Pack de souscription inconnu.',
                    'errors' => ['pack' => ["Le pack « {$input['pack']} » n'existe pas dans le catalogue."]],
                ], 422);
            }

            $input['prix'] = $this->prixServeur($input['pack'], $input['periodicite']);
            // Mandat 2027-01 (GRILLE FEDPAWA) : les frais administratifs
            // officiels sont encaissés AVEC les honoraires (tout passe par
            // CamPay, aucun règlement à faire ailleurs). Miroir serveur de
            // la grille — le détail stocké sert à la facture de vérification.
            $evalAdmin = \App\Services\FraisAdminService::evaluerParPack((string) $input['pack'], $input);
            $adminSomme = 0;
            foreach ($evalAdmin['lignes_admin'] as $ligneAdmin) {
                if ($ligneAdmin['montant'] !== null) {
                    $adminSomme += (int) $ligneAdmin['montant'];
                }
            }
            $input['prix'] += $adminSomme;
            if (! empty($evalAdmin['lignes_admin'])) {
                $input['frais_admin'] = [
                    'lignes' => array_map(static fn (array $l): array => [
                        'label' => $l['label'],
                        'detail' => $l['detail'] ?? null,
                        'montantFCFA' => $l['montant'] !== null ? (int) $l['montant'] : null,
                    ], $evalAdmin['lignes_admin']),
                    'honoraireLibelle' => $evalAdmin['honoraire_libelle'],
                    'honoraireFCFA' => $input['prix'] - $adminSomme,
                    'totalFCFA' => $input['prix'],
                ];
            }

            // 2. Initialiser la souscription
            $sub = $this->subService->store($input);

            // 2. Initier le paiement Campay (ou mode démo si CAMPAY_ENABLED=0)
            $campayEnabled = FedpawaConfig::bool('CAMPAY_ENABLED', true);
            // Devis (service Recouvrement, prix=0) : aucune initiation Campay —
            // la souscription est enregistrée et finalisée par signature OTP,
            // le montant réel sera facturé plus tard (facture émise par l'admin).
            $devis = ((float) ($input['prix'] ?? 0)) <= 0.0;
            $transactionId = null;
            $paiementDiffere = false;
            // BUG-005 : la souscription est DÉJÀ créée à ce stade (store ci-dessus).
            // Un 503/502 après création faisait perdre le dossier côté UI et
            // créait des doublons d'abonnements à chaque retry. Dégradation
            // gracieuse : le dossier est conservé, le paiement est différé
            // (il sera initié depuis le flux unifié signature-paiement, où le
            // client saisit son numéro — y compris un numéro de test simulé
            // +237672039863 / +237659542937 intercepté par CampayService).
            $telephoneTest = CampayService::isSimulatedPhone((string) ($input['telephone'] ?? ''));
            $campayOperationnel = $campayEnabled && $this->campay->isConfigured();
            if ($campayEnabled && ! $campayOperationnel && ! $telephoneTest) {
                $paiementDiffere = true;
                Log::warning('Souscription sans Campay opérationnel : paiement différé (dossier conservé)', [
                    'subscription_id' => $sub['subscription_id'],
                ]);
            }
            if ($campayEnabled && ! $devis && ! $paiementDiffere) {
                try {
                    $payment = $this->campay->collect((float) $input['prix'], (string) ($input['telephone'] ?? ''), 'SUB_'.$sub['subscription_id']);
                    $transactionId = $payment['reference'] ?? $payment['transaction_id'] ?? null;
                } catch (\Exception $e) {
                    report($e);
                    // Dégradation gracieuse (BUG-005) : dossier conservé,
                    // paiement différé au lieu d'un 502 qui perd le dossier.
                    $paiementDiffere = true;
                    $transactionId = null;
                }
            } elseif (! $campayEnabled) {
                // Mode démo : référence simulée, le « Vérifier Mon Paiement » la confirmera
                $transactionId = 'DEMO-SUB-'.$sub['subscription_id'];
            }
            // (devis : ni Campay ni démo — transactionId reste null, signature OTP seule)

            // 3. Enregistrer le paiement en attente (rapprochement webhook ou vérification)
            DB::table('paiements')->insert([
                'client_id' => $sub['client_id'],
                'montant' => (float) $input['prix'],
                'mode_paiement' => 'campay',
                'transaction_id' => (string) ($transactionId ?? ''),
                'numero_dossier' => $sub['numero_dossier'] ?? null,
                'date' => now()->format('Y-m-d H:i:s'),
                'statut' => 'en_attente',
                'simule' => ($transactionId !== null && str_starts_with((string) $transactionId, 'SIM-')) ? 1 : 0,
            ]);

            // 4. Signature — mandat 2026-12-21 : PLUS d'OTP de signature.
            // La signature n'exige aucun code envoyé par e-mail (aucun
            // e-mail « code de signature » n'est plus envoyé à la création
            // de la souscription) ; l'ancien bloc de génération/envoi OTP
            // a été supprimé avec le flux OTP de finalize().

            AuditLogger::log('SUBSCRIPTION_INIT', $sub['client_id'], 'client', 'Sub ID: '.$sub['subscription_id']);

            $payload = [
                'status' => 'payment_pending',
                'transaction_id' => $transactionId,
                'subscription_id' => $sub['subscription_id'],
                'client_id' => $sub['client_id'],
                'numero_dossier' => $sub['numero_dossier'] ?? null,
            ];
            return response()->json($payload);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur serveur: ' . $e->getMessage()], 500);
        }
    }

    /** POST /api/v1/signature — finalise la souscription (OTP + contrat domiciliation). */
    public function finalize(SignatureFinalizeRequest $request): JsonResponse
    {
        $user = $request->user();
        try {
            $input = $request->all();
            $clientId = (int) $input['client_id'];

            // Vérifier que l'abonnement appartient bien à ce client
            $sub = DB::table('abonnements')
                ->join('clients', 'clients.id', '=', 'abonnements.client_id')
                ->where('abonnements.id', (int) $input['sub_id'])
                ->where('abonnements.client_id', $clientId)
                ->select('abonnements.*', 'clients.nom', 'clients.email', 'clients.entreprise')
                ->first();
            if (! $sub) {
                return response()->json(['error' => 'Souscription introuvable'], 404);
            }
            // Parité espace client : le token API doit correspondre au client facturé
            if ($user->email !== $sub->email) {
                return response()->json(['error' => 'Souscription introuvable'], 404);
            }

            // Lane contrat : signature possible uniquement si le paiement est reçu
            $pay = DB::table('paiements')->where('client_id', $clientId)->orderByDesc('id')->first();
            $campayEnabled = FedpawaConfig::bool('CAMPAY_ENABLED', true);
            if ($campayEnabled && (! $pay || $pay->statut !== 'recu')) {
                return response()->json([
                    'error' => 'Paiement non confirmé. Utilisez « Vérifier Mon Paiement » avant de signer.',
                ], 402);
            }
            // Mandat 2026-12-21 : l'OTP de signature est ignoré (plus d'OTP
            // pour signer — aucun e-mail « code de signature »). Le champ
            // reste accepté pour compatibilité des anciens clients.
            OtpService::clear($clientId);

            // Lane#1 : le contrat PDF + signature ne concernent QUE la domiciliation.
            $isDomiciliation = str_starts_with((string) $sub->pack, 'national-')
                || str_starts_with((string) $sub->pack, 'international-');

            if ($isDomiciliation) {
                // Finaliser : générer le PDF, marquer actif, notifier
                $pdf = $this->pdfService->generateContract([
                    'client_name' => $sub->nom,
                    'company_name' => $sub->entreprise ?? ($sub->denomination ?? 'Entreprise'),
                    'price' => $sub->prix,
                    'details' => $sub->details ?? null,
                ]);
                Storage::disk('local')->put('documents/contrat_'.$sub->id.'.pdf', $pdf);

                DB::table('abonnements')->where('id', $sub->id)->update(['statut' => 'actif']);
                $contratId = (int) DB::table('contrats')->insertGetId([
                    'client_id' => $clientId,
                    'type' => 'domiciliation',
                    'fichier' => 'documents/contrat_'.$sub->id.'.pdf',
                    'date_signature' => now()->format('Y-m-d H:i:s'),
                ]);

                $this->notifier->sendWelcomeEmail($sub->email, $sub->nom);

                // Notification catalogue : contrat_signe (best-effort, jamais fatal)
                $this->push->notifyEvent(
                    $clientId,
                    'contrat_signe',
                    'Votre contrat est prêt',
                    'Votre contrat de domiciliation a été signé et est disponible dans votre espace client.',
                    '/espace-client?tab=documents'
                );

                // E-mail événementiel : contrat signé (gabarit 06)
                $client = Client::find($clientId);
                if ($client) {
                    $this->notifier->sendEventEmail(
                        $client,
                        'contrat_signe',
                        'Votre contrat est signé — dossier #'.$contratId.' — FEDPAWA',
                        'emails.06-contrat-signe',
                        [
                            'client_nom' => $sub->nom,
                            'dossier_id' => $contratId,
                            'date_signature' => now()->format('d/m/Y H:i'),
                            'lien_contrat' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=documents',
                        ]
                    );
                }

                OtpService::clear($clientId);
                AuditLogger::log('SUBSCRIPTION_FINALIZED', $clientId, 'client', 'Sub ID: '.$sub->id.' (contrat domiciliation)');

                return response()->json([
                    'message' => 'Souscription finalisée',
                    'contrat_url' => '/api/v1/document?type=contrat&id='.$contratId,
                ]);
            }

            // Autres services : finalisation avec contrat généré pour tous les services
            DB::table('abonnements')->where('id', $sub->id)->update(['statut' => 'actif']);
            $this->notifier->sendWelcomeEmail($sub->email, $sub->nom);

            // Générer un contrat PDF pour tous les services (pas seulement domiciliation)
            $pdf = $this->pdfService->generateContract([
                'client_name' => $sub->nom,
                'company_name' => $sub->entreprise ?? ($sub->denomination ?? 'Entreprise'),
                'price' => $sub->prix,
                'details' => $sub->details ?? null,
                'service' => $sub->pack,
                'numero_dossier' => $sub->numero_dossier,
            ]);
            Storage::disk('local')->put('documents/contrat_'.$sub->id.'.pdf', $pdf);

            $contratId = (int) DB::table('contrats')->insertGetId([
                'client_id' => $clientId,
                'type' => 'contrat_'.$sub->pack,
                'fichier' => 'documents/contrat_'.$sub->id.'.pdf',
                'date_signature' => now()->format('Y-m-d H:i:s'),
            ]);

            $this->notifier->sendWelcomeEmail($sub->email, $sub->nom);

            // Notification catalogue : contrat_signé
            $this->push->notifyEvent(
                $clientId,
                'contrat_signe',
                'Votre contrat est prêt',
                'Votre contrat a été signé et est disponible dans votre espace client.',
                '/espace-client?tab=contrats'
            );

            // E-mail événementiel : contrat signé
            $client = Client::find($clientId);
            if ($client) {
                $this->notifier->sendEventEmail(
                    $client,
                    'contrat_signe',
                    'Votre contrat est signé — dossier #'.$contratId.' — FEDPAWA',
                    'emails.06-contrat-signe',
                    [
                        'client_nom' => $sub->nom,
                        'dossier_id' => $contratId,
                        'date_signature' => now()->format('d/m/Y H:i'),
                        'lien_contrat' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=contrats',
                    ]
                );
            }

            OtpService::clear($clientId);
            AuditLogger::log('SUBSCRIPTION_FINALIZED', $clientId, 'client', 'Sub ID: '.$sub->id.' (contrat généré)');

            return response()->json([
                'message' => 'Contrat signé et généré avec succès.',
                'contrat_url' => '/api/v1/document?type=contrat&id='.$contratId,
                'numero_dossier' => $sub->numero_dossier,
            ]);
        } catch (\Exception $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne lors de la finalisation'], 500);
        }
    }

    /** POST /api/v1/paiement/verifier — statut Campay, W-10 facture + activation. */
    public function verifyPayment(PaiementVerifierRequest $request): JsonResponse
    {
        $user = $request->user();
        try {
            $subId = (int) $request->input('sub_id');
            // clientId = clients row du user API (parité $_SESSION['client_id'])
            $client = DB::table('clients')->where('email', $user->email)->first();
            if (! $client) {
                return response()->json(['error' => 'Souscription introuvable'], 404);
            }
            $clientId = (int) $client->id;

            $sub = DB::table('abonnements')->where('id', $subId)->where('client_id', $clientId)->first();
            if (! $sub) {
                return response()->json(['error' => 'Souscription introuvable'], 404);
            }

            $pay = DB::table('paiements')->where('client_id', $clientId)->orderByDesc('id')->first();

            $campayEnabled = FedpawaConfig::bool('CAMPAY_ENABLED', true);
            $statut = 'en_attente';
            $transactionId = (string) ($pay->transaction_id ?? '');

            // Transaction SIM- (numéro de test) : validée sans appel Campay,
            // même sans credentials configurés (recette, BUG-003).
            $transactionSim = str_starts_with($transactionId, 'SIM-');
            if ($campayEnabled && ! $this->campay->isConfigured() && ! $transactionSim) {
                // Audit : CAMPAY_ENABLED actif mais aucun credential Campay
                // (token ni user/password) => dégradation explicite, pas un 500.
                return response()->json([
                    'error' => "Le service de paiement Campay n'est pas configuré. Contactez le support (CAMPAY_TOKEN ou CAMPAY_USER/CAMPAY_PASSWORD manquants).",
                ], 503);
            }

            if ($campayEnabled && $transactionId !== '') {
                // Numéro simulé : validation automatique sans appel Campay
                if ($transactionSim) {
                    $statut = 'recu';
                    if ($pay) {
                        DB::table('paiements')->where('id', $pay->id)->update([
                            'statut' => $statut,
                            'date_validation' => now()->format('Y-m-d H:i:s'),
                        ]);
                    }
                } else {
                    // Production : statut réel côté Campay
                    $status = $this->campay->checkStatus($transactionId);
                    $statut = (($status['status'] ?? '') === 'SUCCESSFUL') ? 'recu' : 'en_attente';
                    if ($pay) {
                        DB::table('paiements')->where('id', $pay->id)->update(['statut' => $statut]);
                    }
                }
            } elseif (! $campayEnabled) {
                // Mode demo : paiement considéré reçu dès la vérification (parité)
                if ($pay) {
                    $statut = 'recu';
                    DB::table('paiements')->where('id', $pay->id)->update(['statut' => $statut]);
                }
            }

            // W-10 : paiement recu -> facture + activation de l'abonnement en attente
            if ($statut === 'recu') {
                try {
                    // Recalcule du prix officiel côté serveur depuis le pack (source de vérité).
                    // Le prix stocké en base a pu être manipulé côté client à la création.
                    // Audit 2026-12-24 : la facture W-10 honore la PÉRIODE de
                    // l'abonnement (semestriel/annuel payés) — avant : null
                    // => prix mensuel pour un abonnement annuel.
                    $prixOfficiel = $this->prixServeur(
                        (string) $sub->pack,
                        strtolower(trim((string) ($sub->periode ?? 'mensuel')))
                    );
                    // Mandat 2027-01 : la facture honore le GRAND TOTAL
                    // réellement encaissé (honoraires + frais administratifs
                    // officiels) — détail calculé au moment de la souscription.
                    $detailsSub = is_array($sub->details ?? null) ? $sub->details : [];
                    foreach (($detailsSub['frais_admin']['lignes'] ?? []) as $ligneFacture) {
                        $montantLigne = $ligneFacture['montantFCFA'] ?? null;
                        if (is_numeric($montantLigne)) {
                            $prixOfficiel += (float) $montantLigne;
                        }
                    }
                    // Grille officielle : la facture détaille honoraires /
                    // frais administratifs (pack + détails du dossier).
                    FactureService::createForPayment($clientId, $prixOfficiel, $transactionId, [
                        'pack' => (string) $sub->pack,
                        'form' => is_array($sub->details ?? null) ? $sub->details : [],
                    ]);
                } catch (\Exception $fe) {
                    report($fe);
                }

                // Notifications catalogue : paiement_recu + facture_emise + abonnement
                // (une seule fois par transition en_attente -> recu)
                if (! $pay || $pay->statut !== 'recu') {
                    $this->push->notifyEvent(
                        $clientId,
                        'paiement_recu',
                        'Paiement reçu',
                        'Votre paiement a été confirmé. Merci pour votre confiance.',
                        '/espace-client?tab=paiements'
                    );
                    $this->push->notifyEvent(
                        $clientId,
                        'facture_emise',
                        'Votre facture est disponible',
                        'Votre paiement a été confirmé. La facture est disponible dans votre espace client.',
                        '/espace-client?tab=factures'
                    );
                    $this->push->sendToClient(
                        $clientId,
                        'abonnement',
                        'Abonnement activé',
                        "Votre abonnement « {$sub->pack} » est actif.",
                        '/espace-client?tab=abonnements'
                    );

                    // E-mail événementiel : abonnement activé (gabarit 13)
                    $client = Client::find($clientId);
                    if ($client) {
                        $this->notifier->sendEventEmail(
                            $client,
                            'abonnement',
                            'Votre abonnement « '.$sub->pack.' » est actif — FEDPAWA',
                            'emails.13-abonnement-active',
                            [
                                'client_nom' => $client->nom,
                                'pack' => $sub->pack,
                                'prix' => number_format((float) $sub->prix, 0, ',', ' '),
                                'devise' => 'XAF',
                                'date_debut' => now()->format('d/m/Y'),
                                'periode' => 'mois',
                                'lien_action' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=abonnements',
                            ]
                        );
                    }
                }
            }

            return response()->json([
                'status' => ($statut === 'recu') ? 'paid' : 'pending',
                'sub_id' => $subId,
                'client_id' => $clientId,
                'prix' => (float) $sub->prix,
                'transaction_id' => $transactionId,
            ]);
        } catch (\Exception $e) {
            report($e);

            return response()->json(['error' => 'Erreur lors de la vérification du paiement'], 500);
        }
    }

    /** DELETE /api/v1/souscription/abonnements/{id} — résiliation par le
     *  client lui-même (M11, audit 2026-12-27). Le front appelait
     *  DELETE /api/v1/admin/clients/{id}/abonnement : préfixe admin + route
     *  inexistante => 404 systématique, résiliation impossible. */
    public function resilierAbonnement(Request $request, int $id): JsonResponse
    {
        try {
            $user = $request->user();
            if (! $user) {
                return response()->json(['error' => 'Authentification requise'], 401);
            }

            // C4 : résolution du client PAR E-MAIL (jamais users.id).
            $client = Client::where('email', $user->email)->first();
            if (! $client) {
                return response()->json(['error' => 'Client introuvable'], 404);
            }

            // L'abonnement doit appartenir au client connecté.
            $abonnement = DB::table('abonnements')->where('id', $id)->first();
            if (! $abonnement || (int) $abonnement->client_id !== (int) $client->id) {
                return response()->json(['error' => 'Abonnement introuvable'], 404);
            }
            if ($abonnement->statut !== 'actif') {
                return response()->json(['error' => 'Seul un abonnement actif peut être résilié.'], 400);
            }

            DB::table('abonnements')->where('id', $id)->update([
                'statut' => 'resilie',
            ]);

            AuditLogger::log('ABONNEMENT_RESILIE', (int) $client->id, 'client', 'Abonnement #'.$id.' résilié par le client');

            // Notification catalogue (best-effort, jamais fatal).
            try {
                $this->push->notifyEvent(
                    (int) $client->id,
                    'abonnement_resilie',
                    'Abonnement résilié',
                    'Votre abonnement « '.$abonnement->pack.' » a été résilié à votre demande. Il reste actif jusqu\'à la fin de la période payée.',
                    '/espace-client?tab=abonnement'
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('push résiliation non fatal : '.$e->getMessage());
            }

            return response()->json(['message' => 'Abonnement résilié avec succès.']);
        } catch (\Exception $e) {
            report($e);

            return response()->json(['error' => 'Erreur lors de la résiliation'], 500);
        }
    }
}
