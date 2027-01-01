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

        // --- Création & légalisation d'entreprises (honoraires FEDPAWA) ---
        'creation-standard' => 100000, // SARL ≤ 1 000 000 / SARLU — forfait
        'creation-etablissement' => 90000, // Établissement (Nom propre) — forfait TOUT INCLUS (mandat 2027-01)
        'creation-devis' => 0,          // SA/SAS/capital > 1M — devis personnalisé

        // --- Suivi fiscal : barème IGS en 10 classes (art. C40 LPF) ---
        'fiscalite-simplifie' => 35000, // classes 1 à 7
        'fiscalite-cls8-9' => 50000,    // classes 8-9 (CA 10 à 30 M)
        'fiscalite-cls10' => 75000,     // classe 10 (CA 30 à 50 M)
        'fiscalite-reel' => 0,          // Régime du Réel — devis personnalisé

        // --- OAPI : honoraires par type de titre (taxes OAPI au coût réel) ---
        'oapi-marque' => 350000,
        'oapi-nom-commercial' => 200000,
        'oapi-droits-auteur' => 360000,
        'oapi-dessins-modeles' => 200000,
        'oapi-modele-utilite' => 200000,
        'oapi-indications-geographiques' => 300000,
        'oapi-obtentions-vegetales' => 500000,
        'oapi-brevets' => 0,            // inventions — devis personnalisé

        // --- Rédaction de contrats : forfaits actes standards + complexes ---
        'contrats-garantie-cautionnement' => 50000,
        'contrats-mandat-procuration' => 50000,
        'contrats-avenant' => 60000,
        'contrats-nda' => 65000,
        'contrats-travail' => 85000,
        'contrats-prestation-simple' => 100000,
        'contrats-cgv-cgu' => 135000,
        'contrats-bail' => 150000,
        'contrats-location-gerance' => 220000,
        'contrats-sous-traitance' => 250000,
        'contrats-informatique' => 300000,
        'contrats-distribution-franchise' => 350000,
        'contrats-cession-fonds' => 420000,
        'contrats-partenariat-jv' => 450000,
        'contrats-pacte-associes' => 500000,
        // Audits de tiers — sur devis personnalisé.
        'contrats-audit' => 0,
        'contrats-autre' => 0, // option « Autre » de la combobox — hors catalogue, devis personnalisé (mandat 2027-01)
        'contrats-audit-pi' => 0,
        'contrats-audit-ohada' => 0,
        'contrats-audit-social' => 0,
        'contrats-audit-portfolio' => 0,
        'contrats-audit-dd' => 0,

        // --- Alias legacy (compatibilité dossiers anciens uniquement) ---
        'national-basic' => 20000,
        'national-pro' => 35000,
        'international-basic' => 120000,
        'international-pro' => 200000,
        'fiscalite-starter' => 35000,
        'fiscalite-pro' => 50000,
        'fiscalite-premium' => 75000,
        'fiscalite-corporate' => 0,
        'oapi-standard' => 200000,
        'oapi-logo' => 350000,
        'oapi-logiciel' => 360000,
        'oapi-dessin' => 200000,
        'oapi-brevet' => 0,
        'contrats-standard' => 50000,
        'contrats-complexe' => 150000,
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
