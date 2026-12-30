<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Fil de discussion des tickets support (mandat 2026-12-31).
 *
 * Le message initial d'un ticket reste tickets_support.message (racine du
 * fil) ; chaque réponse — admin ou client — est une ligne ticket_messages
 * dont in_reply_to_id désigne le message auquel elle répond (null = réponse
 * au message initial du ticket). Les deux côtés affichent, AVANT le contenu
 * de chaque réponse, une citation du message auquel elle répond.
 */
class TicketThreadService
{
    /**
     * Attache le fil de discussion (clé 'messages') à un tableau de tickets
     * indexé par identifiant — une seule requête pour tous les tickets.
     * Chaque message : {id, sender_type, sender_id, content, in_reply_to_id, created_at}.
     *
     * @param array<int, array> $ticketsById tickets par référence — modifiés sur place
     */
    public static function attachThreads(array &$ticketsById): void
    {
        if (empty($ticketsById)) {
            return;
        }

        $rows = DB::table('ticket_messages')
            ->whereIn('ticket_id', array_keys($ticketsById))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'ticket_id', 'sender_type', 'sender_id', 'content', 'in_reply_to_id', 'created_at']);

        foreach ($rows as $r) {
            $tid = (int) $r->ticket_id;
            if (! isset($ticketsById[$tid])) {
                continue;
            }
            $ticketsById[$tid]['messages'][] = [
                'id' => (int) $r->id,
                'sender_type' => (string) $r->sender_type,
                'sender_id' => $r->sender_id !== null ? (int) $r->sender_id : null,
                'content' => (string) $r->content,
                'in_reply_to_id' => $r->in_reply_to_id !== null ? (int) $r->in_reply_to_id : null,
                'created_at' => (string) $r->created_at,
            ];
        }
    }

    /**
     * Valide qu'un identifiant de référence désigne bien un message du fil
     * du ticket indiqué — sinon 422 (fail-fast : le front n'envoie que des
     * identifiants issus de la conversation affichée).
     */
    public static function assertInReplyTo(?int $inReplyToId, int $ticketId): void
    {
        if ($inReplyToId === null || $inReplyToId <= 0) {
            return;
        }
        $exists = DB::table('ticket_messages')
            ->where('id', $inReplyToId)
            ->where('ticket_id', $ticketId)
            ->exists();
        if (! $exists) {
            abort(response()->json([
                'error' => 'Message de référence introuvable pour ce ticket',
            ], 422));
        }
    }

    /**
     * Ajoute une réponse au fil d'un ticket.
     * Le contenu est échappé (parité SupportController::store) et le statut
     * du ticket redevient « open » quand c'est le client qui relance.
     */
    public static function addReply(
        int $ticketId,
        string $senderType,
        ?int $senderId,
        string $content,
        ?int $inReplyToId,
    ): int {
        $now = now()->format('Y-m-d H:i:s');
        $id = DB::table('ticket_messages')->insertGetId([
            'ticket_id' => $ticketId,
            'sender_type' => $senderType,
            'sender_id' => $senderId,
            'content' => htmlspecialchars(trim($content)),
            'in_reply_to_id' => $inReplyToId,
            'created_at' => $now,
        ]);

        // Une relance client rouvre le ticket côté file admin.
        if ($senderType === 'client') {
            DB::table('tickets_support')->where('id', $ticketId)->update([
                'statut' => 'open',
            ]);
        }

        return $id;
    }
}
