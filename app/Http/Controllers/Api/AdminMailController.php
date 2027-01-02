<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MailEnvoye;
use App\Models\MailRecu;
use App\Models\UserCategory;
use App\Services\AuditLogger;
use App\Services\ImapMailService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use App\Mail\EventMail;

/**
 * CONTRAT-MAIL.md §2 — API admin de la boîte de réception (R3-A) :
 * routes sous /api/v1/admin/mails, garde auth:sanctum + CheckAdminRole
 * (401 non authentifié, 403 non admin).
 *
 * - GET  /admin/mails?lu=&recherche=&page=&par_page=  → liste antichronologique paginée + meta
 * - GET  /admin/mails/count                          → {total, non_lus} (badge)
 * - GET  /admin/mails/{id}                           → détail (corps texte + HTML, pièces jointes)
 * - POST /admin/mails/{id}/lu                        → marquer comme lu
 * - POST /admin/mails/tout-lu                        → tout marquer comme lu
 */
class AdminMailController extends Controller
{
    public function __construct(private NotificationService $notifier) {}

    // =========================================================
    // Comptes d'expédition (mandat 2026-12-31) : l'administrateur peut
    // basculer sa boîte entre le compte Administrateur (1) et le compte
    // Support (2) — réception, envoi, réponses et « envoyés » suivent
    // le compte actif.
    // =========================================================

    /** Adresse + nom d'expédition d'un compte (1 = admin, 2 = support). */
    public static function adresseCompte(int $compte): array
    {
        // Correction prod 2026-12-31 (#7-D-A) : le compte Administrateur
        // lit désormais sa clé dédiée mail.compte_admin (RESEND_ADMIN_MAIL
        // → mme.law@fedpawa.com) — avant, il retombait sur la From globale
        // MAIL_FROM_ADDRESS (= contact@fedpawa.com, l'adresse du support !).
        if ($compte === 2) {
            return [
                'adresse' => (string) config('mail.compte_support.address', 'contact@fedpawa.com'),
                'nom' => (string) config('mail.compte_support.name', 'FEDPAWA Support'),
            ];
        }

        return [
            'adresse' => (string) config('mail.compte_admin.address', 'mme.law@fedpawa.com'),
            'nom' => (string) config('mail.compte_admin.name', 'FEDPAWA Administrateur'),
        ];
    }

    /** Liste descriptif des deux comptes (badge + sélecteur front). */
    public static function listeComptes(): array
    {
        return [
            ['id' => 1, 'role' => 'admin', 'label' => 'Administrateur', 'adresse' => self::adresseCompte(1)['adresse']],
            ['id' => 2, 'role' => 'support', 'label' => 'Support', 'adresse' => self::adresseCompte(2)['adresse']],
        ];
    }

    /**
     * GET /api/v1/admin/mails/provider — fournisseur d'envoi actif
     * (bascule Resend / Private Email via mail.env MAIL_MAILER)
     * + les deux comptes d'expédition de la boîte (admin / support).
     */
    public function provider(): JsonResponse
    {
        return response()->json([
            'driver' => (string) config('mail.default'),
            'from' => (string) config('mail.from.address'),
            'from_name' => (string) config('mail.from.name'),
            'resend_actif' => (string) config('mail.default') === 'resend',
            'comptes' => self::listeComptes(),
        ]);
    }
    /** Ressource liste (sans les gros corps). */
    private function resourceResume(MailRecu $m): array
    {
        return [
            'id' => $m->id,
            'resend_email_id' => $m->resend_email_id,
            'expediteur' => $m->expediteur,
            'destinataires' => $m->destinataires,
            'sujet' => $m->sujet,
            'recu_le' => $m->recu_le?->toIso8601String(),
            'lu' => (bool) $m->lu,
            'nb_pieces_jointes' => count($m->pieces_jointes ?? []),
            'categorie' => $m->categorie?->nom,
            'categorie_couleur' => $m->categorie?->couleur,
        ];
    }

    /** GET /api/v1/admin/mails — liste antichronologique paginée + filtres.
     *
     * ?compte=1|2 : mails reçus du compte choisi (imap_account). Le compte
     * administrateur inclut aussi les mails importés sans compte IMAP
     * (webhook Resend, historiques). */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'lu' => ['nullable', 'boolean'],
            'recherche' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
            'par_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'compte' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $query = MailRecu::orderByDesc('recu_le')->orderByDesc('id');
        if ($request->has('lu') && $request->query('lu') !== null && $request->query('lu') !== '') {
            $query->where('lu', filter_var($request->query('lu'), FILTER_VALIDATE_BOOLEAN));
        }
        if ($recherche = trim((string) $request->query('recherche', ''))) {
            $query->where(function ($q) use ($recherche) {
                $q->where('expediteur', 'like', '%'.$recherche.'%')
                    ->orWhere('sujet', 'like', '%'.$recherche.'%');
            });
        }
        // Mandat 2026-12-31 : boîte par compte — le compte 2 (support)
        // ne voit que ses mails IMAP ; le compte 1 (admin) garde aussi
        // les mails importés historiques (sans imap_account).
        if ($request->has('compte') && $request->query('compte') !== null && $request->query('compte') !== '') {
            $compte = (int) $request->query('compte');
            if ($compte === 2) {
                $query->where('imap_account', 2);
            } else {
                $query->where(function ($q) {
                    $q->where('imap_account', 1)->orWhereNull('imap_account');
                });
            }
        }

        $parPage = (int) $request->query('par_page', 20);
        $paginator = $query->paginate($parPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json([
            'data' => collect($paginator->items())->map(fn (MailRecu $m) => $this->resourceResume($m))->all(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'par_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'derniere_page' => $paginator->lastPage(),
            ],
        ]);
    }

    /** GET /api/v1/admin/mails/count — badge {total, non_lus} du compte actif. */
    public function count(Request $request): JsonResponse
    {
        $request->validate([
            'compte' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $qTotal = MailRecu::query();
        $qNonLus = MailRecu::where('lu', false);
        if ($request->query('compte') !== null && $request->query('compte') !== '') {
            if ((int) $request->query('compte') === 2) {
                $qTotal->where('imap_account', 2);
                $qNonLus->where('imap_account', 2);
            } else {
                $qTotal->where(function ($q) {
                    $q->where('imap_account', 1)->orWhereNull('imap_account');
                });
                $qNonLus->where(function ($q) {
                    $q->where('imap_account', 1)->orWhereNull('imap_account');
                });
            }
        }

        return response()->json([
            'total' => (clone $qTotal)->count(),
            'non_lus' => $qNonLus->count(),
        ]);
    }

    /** GET /api/v1/admin/mails/{id} — détail complet. */
    public function show(int $id): JsonResponse
    {
        $mail = MailRecu::find($id);
        if (! $mail) {
            return response()->json(['error' => 'Mail introuvable'], 404);
        }

        return response()->json([
            'mail' => array_merge($this->resourceResume($mail), [
                'type' => 'recu',
                'copie' => $mail->copie,
                'corps_texte' => $mail->corps_texte,
                'corps_html' => $mail->corps_html,
                'pieces_jointes' => $mail->pieces_jointes,
                'message_id' => $mail->message_id,
                'cree_le' => $mail->created_at?->toIso8601String(),
                'modifie_le' => $mail->updated_at?->toIso8601String(),
            ]),
        ]);
    }

    /** GET /api/v1/admin/mails/envoyes/{id} — détail complet d'un mail ENVOYÉ.
     * (Correction #10 : les envoyés vivent dans mails_envoyes, pas mails_recus —
     * le clic ouvrait le mauvais modèle → « Impossible d'afficher le contenu ».) */
    public function envoyeDetail(int $id): JsonResponse
    {
        $mail = MailEnvoye::find($id);
        if (! $mail) {
            return response()->json(['error' => 'Mail envoyé introuvable'], 404);
        }

        return response()->json([
            'mail' => [
                'id' => $mail->id,
                'type' => 'envoye',
                'expediteur' => $mail->expediteur,
                'compte' => (int) ($mail->compte ?? 1),
                'destinataire' => $mail->destinataire,
                'copie' => $mail->copie ?? [],
                'sujet' => $mail->sujet,
                'statut' => $mail->statut,
                'est_envoye' => $mail->estEnvoye,
                'est_echec' => $mail->estEchec,
                'erreur' => $mail->erreur,
                'corps_texte' => $mail->corps_texte,
                'corps_html' => $mail->corps_html,
                'pieces_jointes' => $mail->pieces_jointes ?? [],
                'envoye_le' => $mail->envoye_le?->toIso8601String(),
                'cree_le' => $mail->created_at?->toIso8601String(),
            ],
        ]);
    }

    /** POST /api/v1/admin/mails/{id}/lu — marquer comme lu (base + IMAP). */
    public function marquerLu(int $id): JsonResponse
    {
        $mail = MailRecu::find($id);
        if (! $mail) {
            return response()->json(['error' => 'Mail introuvable'], 404);
        }
        $mail->lu = true;
        $mail->save();

        // Sync IMAP bidirectionnelle : marquer comme lu sur le serveur
        if ($mail->imap_account && $mail->imap_uid) {
            $imap = app(ImapMailService::class);
            $imap->markAsSeen($mail->imap_account, $mail->imap_uid);
        }

        return response()->json(['mail' => $this->resourceResume($mail)]);
    }

    /** POST /api/v1/admin/mails/tout-lu — tout marquer comme lu (compte actif). */
    public function toutLu(Request $request): JsonResponse
    {
        $request->validate([
            'compte' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $q = MailRecu::where('lu', false);
        if ($request->query('compte') !== null && $request->query('compte') !== '') {
            if ((int) $request->query('compte') === 2) {
                $q->where('imap_account', 2);
            } else {
                $q->where(function ($qq) {
                    $qq->where('imap_account', 1)->orWhereNull('imap_account');
                });
            }
        }
        $n = $q->update(['lu' => true]);

        return response()->json(['marques_lus' => $n]);
    }

    /** PATCH /api/v1/admin/mails/{id}/categorie — affecter une catégorie à un mail reçu (drag & drop). */
    public function updateCategorie(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'categorie_id' => 'nullable|exists:user_categories,id',
        ]);

        $mail = MailRecu::find($id);
        if (!$mail) {
            return response()->json(['error' => 'Mail non trouvé'], 404);
        }

        $mail->categorie_id = $request->categorie_id;
        $mail->save();

        return response()->json([
            'id' => $mail->id,
            'categorie_id' => $mail->categorie_id,
            'categorie' => $mail->categorie?->nom,
            'categorie_couleur' => $mail->categorie?->couleur,
        ]);
    }

    /** Récupère l'ID de la catégorie par défaut (première catégorie système, sinon la première catégorie). */
    public static function getDefaultCategoryId(): ?int
    {
        $cat = UserCategory::where('est_systeme', true)->first();
        if ($cat) {
            return $cat->id;
        }
        return UserCategory::first()?->id;
    }

    /** DELETE /api/v1/admin/mails/{id} — supprimer un mail reçu (base + IMAP). */
    public function destroy(int $id): JsonResponse
    {
        $mail = MailRecu::find($id);
        if (! $mail) {
            return response()->json(['error' => 'Mail introuvable'], 404);
        }

        // Sync IMAP bidirectionnelle : marquer comme supprimé sur le serveur
        if ($mail->imap_account && $mail->imap_uid) {
            $imap = app(ImapMailService::class);
            $imap->markAsDeleted($mail->imap_account, $mail->imap_uid);
        }

        $mail->delete();

        return response()->json(['message' => 'Mail supprimé']);
    }

    // =========================================================
    // ENVOI DE NOUVEAUX E-MAILS DEPUIS L'ADMIN
    // =========================================================

    /**
     * GET /api/v1/admin/mails/segments — segments de ciblage des destinataires
     * (mandat 2026-12 : tous / souscrit ≥1 service / souscrit ce mois / nouveaux
     * comptes / par service). Utilisé par le composer de l'espace mail admin.
     */
    public function segments(): JsonResponse
    {
        $moisDebut = now()->startOfMonth();
        $prefixesService = [
            'service_domiciliation' => ['national-', 'international-'],
            'service_creation' => ['creation-'],
            'service_fiscalite' => ['fiscalite-'],
            'service_oapi' => ['oapi-'],
            'service_contrats' => ['contrats-'],
        ];

        $libelles = [
            'tous' => 'Tous les utilisateurs',
            'souscrit' => 'Ont souscrit à au moins un service',
            'souscrit_mois' => 'Ont souscrit un service ce mois-ci',
            'nouveaux_mois' => 'Comptes créés ce mois-ci',
            'service_domiciliation' => 'Souscripteurs Domiciliation',
            'service_creation' => 'Souscripteurs Création d\'entreprise',
            'service_fiscalite' => 'Souscripteurs Fiscalité',
            'service_oapi' => 'Souscripteurs OAPI',
            'service_contrats' => 'Souscripteurs Contrats',
        ];

        $comptes = [];
        $comptes['tous'] = DB::table('clients')->whereNull('deleted_at')->count();
        $comptes['souscrit'] = DB::table('clients')->whereNull('deleted_at')->whereIn('id', DB::table('abonnements')->select('client_id'))->count();
        $comptes['souscrit_mois'] = DB::table('clients')->whereNull('deleted_at')->whereIn('id', DB::table('abonnements')->where('date_debut', '>=', $moisDebut)->select('client_id'))->count();
        $comptes['nouveaux_mois'] = DB::table('clients')->whereNull('deleted_at')->where('created_at', '>=', $moisDebut)->count();
        foreach ($prefixesService as $seg => $prefixes) {
            $comptes[$seg] = DB::table('clients')->whereNull('deleted_at')->whereIn('id', DB::table('abonnements')->where(function ($qq) use ($prefixes) {
                foreach ($prefixes as $p) {
                    $qq->orWhere('pack', 'like', $p.'%');
                }
            })->select('client_id'))->count();
        }

        $segments = [];
        foreach ($libelles as $id => $label) {
            $segments[] = ['id' => $id, 'label' => $label, 'count' => (int) $comptes[$id]];
        }

        return response()->json(['segments' => $segments]);
    }

    /**
     * Résout un segment en liste d'e-mails clients (max 500 envois par campagne).
     */
    private function emailsDuSegment(string $segment): array
    {
        $moisDebut = now()->startOfMonth();
        $q = DB::table('clients')->whereNull('deleted_at')->select('email');
        switch ($segment) {
            case 'souscrit':
                $q->whereIn('id', DB::table('abonnements')->select('client_id'));
                break;
            case 'souscrit_mois':
                $q->whereIn('id', DB::table('abonnements')->where('date_debut', '>=', $moisDebut)->select('client_id'));
                break;
            case 'nouveaux_mois':
                $q->where('created_at', '>=', $moisDebut);
                break;
            case 'service_domiciliation':
                $q->whereIn('id', DB::table('abonnements')->where(function ($qq) {
                    $qq->where('pack', 'like', 'national-%')->orWhere('pack', 'like', 'international-%');
                })->select('client_id'));
                break;
            case 'service_creation':
                $q->whereIn('id', DB::table('abonnements')->where('pack', 'like', 'creation-%')->select('client_id'));
                break;
            case 'service_fiscalite':
                $q->whereIn('id', DB::table('abonnements')->where('pack', 'like', 'fiscalite-%')->select('client_id'));
                break;
            case 'service_oapi':
                $q->whereIn('id', DB::table('abonnements')->where('pack', 'like', 'oapi-%')->select('client_id'));
                break;
            case 'service_contrats':
                $q->whereIn('id', DB::table('abonnements')->where('pack', 'like', 'contrats-%')->select('client_id'));
                break;
            case 'tous':
                break;
            default:
                return [];
        }
        return array_values(array_unique(array_filter(array_map(
            fn ($r) => trim((string) $r->email),
            $q->limit(500)->get()->all()
        ))));
    }

    /** POST /api/v1/admin/mails — envoyer un nouveau mail (admin).
     *
     * « compte » (1 = administrateur, 2 = support, défaut 1) : l'e-mail
     * part de l'adresse du compte choisi — l'admin peut écrire depuis le
     * compte support sans quitter sa session (mandat 2026-12-31). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'destinataire' => ['required_without_all:segment,destinataires', 'nullable', 'email', 'max:255'],
            'destinataires' => ['nullable', 'array', 'max:500'],
            'destinataires.*' => ['email', 'max:255'],
            'segment' => ['nullable', 'string', 'max:64'],
            'copie' => ['nullable', 'array'],
            'copie.*' => ['email', 'max:255'],
            'sujet' => ['required', 'string', 'max:255'],
            'corps_html' => ['nullable', 'string'],
            'corps_texte' => ['nullable', 'string'],
            'pieces_jointes' => ['nullable', 'array'],
            'pieces_jointes.*' => ['string', 'max:500'],
            'compte' => ['nullable', 'integer', 'in:1,2'],
        ]);

        // Résolution des destinataires : segment > liste > e-mail unique.
        $segment = $validated['segment'] ?? null;

        // Mandat partenaire 2027-01-01 : les restrictions d'envoi ne
        // s'appliquent qu'au partenaire (l'admin reste libre) :
        //  - envoi de masse par segment → permission « mail_segments » ;
        //  - identité d'expédition Administrateur (mme.law@) → permission
        //    « mail_compte_admin » (défaut : partenaire limité au Support).
        $actorRole = \App\Http\Middleware\CheckRole::roleOf($request->user('sanctum'));
        $estPartenaire = $actorRole === 'partenaire';
        if ($estPartenaire && $segment !== null && ! \App\Services\PartenairePermissions::autorise('mail_segments')) {
            return response()->json([
                'error' => 'L\'envoi de masse (segments) est désactivé pour les partenaires. Contactez l\'administrateur.',
            ], 403);
        }

        // Compte d'expédition : administrateur (défaut) ou support.
        $compte = (int) ($validated['compte'] ?? 1) === 2 ? 2 : 1;
        if ($estPartenaire && $compte === 1 && ! \App\Services\PartenairePermissions::autorise('mail_compte_admin')) {
            return response()->json([
                'error' => 'L\'envoi depuis le compte Administrateur est désactivé pour les partenaires. Utilisez le compte Support.',
            ], 403);
        }
        $exp = self::adresseCompte($compte);
        $expediteur = $exp['adresse'];
        $nomExpediteur = $exp['nom'];

        // Résolution effective des destinataires (après gardes partenaire).
        $emails = [];
        if ($segment) {
            $emails = $this->emailsDuSegment($segment);
            if (empty($emails)) {
                return response()->json([
                    'error' => 'Segment vide',
                    'detail' => "Aucun destinataire ne correspond au segment « {$segment} ».",
                ], 422);
            }
        } elseif (! empty($validated['destinataires'])) {
            $emails = array_values(array_unique($validated['destinataires']));
        } else {
            $emails = [$validated['destinataire']];
        }

        $destinatairePrincipal = $emails[0];

        // Un enregistrement MailEnvoye par destinataire (traçabilité),
        // UN SEUL envoi groupé (->to(array)) via le mailer actif
        // (Resend API ou SMTP Private Email selon MAIL_MAILER).
        $mailsEnvoyes = collect($emails)->map(fn ($email) => MailEnvoye::create([
            'expediteur' => $expediteur,
            'compte' => $compte,
            'destinataire' => $email,
            'copie' => $validated['copie'] ?? [],
            'sujet' => $validated['sujet'],
            // Correction prod 2026-12-31 (#7-D-D) : champs nullable — sans
            // « ?? null », une clé absente de $validated levait « Undefined
            // array key » (500) à l'envoi sans corps HTML.
            'corps_texte' => $validated['corps_texte'] ?? null,
            'corps_html' => $validated['corps_html'] ?? null,
            'pieces_jointes' => $validated['pieces_jointes'] ?? [],
            'statut' => 'en_attente',
        ]));

        try {
            $sujetComplet = $validated['sujet'];
            $html = $validated['corps_html'] ?? nl2br(e($validated['corps_texte'] ?? ''));
            $texte = $validated['corps_texte'] ?? strip_tags($validated['corps_html'] ?? '');

            Mail::to($emails)
                ->cc($validated['copie'] ?? [])
                ->send((new EventMail(
                    'admin_courrier_sortant',
                    $sujetComplet,
                    'emails.admin_courrier_sortant',
                    [
                        'expediteur' => $expediteur,
                        'nom_expediteur' => $nomExpediteur,
                        'destinataire' => $destinatairePrincipal,
                        'sujet' => $sujetComplet,
                        'corps_html' => $html,
                        'corps_texte' => $texte,
                        // Bug « PJ non reçues » : transmettre les URL au
                        // mailable — EventMail::build() les attache au mail
                        // (disque public ou URL absolue).
                        'pieces_jointes' => $validated['pieces_jointes'] ?? [],
                        'date_envoi' => now()->format('d/m/Y H:i'),
                        'lien_espace_client' => config('app.url', 'https://www.fedpawa.com').'/admin/mails',
                    ]
                ))->from($expediteur, $nomExpediteur));

            $mailsEnvoyes->each->update(['statut' => 'envoye', 'envoye_le' => now()]);

            AuditLogger::log('ADMIN_MAIL_SENT', $mailsEnvoyes->first()->id, 'admin', 'À: '.count($emails).' destinataire(s)'.($segment ? " (segment {$segment})" : ''));

            return response()->json([
                'message' => count($emails) > 1
                    ? 'E-mail envoyé à '.count($emails).' destinataires avec succès'
                    : 'E-mail envoyé avec succès',
                'total' => count($emails),
                'mail' => [
                    'id' => $mailsEnvoyes->first()->id,
                    'destinataire' => $destinatairePrincipal,
                    'sujet' => $validated['sujet'],
                    'statut' => 'envoye',
                    'envoye_le' => now()->toIso8601String(),
                ],
            ], 201);
        } catch (\Throwable $e) {
            $mailsEnvoyes->each->update([
                'statut' => 'echec',
                'erreur' => $e->getMessage(),
            ]);

            Log::warning('AdminMailController: échec envoi mail vers '.count($emails).' destinataire(s) : '.$e->getMessage());

            return response()->json([
                'error' => 'Échec de l\'envoi de l\'e-mail',
                'detail' => config('app.debug') ? $e->getMessage() : 'Vérifiez la configuration SMTP.',
            ], 500);
        }
    }

    /** POST /api/v1/admin/mails/upload-piece-jointe — uploader une pièce jointe. */
    public function uploadPieceJointe(Request $request): JsonResponse
    {
        $request->validate([
            'fichier' => ['required', 'file', 'max:10240'], // 10 Mo max
        ]);

        $fichier = $request->file('fichier');
        $nomOriginal = $fichier->getClientOriginalName();
        $nomStockage = uniqid('pj_', true) . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $nomOriginal);
        $chemin = $fichier->storeAs('mail-attachments', $nomStockage, 'public');

        $url = Storage::url($chemin);

        return response()->json([
            'url' => $url,
            'nom' => $nomOriginal,
            'type' => $fichier->getMimeType(),
            'taille' => $fichier->getSize(),
        ], 201);
    }

    /** POST /api/v1/admin/mails/{id}/replier — répondre à un mail reçu.
     *
     * « compte » (1 = administrateur, 2 = support, défaut 1) : la réponse
     * part de l'adresse du compte choisi (mandat 2026-12-31). */
    public function reply(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'corps_html' => ['nullable', 'string'],
            'corps_texte' => ['nullable', 'string'],
            'sujet' => ['sometimes', 'string', 'max:255'],
            'pieces_jointes' => ['nullable', 'array'],
            'pieces_jointes.*' => ['string', 'max:500'],
            'compte' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $mailRecu = MailRecu::find($id);
        if (! $mailRecu) {
            return response()->json(['error' => 'Mail introuvable'], 404);
        }

        // Compte d'expédition : administrateur (défaut) ou support.
        $compte = $request->integer('compte', 1) === 2 ? 2 : 1;
        $exp = self::adresseCompte($compte);
        $expediteur = $exp['adresse'];
        $nomExpediteur = $exp['nom'];
        $sujetReponse = $request->string('sujet')
            ?? ('Re: '.$mailRecu->sujet);

        $destinataire = is_array($mailRecu->expediteur) ? ($mailRecu->expediteur[0] ?? '') : $mailRecu->expediteur;
        // extraire l'adresse email si format "Nom <email>"
        if (preg_match('/<([^>]+)>/', $destinataire, $m)) {
            $destinataire = $m[1];
        }

        $mailEnvoye = MailEnvoye::create([
            'expediteur' => $expediteur,
            'compte' => $compte,
            'destinataire' => $destinataire,
            'copie' => [],
            'sujet' => $sujetReponse,
            'corps_texte' => $request->string('corps_texte'),
            'corps_html' => $request->string('corps_html'),
            'pieces_jointes' => $request->validated('pieces_jointes') ?? [],
            'statut' => 'en_attente',
        ]);

        try {
            // $request->string() renvoie un Stringable (jamais null) : le
            // « ?? » historique ne déclenchait jamais le repli. On utilise
            // input() + filled() pour dériver l'un de l'autre proprement.
            $html = $request->filled('corps_html')
                ? (string) $request->input('corps_html')
                : nl2br(e((string) $request->input('corps_texte', '')));
            $texte = $request->filled('corps_texte')
                ? (string) $request->input('corps_texte')
                : strip_tags((string) $request->input('corps_html', ''));

            Mail::to($destinataire)
                ->send((new EventMail(
                    'admin_reponse_courrier',
                    $sujetReponse,
                    'emails.admin_reponse_courrier',
                    [
                        'expediteur' => $expediteur,
                        'nom_expediteur' => $nomExpediteur,
                        'destinataire' => $destinataire,
                        'sujet_original' => $mailRecu->sujet,
                        'sujet' => $sujetReponse,
                        'corps_html' => $html,
                        'corps_texte' => $texte,
                        'pieces_jointes' => $request->input('pieces_jointes', []),
                        'date_reception_originale' => $mailRecu->recu_le?->format('d/m/Y H:i'),
                        'date_envoi' => now()->format('d/m/Y H:i'),
                        'lien_espace_client' => config('app.url', 'https://www.fedpawa.com').'/admin/mails',
                    ]
                ))->from($expediteur, $nomExpediteur));

            $mailEnvoye->update([
                'statut' => 'envoye',
                'envoye_le' => now(),
            ]);

            AuditLogger::log('ADMIN_MAIL_REPLIED', $mailRecu->id, 'admin', 'Réponse à mail #'.$id.' vers '.$destinataire);

            return response()->json([
                'message' => 'Réponse envoyée avec succès',
                'mail' => [
                    'id' => $mailEnvoye->id,
                    'destinataire' => $mailEnvoye->destinataire,
                    'sujet' => $mailEnvoye->sujet,
                    'statut' => 'envoye',
                    'envoye_le' => $mailEnvoye->envoye_le?->toIso8601String(),
                ],
            ], 201);
        } catch (\Throwable $e) {
            $mailEnvoye->update([
                'statut' => 'echec',
                'erreur' => $e->getMessage(),
            ]);

            Log::warning('AdminMailController: échec réponse mail #'.$id.' : '.$e->getMessage());

            return response()->json([
                'error' => 'Échec de l\'envoi de la réponse',
                'detail' => config('app.debug') ? $e->getMessage() : 'Vérifiez la configuration SMTP.',
            ], 500);
        }
    }

    /** GET /api/v1/admin/mails/envoyes — e-mails envoyés par l'admin.
     *
     * ?compte=1|2 : envois du compte choisi (mandat 2026-12-31). Les
     * enregistrements antérieurs (sans colonne compte) appartiennent au
     * compte 1 (administrateur) par défaut SQL. */
    public function envoyes(Request $request): JsonResponse
    {
        $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'par_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'recherche' => ['nullable', 'string', 'max:200'],
            'statut' => ['nullable', 'string', 'in:en_attente,envoye,echec'],
            'compte' => ['nullable', 'integer', 'in:1,2'],
        ]);

        $query = MailEnvoye::orderByDesc('created_at');
        if ($recherche = trim((string) $request->query('recherche', ''))) {
            $query->where(function ($q) use ($recherche) {
                $q->where('destinataire', 'like', '%'.$recherche.'%')
                    ->orWhere('sujet', 'like', '%'.$recherche.'%');
            });
        }
        if ($statut = $request->query('statut')) {
            $query->where('statut', $statut);
        }
        if ($request->query('compte') !== null && $request->query('compte') !== '') {
            $query->where('compte', (int) $request->query('compte'));
        }

        $parPage = (int) $request->query('par_page', 20);
        $paginator = $query->paginate($parPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json([
            'data' => collect($paginator->items())->map(function (MailEnvoye $m) {
                return [
                    'id' => $m->id,
                    'expediteur' => $m->expediteur,
                    'compte' => (int) ($m->compte ?? 1),
                    'destinataire' => $m->destinataire,
                    'copie' => $m->copie,
                    'sujet' => $m->sujet,
                    'statut' => $m->statut,
                    'est_envoye' => $m->estEnvoye,
                    'est_echec' => $m->estEchec,
                    'erreur' => $m->erreur,
                    'envoye_le' => $m->envoye_le?->toIso8601String(),
                    'cree_le' => $m->created_at?->toIso8601String(),
                ];
            })->all(),
            'meta' => [
                'page' => $paginator->currentPage(),
                'par_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'derniere_page' => $paginator->lastPage(),
            ],
        ]);
    }
}
