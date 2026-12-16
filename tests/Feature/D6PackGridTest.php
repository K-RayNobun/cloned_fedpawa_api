<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PaymentLinkController;
use App\Services\CampayService;
use App\Http\Controllers\Api\SouscriptionController;
use App\Http\Controllers\Api\SouscriptionNouveauFluxController;
use Tests\TestCase;

/**
 * Test de coherence D6 (mission fusion FEDPAWA).
 *
 * Verifie que les trois grilles de prix serveur portent la grille D6
 * (arbitrage mission 2026-12) et restent synchronisees avec le front :
 * components/souscription-generique/specs/domiciliation.json (feat/fusion).
 *
 * Grille D6 : national 25 000 / 45 000 / 70 000 FCFA,
 *             international 50 000 / 110 000 / 175 000 FCFA.
 *
 * Sans base de donnees (aucune interrogation de la DB dans les assertions) :
 * Tests\TestCase boote le framework (façades requises par CampayService via
 * FedpawaConfig) mais aucune RefreshDatabase — le test reste gratuit. Il
 * protege le fix D6 (commit fix/d6-packs) contre toute regression future.
 */
class D6PackGridTest extends TestCase
{
    /** Grille D6 attendue : id pack => prix FCFA. */
    private const GRILLE_D6 = [
        'national-essential' => 25000,
        'national-business' => 45000,
        'national-premium' => 70000,
        'international-essential' => 50000,
        'international-business' => 110000,
        'international-premium' => 175000,
    ];

    public function test_nouveau_flux_porte_la_grille_d6(): void
    {
        $packs = $this->constPrivee(SouscriptionNouveauFluxController::class, 'PACKS_SERVER');

        foreach (self::GRILLE_D6 as $pack => $prix) {
            $this->assertArrayHasKey($pack, $packs, "Pack D6 manquant dans SouscriptionNouveauFluxController::PACKS_SERVER : $pack");
            $this->assertSame($prix, $packs[$pack], "Prix D6 incorrect dans SouscriptionNouveauFluxController pour $pack");
        }
    }

    public function test_souscription_porte_la_grille_d6(): void
    {
        $packs = $this->constPrivee(SouscriptionController::class, 'PACKS_SERVER');

        foreach (self::GRILLE_D6 as $pack => $prix) {
            $this->assertArrayHasKey($pack, $packs, "Pack D6 manquant dans SouscriptionController::PACKS_SERVER : $pack");
            $this->assertSame($prix, $packs[$pack], "Prix D6 incorrect dans SouscriptionController pour $pack");
        }
    }

    public function test_prix_pour_pack_porte_la_grille_d6(): void
    {
        $methode = new \ReflectionMethod(PaymentLinkController::class, 'prixPourPack');
        $methode->setAccessible(true);
        // Le constructeur exige CampayService : instantiation sans conteneur
        // interdite depuis l'ajout de la dépendance (CampayService accepte les
        // credentials par defaut sans aucune config requise pour prixPourPack).
        $controleur = new PaymentLinkController(new CampayService());

        foreach (self::GRILLE_D6 as $pack => $prix) {
            $this->assertSame(
                (float) $prix,
                $methode->invoke($controleur, $pack),
                "Prix D6 incorrect dans PaymentLinkController::prixPourPack pour $pack"
            );
        }
    }

    public function test_aucun_prix_a_zero_sur_les_packs_d6(): void
    {
        // Le bug D6 historique : pack inconnu du serveur => prix 0 silencieux
        // (facture a 0 FCFA sans erreur visible). Ce test l'interdit.
        $grilles = [
            'SouscriptionNouveauFluxController' => $this->constPrivee(SouscriptionNouveauFluxController::class, 'PACKS_SERVER'),
            'SouscriptionController' => $this->constPrivee(SouscriptionController::class, 'PACKS_SERVER'),
        ];

        foreach ($grilles as $nom => $packs) {
            foreach ($packs as $pack => $prix) {
                $this->assertGreaterThan(0, $prix, "Prix a zero interdit ($nom : $pack)");
            }
        }
    }

    private function constPrivee(string $classe, string $constante)
    {
        return (new \ReflectionClass($classe))->getConstant($constante);
    }
}
