<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class FaqController extends Controller
{
    /** GET /api/v1/faq — PUBLIC */
    public function index(): JsonResponse
    {
        $faqs = [
            [
                'theme' => 'Domiciliation',
                'q' => 'Qu\'est-ce que la domiciliation d\'entreprise ?',
                'a' => 'Elle permet d\'installer le siège social de votre entreprise à une adresse commerciale établie - ici, au cœur de Logpom à Douala - sans louer un bureau dédié. Vous disposez d\'une adresse crédible pour vos documents, vos clients et l\'administration, avec réception et numérisation du courrier.',
            ],
            [
                'theme' => 'Domiciliation',
                'q' => 'Combien coûte une domiciliation chez FEDPAWA ?',
                'a' => 'Notre grille comprend plusieurs formules adaptées à vos besoins. Le devis détaillé est remis avant tout engagement, sans frais cachés.',
            ],
            [
                'theme' => 'Domiciliation',
                'q' => 'Puis-je créer mon entreprise en étant domicilié chez vous ?',
                'a' => 'Oui. L\'attestation de domiciliation est précisément l\'un des documents exigés à l\'immatriculation. Nous enchaînons domiciliation et création dans un seul parcours, avec un seul devis.',
            ],
            [
                'theme' => 'Création d\'entreprise',
                'q' => 'Quelle forme juridique choisir : SARL, SA ou autre ?',
                'a' => 'Le choix dépend du nombre d\'associés, du capital, de la fiscalité visée et du niveau de responsabilité souhaité. Lors du diagnostic, nous recommandons une forme argumentée par écrit.',
            ],
            [
                'theme' => 'Création d\'entreprise',
                'q' => 'Combien de temps faut-il pour créer mon entreprise ?',
                'a' => 'Le délai dépend du greffe et de la complétude de vos pièces ; l\'espace client affiche l\'avancement en temps réel.',
            ],
            [
                'theme' => 'Création d\'entreprise',
                'q' => 'Peut-on créer son entreprise sans venir au Cameroun ?',
                'a' => 'Oui : mandats et actes préparés puis validés par nos équipes, dossier instruit à distance, suivi dans l\'espace client.',
            ],
            [
                'theme' => 'OAPI',
                'q' => 'Pourquoi passer par l\'OAPI plutôt qu\'un dépôt national ?',
                'a' => 'L\'OAPI regroupe 17 États membres dont le Cameroun : un seul dépôt protège votre droit sur l\'ensemble de cet espace, ce qui est bien plus efficace que des dépôts pays par pays.',
            ],
        ];

        return response()->json([
            'faqs' => $faqs,
        ]);
    }
}
