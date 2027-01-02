<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CourierController;
use App\Http\Controllers\Api\CourrierController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FaqController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\KycController;
use App\Http\Controllers\Api\MailController;
use App\Http\Controllers\Api\PushController;
use App\Http\Controllers\Api\StorageController;
use App\Http\Controllers\Api\SouscriptionController;
use App\Http\Controllers\Api\SouscriptionNouveauFluxController;
use App\Http\Controllers\Api\TemoignageController;
use App\Http\Controllers\Api\PaymentLinkController;
use App\Http\Controllers\Api\SubscriptionFileController;
use App\Http\Controllers\Api\SignatureController;
use App\Http\Controllers\Api\ContractSigningController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Api\AdminMailController;
use App\Http\Controllers\Api\PaiementVirementController;
use App\Http\Controllers\Api\PaiementTranzakController;
use App\Http\Controllers\Api\UserCategoryController;
use App\Http\Controllers\Api\AdminPublicationController;
use App\Http\Controllers\Api\PublicationController;
use App\Http\Controllers\Api\PublicationLectureController;
use App\Http\Controllers\Api\PortantSignController;
use App\Http\Controllers\Api\ResendWebhookController;
use App\Http\Controllers\Api\PrivateEmailWebhookController;
use App\Http\Middleware\CheckAdminRole;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\PartenairePermission;
use App\Http\Middleware\ResolveAdminToken;
use App\Services\ImapMailService;
use App\Services\PartenairePermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// ===== Section BE-BUSINESS (tunnel souscription / KYC / Campay / facturation) =====
// Parité routes source : public/index.php (lignes 19-24, 66, 79-80, 90).
// Auth Sanctum : le client connecté prime (parité requireClient session).

// =========================================================
// Mandat partenaire 2027-01-01 (SPEC-COMPTE-PARTENAIRE) — garde IMAP :
// le partenaire n'accède à la boîte du compte Administrateur (account=1,
// mme.law@fedpawa.com) QUE si la permission « mail_compte_admin » est
// active (défaut : partenaire limité au compte Support, account=2).
// =========================================================
$partenaireImapGuard = function (Request $request, int $account): ?\Illuminate\Http\JsonResponse {
    if ($account !== 1) {
        return null;
    }
    $user = $request->user('sanctum');
    if (! $user) {
        return response()->json(['error' => 'Connexion requise'], 401);
    }
    if (CheckRole::roleOf($user) === 'partenaire' && ! PartenairePermissions::autorise('mail_compte_admin')) {
        return response()->json(['error' => 'Accès au compte Administrateur désactivé pour les partenaires.'], 403);
    }

    return null;
};

Route::prefix('v1')->group(function () use ($partenaireImapGuard): void {

    // ===== Paramètres publics du site (mandat 2026-12-24) =====
    // Réglages UX pilotés depuis le dashboard admin (onglet Paramètres).
    // PUBLIC : ces valeurs contrôlent des parcours (vérification e-mail,
    // lien de paiement par e-mail), rien de sensible n'y figure.
    Route::get('/settings', function () {
        return response()->json([
            'email_verification_enabled' => \App\Models\Setting::emailVerificationEnabled(),
            'payment_link_email_enabled' => \App\Models\Setting::paymentLinkEmailEnabled(),
            // Mandat v3 : affichage des tableaux de frais administratifs +
            // mode de collecte du virement (Tranzak vs manuel).
            'show_fees_tables' => \App\Models\Setting::showFeesTables(),
            'bank_transfer_mode' => \App\Models\Setting::bankTransferMode(),
        ]);
    });

    // ===== Section BE-AUTH (parité src/Controller/AuthController.php) =====
    // Mêmes contrats JSON/codes HTTP que le PHP source ; sessions → tokens Sanctum.
    Route::prefix('auth')->group(function (): void {
        // Audit 2026-12-24 : création de comptes + e-mails — limitée
        // (aucun throttle auparavant : spam de comptes/emails possible).
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
        Route::post('/login', [AuthController::class, 'login']);
        Route::post('/password/forgot', [AuthController::class, 'forgotPassword']);
        Route::post('/otp/verify', [AuthController::class, 'verifyOtp']);
        Route::post('/password/reset', [AuthController::class, 'resetPassword']);
        Route::get('/me', [AuthController::class, 'me']); // parité PHP : 200 {authenticated:false} si non connecté

        // Vérification e-mail (CONTRAT-VERIF.md) : PUBLIC, pas d'auth requise
        Route::post('/verify-email', [AuthController::class, 'verifyEmail']);

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::post('/logout', [AuthController::class, 'logout']);
            // Renvoi du lien de vérification : auth requise, throttle 60 s côté contrôleur
            Route::post('/resend-verification', [AuthController::class, 'resendVerification']);
            // M12 (audit 2026-12-27) : changement de mot de passe depuis
            // l'espace client (mot de passe actuel requis).
            Route::post('/password/change', [AuthController::class, 'changePassword'])->middleware('throttle:5,1');
        });
    });
    // ===== Fin section BE-AUTH =====

    // Webhook Campay : serveur-à-serveur, signature HMAC vérifiée dans le contrôleur
    // (pas de middleware auth ; exempté CSRF par nature — API stateless).
    Route::post('/webhooks/campay', [WebhookController::class, 'handleCampay']);

    // ===== Section RESEND-MAIL (CONTRAT-MAIL.md §2) — webhook public Resend ====
    Route::post('/webhooks/resend', [ResendWebhookController::class, 'handle']);
    // ===== Fin section RESEND-MAIL (webhook) =====

    // ===== Section PRIVATEEMAIL-MAIL — webhook statut mails sortants =====
    Route::post('/webhooks/privateemail', [PrivateEmailWebhookController::class, 'handle']);
    // ===== Fin section PRIVATEEMAIL-MAIL (webhook) =====

    // ===== Section PUSH PWA =====
    // VAPID public : la clé publique n'est pas un secret (le PWA en a besoin
    // avant login pour PushManager.subscribe) — PUBLIC, sans auth.
    Route::get('/push/vapid', [PushController::class, 'vapid']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/push/subscribe', [PushController::class, 'subscribe'])->middleware('email_verified');
        Route::post('/push/unsubscribe', [PushController::class, 'unsubscribe']);

        // Notifications in-app du client (20/page, ?unread=1)
        Route::get('/notifications', [PushController::class, 'notifications']);
        Route::post('/notifications/read', [PushController::class, 'read']);

        // Préférences de notification (contrat PWA) : GET complet, PUT partiel
        Route::get('/notifications/preferences', [PushController::class, 'preferences']);
        Route::put('/notifications/preferences', [PushController::class, 'updatePreferences']);
    });
    // ===== Fin section PUSH PWA =====

    Route::middleware('auth:sanctum')->group(function (): void {
        // Tunnel souscription (flux le plus critique) — gating e-mail vérifié
        // (CONTRAT-VERIF.md). Mandat 2027-01-01 : SEUL LE CLIENT peut
        // souscrire — l'admin et le partenaire reçoivent un 403 explicite
        // (« exact,client », SPEC §6.3 + demande client n°1).
        $clientOnly = [CheckRole::class.':exact,client'];
        Route::post('/souscription', [SouscriptionController::class, 'process'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::post('/souscription/creation-entreprise', [SouscriptionController::class, 'process'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::post('/souscription/conseil-fiscal', [SouscriptionController::class, 'process'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::post('/souscription/oapi', [SouscriptionController::class, 'process'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::post('/souscription/contrats', [SouscriptionController::class, 'process'])->middleware(array_merge(['email_verified'], $clientOnly));
        // M11 (audit 2026-12-27) : résiliation d'abonnement par le client
        // lui-même (l'ancien appel front visait une route admin inexistante).
        Route::delete('/souscription/abonnements/{id}', [SouscriptionController::class, 'resilierAbonnement'])->middleware($clientOnly)->whereNumber('id');
        Route::post('/signature', [SouscriptionController::class, 'finalize'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::post('/paiement/verifier', [SouscriptionController::class, 'verifyPayment'])->middleware(array_merge(['email_verified'], $clientOnly));
        // Signature électronique — chaîne complète côté serveur (C1)
        // C3 (audit 2026-12-27) : l'OTP de signature a été complètement retiré
        // — plus de route /signature/otp ni de vérification OTP dans signer().
        Route::post('/signature/dossier', [SignatureController::class, 'createDossier'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::post('/signature/signer', [SignatureController::class, 'signer'])->middleware(array_merge(['email_verified'], $clientOnly));
        Route::get('/signature/dossier/{id}', [SignatureController::class, 'getDossierState'])->middleware('email_verified');
        Route::get('/signature/dossier/{id}/contrat.pdf', [SignatureController::class, 'downloadSignedContract'])->middleware('email_verified');
        Route::get('/signature/dossier/{id}/preuve.pdf', [SignatureController::class, 'downloadProof'])->middleware('email_verified');
        Route::get('/contract-signing/my-contracts', [ContractSigningController::class, 'myContracts'])->middleware('email_verified');
        Route::get('/contract/preview', [InvoiceController::class, 'previewContract']);
        Route::get('/contract/download', [InvoiceController::class, 'downloadContract']);

        // KYC
        Route::post('/kyc/submit', [KycController::class, 'submit'])->middleware($clientOnly);
        Route::get('/kyc/download-zip', [KycController::class, 'downloadZip'])->middleware('email_verified');

        // ===== Liste blanche PARTENAIRE (min:partenaire — SPEC §7.1) =====
        // L'admin passe toujours (T11) ; chaque capacité est en plus
        // gardée par sa permission (dashboard admin, toggles settings).
        Route::middleware(CheckRole::class.':min,partenaire')->group(function (): void {
            // Overview/lists TRIMÉS : tickets + messages (+ courriers/clients
            // réduits/kyc réduit dans lists/support, selon permissions) —
            // JAMAIS de stats, paiements, abonnements, throttled.
            Route::get('/admin/overview/support', [AdminController::class, 'overviewSupport']);
            Route::get('/admin/lists/support', [AdminController::class, 'listsSupport']);

            // Permissions propres au partenaire (auto-filtrage navigation).
            Route::get('/admin/partenaire/permissions', function () {
                return response()->json(['permissions' => PartenairePermissions::liste()]);
            });

            // Tickets : consultation + réponse (onglet d'accueil, SPEC §5.1).
            Route::post('/admin/ticket/reply', [AdminController::class, 'ticketReply'])
                ->middleware(PartenairePermission::class.':tab_support');

            // Réponse à un client depuis la messagerie (SPEC §5.2).
            Route::post('/mail/reply', [MailController::class, 'reply'])
                ->middleware(PartenairePermission::class.':tab_messagerie');

            // Courriers : enregistrement pour un client (SPEC §5.4).
            Route::post('/admin/courrier/add', [CourrierController::class, 'add'])
                ->middleware(PartenairePermission::class.':tab_courriers');

            // KYC : liste MASQUÉE (référence/date/statut, SPEC §5.5 — le
            // trim des champs se fait dans KycController selon le rôle).
            Route::get('/admin/kyc/clients', [KycController::class, 'kycClients'])
                ->middleware(PartenairePermission::class.':tab_kyc');

            // Clients : annuaire réduit 3 champs (SPEC §5.6).
            Route::get('/admin/clients-reduits', [AdminController::class, 'clientsReduits'])
                ->middleware(PartenairePermission::class.':tab_clients');
        });

        Route::middleware(CheckAdminRole::class)->group(function (): void {
            Route::post('/admin/kyc/approve', [KycController::class, 'approve']);
            Route::post('/admin/kyc/reject', [KycController::class, 'reject']);
            // Nouveaux endpoints : gestion par document
            Route::get('/admin/kyc/client/{id}/documents', [KycController::class, 'kycClientDocuments']); // détail documents d'un client
            Route::post('/admin/kyc/document/decision', [KycController::class, 'documentDecision']); // valider/rejeter un document
            Route::post('/admin/kyc/client/{id}/complete-batch', [KycController::class, 'completeBatch']); // à compléter + email groupé
        });

        // Facturation
        Route::get('/factures', [InvoiceController::class, 'index']);
        Route::get('/factures/{id}/pdf', [InvoiceController::class, 'download'])->whereNumber('id');
    });
    // ===== Fin section BE-BUSINESS =====

    // ===== Section BE-EDGE (périphérie : contact, support, mail interne,
    // courrier/courier, storage, dashboard) — parité public/index.php
    // lignes 26, 30-31, 61-62, 64-65, 67-70, 78, 87 =====

    // Contact public (anonyme) — honeypot « site », notification admin best-effort
    Route::post('/contact', [ContactController::class, 'store']);

    Route::middleware('auth:sanctum')->group(function (): void {
        // Mandat partenaire 2027-01-01 (SPEC §6.2) : l'ESPACE CLIENT est fermé
        // au partenaire (l'admin reste autorisé) — garde « exclu,partenaire ».
        $interditPartenaire = [CheckRole::class.':exclu,partenaire'];

        // Dashboard espace client + mise à jour profil
        Route::get('/dashboard', [DashboardController::class, 'index'])->middleware($interditPartenaire);
        Route::post('/profil/update', [DashboardController::class, 'updateProfile'])->middleware($interditPartenaire);

        // Courriers (scans) — le client voit SES courriers (date_reception DESC)
        Route::get('/courriers', [CourrierController::class, 'index'])->middleware($interditPartenaire);
        // Upload multi-pages courier (client ou admin, garde interne contrôleur)
        Route::post('/courrier/upload', [CourierController::class, 'upload']);

        // Upload fichier de souscription (pièces KYC, statuts, contrat, etc.)
        Route::post('/souscription/upload', [SubscriptionFileController::class, 'upload'])->middleware([CheckRole::class.':exact,client']);

        // Support : création + listing (50 derniers)
        Route::post('/support', [SupportController::class, 'store'])->middleware($interditPartenaire);
        Route::get('/support/tickets', [SupportController::class, 'myTickets'])->middleware($interditPartenaire);
        // Mandat 2026-12-31 : le client répond dans le fil d'un de ses
        // tickets (in_reply_to_id = message du fil auquel il répond).
        Route::post('/support/reply', [SupportController::class, 'reply'])->middleware($interditPartenaire);

        // Messagerie interne client<->admin
        Route::get('/mail/thread', [MailController::class, 'thread'])->middleware($interditPartenaire);
        Route::post('/mail/send', [MailController::class, 'send'])->middleware($interditPartenaire);
        // POST /mail/reply : liste blanche partenaire (cf. section BE-BUSINESS).

        // Documents : ownership dans le contrôleur (client = ses docs, admin = tout),
        // anti path-traversal, factures générées à la volée (L019)
        Route::get('/document', [StorageController::class, 'serve']);

        // Admin (garde CheckAdminRole : 401 non connecté, 403 client)
        Route::middleware(CheckAdminRole::class)->group(function (): void {
            Route::get('/admin/document-info', [StorageController::class, 'documentInfo']);

            // Dashboard admin (parité AdminController source, public/index.php
            // lignes 75-76, 81-86) — listes, KPI, éditeur template L012, tickets
            Route::get('/admin/lists', [AdminController::class, 'lists']);
            Route::get('/admin/overview', [AdminController::class, 'overview']);
            Route::get('/admin/template', [AdminController::class, 'getTemplate']);
            Route::post('/admin/template/otp-request', [AdminController::class, 'templateOtpRequest']);
            Route::post('/admin/template/otp-verify', [AdminController::class, 'templateOtpVerify']);
            Route::post('/admin/template/update', [AdminController::class, 'updateTemplate']);
            // Réinitialisation des tentatives de connexion (throttle) d'un client
            Route::post('/admin/throttle/reset', [AdminController::class, 'resetThrottle']);
            // Détails complets d'un client (toutes ses activités)
            Route::get('/admin/clients/{id}/details', [AdminController::class, 'clientDetails'])->whereNumber('id');

            // ===== Comptes PARTENAIRES (SPEC §2 : créés par l'admin) =====
            Route::get('/admin/partenaires', [AdminController::class, 'partenaires']);
            Route::post('/admin/partenaires', [AdminController::class, 'creerPartenaire']);
            Route::post('/admin/partenaires/{id}/toggle', [AdminController::class, 'togglePartenaire'])->whereNumber('id');
            Route::post('/admin/partenaires/{id}/password', [AdminController::class, 'resetMotDePassePartenaire'])->whereNumber('id');

            // Mandat 2026-12 : Paramètres du site (section « Paramètres » du
            // dashboard admin) — dont le toggle global de vérification e-mail.
            Route::get('/admin/settings', [AdminController::class, 'getSettings']);
            Route::post('/admin/settings', [AdminController::class, 'updateSettings']);
        });
    });

    // ===== Section PUBLICATIONS (CONTRAT-PUBLICATIONS.md §3) =====
    Route::get('/publications/non-lues', [PublicationLectureController::class, 'nonLues'])->middleware('auth:sanctum');
    Route::get('/publications', [PublicationController::class, 'index']);
    Route::get('/publications/{id}', [PublicationController::class, 'show'])->whereNumber('id');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/publications/tout-lu', [PublicationLectureController::class, 'toutLu']);
        Route::post('/publications/{id}/lu', [PublicationLectureController::class, 'marquerLu'])->whereNumber('id');

        // Mandat partenaire 2027-01-01 (SPEC §5.7) : Publications COMPLÈTES
        // pour le partenaire (permission « tab_publications ») — l'admin
        // passe toujours. Publier/dépublier : permission « publication_publier ».
        Route::middleware(CheckRole::class.':min,partenaire', PartenairePermission::class.':tab_publications')->prefix('admin')->group(function (): void {
            Route::get('/publications', [AdminPublicationController::class, 'index']);
            Route::post('/publications', [AdminPublicationController::class, 'store']);
            Route::put('/publications/{id}', [AdminPublicationController::class, 'update'])->whereNumber('id');
            Route::post('/publications/{id}/medias', [AdminPublicationController::class, 'ajouterMedia'])->whereNumber('id');
            Route::delete('/publications/{id}/medias/{mediaId}', [AdminPublicationController::class, 'supprimerMedia'])->whereNumber('id')->whereNumber('mediaId');
            Route::post('/publications/{id}/publier', [AdminPublicationController::class, 'publier'])->whereNumber('id')
                ->middleware(PartenairePermission::class.':publication_publier');
            Route::post('/publications/{id}/depublier', [AdminPublicationController::class, 'depublier'])->whereNumber('id')
                ->middleware(PartenairePermission::class.':publication_publier');
            Route::delete('/publications/{id}', [AdminPublicationController::class, 'destroy'])->whereNumber('id');
        });
    });
    // ===== Fin section PUBLICATIONS =====

    // ===== Section RESEND-MAIL (CONTRAT-MAIL.md §2) — boîte de réception admin =====
    // Mandat partenaire 2027-01-01 (SPEC §5.3) : la Boîte Mail est ouverte
    // au partenaire (permission « tab_boite_mail ») — l'admin passe
    // toujours (T11). Restrictions fines : segments + identité d'expédition
    // dans AdminMailController, compte IMAP Administrateur dans les closures.
    Route::middleware(ResolveAdminToken::class)->middleware('auth:sanctum')->group(function () use ($partenaireImapGuard): void {
        Route::middleware(CheckRole::class.':min,partenaire', PartenairePermission::class.':tab_boite_mail')->prefix('admin')->group(function () use ($partenaireImapGuard): void {
            Route::get('/mails', [AdminMailController::class, 'index']);
            Route::get('/mails/count', [AdminMailController::class, 'count']);
            Route::get('/mails/provider', [AdminMailController::class, 'provider']);
            // Segments : ouverts au partenaire si permission « mail_segments ».
            Route::get('/mails/segments', [AdminMailController::class, 'segments'])
                ->middleware(PartenairePermission::class.':mail_segments');
            Route::post('/mails', [AdminMailController::class, 'store']);
            Route::post('/mails/tout-lu', [AdminMailController::class, 'toutLu']);
            Route::get('/mails/{id}', [AdminMailController::class, 'show'])->whereNumber('id');
            Route::post('/mails/{id}/lu', [AdminMailController::class, 'marquerLu'])->whereNumber('id');
            Route::post('/mails/{id}/replier', [AdminMailController::class, 'reply'])->whereNumber('id');
            Route::patch('/mails/{id}/categorie', [AdminMailController::class, 'updateCategorie'])->whereNumber('id');
            Route::get('/mails/envoyes', [AdminMailController::class, 'envoyes']);
            // Correction #10 : détail d'un mail ENVOYÉ (sujet, corps, pièces,
            // statut) — distinct de /mails/{id} qui lit mails_recus.
            Route::get('/mails/envoyes/{id}', [AdminMailController::class, 'envoyeDetail'])->whereNumber('id');
            Route::get('/mail-categories', [UserCategoryController::class, 'index']);
            Route::post('/mail-categories', [UserCategoryController::class, 'store']);
            Route::delete('/mail-categories/{id}', [UserCategoryController::class, 'destroy'])->whereNumber('id');
            Route::post('/mails/upload-piece-jointe', [AdminMailController::class, 'uploadPieceJointe']);
            Route::get('/imap/test/{account}', function (Request $request, int $account) use ($partenaireImapGuard) {
                if ($refus = $partenaireImapGuard($request, $account)) {
                    return $refus;
                }
                $imap = app(ImapMailService::class);
                return $imap->testConnection($account);
            })->whereNumber('account');
            Route::get('/imap/messages/{account}', function (Request $request, int $account) use ($partenaireImapGuard) {
                if ($refus = $partenaireImapGuard($request, $account)) {
                    return $refus;
                }
                $imap = app(ImapMailService::class);
                return response()->json($imap->listMessages($account));
            })->whereNumber('account');
            Route::get('/imap/messages/{account}/{mailbox}/{page?}', function (Request $request, int $account, string $mailbox, int $page = 1) use ($partenaireImapGuard) {
                if ($refus = $partenaireImapGuard($request, $account)) {
                    return $refus;
                }
                $imap = app(ImapMailService::class);
                return response()->json($imap->listMessages($account, 50, $mailbox, $page));
            })->whereNumber('account')->whereNumber('page');
            Route::get('/imap/search/{account}/{query}', function (Request $request, int $account, string $query) use ($partenaireImapGuard) {
                if ($refus = $partenaireImapGuard($request, $account)) {
                    return $refus;
                }
                $imap = app(ImapMailService::class);
                return response()->json($imap->searchMessages($account, $query));
            })->whereNumber('account');
            Route::post('/imap/sync/{account}', function (Request $request, int $account) use ($partenaireImapGuard) {
                if ($refus = $partenaireImapGuard($request, $account)) {
                    return $refus;
                }
                $imap = app(ImapMailService::class);
                $messages = $imap->listMessages($account);
                $synced = 0;
                $defaultCategoryId = \App\Http\Controllers\Api\AdminMailController::getDefaultCategoryId();
                foreach ($messages as $m) {
                    $full = $imap->fetchFullMessage($account, $m['uid']);
                    $existing = \App\Models\MailRecu::where('message_id', $full['message_id'] ?? (string) $m['uid'])->first();
                    if (!$existing) {
                        \App\Models\MailRecu::create([
                            'message_id' => $full['message_id'] ?? (string) $m['uid'],
                            'resend_email_id' => $full['message_id'] ?? (string) $m['uid'],
                            'expediteur' => $full['expediteur'] ?? $m['expediteur'],
                            'destinataires' => [$full['destinataire'] ?? ''],
                            'sujet' => $full['sujet'] ?? $m['sujet'],
                            'corps_texte' => $full['corps_texte'] ?? '',
                            'corps_html' => $full['corps_html'] ?? '',
                            'pieces_jointes' => $full['pieces_jointes'] ?? [],
                            'recu_le' => $full['recu_le'] ?? $m['date_recue'],
                            'lu' => $m['lu'] ?? false,
                            'categorie_id' => $defaultCategoryId,
                            'imap_account' => $account,
                            'imap_uid' => $m['uid'] ?? 0,
                        ]);
                        $synced++;
                    }
                }
                return response()->json(['synced' => $synced, 'total' => count($messages)]);
            })->whereNumber('account');
            Route::delete('/mails/{id}', [AdminMailController::class, 'destroy'])->whereNumber('id');
        });
    });
    // ===== Fin section RESEND-MAIL (admin) =====
    // Fin section BE-EDGE

    // ===== Section PORTANT-SIGN (signature électronique via Portant) =====
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/portant-sign/send', [PortantSignController::class, 'send']);
        Route::get('/portant-sign/status/{id}', [PortantSignController::class, 'status']);
        Route::get('/portant-sign/download/{id}', [PortantSignController::class, 'download']);
        Route::get('/portant-sign/file/{id}', [PortantSignController::class, 'file']);
    });

    // ===== Section NOUVEAU FLUX SOUSCRIPTION (Signature avant Paiement) =====
    // Mandat 2027-01-01 : SEUL LE CLIENT souscrit — les routes de MUTATION
    // du tunnel (draft, étapes, approbation, signature, paiements) sont
    // fermées à l'admin ET au partenaire (« exact,client », SPEC §6.3).
    // Les GET restent ouverts (garde anti-IDOR forbiddenSiNonProprietaire)
    // et les routes publiques (webhook, consommation de liens e-mail)
    // restent hors auth par nature (SPEC §7.3).
    Route::middleware('auth:sanctum')->group(function (): void {
        $clientOnly = [CheckRole::class.':exact,client'];
        Route::prefix('souscription')->group(function () use ($clientOnly): void {
            Route::get('/draft/restore', [SouscriptionNouveauFluxController::class, 'restoreDraft']);
            Route::get('/{draftId}', [SouscriptionNouveauFluxController::class, 'getDraft']);
            Route::get('/{draftId}/preview', [SouscriptionNouveauFluxController::class, 'previewDraft']);
            Route::post('/draft', [SouscriptionNouveauFluxController::class, 'createDraft'])->middleware($clientOnly);
            Route::patch('/{draftId}/step', [SouscriptionNouveauFluxController::class, 'updateStep'])->middleware($clientOnly);
            Route::post('/{draftId}/approve', [SouscriptionNouveauFluxController::class, 'approveDraft'])->middleware($clientOnly);
            Route::post('/{draftId}/email-link', [SouscriptionNouveauFluxController::class, 'collectEmail'])->middleware(array_merge(['throttle:10,1'], $clientOnly));
            Route::post('/{draftId}/sign', [SouscriptionNouveauFluxController::class, 'signDraft'])->middleware($clientOnly);
            // request-otp supprimé (mandat 2026-12-21) : la signature n'exige plus d'OTP
            Route::post('/{draftId}/payment-link', [SouscriptionNouveauFluxController::class, 'sendPaymentLink'])->middleware(array_merge(['throttle:10,1'], $clientOnly));
            Route::post('/{draftId}/pay', [SouscriptionNouveauFluxController::class, 'processPayment'])->middleware(array_merge(['throttle:10,1'], $clientOnly));
            Route::post('/{draftId}/payment-email', [SouscriptionNouveauFluxController::class, 'sendPaymentEmail'])->middleware(array_merge(['throttle:10,1'], $clientOnly));
            Route::post('/{draftId}/paiement-virement/init', [PaiementVirementController::class, 'init'])->middleware($clientOnly);
            Route::post('/{draftId}/paiement-virement/preuve', [PaiementVirementController::class, 'uploadPreuve'])->middleware($clientOnly);
            Route::get('/{draftId}/paiement-virement/status', [PaiementVirementController::class, 'status']);
            // Paiement bancaire en ligne via l'API Tranzak — mode administrateur
            // bank_transfer_mode = 'tranzak' (Paramètres) + clés TRANZAK_* (.env).
            Route::post('/{draftId}/paiement-tranzak/init', [PaiementTranzakController::class, 'init'])->middleware($clientOnly);
            Route::get('/{draftId}/paiement-tranzak/status', [PaiementTranzakController::class, 'status']);
            Route::get('/{draftId}/resume', [SouscriptionNouveauFluxController::class, 'resumePayment']);
        });
    });

    // ===== Section PAIEMENTS VIREMENTS (admin) =====

    Route::middleware(ResolveAdminToken::class)->middleware('auth:sanctum')->group(function (): void {

        Route::middleware(CheckAdminRole::class)->group(function (): void {
            Route::get('/admin/paiements-virements/en-attente', [PaiementVirementController::class, 'listeEnAttente']);
            Route::get('/admin/paiements-virements/{id}/detail', [PaiementVirementController::class, 'detail']);
            // Audit 2026-12-24 : preuve servie depuis le disque privé (admin only)
            Route::get('/admin/paiements-virements/{id}/preuve', [PaiementVirementController::class, 'servePreuve']);
            Route::post('/admin/paiements-virements/{id}/valider', [PaiementVirementController::class, 'valider']);
            Route::post('/admin/paiements-virements/{id}/rejeter', [PaiementVirementController::class, 'rejeter']);
        });

    });

    // Consommation des jetons à usage unique (anti-prefetch) — SANS auth (lien public dans l'email)
    Route::post('/souscription/signature-link/consume', [SouscriptionNouveauFluxController::class, 'consumeSignatureLink']);

    // BUG-009 : consume du lien de paiement (PaiementDynamiqueClient) — SANS auth
    Route::post('/souscription/payment-link/consume', [PaymentLinkController::class, 'consume']);

    // Webhook Campay pour confirmation de paiement — PUBLIC (serveur-à-serveur, HMAC vérifié)
    Route::post('/souscription/webhook-campay', [SouscriptionNouveauFluxController::class, 'confirmPayment']);

    // ===== Contenus éditoriaux (témoignages, FAQ) — PUBLIC =====
    Route::get('/temoignages', [TemoignageController::class, 'index']);
    Route::get('/faq', [FaqController::class, 'index']);

    // ===== Fin section BE-EDGE ====
});

// ===== Routes publiques de paiement par lien (SANS auth — lien dans l'email) =====
// Hors du groupe v1 pour que l'URL soit /payment/{token} et non /api/v1/payment/{token}
Route::get('/payment/{token}', [PaymentLinkController::class, 'show']);
Route::post('/payment/{token}/pay', [PaymentLinkController::class, 'pay']);
Route::get('/payment/{token}/download-invoice', [PaymentLinkController::class, 'downloadInvoice']);

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::get('/up', function () {
    return response('OK', 200);
});
