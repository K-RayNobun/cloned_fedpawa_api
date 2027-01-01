<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\TemplateOtpVerifyRequest;
use App\Http\Requests\TemplateUpdateRequest;
use App\Http\Requests\TicketReplyRequest;
use App\Mail\OtpMail;
use App\Models\Abonnement;
use App\Models\Courrier;
use App\Models\Contrat;
use App\Models\Facture;
use App\Models\Kyc;
use App\Models\LoginThrottle;
use App\Models\Paiement;
use App\Services\AuditLogger;
use App\Services\LoginThrottleService;
use App\Services\OtpService;
use App\Services\PushService;
use App\Services\TicketThreadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use App\Models\Setting;
use App\Services\AuditService;
use App\Services\PartenairePermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Parité de src/Controller/AdminController.php (API JSON uniquement — les vues
 * HTML dashboard()/settings() restent côté front Next) :
 * - GET  /api/v1/admin/lists              : listes complètes + doc_exists (L011) ;
 * - GET  /api/v1/admin/overview           : stats KPI + messages + tickets + throttled ;
 * - GET  /api/v1/admin/template           : modèle 'contract' + unlocked (L012) ;
 * - POST /api/v1/admin/template/otp-request : OTP 6 chiffres email admin, masqué ;
 * - POST /api/v1/admin/template/otp-verify  : déverrouillage 10 min (5 essais max) ;
 * - POST /api/v1/admin/template/update       : OTP requis, history + audit ;
 * - POST /api/v1/admin/ticket/reply          : réponse ticket, statut 'répondu'.
 *
 * Garde : CheckAdminRole (401 non connecté, 403 client) — parité
 * constructeur source $_SESSION['admin_logged_in'] / role admin.
 * Sessions PHP → cache Laravel (stateless Sanctum).
 */
class AdminController extends Controller
{
    /** Validité du déverrouillage édition template (parité source : 600 s). */
    private const UNLOCK_TTL = 600;

    private const OTP_MAX_ATTEMPTS = 5;

    public function __construct(private PushService $push) {}

    // =========================================================
    // GET /api/v1/admin/lists — listes enrichies (Lane audit + L011)
    // =========================================================
    public function lists(): JsonResponse
    {
        try {
            $clients = DB::table('clients')
                ->orderByDesc('id')
                ->paginate(25, ['id', 'nom', 'entreprise', 'email', 'telephone', 'date_inscription']);

            $abonnements = DB::table('abonnements as a')
                ->join('clients as c', 'c.id', '=', 'a.client_id')
                ->orderByDesc('a.id')
                ->paginate(25, ['a.id', 'a.client_id', 'c.nom as client_nom', 'c.entreprise', 'a.pack', 'a.prix', 'a.date_debut', 'a.date_fin', 'a.statut']);

            $paiements = DB::table('paiements as p')
                ->leftJoin('clients as c', 'c.id', '=', 'p.client_id')
                ->orderByDesc('p.id')
                ->paginate(25, ['p.id', 'p.client_id', 'c.nom as client_nom', 'c.entreprise', 'p.montant', 'p.mode_paiement', 'p.transaction_id', 'p.date', 'p.statut']);

            $courriers = DB::table('courriers as co')
                ->leftJoin('clients as c', 'c.id', '=', 'co.client_id')
                ->orderByDesc('co.id')
                ->paginate(25, ['co.id', 'co.client_id', 'c.nom as client_nom', 'c.entreprise', 'co.date_reception', 'co.scan', 'co.statut']);

            $contrats = DB::table('contrats as ct')
                ->leftJoin('clients as c', 'c.id', '=', 'ct.client_id')
                ->orderByDesc('ct.id')
                ->paginate(25, ['ct.id', 'ct.client_id', 'c.nom as client_nom', 'c.entreprise', 'ct.type', 'ct.fichier', 'ct.date_signature']);

            $kyc = DB::table('kyc as k')
                ->join('clients as c', 'c.id', '=', 'k.client_id')
                ->orderByDesc('k.id')
                ->paginate(25, ['k.id', 'k.client_id', 'c.nom as client_nom', 'c.entreprise', 'k.piece_identite', 'k.justificatif_domicile', 'k.statuts', 'k.date_soumission']);

            $tickets = DB::table('tickets_support as t')
                ->join('clients as c', 'c.id', '=', 't.client_id')
                ->orderByDesc('t.created_at')
                ->paginate(25, ['t.*', 'c.nom as client_nom']);

            // Mandat 2026-12-31 : fil de discussion attaché à chaque ticket
            // de la page (clé « messages », réponses admin/client ordonnées,
            // in_reply_to_id = message auquel chaque réponse répond).
            $ticketsById = [];
            foreach ($tickets->getCollection() as $t) {
                $t = (array) $t;
                $t['messages'] = [];
                $ticketsById[(int) $t['id']] = $t;
            }
            TicketThreadService::attachThreads($ticketsById);
            $tickets->setCollection(collect(array_values($ticketsById)));

            $messages = DB::table('internal_messages as m')
                ->leftJoin('clients as c', 'c.id', '=', 'm.sender_id')
                ->orderByDesc('m.created_at')
                ->paginate(25, ['m.id', 'm.sender_id', 'm.sender_type', 'm.receiver_id', 'm.content', 'm.is_read', 'm.created_at', 'c.nom as client_nom', 'c.entreprise']);

            // L011 — doc_exists : le fichier existe RÉELLEMENT sur le disque.
            $fileExists = function (?string $relPath, bool $uploadsFirst): bool {
                if ($relPath === null || $relPath === '' || str_contains($relPath, '..')) {
                    return false;
                }
                $base = realpath(storage_path());
                if ($base === false) {
                    return false;
                }
                $uploadsBase = $base.DIRECTORY_SEPARATOR.'uploads';
                $candidates = $uploadsFirst ? [$uploadsBase, $base] : [$base, $uploadsBase];
                foreach ($candidates as $candidateBase) {
                    $resolved = realpath($candidateBase.DIRECTORY_SEPARATOR.$relPath);
                    if ($resolved !== false
                        && str_starts_with($resolved, $base.DIRECTORY_SEPARATOR)
                        && is_file($resolved)) {
                        return true;
                    }
                }

                return false;
            };

            // Le query builder renvoie des stdClass : conversion en tableaux + calcul
            // des drapeaux doc_exists DIRECTEMENT dans la collection (sinon l'écriture
            // $item['doc_exists'] sur items() ne persiste pas dans le payload sérialisé).
            $courriers->setCollection($courriers->getCollection()->map(function ($c) use ($fileExists) {
                $c = (array) $c;
                $c['doc_exists'] = ! empty($c['scan']) && $fileExists($c['scan'], true);

                return $c;
            }));
            $contrats->setCollection($contrats->getCollection()->map(function ($c) use ($fileExists) {
                $c = (array) $c;
                $c['doc_exists'] = ! empty($c['fichier']) && $fileExists($c['fichier'], false);

                return $c;
            }));
            $kyc->setCollection($kyc->getCollection()->map(function ($c) use ($fileExists) {
                $c = (array) $c;
                $c['doc_exists_identite'] = ! empty($c['piece_identite']) && $fileExists($c['piece_identite'], true);
                $c['doc_exists_justificatif'] = ! empty($c['justificatif_domicile']) && $fileExists($c['justificatif_domicile'], true);
                $c['doc_exists'] = $c['doc_exists_identite'] || $c['doc_exists_justificatif'];

                return $c;
            }));

            $contactMessages = DB::table('contact_messages')
                ->orderByDesc('date_reception')
                ->paginate(25, ['id', 'nom', 'email', 'telephone', 'sujet', 'message', 'statut', 'date_reception']);

            return response()->json([
                'clients' => $clients,
                'abonnements' => $abonnements,
                'paiements' => $paiements,
                'courriers' => $courriers,
                'contrats' => $contrats,
                'kyc' => $kyc,
                'tickets' => $tickets,
                'messages' => $messages,
                'contact_messages' => $contactMessages,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // GET /api/v1/admin/overview — KPI + communications
    // =========================================================
    public function overview(): JsonResponse
    {
        try {
            $stats = [
                'clients' => (int) DB::table('clients')->count(),
                'abonnements' => (int) DB::table('abonnements')->count(),
                'paiements' => (int) DB::table('paiements')->count(),
                'courriers' => (int) DB::table('courriers')->count(),
                'kyc_en_cours' => (int) DB::table('kyc')->where('statuts', 'en_cours')->count(),
                'tickets_open' => (int) DB::table('tickets_support')->where('statut', 'open')->count(),
            ];

            $messages = DB::table('internal_messages')
                ->orderByDesc('created_at')->limit(50)
                ->get()->map(fn ($r) => (array) $r)->all();

            $tickets = DB::table('tickets_support as t')
                ->join('clients as c', 'c.id', '=', 't.client_id')
                ->orderByDesc('t.created_at')->limit(50)
                ->get(['t.*', 'c.nom as client_nom'])
                ->map(fn ($r) => (array) $r)->all();

            // Parité LoginThrottler::listLocked() — verrous actifs uniquement.
            $throttled = DB::table('login_throttle')
                ->whereNotNull('locked_until')
                ->where('locked_until', '>', now())
                ->orderByDesc('locked_until')
                ->get(['identifier', 'user_type', 'ip', 'attempts', 'locked_until'])
                ->map(function ($r) {
                    $row = (array) $r;
                    $row['minutes_remaining'] = (int) ceil((strtotime((string) $r->locked_until) - time()) / 60);

                    return $row;
                })->all();

            return response()->json([
                'stats' => $stats,
                'messages' => $messages,
                'tickets' => $tickets,
                'throttled' => $throttled,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // GET /api/v1/admin/template — contenu + unlocked (L012)
    // =========================================================
    public function getTemplate(Request $request): JsonResponse
    {
        try {
            $template = DB::table('contract_templates')->where('name', 'contract')->first();
            if (! $template) {
                return response()->json(['error' => 'Modèle de contrat introuvable'], 404);
            }

            return response()->json([
                'id' => (int) $template->id,
                'name' => $template->name,
                'content' => (string) $template->content,
                'updated_at' => $template->updated_at,
                'unlocked' => $this->isUnlocked($this->adminId($request)),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // POST /api/v1/admin/template/otp-request — OTP email admin
    // =========================================================
    public function templateOtpRequest(Request $request): JsonResponse
    {
        try {
            $adminId = $this->adminId($request);
            $adminEmail = $this->adminEmail($request);
            if ($adminId === null || $adminEmail === '' || ! filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['error' => 'Session admin invalide'], 403);
            }

            $otp = OtpService::generate($adminId, 'admin');

            $sent = false;
            try {
                Mail::to($adminEmail)->send(new OtpMail($otp));
                $sent = true;
            } catch (\Throwable $mailEx) {
                Log::error('OTP admin mail envoi échoué: '.$mailEx->getMessage());
            }
            if (! $sent) {
                // SMTP non configuré : le code OTP n'est JAMAIS journalisé en clair.
                // Seul l'envoi (ou l'échec) est consigné, sans le code ni l'email en clair.
                Log::warning('OTP admin : envoi SMTP échoué, code non journalisé.');
            }

            AuditLogger::log(
                'TEMPLATE_OTP_SENT',
                $adminId,
                'admin',
                'Email: '.$adminEmail.($sent ? ' (SMTP)' : ' (fallback log)')
            );

            // Email masqué a***@domain.tld — jamais l'email complet ni le code.
            $masked = preg_replace('/^(.).*(@.*)$/', '$1***$2', $adminEmail);

            return response()->json(['sent' => true, 'email' => $masked]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // POST /api/v1/admin/template/otp-verify — déverrouillage 10 min
    // =========================================================
    public function templateOtpVerify(TemplateOtpVerifyRequest $request): JsonResponse
    {
        try {
            $adminId = $this->adminId($request);
            if ($adminId === null) {
                return response()->json(['error' => 'Session admin invalide'], 403);
            }

            $otp = preg_replace('/\D/', '', (string) $request->validated('otp'));
            if (strlen($otp) !== 6) {
                return response()->json(['error' => 'Code à 6 chiffres requis'], 400);
            }

            // Rate-limit : 5 mauvaises tentatives max, au-delà le code est purgé.
            $attemptsKey = "template_otp_attempts_{$adminId}";
            $attempts = (int) Cache::get($attemptsKey, 0);
            if ($attempts >= self::OTP_MAX_ATTEMPTS) {
                OtpService::clear($adminId, 'admin');
                Cache::forget($attemptsKey);
                AuditLogger::log('TEMPLATE_OTP_LOCKED', $adminId, 'admin', '5 tentatives invalides');

                return response()->json(['error' => 'Trop de tentatives. Demandez un nouveau code.'], 429);
            }

            if (! OtpService::verify($adminId, $otp, 'admin')) {
                $attempts++;
                Cache::put($attemptsKey, $attempts, now()->addMinutes(10));
                AuditLogger::log('TEMPLATE_OTP_FAILED', $adminId, 'admin', 'Tentative '.$attempts.'/'.self::OTP_MAX_ATTEMPTS);

                return response()->json([
                    'error' => 'Code invalide',
                    'attempts_remaining' => max(0, self::OTP_MAX_ATTEMPTS - $attempts),
                ], 400);
            }

            // Succès : déverrouillage 10 minutes + reset du compteur.
            Cache::put("template_edit_unlocked_{$adminId}", time(), now()->addSeconds(self::UNLOCK_TTL));
            Cache::forget($attemptsKey);
            OtpService::clear($adminId, 'admin');
            AuditLogger::log('TEMPLATE_OTP_VERIFIED', $adminId, 'admin', 'Édition modèle déverrouillée 10 min');

            return response()->json(['unlocked' => true, 'expires_in' => self::UNLOCK_TTL]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // POST /api/v1/admin/template/update — exige OTP < 10 min (L012)
    // =========================================================
    public function updateTemplate(TemplateUpdateRequest $request): JsonResponse
    {
        try {
            $adminId = $this->adminId($request);

            if (! $this->isUnlocked($adminId)) {
                AuditLogger::log('TEMPLATE_UPDATE_BLOCKED', $adminId, 'admin', 'Tentative sans OTP valide');

                return response()->json(['error' => 'OTP requis'], 403);
            }

            $content = (string) $request->validated('content');
            if (strlen(trim($content)) < 50) {
                return response()->json(['error' => 'Contenu de template invalide'], 400);
            }

            $current = DB::table('contract_templates')->where('name', 'contract')->first();
            if (! $current) {
                return response()->json(['error' => 'Modèle de contrat introuvable'], 404);
            }

            DB::table('contract_templates')->where('name', 'contract')
                ->update(['content' => $content, 'updated_at' => now()]);

            DB::table('contract_history')->insert([
                'template_id' => (int) $current->id,
                'old_content' => (string) $current->content,
                'changed_at' => now()->format('Y-m-d H:i:s'),
            ]);

            AuditLogger::log('UPDATE_CONTRACT_TEMPLATE', $adminId, 'admin', 'Template ID: '.$current->id);

            // L012 : après succès, on referme la porte — l'OTP a été consommé.
            OtpService::clear($adminId ?? 0, 'admin');
            Cache::forget("template_edit_unlocked_{$adminId}");
            Cache::forget("template_otp_attempts_{$adminId}");

            return response()->json(['message' => 'Template mis à jour']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // POST /api/v1/admin/ticket/reply — réponse admin au ticket (W-13)
    // Mandat 2026-12-31 : la réponse rejoint AUSSI le fil de discussion
    // (ticket_messages) avec in_reply_to_id — le message du fil auquel
    // l'admin répond (null = message initial du ticket). La mise à jour
    // legacy reponse/reponse_at/statut est conservée (affichages et
    // e-mails existants inchangés).
    // =========================================================
    public function ticketReply(TicketReplyRequest $request): JsonResponse
    {
        try {
            $ticketId = (int) $request->validated('ticket_id');
            $reponse = trim((string) $request->validated('reponse'));
            $inReplyTo = $request->validated('in_reply_to_id');
            $inReplyTo = ($inReplyTo !== null && $inReplyTo !== '') ? (int) $inReplyTo : null;

            $ticket = DB::table('tickets_support')->where('id', $ticketId)->first();
            if (! $ticket) {
                return response()->json(['error' => 'Ticket introuvable'], 404);
            }

            // La référence doit désigner un message de CE fil.
            TicketThreadService::assertInReplyTo($inReplyTo, $ticketId);

            $updated = DB::table('tickets_support')->where('id', $ticketId)->update([
                'reponse' => $reponse,
                'reponse_at' => now()->format('Y-m-d H:i:s'),
                'statut' => 'répondu',
            ]);

            if ($updated === 0) {
                return response()->json(['error' => 'Ticket introuvable'], 404);
            }

            // Fil de discussion : la réponse admin est rattachée au
            // message auquel elle répond (citation visible des deux côtés).
            TicketThreadService::addReply(
                $ticketId,
                'admin',
                $this->adminId($request),
                $reponse,
                $inReplyTo,
            );

            // Mandat partenaire 2027-01-01 : tracer QUI a répondu — un
            // partenaire agit au nom du service client, l'audit doit le
            // distinguer d'un administrateur (SPEC §8.4).
            $actorRole = \App\Http\Middleware\CheckRole::roleOf($request->user('sanctum'));
            if ($actorRole === 'partenaire') {
                AuditLogger::log(
                    'PARTENAIRE_TICKET_REPLY',
                    $ticketId,
                    'partenaire',
                    json_encode([
                        'partenaire' => $this->adminEmail($request),
                        'ticket_id' => $ticketId,
                        'timestamp_utc' => now()->toIso8601String(),
                    ], JSON_UNESCAPED_UNICODE)
                );
            }

            // Notification catalogue : ticket_reponse (best-effort, jamais fatal)
            if ($ticket->client_id) {
                $this->push->notifyEvent(
                    (int) $ticket->client_id,
                    'ticket_reponse',
                    'Réponse à votre ticket',
                    'Notre équipe a répondu à votre demande de support.',
                    '/espace-client?tab=support'
                );
            }

            return response()->json(['message' => 'Réponse enregistrée']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // POST /api/v1/admin/throttle/reset — réinitialiser les tentatives
    // =========================================================
    public function resetThrottle(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'user_type' => ['sometimes', 'string', Rule::in(['client', 'admin'])],
        ]);

        $email = $data['email'];
        $type = $data['user_type'] ?? 'client';

        $deleted = DB::table('login_throttle')
            ->where('identifier', $email)
            ->where('user_type', $type)
            ->update(['attempts' => 0, 'locked_until' => null]);

        return response()->json([
            'message' => $deleted > 0 ? 'Tentatives réinitialisées avec succès.' : 'Aucun verrou trouvé pour ce compte.',
            'cleared' => (bool) $deleted,
        ]);
    }

    // ------------------------------------------------------------------
    // Mandat 2026-12 : Paramètres du site (dashboard admin, section
    // « Paramètres »). Table settings clé/valeur, allow-list Setting::KEYS.
    // ------------------------------------------------------------------

    /** GET /api/v1/admin/settings — paramètres du site (clé => booléen). */
    public function getSettings(): JsonResponse
    {
        return response()->json([
            'email_verification_enabled' => Setting::emailVerificationEnabled(),
            'payment_link_email_enabled' => Setting::paymentLinkEmailEnabled(),
            'show_fees_tables' => Setting::showFeesTables(),
            'bank_transfer_mode' => Setting::bankTransferMode(),
            // Mandat partenaire 2027-01-01 : les toggles d'accès du
            // partenaire, pilotés depuis ce même écran.
            'partenaire' => PartenairePermissions::liste(),
        ]);
    }

    /** POST /api/v1/admin/settings — met à jour les paramètres autorisés.
     * Chaque clé est optionnelle (au moins une requise) : le dashboard
     * n'envoie que le paramètre modifié. */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email_verification_enabled' => ['nullable', 'boolean'],
            'payment_link_email_enabled' => ['nullable', 'boolean'],
            'show_fees_tables' => ['nullable', 'boolean'],
            'bank_transfer_mode' => ['nullable', 'string', 'in:manual,tranzak'],
            // Mandat partenaire 2027-01-01 : toggles d'accès du partenaire
            // (objet {cle: bool} — allow-list PartenairePermissions::DEFINITIONS).
            'partenaire' => ['nullable', 'array'],
            'partenaire.*' => ['boolean'],
        ]);
        $changes = [];

        if (array_key_exists('email_verification_enabled', $data)) {
            Setting::put('email_verification_enabled', $data['email_verification_enabled'] ? '1' : '0');
            $changes[] = 'email_verification_enabled = '.($data['email_verification_enabled'] ? '1' : '0');
        }
        if (array_key_exists('payment_link_email_enabled', $data)) {
            Setting::put('payment_link_email_enabled', $data['payment_link_email_enabled'] ? '1' : '0');
            $changes[] = 'payment_link_email_enabled = '.($data['payment_link_email_enabled'] ? '1' : '0');
        }
        if (array_key_exists('show_fees_tables', $data)) {
            Setting::put('show_fees_tables', $data['show_fees_tables'] ? '1' : '0');
            $changes[] = 'show_fees_tables = '.($data['show_fees_tables'] ? '1' : '0');
        }
        if (array_key_exists('bank_transfer_mode', $data)) {
            Setting::put('bank_transfer_mode', (string) $data['bank_transfer_mode']);
            $changes[] = 'bank_transfer_mode = '.((string) $data['bank_transfer_mode']);
        }
        if (is_array($data['partenaire'] ?? null)) {
            foreach ($data['partenaire'] as $cle => $actif) {
                if (! isset(PartenairePermissions::DEFINITIONS[$cle])) {
                    continue;
                }
                PartenairePermissions::definir($cle, (bool) $actif);
                $changes[] = "partenaire.{$cle} = ".((bool) $actif ? '1' : '0');
            }
        }
        if ($changes === []) {
            return response()->json(['error' => 'Aucun paramètre fourni.'], 422);
        }

        AuditService::log(
            'ADMIN_SETTINGS_UPDATE',
            (int) $request->user()->id,
            'setting',
            implode(', ', $changes)
        );

        return response()->json([
            'message' => 'Paramètres enregistrés.',
            'email_verification_enabled' => Setting::emailVerificationEnabled(),
            'show_fees_tables' => Setting::showFeesTables(),
            'bank_transfer_mode' => Setting::bankTransferMode(),
            'payment_link_email_enabled' => Setting::paymentLinkEmailEnabled(),
            'partenaire' => PartenairePermissions::liste(),
        ]);
    }

    // =========================================================
    // COMPTE PARTENAIRE (mandat 2027-01-01) — SPEC-COMPTE-PARTENAIRE
    // =========================================================
    // Rôle intermédiaire admin > partenaire > client : le partenaire
    // gère le service client (tickets, messagerie, courriers, KYC liste,
    // clients réduits, boîte mail, publications) SANS chiffres ni
    // informations sensibles, sans espace client et sans souscription.
    //
    // GET  /api/v1/admin/lists/support    : listes trimées (tickets,
    //      messages, courriers, clients réduits, kyc réduit) — chaque
    //      section ne figure QUE si la permission correspondante est
    //      active (table settings, pilotée par le dashboard admin).
    // GET  /api/v1/admin/overview/support : tickets + messages UNIQUEMENT
    //      (jamais stats, jamais throttled — pas de fuite de chiffres).
    // GET  /api/v1/admin/clients-reduits  : annuaire 3 champs (id, nom,
    //      email, entreprise) + recherche ?q=.
    // =========================================================

    public function listsSupport(): JsonResponse
    {
        try {
            $out = [];

            // Tickets + fils de discussion (identique à lists() : le service
            // client a besoin du nom, e-mail, sujet et fil complet).
            if (PartenairePermissions::autorise('tab_support')) {
                $tickets = DB::table('tickets_support as t')
                    ->join('clients as c', 'c.id', '=', 't.client_id')
                    ->orderByDesc('t.created_at')
                    ->paginate(25, ['t.*', 'c.nom as client_nom']);
                $ticketsById = [];
                foreach ($tickets->getCollection() as $t) {
                    $t = (array) $t;
                    $t['messages'] = [];
                    $ticketsById[(int) $t['id']] = $t;
                }
                TicketThreadService::attachThreads($ticketsById);
                $tickets->setCollection(collect(array_values($ticketsById)));
                $out['tickets'] = $tickets;
            }

            // Messagerie interne (parité lists()).
            if (PartenairePermissions::autorise('tab_messagerie')) {
                $out['messages'] = DB::table('internal_messages as m')
                    ->leftJoin('clients as c', 'c.id', '=', 'm.sender_id')
                    ->orderByDesc('m.created_at')
                    ->paginate(25, ['m.id', 'm.sender_id', 'm.sender_type', 'm.receiver_id', 'm.content', 'm.is_read', 'm.created_at', 'c.nom as client_nom', 'c.entreprise']);
            }

            // Courriers (scan + client associé — nécessaire à l'enregistrement).
            if (PartenairePermissions::autorise('tab_courriers')) {
                $out['courriers'] = DB::table('courriers as co')
                    ->leftJoin('clients as c', 'c.id', '=', 'co.client_id')
                    ->orderByDesc('co.id')
                    ->paginate(25, ['co.id', 'co.client_id', 'c.nom as client_nom', 'c.entreprise', 'co.date_reception', 'co.scan', 'co.statut']);
                $fileExists = function (?string $relPath): bool {
                    if ($relPath === null || $relPath === '' || str_contains($relPath, '..')) {
                        return false;
                    }
                    $base = realpath(storage_path());

                    return $base !== false && is_file($base.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.$relPath);
                };
                $out['courriers']->setCollection($out['courriers']->getCollection()->map(function ($c) use ($fileExists) {
                    $c = (array) $c;
                    $c['doc_exists'] = ! empty($c['scan']) && $fileExists($c['scan']);

                    return $c;
                }));
            }

            // Clients : liste réduite — id, nom, email, entreprise UNIQUEMENT
            // (SPEC §5.6 : pas de RC, NIU, téléphone, statut d'abonnement).
            if (PartenairePermissions::autorise('tab_clients')) {
                $out['clients'] = DB::table('clients')
                    ->orderByDesc('id')
                    ->paginate(25, ['id', 'nom', 'email', 'entreprise']);
            }

            // KYC : liste masquée — référence, date, statut UNIQUEMENT
            // (SPEC §5.5 : aucune pièce, aucun RC/NIU, aucune décision).
            if (PartenairePermissions::autorise('tab_kyc')) {
                $out['kyc'] = DB::table('kyc as k')
                    ->orderByDesc('k.id')
                    ->paginate(25, ['k.id', 'k.client_id', 'k.statuts', 'k.date_soumission', 'k.piece_identite_statut', 'k.justificatif_domicile_statut']);
            }

            // JAMAIS ici : paiements, abonnements, contrats, throttled,
            // contact_messages, stats — fuites de chiffres (SPEC §9.1).
            return response()->json($out);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    public function overviewSupport(): JsonResponse
    {
        try {
            $messages = DB::table('internal_messages')
                ->orderByDesc('created_at')->limit(50)
                ->get()->map(fn ($r) => (array) $r)->all();

            $tickets = DB::table('tickets_support as t')
                ->join('clients as c', 'c.id', '=', 't.client_id')
                ->orderByDesc('t.created_at')->limit(50)
                ->get(['t.*', 'c.nom as client_nom'])
                ->map(fn ($r) => (array) $r)->all();

            // Pas de « stats », pas de « throttled » (SPEC §7.1) : le
            // partenaire ne voit AUCUN chiffre d'activité de l'entreprise.
            return response()->json([
                'messages' => $messages,
                'tickets' => $tickets,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    /** GET /api/v1/admin/clients-reduits — annuaire 3 champs + ?q=. */
    public function clientsReduits(Request $request): JsonResponse
    {
        try {
            $q = trim((string) $request->query('q', ''));
            $query = DB::table('clients')->select(['id', 'nom', 'email', 'entreprise']);
            if ($q !== '') {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                $query->where(function ($w) use ($like) {
                    $w->where('nom', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('entreprise', 'like', $like);
                });
            }

            return response()->json([
                'clients' => $query->orderByDesc('id')->limit(500)->get()->map(fn ($r) => (array) $r)->all(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // Gestion des COMPTES partenaires (admin seul) — SPEC §2 :
    // c'est l'administrateur qui crée les comptes partenaires (e-mail +
    // mot de passe) et transmet les identifiants de façon externe.
    // =========================================================

    /** GET /api/v1/admin/partenaires — liste des comptes partenaires. */
    public function partenaires(): JsonResponse
    {
        $rows = DB::table('clients')
            ->where('role', 'partenaire')
            ->orderByDesc('id')
            ->get(['id', 'nom', 'email', 'statut', 'date_inscription'])
            ->map(fn ($r) => (array) $r)
            ->all();

        return response()->json(['partenaires' => $rows]);
    }

    /** POST /api/v1/admin/partenaires — crée un compte partenaire. */
    public function creerPartenaire(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'mot_de_passe' => ['required', 'string', 'min:8', 'max:128'],
        ]);

        $email = strtolower(trim((string) $data['email']));
        if (DB::table('clients')->where('email', $email)->exists()
            || DB::table('admins')->where('email', $email)->exists()) {
            return response()->json(['error' => 'Cette adresse e-mail est déjà utilisée.'], 422);
        }

        $id = DB::table('clients')->insertGetId([
            'nom' => htmlspecialchars((string) $data['nom']),
            'entreprise' => '',
            'email' => $email,
            'mot_de_passe' => \Hash::make((string) $data['mot_de_passe']),
            'date_inscription' => now()->format('Y-m-d H:i:s'),
            'statut' => 'actif',
            'role' => 'partenaire',
            // Compte créé par l'admin : pré-vérifié (pas de parcours
            // d'e-mail de vérification pour un compte interne).
            'email_verified_at' => now()->format('Y-m-d H:i:s'),
        ]);

        AuditService::log(
            'ADMIN_PARTENAIRE_CREE',
            (int) $id,
            'admin',
            'Partenaire créé : '.$email.' (par '.$this->adminEmail($request).')'
        );

        return response()->json([
            'message' => 'Compte partenaire créé. Transmettez les identifiants au partenaire de façon externe au site.',
            'id' => $id,
        ], 201);
    }

    /** POST /api/v1/admin/partenaires/{id}/toggle — active/désactive. */
    public function togglePartenaire(Request $request, int $id): JsonResponse
    {
        $partenaire = DB::table('clients')->where('id', $id)->where('role', 'partenaire')->first();
        if (! $partenaire) {
            return response()->json(['error' => 'Partenaire introuvable.'], 404);
        }

        $nouveau = ($partenaire->statut ?? 'actif') === 'actif' ? 'inactif' : 'actif';
        DB::table('clients')->where('id', $id)->update(['statut' => $nouveau]);

        AuditService::log(
            'ADMIN_PARTENAIRE_'.($nouveau === 'actif' ? 'ACTIVE' : 'DESACTIVE'),
            $id,
            'admin',
            'Partenaire '.$partenaire->email.' → '.$nouveau.' (par '.$this->adminEmail($request).')'
        );

        return response()->json(['message' => 'Compte '.($nouveau === 'actif' ? 'activé' : 'désactivé').'.', 'statut' => $nouveau]);
    }

    /** POST /api/v1/admin/partenaires/{id}/password — nouveau mot de passe. */
    public function resetMotDePassePartenaire(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'mot_de_passe' => ['required', 'string', 'min:8', 'max:128'],
        ]);
        $partenaire = DB::table('clients')->where('id', $id)->where('role', 'partenaire')->first();
        if (! $partenaire) {
            return response()->json(['error' => 'Partenaire introuvable.'], 404);
        }

        DB::table('clients')->where('id', $id)->update([
            'mot_de_passe' => \Hash::make((string) $data['mot_de_passe']),
        ]);

        AuditService::log(
            'ADMIN_PARTENAIRE_MDP_REINIT',
            $id,
            'admin',
            'Mot de passe réinitialisé (par '.$this->adminEmail($request).')'
        );

        return response()->json(['message' => 'Mot de passe réinitialisé.']);
    }

    // =========================================================
    // GET /api/v1/admin/clients/{id}/details — détails complets d'un client
    // =========================================================
    public function clientDetails(Request $request, int $id): JsonResponse
    {
        try {
            $client = DB::table('clients')->where('id', $id)->first();
            if (! $client) {
                return response()->json(['error' => 'Client introuvable'], 404);
            }

            $client = (array) $client;
            // Masquer les champs sensibles
            unset($client['mot_de_passe']);
            unset($client['email_verification_hash']);

            $getTable = function (string $table, array $columns = [], string $order = 'id', string $dir = 'desc') use ($id): array {
                $query = DB::table($table);
                if (! empty($columns)) {
                    $query->select($columns);
                }
                if ($table === 'internal_messages') {
                    $query->where('sender_id', $id)->orWhere('receiver_id', $id);
                } elseif ($table === 'login_throttle') {
                    $query->where('identifier', $client['email'] ?? '')->where('user_type', 'client');
                } else {
                    $query->where('client_id', $id);
                }
                if ($order && in_array($order, Schema::getColumnListing($table))) {
                    $query->orderBy($order, $dir);
                }
                return $query->get()->map(fn ($r) => (array) $r)->all();
            };

            $abonnements = $getTable('abonnements', [], 'date_debut');
            $paiements = $getTable('paiements', [], 'date');
            $factures = $getTable('factures', [], 'date');
            $contrats = $getTable('contrats', [], 'date_signature');
            $courriers = $getTable('courriers', [], 'date_reception');
            $kyc = $getTable('kyc', [], 'date_soumission');
            $tickets = $getTable('tickets_support', [], 'created_at');
            $messages = $getTable('internal_messages', [], 'created_at');
            $publicationLectures = $getTable('publication_lectures', [], 'lu_le');
            $pushSubscriptions = $getTable('push_subscriptions', [], 'created_at');
            $notificationEvents = $getTable('notification_events', [], 'created_at');
            $loginDevices = $getTable('login_devices', ['id', 'client_id', 'ua_hash', 'first_seen_at', 'last_seen_at'], 'first_seen_at');
            $mailsRecus = $getTable('mails_recus', [], 'created_at');
            // Masquer les corps des e-mails reçus (fuite de données sensibles)
            foreach ($mailsRecus as &$mail) {
                unset($mail['corps_html'], $mail['corps_texte']);
            }
            unset($mail);

            // Tentative sur les tables optionnelles (peuvent ne pas exister)
            $contractSigningRequests = [];
            try {
                $contractSigningRequests = $getTable('contract_signing_requests', [], 'created_at');
            } catch (\Throwable $e) {
                // Table inexistante, on ignore
            }

            // Statut de verrouillage (throttle)
            $throttle = DB::table('login_throttle')
                ->where('identifier', $client['email'] ?? '')
                ->where('user_type', 'client')
                ->first();

            return response()->json([
                'client' => $client,
                'abonnements' => $abonnements,
                'paiements' => $paiements,
                'factures' => $factures,
                'contrats' => $contrats,
                'courriers' => $courriers,
                'kyc' => $kyc,
                'tickets' => $tickets,
                'messages' => $messages,
                'publication_lectures' => $publicationLectures,
                'push_subscriptions' => $pushSubscriptions,
                'notification_events' => $notificationEvents,
                'login_devices' => $loginDevices,
                'mails_recus' => $mailsRecus,
                'contract_signing_requests' => $contractSigningRequests,
                'throttle' => $throttle ? (array) $throttle : null,
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    // =========================================================
    // Helpers — sessions PHP → cache/DB (stateless Sanctum)
    // =========================================================

    /** Client admin lié au token Sanctum (parité $_SESSION['admin_id']). */
    private function adminId(Request $request): ?int
    {
        $user = $request->user('sanctum');
        if (! $user) {
            return null;
        }
        $client = DB::table('clients')->where('email', $user->email)->first();

        return $client ? (int) $client->id : null;
    }

    private function adminEmail(Request $request): string
    {
        return (string) ($request->user('sanctum')?->email ?? '');
    }

    /** Déverrouillage actif (< 10 min) — parité $_SESSION['template_edit_unlocked']. */
    private function isUnlocked(?int $adminId): bool
    {
        if ($adminId === null) {
            return false;
        }
        $unlockedAt = (int) Cache::get("template_edit_unlocked_{$adminId}", 0);

        return $unlockedAt > 0 && (time() - $unlockedAt) <= self::UNLOCK_TTL;
    }
}
