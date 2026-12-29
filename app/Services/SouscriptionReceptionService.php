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
 */
class SouscriptionReceptionService
{
    public function __construct(private PushService $push) {}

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
