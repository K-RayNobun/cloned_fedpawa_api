<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Seeder E2E (mission fusion FEDPAWA) - reproductibilite de la recette.
 *
 * Usage :
 *   php artisan migrate:fresh && php artisan db:seed --class=E2eSeeder
 *
 * Comptes crees (mots de passe jetables, environnement de test uniquement) :
 *   - client.test@fedpawa.test       / E2eTest#2026  (client, e-mail verifie)
 *   - admin.test@fedpawa.test        / E2eTest#2026  (admin, e-mail verifie)
 *   - client.unverified@fedpawa.test / E2eTest#2026  (client, e-mail NON verifie)
 *
 * L'admin repose sur la presence de l'e-mail dans la table `admins`
 * (AuthController : $isAdmin = DB::table('admins')->where('email', ...)->exists()).
 * Le compte non verifie sert au scenario dedie au flux de verification
 * (useEmailVerification + lien signe Laravel, capte par le sink :8090).
 *
 * Le seeder est idempotent : il supprime puis recree ses propres comptes et
 * nettoie le throttle de login associe (verrouillage ~5 tentatives).
 */
class E2eSeeder extends Seeder
{
    private const MOT_DE_PASSE = 'E2eTest#2026';

    public function run(): void
    {
        $comptes = [
            ['email' => 'client.test@fedpawa.test', 'name' => 'Client Test E2E', 'verified' => true, 'admin' => false],
            ['email' => 'admin.test@fedpawa.test', 'name' => 'Admin Test E2E', 'verified' => true, 'admin' => true],
            ['email' => 'client.unverified@fedpawa.test', 'name' => 'Client Non Verifie E2E', 'verified' => false, 'admin' => false],
        ];

        foreach ($comptes as $c) {
            // Idempotence : purge des traces precedentes de ce compte de test.
            DB::table('users')->where('email', $c['email'])->delete();
            DB::table('clients')->where('email', $c['email'])->delete();
            DB::table('admins')->where('email', $c['email'])->delete();
            DB::table('login_throttle')->where('identifier', $c['email'])->delete();
            DB::table('password_reset_tokens')->where('email', $c['email'])->delete();

            $hash = Hash::make(self::MOT_DE_PASSE);
            $verifie = $c['verified'] ? now() : null;

            DB::table('users')->insert([
                'name' => $c['name'],
                'email' => $c['email'],
                'email_verified_at' => $verifie,
                'password' => $hash,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // La table clients est la fiche metier du client (nom, entreprise,
            // mot_de_passe, role) - entreprise est NOT NULL dans la migration.
            // N.1 (vague 2) : la gate EnsureEmailVerified lit clients.email_verified_at
            // — les comptes client/admin nominaux DOIVENT etre marques verifies pour
            // traverser la gate (le compte non verifie reste NULL, c'est son role).
            DB::table('clients')->insert([
                'nom' => $c['name'],
                'entreprise' => 'Fedpawa E2E Test',
                'email' => $c['email'],
                'mot_de_passe' => $hash,
                'statut' => 'actif',
                'role' => 'client',
                'email_verified_at' => $c['verified'] ? now() : null,
                'date_inscription' => now(),
            ]);

            if ($c['admin']) {
                DB::table('admins')->insert([
                    'email' => $c['email'],
                    'mot_de_passe' => $hash,
                ]);
            }
        }

        // BUG-011 : l'init virement (PaiementVirementController::init) renvoie
        // « Aucune information bancaire configurée » (500) si la table
        // infos_bancaires est vide — le parcours virement D10 était mort en
        // recette. On seed une ligne sandbox idempotente.
        DB::table('infos_bancaires')->where('nom_titulaire', 'FEDPAWA E2E SANDBOX')->delete();
        DB::table('infos_bancaires')->insert([
            'nom_titulaire' => 'FEDPAWA E2E SANDBOX',
            'numero_compte' => 'E2E-0000000001',
            'iban' => 'CM21 E2E0 0000 0000 0000 0001',
            'bic_swift' => 'E2ETSTX',
            'nom_banque' => 'Banque Sandbox E2E',
            'devise' => 'XAF',
            'est_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
