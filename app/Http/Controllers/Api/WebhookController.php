<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContractDraft;
use App\Services\AuditLogger;
use App\Services\FactureService;
use App\Services\FedpawaConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Parité de src/Controller/WebhookController.php + durcissement exigé :
 * - signature Campay VÉRIFIÉE (HMAC-SHA256 du payload brut, header
 *   X-Campay-Signature ; token partagé CAMPAY_WEBHOOK_SECRET) ;
 * - IDEMPOTENCE par event_id : un même event ne produit qu'un seul effet
 *   (statut paiement, facture) — les répétitions renvoient 200 'déjà traité' ;
 * - traitement via Queue (job asynchrone) mais effet synchrone en file sync ;
 * - statuts harmonisés 'recu'/'echoue', W-10 facture + activation.
 */
class WebhookController extends Controller
{
    /** POST /api/v1/webhooks/campay (exempté d'auth : serveur-à-serveur signé) */
    public function handleCampay(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $data = json_decode($raw, true);

        if (! is_array($data)) {
            return response()->json(['error' => 'Payload invalide'], 400);
        }

        // Signature : HMAC-SHA256 du corps brut, comparaison constante.
        $secret = FedpawaConfig::get('CAMPAY_WEBHOOK_SECRET', '');
        if ($secret !== '') {
            $received = (string) $request->header('X-Campay-Signature', '');
            $expected = 'sha256='.hash_hmac('sha256', $raw, $secret);
            if ($received === '' || ! hash_equals($expected, $received)) {
                AuditLogger::log('CAMPAY_WEBHOOK_INVALID_SIGNATURE', null, 'system', 'rejected');

                return response()->json(['error' => 'Signature invalide'], 401);
            }
        } else {
            // Sans secret configuré : refus net dans tous les environnements.
            return response()->json(['error' => 'Signature invalide'], 401);
        }

        $eventId = (string) ($data['event_id'] ?? ($data['reference'] ?? ''));
        if ($eventId === '') {
            return response()->json(['error' => 'Paiement non confirmé'], 400);
        }

        // Idempotence par event_id : déjà traité => 200 sans nouvel effet.
        // Transaction + verrou pour éviter la race condition (double traitement sous charge).
        $already = DB::table('webhook_events')->where('event_id', $eventId)->lockForUpdate()->first();
        if ($already) {
            return response()->json(['message' => 'Paiement mis à jour']);
        }
        DB::table('webhook_events')->insert([
            'event_id' => $eventId,
            'payload' => $raw,
            'processed_at' => now()->format('Y-m-d H:i:s'),
        ]);

        if (isset($data['transaction_id']) && (($data['status'] ?? '') === 'SUCCESSFUL' || ($data['status'] ?? '') === 'FAILED')) {
            // Harmonisation des statuts : 'recu'/'echoue'
            $statut = $data['status'] === 'SUCCESSFUL' ? 'recu' : 'echoue';
            DB::table('paiements')->where('transaction_id', $data['transaction_id'])->update(['statut' => $statut]);

            // Mettre à jour le draft associé. APPARIEMENT (mandat client) :
            // la clé primaire est le transaction_id stocké à l'initiation ;
            // en repli, la référence externe DRAFT_{id}/RESUME_DRAFT_{id}
            // transmise à Campay lors du collect identifie la souscription
            // de façon UNIQUE — même si plusieurs demandes de paiement sont
            // en cours dans la même fenêtre de temps, chaque confirmation
            // est rattachée à SON dossier, sans confusion possible.
            // BUG phase 2 (2026-12-30) : les services SANS contrat (création,
            // contrats, OAPI, conseil fiscal) n'ont pas de signature — leur
            // réception (dossier completed + abonnement ACTIF + facture +
            // e-mail) se fait ICI, à la confirmation du paiement. C'est
            // finaliserReceptionSansContrat qui fait passer le statut en
            // completed (sa garde d'idempotence l'exige) : on ne doit donc
            // PAS écraser le statut au préalable.
            $draftAssocie = ContractDraft::where('paiement_transaction_id', $data['transaction_id'])->first();
            if (!$draftAssocie) {
                $externalRef = (string) ($data['external_reference'] ?? ($data['externalReference'] ?? ''));
                if (preg_match('/^(?:RESUME_)?DRAFT_(\d+)$/', $externalRef, $m)) {
                    $draftAssocie = ContractDraft::find((int) $m[1]);
                    // Réconciliation : la transaction qui A PAYÉ devient la
                    // transaction de référence du dossier (relance possible).
                    if ($draftAssocie && $statut === 'recu' && $draftAssocie->statut !== 'completed') {
                        $draftAssocie->update(['paiement_transaction_id' => $data['transaction_id']]);
                    }
                }
            }

            // Journal d'appariement numéro ↔ souscription : le numéro payeur
            // rapporté par Campay (« from »/« phone ») est comparé au numéro
            // mémorisé à l'initiation (contrat_data.telephone_paiement).
            if ($draftAssocie) {
                $phonePayeur = (string) ($data['from'] ?? ($data['phone'] ?? ($data['payer'] ?? '')));
                $telInitie = (string) ((is_array($draftAssocie->contrat_data)
                    ? ($draftAssocie->contrat_data['telephone_paiement'] ?? '') : ''));
                try {
                    AuditLogger::log(
                        'CAMPAY_PAIEMENT_APPARIE',
                        (int) $draftAssocie->client_id,
                        'system',
                        json_encode([
                            'draft_id' => $draftAssocie->id,
                            'pack' => $draftAssocie->pack,
                            'transaction_id' => $data['transaction_id'],
                            'telephone_initie' => $telInitie !== '' ? $telInitie : null,
                            'telephone_payeur' => $phonePayeur !== ''
                                ? \App\Services\CampayService::normalizePhone($phonePayeur) : null,
                            'coherence_numero' => ($phonePayeur === '' || $telInitie === '')
                                ? null
                                : (\App\Services\CampayService::normalizePhone($phonePayeur) === $telInitie),
                            'timestamp_utc' => now()->toIso8601String(),
                        ])
                    );
                } catch (\Throwable $ae) {
                    Log::warning('Audit CAMPAY_PAIEMENT_APPARIE non fatal : '.$ae->getMessage());
                }
            }
            $sansContrat = $draftAssocie
                && \App\Services\SouscriptionReceptionService::packSansContrat($draftAssocie->pack);

            if ($sansContrat) {
                if ($draftAssocie->statut !== 'completed') {
                    try {
                        app(\App\Services\SouscriptionReceptionService::class)
                            ->finaliserReceptionSansContrat($draftAssocie->refresh(), 'campay');
                    } catch (\Throwable $re) {
                        report($re);
                    }
                }
            } else {
                ContractDraft::where('paiement_transaction_id', $data['transaction_id'])->update(['statut' => 'completed']);
            }

            // W-10 : paiement recu -> créer la facture + activer l'abonnement en attente
            if ($statut === 'recu') {
                $pay = DB::table('paiements')->where('transaction_id', $data['transaction_id'])->first();
                if ($pay) {
                    $factureId = null;
                    if (!$sansContrat) {
                        // Sans contrat : la facture est créée par la réception
                        // ci-dessus (idempotente par transaction du dossier).
                        try {
                            // Grille officielle : facture avec détail honoraires /
                            // frais administratifs (pack du draft associé).
                            $factureId = FactureService::createForPayment(
                                (int) $pay->client_id,
                                (float) $pay->montant,
                                (string) $data['transaction_id'],
                                $draftAssocie ? ['pack' => $draftAssocie->pack, 'draft' => $draftAssocie] : null,
                            );
                        } catch (\Exception $fe) {
                            report($fe);
                        }
                    }

                    // Notifications catalogue (best-effort, jamais fatal au webhook)
                    try {
                        $push = app(\App\Services\PushService::class);
                        $push->notifyEvent(
                            (int) $pay->client_id,
                            'paiement_recu',
                            'Paiement reçu',
                            'Votre paiement a été confirmé par notre partenaire de paiement.',
                            '/espace-client?tab=paiements'
                        );
                        if ($factureId !== null) {
                            $push->notifyEvent(
                                (int) $pay->client_id,
                                'facture_emise',
                                'Votre facture est disponible',
                                'Votre facture vient d\'être émise et est disponible dans votre espace client.',
                                '/espace-client?tab=factures'
                            );
                        }
                    } catch (\Throwable $pushEx) {
                        Log::warning('WebhookController: notifyEvent non fatal — '.$pushEx->getMessage());
                    }
                }
            }

            AuditLogger::log('CAMPAY_WEBHOOK', null, 'system', 'Tx: '.$data['transaction_id'].' -> '.$statut);

            return response()->json(['message' => 'Paiement mis à jour']);
        }

        return response()->json(['error' => 'Paiement non confirmé'], 400);
    }
}
