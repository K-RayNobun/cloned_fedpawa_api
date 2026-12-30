<?php

/**
 * Intégration Tranzak — paiement bancaire en ligne (Collection API).
 * Doc : https://docs.developer.tranzak.me/
 *
 * Clés à renseigner en production (aucune autre modification requise) :
 *   TRANZAK_ENABLED, TRANZAK_APP_ID, TRANZAK_APP_KEY, TRANZAK_MODE, TRANZAK_RETURN_URL
 * L'appKey sandbox est préfixée SAND_…, la clé de production PROD_….
 */
return [
    'enabled' => env('TRANZAK_ENABLED', false),
    'app_id' => env('TRANZAK_APP_ID', ''),
    'app_key' => env('TRANZAK_APP_KEY', ''),
    // 'sandbox' (défaut) ou 'production' — base URL dsapi correspondante.
    'mode' => env('TRANZAK_MODE', 'sandbox'),
    // Page de retour après paiement (défaut : APP_URL + /souscription/signature-paiement).
    'return_url' => env('TRANZAK_RETURN_URL', ''),
];
