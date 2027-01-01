<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Permissions du compte Partenaire (mandat 2027-01-01).
 *
 * L'administrateur peut, depuis son dashboard (onglet Paramètres →
 * « Accès des partenaires »), ACTIVER ou DÉSACTIVER individuellement
 * chaque capacité du partenaire. Les valeurs vivent dans la table
 * settings (clé « partenaire.<cle> », '1'/'0') ; les défauts ci-dessous
 * reproduisent le SPEC-COMPTE-PARTENAIRE §4.1 (7 onglets visibles).
 *
 * Règle d'or : la permission ne masque pas seulement l'UI — chaque
 * route concernée est gardée par le middleware PartenairePermission
 * (403 si désactivée) ; masquer un onglet n'est pas une sécurité.
 */
class PartenairePermissions
{
    /**
     * @var array<string, array{label: string, description: string, defaut: bool, groupe: string}>
     */
    public const DEFINITIONS = [
        // ---- Onglets du dashboard (SPEC §4.1) ----
        'tab_support' => [
            'label' => 'Support Client',
            'description' => 'Tickets clients : consultation du fil et réponses (onglet d\'accueil du partenaire).',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],
        'tab_messagerie' => [
            'label' => 'Messagerie',
            'description' => 'Messages internes équipe et réponses aux clients.',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],
        'tab_boite_mail' => [
            'label' => 'Boîte Mail',
            'description' => 'Réception/envoi des e-mails (2 comptes) et catégories.',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],
        'tab_courriers' => [
            'label' => 'Courriers',
            'description' => 'Enregistrement des courriers reçus pour un client.',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],
        'tab_kyc' => [
            'label' => 'Validation KYC (liste masquée)',
            'description' => 'Suivi du volume de dossiers en attente — SANS pièces d\'identité ni décision possible.',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],
        'tab_clients' => [
            'label' => 'Gestion Clients (liste réduite)',
            'description' => 'Annuaire minimal : nom, e-mail, entreprise — aucune fiche détaillée.',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],
        'tab_publications' => [
            'label' => 'Publications',
            'description' => 'Création, modification et gestion des médias du contenu du site.',
            'defaut' => true,
            'groupe' => 'Onglets',
        ],

        // ---- Détails d'accès (points d'attention SPEC §10) ----
        'mail_segments' => [
            'label' => 'Envoi de masse (segments)',
            'description' => 'Envoi d\'e-mails par segment (« tous les utilisateurs », par service…) — chaque envoi est tracé.',
            'defaut' => true,
            'groupe' => 'Boîte Mail',
        ],
        'mail_compte_admin' => [
            'label' => 'Envoi depuis le compte Administrateur',
            'description' => 'Désactivé par défaut : le partenaire n\'écrit qu\'avec l\'identité Support (contact@fedpawa.com).',
            'defaut' => false,
            'groupe' => 'Boîte Mail',
        ],
        'publication_publier' => [
            'label' => 'Publier / dépublier les contenus',
            'description' => 'Mise en ligne et retrait des publications (création et modification restent possibles).',
            'defaut' => true,
            'groupe' => 'Publications',
        ],
    ];

    /** Clé settings d'une permission. */
    public static function cleSetting(string $cle): string
    {
        return 'partenaire.'.$cle;
    }

    /** La permission est-elle accordée au partenaire ? (défaut = SPEC §4.1) */
    public static function autorise(string $cle): bool
    {
        $defaut = self::DEFINITIONS[$cle]['defaut'] ?? false;

        // Permission inconnue => refus (défense en profondeur).
        if (! isset(self::DEFINITIONS[$cle])) {
            return false;
        }

        return Setting::get(self::cleSetting($cle), $defaut ? '1' : '0') === '1';
    }

    /**
     * Liste complète (pour le dashboard admin et l'auto-filtrage de la
     * navigation partenaire) : clé, libellé, description, groupe, défaut
     * et valeur active.
     *
     * @return list<array{cle: string, label: string, description: string, groupe: string, defaut: bool, actif: bool}>
     */
    public static function liste(): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $cle => $def) {
            $out[] = [
                'cle' => $cle,
                'label' => $def['label'],
                'description' => $def['description'],
                'groupe' => $def['groupe'],
                'defaut' => (bool) $def['defaut'],
                'actif' => self::autorise($cle),
            ];
        }

        return $out;
    }

    /** Enregistre une permission (1/0) + trace du changement. */
    public static function definir(string $cle, bool $actif): void
    {
        if (! isset(self::DEFINITIONS[$cle])) {
            return;
        }
        Setting::put(self::cleSetting($cle), $actif ? '1' : '0');
    }
}
