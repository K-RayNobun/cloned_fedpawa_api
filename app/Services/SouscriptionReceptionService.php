<?php

namespace App\Services;

use App\Mail\EventMail;
use App\Models\Client;
use App\Models\ContractDraft;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * SouscriptionReceptionService — « Réception du service » après signature
 * scellée (mandat 2026-12-21) : la fin du flux de souscription domiciliation.
 *
 * Avant ce service, SEUL l'événement simulé de recette débloquait l'Espace
 * Client (SimulationService::reussiteSignatureSiDue) : une signature RÉELLE
 * (POST /souscription/{id}/sign) laissait le client sans abonnement actif,
 * sans contrat visible, sans facture et sans e-mail de confirmation.
 *
 * finaliserReception() est désormais appelé par les DEUX chemins (signature
 * réelle + événement simulé) et est idempotent :
 *   1. Abonnement ACTIF (activation de l'abonnement en_attente existant du
 *      même pack, sinon création) — source de vérité du déblocage Espace Client ;
 *   2. Contrat signé visible dans l'onglet « Contrats » ;
 *   3. Facture du paiement (onglet « Factures », FactureService idempotent) ;
 *   4. E-mail de confirmation avec le CONTRAT SIGNÉ EN PIÈCE JOINTE ;
 *   5. Notifications push (client + interne FEDPAWA).
 *
 * BUG phase 2 (2026-12-30, revue préventive) : les 4 services SANS contrat
 * (création d'entreprise, rédaction de contrats, OAPI, conseil fiscal) ne
 * passent JAMAIS par la signature — leur « réception du service » doit donc
 * être déclenchée à la CONFIRMATION DU PAIEMENT via
 * finaliserReceptionSansContrat() (mêmes effets, sans contrat signé).
 */
class SouscriptionReceptionService
{
    public function __construct(private PushService $push) {}

    /** Service métier propriétaire du dossier, déduit du code pack.
     *  Miroir du front (PaiementEcran::serviceDepuisPack) : fiscalite- →
     *  conseil fiscal, creation- → création d'entreprise, oapi- → OAPI,
     *  contrats- → rédaction de contrats, sinon domiciliation. */
    public static function serviceDepuisPack(?string $pack): string
    {
        $pack = strtolower(trim((string) $pack));
        if (str_starts_with($pack, 'fiscalite-')) {
            return 'conseil-fiscal';
        }
        if (str_starts_with($pack, 'creation-')) {
            return 'creation-entreprise';
        }
        if (str_starts_with($pack, 'oapi-')) {
            return 'oapi';
        }
        if (str_starts_with($pack, 'contrats-')) {
            return 'contrats';
        }

        return 'domiciliation';
    }

    /** Le pack relève-t-il d'un service SANS contrat (paiement seul) ?
     *  Règle métier phase 2 : seule la domiciliation a un contrat (aperçu +
     *  signature) — les 4 autres services vont directement au paiement. */
    public static function packSansContrat(?string $pack): bool
    {
        return self::serviceDepuisPack($pack) !== 'domiciliation';
    }

    /**
     * @param  string  $signedPdf  Contenu binaire du contrat signé (pièce jointe de l'e-mail).
     * @param  bool  $simule  Vrai si déclenché par l'événement simulé de recette (traçabilité).
     */
    public function finaliserReception(ContractDraft $draft, string $signedPdf, bool $simule = false): void
    {
        $clientId = (int) $draft->client_id;

        // Idempotence : le contrat est-il déjà enregistré pour ce dossier ?
        $dejaEnregistre = DB::table('contrats')
            ->where('client_id', $clientId)
            ->where('fichier', $draft->signed_pdf_path)
            ->exists();
        if ($dejaEnregistre) {
            return;
        }

        // 1.a Abonnement ACTIF : réutiliser l'abonnement « en_attente » du même
        // pack créé par la soumission du formulaire (évite les doublons), sinon
        // en créer un.
        $periode = (string) ($draft->contrat_data['periodicite'] ?? 'mensuel');
        $abonnement = DB::table('abonnements')
            ->where('client_id', $clientId)
            ->where('pack', $draft->pack)
            ->where('statut', 'en_attente')
            ->orderByDesc('id')
            ->first();
        if ($abonnement) {
            DB::table('abonnements')
                ->where('id', $abonnement->id)
                ->update([
                    'statut' => 'actif',
                    'date_debut' => now()->format('Y-m-d H:i:s'),
                    'details' => $draft->contrat_data ? json_encode($draft->contrat_data, JSON_UNESCAPED_UNICODE) : $abonnement->details,
                ]);
            $abonnementId = (int) $abonnement->id;
        } else {
            $abonnementId = (int) DB::table('abonnements')->insertGetId([
                'client_id' => $clientId,
                'pack' => htmlspecialchars((string) $draft->pack),
                'prix' => (float) $draft->prix,
                'periode' => htmlspecialchars($periode),
                'numero_dossier' => 'DOS-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
                'date_debut' => now()->format('Y-m-d H:i:s'),
                'statut' => 'actif',
                'details' => $draft->contrat_data ? json_encode($draft->contrat_data, JSON_UNESCAPED_UNICODE) : null,
            ]);
        }

        // 1.b Contrat signé visible dans l'onglet « Contrats » de l'Espace Client.
        DB::table('contrats')->insert([
            'client_id' => $clientId,
            'type' => 'domiciliation',
            'fichier' => $draft->signed_pdf_path,
            'date_signature' => now()->format('Y-m-d H:i:s'),
        ]);

        // 1.c Facture du paiement (onglet « Factures ») — FactureService est
        // idempotent par numéro de transaction.
        try {
            // Grille officielle : détail honoraires / frais administratifs.
            FactureService::createForPayment(
                $clientId,
                (float) $draft->prix,
                (string) ($draft->paiement_transaction_id ?? 'DRAFT-'.$draft->id),
                ['pack' => $draft->pack, 'draft' => $draft],
            );
        } catch (\Throwable $e) {
            Log::warning('Réception : facture non créée (non fatal) : '.$e->getMessage());
        }

        // 2. E-mail de confirmation avec le CONTRAT SIGNÉ en pièce jointe.
        $this->envoyerEmailContratSigne($draft, $signedPdf);

        // 3. Notifications push (client + interne FEDPAWA).
        try {
            $this->push->notifyEvent(
                $clientId,
                'contrat_completed',
                'Souscription finalisée',
                'Votre contrat est signé et votre paiement est confirmé. Votre service est activé.',
                '/espace-client?tab=contrats'
            );
            $this->push->notifyEvent(
                0,
                'nouveau_contrat_signe',
                'Nouveau contrat signé — '.$draft->pack,
                'Un client a signé et payé un contrat de domiciliation'.($simule ? ' (événement simulé de recette)' : '').'. Dossier #'.$draft->id,
                '/admin/contrats'
            );
        } catch (\Throwable $e) {
            Log::warning('Réception : push completion non fatal : '.$e->getMessage());
        }

        Log::info('SOUSCRIPTION_RECEPTION_FINALISEE', [
            'draft_id' => $draft->id,
            'client_id' => $clientId,
            'abonnement_id' => $abonnementId,
            'simule' => $simule,
        ]);
    }

    /**
     * « Réception du service » pour les services SANS contrat (création
     * d'entreprise, rédaction de contrats, OAPI, conseil fiscal — bug phase 2
     * 2026-12-30) : ces services ne passent jamais par la signature, la
     * réception est donc déclenchée à la confirmation du PAIEMENT.
     *
     * Effets : passage du dossier en « completed » + abonnement ACTIF (activation
     * de l'en_attente existant du même pack, sinon création) + facture + e-mail
     * d'activation + notifications push. Pas de contrat signé (aucun contrat
     * n'existe pour ces services).
     *
     * Idempotence : ne fait rien si le dossier est déjà « completed » ; chaque
     * appelant ne l'invoque qu'à la transition de statut vers completed.
     *
     * @param  string  $mode  Mode de paiement confirmé ('campay', 'tranzak', 'virement', 'simulation').
     * @param  bool  $simule  Vrai si déclenché par l'événement simulé de recette.
     */
    public function finaliserReceptionSansContrat(ContractDraft $draft, string $mode = 'campay', bool $simule = false): void
    {
        if ($draft->statut === 'completed') {
            return; // déjà réceptionné : idempotence
        }

        $clientId = (int) $draft->client_id;

        // 0. Le dossier est finalisé (statut terminal de ces services).
        $draft->update(['statut' => 'completed']);

        // 1. Abonnement ACTIF : activer l'abonnement « en_attente » du même
        //    pack créé par la phase 1 (évite les doublons), sinon en créer un.
        $periode = (string) ($draft->contrat_data['periodicite'] ?? 'mensuel');
        $abonnement = DB::table('abonnements')
            ->where('client_id', $clientId)
            ->where('pack', $draft->pack)
            ->where('statut', 'en_attente')
            ->orderByDesc('id')
            ->first();
        if ($abonnement) {
            DB::table('abonnements')
                ->where('id', $abonnement->id)
                ->update([
                    'statut' => 'actif',
                    'date_debut' => now()->format('Y-m-d H:i:s'),
                    'details' => $draft->contrat_data ? json_encode($draft->contrat_data, JSON_UNESCAPED_UNICODE) : $abonnement->details,
                ]);
            $abonnementId = (int) $abonnement->id;
        } else {
            $abonnementId = (int) DB::table('abonnements')->insertGetId([
                'client_id' => $clientId,
                'pack' => htmlspecialchars((string) $draft->pack),
                'prix' => (float) $draft->prix,
                'periode' => htmlspecialchars($periode),
                'numero_dossier' => 'DOS-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(3))),
                'date_debut' => now()->format('Y-m-d H:i:s'),
                'statut' => 'actif',
                'details' => $draft->contrat_data ? json_encode($draft->contrat_data, JSON_UNESCAPED_UNICODE) : null,
            ]);
        }

        // 2. Facture du paiement (idempotente par numéro de transaction).
        try {
            FactureService::createForPayment(
                $clientId,
                (float) $draft->prix,
                (string) ($draft->paiement_transaction_id ?? 'DRAFT-'.$draft->id),
                ['pack' => $draft->pack, 'draft' => $draft],
            );
        } catch (\Throwable $e) {
            Log::warning('Réception (sans contrat) : facture non créée (non fatal) : '.$e->getMessage());
        }

        // 3. E-mail d'activation (gabarit charté 13-abonnement-active).
        $client = Client::find($clientId);
        if ($client) {
            try {
                Mail::to($client->email)->send(new EventMail(
                    'abonnement_active',
                    'Votre service '.$draft->pack.' est actif — dossier #'.$draft->id.' — FEDPAWA',
                    'emails.13-abonnement-active',
                    [
                        'client_nom' => $client->nom,
                        'dossier_id' => $draft->id,
                        'pack' => $draft->pack,
                        'prix' => number_format((float) $draft->prix, 0, ',', ' '),
                        'devise' => 'FCFA',
                        'periode' => $periode,
                        'date_debut' => now()->format('d/m/Y H:i'),
                        'transaction_id' => $draft->paiement_transaction_id,
                        'lien_espace_client' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=factures',
                    ]
                ));
            } catch (\Throwable $e) {
                Log::error('Réception (sans contrat) : échec envoi e-mail activation : '.$e->getMessage());
            }
        }

        // 4. Notifications push (client + interne FEDPAWA).
        try {
            $this->push->notifyEvent(
                $clientId,
                'service_active',
                'Service activé',
                'Votre paiement est confirmé et votre service '.$draft->pack.' est désormais actif.',
                '/espace-client?tab=factures'
            );
            $this->push->notifyEvent(
                0,
                'nouveau_service_actif',
                'Nouveau service activé — '.$draft->pack,
                'Un paiement ('.$mode.') a été confirmé pour le dossier #'.$draft->id.' (pack '.$draft->pack.'). Service activé.'.($simule ? ' (événement simulé de recette)' : ''),
                '/admin/contrats'
            );
        } catch (\Throwable $e) {
            Log::warning('Réception (sans contrat) : push completion non fatal : '.$e->getMessage());
        }

        Log::info('SOUSCRIPTION_RECEPTION_SANS_CONTRAT_FINALISEE', [
            'draft_id' => $draft->id,
            'client_id' => $clientId,
            'abonnement_id' => $abonnementId,
            'mode' => $mode,
            'simule' => $simule,
        ]);
    }

    /**
     * E-mail de confirmation final : gabarit charté + contrat signé PDF en
     * pièce jointe (mandat : « on doit recevoir un mail avec le contrat
     * signé bien rempli »).
     */
    private function envoyerEmailContratSigne(ContractDraft $draft, string $signedPdf): void
    {
        $client = Client::find((int) $draft->client_id);
        if (! $client) {
            return;
        }

        try {
            Mail::to($client->email)->send(new EventMail(
                'contrat_signe_paiement',
                'Votre contrat signé — dossier #'.$draft->id.' — FEDPAWA',
                'emails.contrat-signe-paiement',
                [
                    'client_nom' => $client->nom,
                    'dossier_id' => $draft->id,
                    'pack' => $draft->pack,
                    'montant_paye' => number_format((float) $draft->prix, 0, ',', ' ').' FCFA',
                    'transaction_id' => $draft->paiement_transaction_id,
                    'horodatage_signature' => $draft->otp_verified_at?->format('d/m/Y H:i:s') ?? now()->format('d/m/Y H:i:s'),
                    'hash_sha256' => $draft->hash_sha256,
                    'lien_espace_client' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=contrats',
                    'attach_pdf' => $signedPdf,
                    'attach_filename' => 'contrat_domiciliation_signe_'.$draft->id.'.pdf',
                ]
            ));
        } catch (\Throwable $e) {
            Log::error('Réception : échec envoi e-mail contrat signé : '.$e->getMessage());
        }
    }
}
