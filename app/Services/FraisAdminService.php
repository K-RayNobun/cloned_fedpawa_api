<?php

namespace App\Services;

/**
 * FRAIS ADMINISTRATIFS — Grille Tarifaire Officielle FEDPAWA (GRILLE FEDPAWA.pdf).
 *
 * Miroir backend de la source unique frontend (fedpawa-next/lib/frais-admin.ts
 * + lib/tarifs.ts). Chaque souscription distingue :
 *   1. les HONORAIRES FEDPAWA (frais de service — payés en ligne) ;
 *   2. les FRAIS ADMINISTRATIFS officiels — « Frais administratifs & timbres »
 *      (création), « Tarif IGS annuel » (suivi fiscal), « Frais administratifs
 *      OAPI » (propriété intellectuelle) — facturés au coût réel.
 *
 * Certaines configurations relèvent du SUR DEVIS PERSONNALISÉ :
 * SA/SAS ou capital > 1 000 000 FCFA (acte notarié obligatoire), Régime du
 * Réel (CA ≥ 50 000 000), brevets, audits juridiques de tiers.
 */
class FraisAdminService
{
    /** Frais administratifs & timbres des créations sous seing privé. */
    public const CREATION_FRAIS_ADMIN = 110000;
    public const CREATION_TIMBRES_MIN = 20000;

    /** Barème IGS en 10 classes (art. C40 LPF) : [caMin, caMax, tarif annuel, honoraires/mois]. */
    public const GRILLE_IGS = [
        ['Classe 1', 0, 499999, 20000, 35000],
        ['Classe 2', 500000, 999999, 30000, 35000],
        ['Classe 3', 1000000, 1499999, 40000, 35000],
        ['Classe 4', 1500000, 1999999, 50000, 35000],
        ['Classe 5', 2000000, 2499999, 60000, 35000],
        ['Classe 6', 2500000, 4999999, 150000, 35000],
        ['Classe 7', 5000000, 9999999, 300000, 35000],
        ['Classe 8', 10000000, 19999999, 500000, 50000],
        ['Classe 9', 20000000, 29999999, 1000000, 50000],
        ['Classe 10', 30000000, 49999999, 2000000, 75000],
    ];

    /** OAPI — type d'actif => [frais administratifs, supplément/classe, honoraires]. Null = SUR DEVIS. */
    public const TYPES_OAPI = [
        'oapi-brevets' => ['Invention (brevet)', null, null, null],
        'oapi-modele-utilite' => ['Modèle d\'utilité', 115000, null, 200000],
        'oapi-marque' => ['Marque', 350000, 75000, 350000],
        'oapi-nom-commercial' => ['Nom commercial', 60000, null, 200000],
        'oapi-droits-auteur' => ['Droit d\'auteur (logiciel & application)', 50000, null, 360000],
        'oapi-dessins-modeles' => ['Dessin et modèle esthétique', 30000, null, 200000],
        'oapi-indications-geographiques' => ['Indication géographique', 150000, null, 300000],
        'oapi-obtentions-vegetales' => ['Obtention végétale', 250000, null, 500000],
    ];

    /** Contrats — forfaits : pack => [libellé, honoraires]. */
    public const FORFAITS_CONTRATS = [
        'contrats-garantie-cautionnement' => ['Engagement de garantie / cautionnement simple', 50000],
        'contrats-mandat-procuration' => ['Contrat de mandat / procuration', 50000],
        'contrats-avenant' => ['Avenant simple à un contrat existant', 60000],
        'contrats-nda' => ['Accord de confidentialité (NDA)', 65000],
        'contrats-travail' => ['Contrat de travail (CDD / CDI / essai)', 85000],
        'contrats-prestation-simple' => ['Contrat de prestation de services simple', 100000],
        'contrats-cgv-cgu' => ['Conditions Générales de Vente / d\'Utilisation (CGV / CGU)', 135000],
        'contrats-bail' => ['Bail commercial ou d\'habitation standard', 150000],
        'contrats-location-gerance' => ['Contrat de location-gérance / mise à disposition de flotte', 220000],
        'contrats-sous-traitance' => ['Contrat de sous-traitance / marché de travaux', 250000],
        'contrats-informatique' => ['Contrat informatique / licence logicielle / SLA', 300000],
        'contrats-distribution-franchise' => ['Contrat de distribution, franchise ou agence commerciale', 350000],
        'contrats-cession-fonds' => ['Cession de fonds de commerce / parts sociales (hors notaire)', 420000],
        'contrats-partenariat-jv' => ['Contrat de partenariat / joint-venture / consortium', 450000],
        'contrats-pacte-associes' => ['Pacte d\'associés / convention d\'actionnaires', 500000],
    ];

    /** Audits juridiques de tiers — sur devis personnalisé. */
    public const AUDITS_SUR_DEVIS = [
        'contrats-audit-pi' => 'Audit de propriété intellectuelle / actifs immatériels',
        'contrats-audit-ohada' => 'Audit de conformité OHADA & gouvernance',
        'contrats-audit-social' => 'Audit social & conformité Code du travail',
        'contrats-audit-portfolio' => 'Audit contractuel de portefeuille',
        'contrats-audit-dd' => 'Audit d\'acquisition / due diligence juridique',
    ];

    public const NOTE_OFFICIELLE = 'Les frais administratifs sont des frais officiels (CFCE, enregistrement, timbres, DGI, OAPI) facturés au coût réel : ils figurent en ligne séparément des honoraires FEDPAWA, mais sont encaissés ensemble avec eux via CamPay. Aucun règlement complémentaire à faire ailleurs.';

    /**
     * Évalue les frais administratifs et la nature (forfait / devis) d'une
     * souscription depuis les données du formulaire.
     *
     * @param  array<string,mixed>  $form  champs du formulaire (ou contrat_data du draft)
     * @return array{sur_devis: bool, criteres_devis: string[], lignes_admin: array<int, array{label: string, detail: ?string, montant: ?int}>, honoraire_fcfa: ?int, honoraire_libelle: string, pack_code: ?string}
     */
    public static function evaluer(string $serviceId, array $form): array
    {
        switch ($serviceId) {
            case 'creation-entreprise':
                return self::evaluerCreation($form);
            case 'conseil-fiscal':
                return self::evaluerFiscalite($form);
            case 'oapi':
                return self::evaluerOapi($form);
            case 'contrats':
                return self::evaluerContrats($form);
            default:
                return self::vide();
        }
    }

    /** Service depuis un code pack (miroir de serviceDepuisPack côté Next). */
    public static function serviceDepuisPack(string $pack): string
    {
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

    /**
     * Évaluation directe depuis un pack + données : le pack prime (décision
     * de la phase 1 côté frontend), les données servent au détail des lignes.
     */
    public static function evaluerParPack(string $pack, array $form = []): array
    {
        $service = self::serviceDepuisPack($pack);

        // Packs à prix 0 : devis personnalisé.
        $devisParPrix = ['fiscalite-reel', 'contrats-audit', 'creation-devis', 'oapi-brevets'];
        if (in_array($pack, $devisParPrix, true) || isset(self::AUDITS_SUR_DEVIS[$pack])) {
            $libelle = self::AUDITS_SUR_DEVIS[$pack] ?? 'prestation sur mesure';
            $base = self::vide();
            $base['sur_devis'] = true;
            $base['criteres_devis'] = ['prestation « '.$libelle.' » — sur devis personnalisé'];
            $base['honoraire_libelle'] = 'Honoraires FEDPAWA (sur devis personnalisé)';
            $base['pack_code'] = $pack;

            return $base;
        }

        $r = self::evaluer($service, $form);
        // Création : le pack décide (devis ou forfait) ; par sécurité on
        // réévalue la forme juridique du dossier : un pack standard avec une
        // forme notariée / hors forfait reste un devis personnalisé.
        if ($service === 'creation-entreprise') {
            $r = self::evaluerCreation($form);
            if ($r['sur_devis']) {
                return $r;
            }
            // Forfait établissement : le détail « tout inclus » renvoyé par
            // evaluerCreation fait autorité (libellé + pack spécifiques).
            if (($r['pack_code'] ?? null) !== 'creation-etablissement') {
                $r['pack_code'] = $pack;
                $r['honoraire_libelle'] = 'Honoraires FEDPAWA — Création d\'entreprise (forfait)';
            }

            return $r;
        }

        // Fiscalité par classes : le pack porte le bon forfait mensuel.
        if ($service === 'conseil-fiscal') {
            $r['pack_code'] = $pack;
            $r['sur_devis'] = false;
            $r['criteres_devis'] = [];
            $r['honoraire_fcfa'] = (int) (self::prixPack($pack) ?: 35000);
            $r['honoraire_libelle'] = 'Honoraires FEDPAWA / mois — suivi fiscal';

            return $r;
        }

        $r['pack_code'] = $pack;

        return $r;
    }

    /* ------------------------------------------------------------------ */

    private static function evaluerCreation(array $form): array
    {
        $forme = trim((string) ($form['formeJuridique'] ?? ''));
        $capital = self::nombre($form['capital'] ?? null);

        $notaire = preg_match('/^(SAS|SASU|SA\b|Société Anonyme)/i', $forme) === 1;
        $capitalEleve = (strcasecmp($forme, 'SARL') === 0) && $capital !== null && $capital > 1000000;
        // Établissement (Nom propre) : forfait TOUT INCLUS 90 000 FCFA
        // (mandat 2027-01) — honoraires FEDPAWA ET frais administratifs
        // couverts par ce forfait unique.
        $etablissement = $forme !== ''
            && preg_match('/^(établissement|etablissement)/iu', $forme) === 1;
        // Autres formes non forfaitisées par la grille officielle (GIE,
        // succursale, autre, restructuration) → SUR DEVIS PERSONNALISÉ.
        $horsForfait = $forme !== ''
            && strcasecmp($forme, 'SARL') !== 0
            && strcasecmp($forme, 'SARLU') !== 0
            && ! $etablissement
            && ! $notaire;

        if ($notaire || $capitalEleve || $horsForfait) {
            $criteres = [];
            if ($notaire) {
                $criteres[] = 'forme juridique SA / SAS (acte notarié obligatoire)';
            }
            if ($capitalEleve) {
                $criteres[] = 'capital social strictement supérieur à 1 000 000 FCFA (acte notarié obligatoire)';
            }
            if ($horsForfait) {
                $criteres[] = 'forme juridique « '.$forme.' » hors forfait de la grille officielle';
            }

            return [
                'sur_devis' => true,
                'criteres_devis' => $criteres,
                'lignes_admin' => [[
                    'label' => 'Frais administratifs (notaire & enregistrement)',
                    'detail' => 'Selon barème notarial — établis sur devis',
                    'montant' => null,
                ]],
                'honoraire_fcfa' => null,
                'honoraire_libelle' => 'Honoraires FEDPAWA (sur devis personnalisé)',
                'pack_code' => 'creation-devis',
            ];
        }

        // Forfait Établissement (Nom propre) : 90 000 FCFA tout inclus.
        if ($etablissement) {
            return [
                'sur_devis' => false,
                'criteres_devis' => [],
                'lignes_admin' => [],
                'honoraire_fcfa' => 90000,
                'honoraire_libelle' => 'Honoraires FEDPAWA — Établissement (frais administratifs inclus)',
                'pack_code' => 'creation-etablissement',
            ];
        }

        return [
            'sur_devis' => false,
            'criteres_devis' => [],
            'lignes_admin' => [[
                'label' => 'Frais administratifs & timbres (CFCE + enregistrement)',
                'detail' => '110 000 FCFA + timbres (min. 20 000 FCFA)',
                'montant' => self::CREATION_FRAIS_ADMIN,
            ]],
            'honoraire_fcfa' => 100000,
            'honoraire_libelle' => 'Honoraires FEDPAWA — Création d\'entreprise (forfait)',
            'pack_code' => 'creation-standard',
        ];
    }

    private static function evaluerFiscalite(array $form): array
    {
        $regime = mb_strtolower((string) ($form['regimeFiscal'] ?? $form['gamme'] ?? ''));
        $ca = self::nombre($form['caEstime'] ?? null);

        $estReel = str_contains($regime, 'réel') || str_contains($regime, 'reel');
        if ($estReel || ($ca !== null && $ca >= 50000000)) {
            $criteres = [];
            if ($estReel) {
                $criteres[] = 'Régime du Réel (IS / TVA / Patente)';
            }
            if ($ca !== null && $ca >= 50000000) {
                $criteres[] = 'chiffre d\'affaires annuel estimé ≥ 50 000 000 FCFA';
            }

            return [
                'sur_devis' => true,
                'criteres_devis' => $criteres,
                'lignes_admin' => [[
                    'label' => 'Impôts officiels (IS / TVA / Patente)',
                    'detail' => 'Selon avis d\'imposition DGI',
                    'montant' => null,
                ]],
                'honoraire_fcfa' => null,
                'honoraire_libelle' => 'Honoraires FEDPAWA (sur devis personnalisé)',
                'pack_code' => 'fiscalite-reel',
            ];
        }

        if ($ca === null) {
            return [
                'sur_devis' => false,
                'criteres_devis' => [],
                'lignes_admin' => [],
                'honoraire_fcfa' => 35000,
                'honoraire_libelle' => 'Honoraires FEDPAWA / mois — suivi fiscal (à partir de)',
                'pack_code' => 'fiscalite-simplifie',
            ];
        }

        foreach (self::GRILLE_IGS as [$classe, $min, $max, $tarif, $honoraires]) {
            if ($ca >= $min && $ca <= $max) {
                return [
                    'sur_devis' => false,
                    'criteres_devis' => [],
                    'lignes_admin' => [[
                        'label' => 'Tarif IGS annuel — '.$classe.' (DGI)',
                        'detail' => 'Montant exact confirmé sur l\'avis d\'imposition',
                        'montant' => $tarif,
                    ]],
                    'honoraire_fcfa' => $honoraires,
                    'honoraire_libelle' => 'Honoraires FEDPAWA / mois — '.$classe,
                    'pack_code' => $honoraires === 50000 ? 'fiscalite-cls8-9' : ($honoraires === 75000 ? 'fiscalite-cls10' : 'fiscalite-simplifie'),
                ];
            }
        }

        return self::vide();
    }

    private static function evaluerOapi(array $form): array
    {
        $typeActif = trim((string) ($form['typeActif'] ?? ''));

        // Par code pack (radio / décision de la phase 1).
        foreach (self::TYPES_OAPI as $code => [$libelle, $fraisAdmin, $supp, $honoraires]) {
            if ($code === ($form['pack'] ?? null) || strcasecmp($libelle, $typeActif) === 0) {
                if ($honoraires === null || $fraisAdmin === null) {
                    return [
                        'sur_devis' => true,
                        'criteres_devis' => ['type d\'actif « '.$libelle.' » (frais OAPI et honoraires sur devis)'],
                        'lignes_admin' => [[
                            'label' => 'Frais administratifs OAPI',
                            'detail' => 'Selon le type de titre — SUR DEVIS',
                            'montant' => null,
                        ]],
                        'honoraire_fcfa' => null,
                        'honoraire_libelle' => 'Honoraires FEDPAWA (sur devis personnalisé)',
                        'pack_code' => $code,
                    ];
                }

                return [
                    'sur_devis' => false,
                    'criteres_devis' => [],
                    'lignes_admin' => [[
                        'label' => 'Frais administratifs OAPI — '.$libelle,
                        'detail' => $supp !== null ? '+ '.number_format($supp, 0, ',', ' ').' FCFA par classe de Nice supplémentaire' : null,
                        'montant' => $fraisAdmin,
                    ]],
                    'honoraire_fcfa' => $honoraires,
                    'honoraire_libelle' => 'Honoraires FEDPAWA — '.$libelle,
                    'pack_code' => $code,
                ];
            }
        }

        return self::vide();
    }

    private static function evaluerContrats(array $form): array
    {
        $candidats = array_values(array_filter([
            trim((string) ($form['typeContrat'] ?? '')),
            trim((string) ($form['acte'] ?? '')),
        ], fn ($v) => $v !== ''));
        // Radios du formulaire (clés _radio_*) : valeur = packCode.
        foreach ($form as $k => $v) {
            if (str_starts_with((string) $k, '_radio_') && is_string($v) && $v !== '') {
                $candidats[] = $v;
            }
        }
        if ($candidats === []) {
            return self::vide();
        }

        $choisi = $candidats[0];
        // Option « Autre » (mandat 2027-01) : type de contrat hors catalogue
        // → devis personnalisé, critère lisible (pas le code brut).
        if ($choisi === 'contrats-autre') {
            return [
                'sur_devis' => true,
                'criteres_devis' => ['type de contrat « Autre » non catalogué dans la grille officielle (à préciser avec notre équipe)'],
                'lignes_admin' => [],
                'honoraire_fcfa' => null,
                'honoraire_libelle' => 'Honoraires FEDPAWA (sur devis personnalisé)',
                'pack_code' => 'contrats-autre',
            ];
        }
        if (isset(self::FORFAITS_CONTRATS[$choisi])) {
            [$libelle, $honoraires] = self::FORFAITS_CONTRATS[$choisi];

            return [
                'sur_devis' => false,
                'criteres_devis' => [],
                'lignes_admin' => [],
                'honoraire_fcfa' => $honoraires,
                'honoraire_libelle' => 'Honoraires FEDPAWA — '.$libelle,
                'pack_code' => $choisi,
            ];
        }
        if (isset(self::AUDITS_SUR_DEVIS[$choisi])) {
            return self::devisContrats($choisi, self::AUDITS_SUR_DEVIS[$choisi]);
        }
        foreach ($candidats as $c) {
            foreach (self::FORFAITS_CONTRATS as $code => [$libelle, $honoraires]) {
                if (strcasecmp($libelle, $c) === 0) {
                    return [
                        'sur_devis' => false,
                        'criteres_devis' => [],
                        'lignes_admin' => [],
                        'honoraire_fcfa' => $honoraires,
                        'honoraire_libelle' => 'Honoraires FEDPAWA — '.$libelle,
                        'pack_code' => $code,
                    ];
                }
            }
            if (isset(self::AUDITS_SUR_DEVIS[$c])) {
                return self::devisContrats($c, self::AUDITS_SUR_DEVIS[$c]);
            }
        }

        return self::devisContrats('contrats-audit', $choisi);
    }

    private static function devisContrats(string $pack, string $libelle): array
    {
        return [
            'sur_devis' => true,
            'criteres_devis' => ['prestation « '.$libelle.' » (audit de tiers — sur devis personnalisé)'],
            'lignes_admin' => [],
            'honoraire_fcfa' => null,
            'honoraire_libelle' => 'Honoraires FEDPAWA (sur devis personnalisé)',
            'pack_code' => $pack,
        ];
    }

    private static function vide(): array
    {
        return [
            'sur_devis' => false,
            'criteres_devis' => [],
            'lignes_admin' => [],
            'honoraire_fcfa' => null,
            'honoraire_libelle' => 'Honoraires FEDPAWA',
            'pack_code' => null,
        ];
    }

    private static function nombre($v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = preg_replace('/[\s\xC2\xA0\xE2\x80\xAF.,]/u', '', (string) $v);
        if (!is_numeric($s)) {
            return null;
        }

        return (float) $s;
    }

    /** Prix officiel d'un pack (source unique : config/tarifs.php). */
    private static function prixPack(string $pack): ?float
    {
        $grille = config('tarifs.packs');
        if (is_array($grille) && array_key_exists($pack, $grille)) {
            return (float) $grille[$pack];
        }

        return null;
    }
}
