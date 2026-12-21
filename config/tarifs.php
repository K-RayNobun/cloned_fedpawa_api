<?php

// ==========================================================
// FEDPAWA — SOURCE UNIQUE DES TARIFS (miroir front lib/tarifs.ts)
// Référence : PROJECT FEDPAWA.docx (tarifs réels, 2026-12).
// Toute modification de prix se fait ICI et uniquement ici.
// Garde anti-régression : e2e/check_prix.py + e2e/check_tarifs.py (front).
// ==========================================================

return [

    /*
    |------------------------------------------------------------------
    | Catalogue des packs — prix mensuel FCFA par code pack
    |------------------------------------------------------------------
    */
    'packs' => [
        // --- Domiciliation — gamme nationale (grille officielle 2026-12) ---
        'national-essential' => 25000,
        'national-business' => 45000,
        'national-premium' => 75000,
        // --- Domiciliation — gamme internationale ---
        'international-essential' => 50000,
        'international-business' => 110000,
        'international-premium' => 175000,

        // --- Création & légalisation d'entreprises (frais FEDPAWA) ---
        'creation-standard' => 100000,

        // --- OAPI (Forfait Protect Brand & Tech : de 200 000 à 900 000 / dossier ;
        //     taxes OAPI, recherche d'antériorité et publications au coût réel) ---
        'oapi-marque' => 200000,
        'oapi-logo' => 200000,
        'oapi-logiciel' => 200000,
        'oapi-dessin' => 200000,
        'oapi-brevet' => 200000,
        'oapi-standard' => 200000,

        // --- Suivi réglementaire & fiscalité ---
        'fiscalite-simplifie' => 35000, // à partir de 35 000 FCFA/mois
        'fiscalite-reel' => 0,          // sur devis personnalisé (pas d'initiation Campay)

        // --- Rédaction de contrats ---
        'contrats-standard' => 50000,
        'contrats-complexe' => 150000,
        'contrats-audit' => 0,          // sur devis personnalisé

        // --- Alias legacy (compatibilité dossiers anciens uniquement) ---
        'national-basic' => 20000,
        'national-pro' => 35000,
        'international-basic' => 120000,
        'international-pro' => 200000,
        'fiscalite-starter' => 35000,
        'fiscalite-pro' => 65000,
        'fiscalite-premium' => 120000,
        'fiscalite-corporate' => 200000,
        'contrats-premium' => 100000,
    ],

    /*
    |------------------------------------------------------------------
    | Multiplicateurs de périodicité (en mois)
    |------------------------------------------------------------------
    */
    'periodes_mois' => [
        'mensuel' => 1,
        'semestriel' => 6,
        'annuel' => 12,
    ],
];
