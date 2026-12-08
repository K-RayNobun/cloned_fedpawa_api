<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class TemoignageController extends Controller
{
    /** GET /api/v1/temoignages — PUBLIC */
    public function index(): JsonResponse
    {
        $temoignages = [
            [
                'citation' => '« FEDPAWA a géré toute ma création d\'entreprise à distance depuis mon poste en France. En trois semaines, j\'avais mon RC et mon IFU. »',
                'signature' => 'Jean M., Paris — Diaspora',
                'profil' => 'diaspora',
            ],
            [
                'citation' => '« Grâce à FEDPAWA, mon commerce a une adresse crédible à Douala. Mes factures sont enfin professionnelles. »',
                'signature' => 'Sarah K., Douala — Local',
                'profil' => 'local',
            ],
            [
                'citation' => '« Le dépôt de ma marque OAPI a été fait rapidement et sans erreur. Je suis sereine pour l\'expansion de mes produits. »',
                'signature' => 'Amina S., Bruxelles — Investisseur',
                'profil' => 'investisseur',
            ],
            [
                'citation' => '« La domiciliation et la gestion du courrier nous font gagner un temps précieux chaque mois. »',
                'signature' => 'David L., Cameroun — PME',
                'profil' => 'pme',
            ],
        ];

        $chiffres = [
            ['valeur' => '0', 'label' => 'entreprises accompagnées'],
            ['valeur' => '0', 'label' => 'pays d\'origine des clients'],
            ['valeur' => '0', 'label' => 'délai moyen de création (jours)'],
            ['valeur' => '0', 'label' => 'taux de satisfaction'],
        ];

        return response()->json([
            'chiffres' => $chiffres,
            'temoignages' => $temoignages,
        ]);
    }
}
