<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SupportReplyRequest;
use App\Http\Requests\SupportStoreRequest;
use App\Models\Client;
use App\Services\NotificationService;
use App\Services\TicketThreadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Parité de src/Controller/SupportController.php :
 * - GET  /api/v1/support/tickets : 50 derniers tickets du client connecté ;
 * - POST /api/v1/support         : création ticket (statut 'open') ;
 * - htmlspecialchars conservé (parité source) ;
 * - 401 non authentifié (auth:sanctum).
 *
 * Tables : tickets_support (client_id, sujet, message, statut, created_at,
 * reponse, reponse_at — colonnes réponse présentes côté admin BE-BUSINESS).
 */
class SupportController extends Controller
{
    public function __construct(private NotificationService $notifier) {}

    /** GET /api/v1/support/tickets
     *
     * Chaque ticket embarque son fil de discussion (clé « messages ») :
     * les réponses admin ET client, ordonnées, avec in_reply_to_id —
     * le front affiche, avant chaque réponse, le message auquel elle répond.
     */
    public function myTickets(Request $request): JsonResponse
    {
        $clientId = $this->clientId($request);
        if ($clientId === null) {
            return response()->json(['error' => 'Non autorisé'], 401);
        }

        $tickets = DB::table('tickets_support')
            ->where('client_id', $clientId)
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'sujet', 'type', 'message', 'statut', 'created_at', 'reponse', 'reponse_at'])
            ->map(fn ($r) => (array) $r)
            ->all();

        // Fil de discussion par ticket (une seule requête pour les 50).
        $byId = [];
        foreach ($tickets as $t) {
            $t['messages'] = [];
            $byId[(int) $t['id']] = $t;
        }
        TicketThreadService::attachThreads($byId);

        return response()->json(['tickets' => array_values($byId)]);
    }

    /** POST /api/v1/support/reply — le client répond dans le fil d'un de ses tickets.
     *
     * in_reply_to_id (optionnel) = identifiant du message du fil auquel le
     * client répond ; null = réponse au message initial (le ticket lui-même).
     */
    public function reply(SupportReplyRequest $request): JsonResponse
    {
        $clientId = $this->clientId($request);
        if ($clientId === null) {
            return response()->json(['error' => 'Non autorisé'], 401);
        }

        $ticketId = (int) $request->validated('ticket_id');

        // IDOR : le ticket doit appartenir au client connecté.
        $ticket = DB::table('tickets_support')
            ->where('id', $ticketId)
            ->where('client_id', $clientId)
            ->first();
        if (! $ticket) {
            return response()->json(['error' => 'Ticket introuvable'], 404);
        }

        // La référence doit désigner un message de CE fil.
        TicketThreadService::assertInReplyTo(
            $request->validated('in_reply_to_id') !== null ? (int) $request->validated('in_reply_to_id') : null,
            $ticketId
        );

        try {
            $messageId = TicketThreadService::addReply(
                $ticketId,
                'client',
                $clientId,
                (string) $request->validated('content'),
                $request->validated('in_reply_to_id') !== null ? (int) $request->validated('in_reply_to_id') : null,
            );

            // Alerte e-mail à l'administration (best-effort, jamais fatal).
            try {
                \Illuminate\Support\Facades\Mail::raw(
                    'Le client a répondu au ticket de support #'.$ticketId.' — sujet : '.$ticket->sujet.'.',
                    function ($message) use ($ticketId) {
                        $message->to(config('mail.from.address', 'contact@fedpawa.com'))
                            ->subject('Réponse client au ticket de support #'.$ticketId.' — FEDPAWA');
                    }
                );
            } catch (\Throwable $mailEx) {
                Log::warning('Alerte admin réponse client ticket échouée : '.$mailEx->getMessage());
            }

            return response()->json([
                'message' => 'Réponse envoyée',
                'ticket_id' => $ticketId,
                'message_id' => $messageId,
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    /** POST /api/v1/support */
    public function store(SupportStoreRequest $request): JsonResponse
    {
        $clientId = $this->clientId($request);
        if ($clientId === null) {
            return response()->json(['error' => 'Non autorisé'], 401);
        }

        try {
            $ticketId = DB::table('tickets_support')->insertGetId([
                'client_id' => $clientId,
                'sujet' => htmlspecialchars(trim($request->validated('sujet'))),
                'type' => htmlspecialchars(trim((string) $request->validated('type')) ?: 'general'),
                'message' => htmlspecialchars(trim($request->validated('message'))),
                'statut' => 'open',
                'created_at' => now()->format('Y-m-d H:i:s'),
            ]);

            // E-mail de confirmation au client
            $client = Client::find($clientId);
            if ($client) {
                $this->notifier->sendEventEmail(
                    $client,
                    'ticket_cree',
                    'Votre ticket de support a été reçu — FEDPAWA',
                    'emails.09-ticket-reponse',
                    [
                        'client_nom' => $client->nom,
                        'ticket_id' => $ticketId,
                        'ticket_sujet' => htmlspecialchars(trim($request->validated('sujet'))),
                        'agent_nom' => 'Équipe FEDPAWA',
                        'date_reponse' => now()->format('d/m/Y H:i'),
                        'reponse_extrait' => 'Votre demande a bien été enregistrée. Un conseiller vous répondra sous les plus brefs délais.',
                        'lien_action' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=support',
                    ]
                );
            }

            // E-mail d'alerte à l'administration
            try {
                \Illuminate\Support\Facades\Mail::raw(
                    'Nouveau ticket de support #'.$ticketId.' de '.htmlspecialchars($client?->nom ?? 'Inconnu').' ('.htmlspecialchars($client?->email ?? '').'). Sujet : '.htmlspecialchars(trim($request->validated('sujet'))).'.',
                    function ($message) use ($ticketId) {
                        $message->to(config('mail.from.address', 'contact@fedpawa.com'))
                            ->subject('Nouveau ticket de support #'.$ticketId.' — FEDPAWA');
                    }
                );
            } catch (\Throwable $mailEx) {
                Log::warning('Alerte admin nouveau ticket échouée : '.$mailEx->getMessage());
            }

            return response()->json(['message' => 'Ticket de support envoyé', 'ticket_id' => $ticketId]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Erreur interne'], 500);
        }
    }

    private function clientId(Request $request): ?int
    {
        $user = $request->user();
        if (! $user) {
            return null;
        }
        $client = DB::table('clients')->where('email', $user->email)->first();

        return $client ? (int) $client->id : null;
    }
}
