<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Parité de src/Service/FactureService.php (W-10) :
 * - crée la facture d'un paiement reçu et active l'abonnement en attente ;
 * - idempotent : une seule facture par transaction (numero = FAC-<tx>) ;
 * - génère le PDF immédiatement (L019) et remplit lien_pdf ;
 * - active l'abonnement 'en_attente' le plus récent du client (cohérence W-9)
 *   avec date_fin = engagement (mois) ou +1 mois.
 *
 * Grille Tarifaire Officielle (GRILLE FEDPAWA.pdf) : la facture détaille
 * désormais les HONORAIRES FEDPAWA (payés en ligne) et les FRAIS
 * ADMINISTRATIFS officiels (frais & timbres, tarif IGS annuel, taxes OAPI —
 * facturés au coût réel). Le contexte optionnel $context porte le pack et
 * les données du dossier ; à défaut, on retombe sur le dernier abonnement
 * du client (pack) et l'évaluation FraisAdminService.
 *
 * @return int|null id de la facture créée, null si rien à faire
 */
class FactureService
{
    /**
     * @param  array{pack?: ?string, form?: array<string,mixed>}|null  $context
     */
    public static function createForPayment(
        int $clientId,
        float $montant,
        string $transactionId = '',
        ?array $context = null,
    ): ?int {
        // Idempotence : transaction déjà facturée ?
        if ($transactionId !== '') {
            $chk = DB::table('factures')->where('numero', 'FAC-'.$transactionId)->first();
            if ($chk) {
                return null;
            }
        }

        $numero = 'FAC-'.($transactionId !== '' ? $transactionId : ('PMT-'.$clientId.'-'.time()));

        // Contexte tarifaire (grille officielle) : honoraires vs frais administratifs.
        $detail = self::detailTarifaire($clientId, $montant, $context);

        // L019: générer le PDF AVANT l'insertion pour ne jamais laisser une facture sans lien_pdf
        $client = DB::table('clients')->where('id', $clientId)->first();
        // Coordonnées saisies dans le formulaire de souscription : le dernier
        // draft du client porte les valeurs les plus fraîches (téléphone,
        // adresse, e-mail) — on complète la fiche clients si elle est vide.
        $draftData = null;
        try {
            $draft = DB::table('contract_drafts')->where('client_id', $clientId)
                ->orderByDesc('id')->first();
            if ($draft && $draft->contrat_data) {
                $decoded = json_decode((string) $draft->contrat_data, true);
                if (is_array($decoded)) {
                    $draftData = $decoded;
                }
            }
        } catch (\Throwable $e) {
            // champ JSON invalide : ignorer
        }
        $clientEmail = trim((string) ($client->email ?? '')) ?: trim((string) ($draftData['email'] ?? ''));
        $clientPhone = trim((string) ($client->telephone ?? '')) ?: trim((string) ($draftData['telephone'] ?? ''));
        $clientAddress = trim((string) ($client->adresse ?? ''));
        if ($clientAddress === '') {
            $ville = trim((string) ($draftData['ville'] ?? ''));
            $pays = trim((string) ($draftData['pays'] ?? ''));
            $clientAddress = trim((string) ($draftData['adresse'] ?? ''));
            if ($ville !== '' && ! str_contains($clientAddress, $ville)) {
                $clientAddress = trim($clientAddress . ($clientAddress ? ', ' : '') . $ville);
            }
            if ($pays !== '' && $clientAddress !== '' && ! str_contains($clientAddress, $pays)) {
                $clientAddress .= ', ' . $pays;
            }
        }
        $pdfContent = null;
        try {
            $pdf = (new PdfService)->generateInvoice([
                'invoice_number' => $numero,
                'client_name' => $client->nom ?? 'Client',
                'client_email' => $clientEmail,
                'client_phone' => $clientPhone,
                'client_address' => $clientAddress,
                'amount' => (float) $montant,
                'service_label' => $detail['service_label'] ?? null,
                'honoraire_libelle' => $detail['honoraire_libelle'] ?? null,
                'lignes_admin' => $detail['lignes_admin'] ?? [],
                'note_admin' => $detail['note_admin'] ?? null,
            ]);
            $pdfContent = $pdf;
        } catch (\Exception $e) {
            report($e);
        }

        $factureId = (int) DB::table('factures')->insertGetId([
            'client_id' => $clientId,
            'numero' => $numero,
            'montant' => $montant,
            'date' => now()->format('Y-m-d H:i:s'),
            'lien_pdf' => null,
        ]);

        // Stocker le PDF si généré, puis mettre à jour lien_pdf
        if ($pdfContent !== null) {
            Storage::disk('local')->put('documents/facture_'.$factureId.'.pdf', $pdfContent);
            DB::table('factures')->where('id', $factureId)
                ->update(['lien_pdf' => 'documents/facture_'.$factureId.'.pdf']);
        }

        // Activer l'abonnement en attente le plus récent du client (cohérence W-9)
        $pending = DB::table('abonnements')
            ->where('client_id', $clientId)
            ->where('statut', 'en_attente')
            ->orderByDesc('id')
            ->first();
        if ($pending) {
            // Lire la périodicité stockée (mensuel=1, semestriel=6, annuel=12)
            $periode = (string) ($pending->periode ?? 'mensuel');
            $moisMap = ['mensuel' => 1, 'semestriel' => 6, 'annuel' => 12];
            $months = $moisMap[$periode] ?? 1;
            DB::table('abonnements')->where('id', $pending->id)->update([
                'statut' => 'actif',
                'date_debut' => $pending->date_debut ?: now()->format('Y-m-d H:i:s'),
                'date_fin' => now()->addMonths($months)->format('Y-m-d H:i:s'),
                'date_validation' => now()->format('Y-m-d H:i:s'),
            ]);
        }

        return $factureId;
    }

    /**
     * Détail tarifaire officiel de la facture : honoraires FEDPAWA + lignes
     * de frais administratifs. Priorité au détail enregistré en phase 1
     * (contrat_data.frais_admin du dossier), sinon évaluation FraisAdminService.
     *
     * @param  array{pack?: ?string, form?: array<string,mixed>, draft?: ?object}|null  $context
     * @return array{service_label?: string, honoraire_libelle?: string, lignes_admin: array<int, array{label: string, detail?: ?string, montantFCFA?: ?int}>, note_admin?: string}
     */
    private static function detailTarifaire(int $clientId, float $montant, ?array $context): array
    {
        // 1. Détail enregistré en phase 1 sur le draft du client (contrat_data).
        $draft = $context['draft'] ?? DB::table('contract_drafts')
            ->where('client_id', $clientId)
            ->orderByDesc('id')
            ->first();
        $contratData = [];
        if ($draft) {
            $raw = $draft->contrat_data ?? null;
            $contratData = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        }
        $pack = $context['pack'] ?? ($draft->pack ?? null);
        $form = $context['form'] ?? $contratData;

        $fa = $contratData['frais_admin'] ?? ($form['frais_admin'] ?? null);
        if (is_array($fa) && !empty($fa['lignes'])) {
            return [
                'service_label' => self::libelleService((string) ($pack ?? '')),
                'honoraire_libelle' => (string) ($fa['honoraireLibelle'] ?? 'Honoraires FEDPAWA'),
                'lignes_admin' => $fa['lignes'],
                'note_admin' => (string) ($fa['note'] ?? FraisAdminService::NOTE_OFFICIELLE),
            ];
        }

        // 2. Évaluation serveur depuis le pack + les données du dossier.
        if ($pack) {
            $eval = FraisAdminService::evaluerParPack((string) $pack, is_array($form) ? $form : []);
            if (!empty($eval['lignes_admin'])) {
                return [
                    'service_label' => self::libelleService((string) $pack),
                    'honoraire_libelle' => (string) $eval['honoraire_libelle'],
                    'lignes_admin' => $eval['lignes_admin'],
                    'note_admin' => FraisAdminService::NOTE_OFFICIELLE,
                ];
            }
        }

        return ['lignes_admin' => []];
    }

    private static function libelleService(string $pack): string
    {
        $labels = [
            'domiciliation' => 'Domiciliation d\'Entreprise',
            'conseil-fiscal' => 'Conseil & Suivi Juridique et Fiscal',
            'creation-entreprise' => 'Création d\'Entreprise',
            'oapi' => 'Protection de la Propriété Intellectuelle (OAPI)',
            'contrats' => 'Rédaction de Contrats',
        ];

        return $labels[FraisAdminService::serviceDepuisPack($pack)] ?? 'Prestation FEDPAWA';
    }
}
