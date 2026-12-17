<?php

// ============================================================
// CORS — Origine unique : https://www.fedpawa.com
// ============================================================

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Origine de production + origines de recette locales (env CORS_ALLOWED_ORIGINS,
    // liste séparée par des virgules — ex : http://localhost:3000). En production
    // la variable est absente : le comportement reste identique à l'origine unique.
    'allowed_origins' => array_values(array_filter(array_merge(
        ['https://www.fedpawa.com'],
        array_map('trim', explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    // Requis : auth SPA Sanctum (cookies de session).
    'supports_credentials' => true,

];
