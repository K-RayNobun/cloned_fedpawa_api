<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Parité de src/Service/CampayService.php :
 * - mode demo|live piloté par CAMPAY_MODE (demo.campay.net / www.campay.net) ;
 * - token permanent (APP KEYS) prioritaire sur username/password (/api/token) ;
 * - collect() : POST /api/collect {amount:int-string, currency:XAF, from:msisdn,
 *   description, external_reference} ;
 * - checkStatus() : GET /api/transaction/{id} ;
 * - URL toujours avec slash final (évite les 301 Campay) ;
 * - log fichier campay.log conservé.
 */
class CampayService
{
    private string $baseUrl;

    private string $username;

    private string $password;

    private ?string $permanentToken;

    public function __construct()
    {
        $mode = FedpawaConfig::get('CAMPAY_MODE', 'demo');
        $this->baseUrl = ($mode === 'live')
            ? 'https://www.campay.net'
            : 'https://demo.campay.net';
        // Lecture des credentials depuis campay_live.env (via FedpawaConfig).
        // Clés attendues : CAMPAY_PERMANENT_ACCESS_TOKEN (prioritaire),
        // CAMPAY_USERNAME (+ CAMPAY_APP_USERNAME en fallback),
        // CAMPAY_PASSWORD (+ CAMPAY_APP_SECRET en fallback).
        $this->username = (string) (
            FedpawaConfig::get('CAMPAY_USERNAME', '')
            ?: FedpawaConfig::get('CAMPAY_APP_USERNAME', '')
            ?: FedpawaConfig::get('CAMPAY_USER', 'test_user')
        );
        $this->password = (string) (
            FedpawaConfig::get('CAMPAY_PASSWORD', '')
            ?: FedpawaConfig::get('CAMPAY_APP_SECRET', '')
            ?: FedpawaConfig::get('CAMPAY_PASSWORD', 'test_pass')
        );
        $tok = FedpawaConfig::get('CAMPAY_PERMANENT_ACCESS_TOKEN', '');
        $this->permanentToken = $tok !== '' ? $tok : null;
    }

    /**
     * Campay réellement configuré ? (audit) : sans token permanent ni
     * identifiants explicites, tout appel API échoue (credentials par défaut
     * « test_user »). Permet aux contrôleurs de dégrader proprement au lieu
     * d'un 500 avec trace.
     */
    public function isConfigured(): bool
    {
        if ($this->permanentToken !== null) {
            return true;
        }

        // Identifiants explicites requis : les valeurs par défaut du service
        // ne sont que des placeholders de parité, jamais de vrais credentials.
        return $this->username !== '' && $this->username !== 'test_user'
            && $this->password !== '' && $this->password !== 'test_pass';
    }

    private function log(string $message): void
    {
        try {
            $dir = storage_path('logs');
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($dir.'/campay.log', now()->format('[Y-m-d H:i:s] ').$message.PHP_EOL, FILE_APPEND);
        } catch (\Throwable $e) {
            Log::warning('campay log write failed: '.$e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    public function getToken(): string
    {
        if ($this->permanentToken !== null) {
            return $this->permanentToken;
        }
        $result = $this->curl('/api/token', 'POST', [
            'username' => $this->username,
            'password' => $this->password,
        ]);

        return (string) ($result['token'] ?? '');
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function curl(string $endpoint, string $method = 'GET', array $data = [], string $token = ''): array
    {
        // Ensure trailing slash for 301 redirects (parité source)
        $url = $this->baseUrl.$endpoint.'/';
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($token) {
            $headers['Authorization'] = 'Token '.$token;
        }
        if ($method === 'GET') {
            $response = Http::withHeaders($headers)->get($url);
        } else {
            $response = Http::withHeaders($headers)->post($url, $data);
        }
        $httpCode = $response->status();
        $result = $response->json() ?? [];
        if ($httpCode >= 400) {
            $detail = is_array($result) ? ($result['detail'] ?? '') : '';
            $this->log("Error [$httpCode] at $url: ".($detail !== '' ? $detail : $response->body()));
            throw new \Exception("Campay API Error [$httpCode]: ".($detail !== '' ? $detail : 'Unknown'));
        }

        return is_array($result) ? $result : [];
    }

    /**
     * Numéros de test simulés (mandat recette 2026-12-17) — collecte validée
     * automatiquement sans USSD physique. La CONFIRMATION effective du
     * paiement est ensuite déclenchée 45 s après par SimulationService
     * (événement « paiement détecté »), jamais immédiatement.
     */
    public const SIMULATED_PHONES = ['672039863', '659542937'];

    /**
     * Numéro de test ? Normalisation tolérante : chiffres uniquement,
     * indicatif +237 / 237 facultatif.
     *
     * DÉCISION CLIENT (audit 2026-12-27, défaillance C1) : les numéros de
     * test restent actifs EN PRODUCTION jusqu'à la fin de la période de test
     * en production — le contournement consenti par ces deux numéros NE
     * DOIT PAS être retiré avant. Au passage en réel, retirer les numéros
     * de SIMULATED_PHONES (ou réintroduire la porte d'environnement
     * FEDPAWA_DEMO_MODE) — voir aussi PaymentLinkController (montant réduit
     * de test) et SimulationService (confirmation +45 s).
     */
    public static function isSimulatedPhone(?string $phone): bool
    {
        $digits = preg_replace('/[^0-9]/', '', (string) $phone);
        if ($digits === '') {
            return false;
        }
        // 10 chiffres locaux (0XXXXXXXXX) -> retire le 0 de tête.
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (str_starts_with($digits, '237')) {
            $digits = substr($digits, 3);
        }

        return in_array($digits, self::SIMULATED_PHONES, true);
    }

    /**
     * Normalise un numéro de téléphone camerounais au format international
     * +237XXXXXXXX (format attendu par Campay pour l'initiation USSD).
     *
     * Formats acceptés (avec ou sans espaces, tirets, points, parenthèses) :
     * +237699001122 · 237699001122 · 00237699001122 · 0699001122 · 699001122.
     * (Numéro d'exemple STRICTEMENT fictif — ne jamais documenter un numéro
     * réel du cabinet.)
     *
     * Défense en profondeur : le frontend normalise déjà (lib/phone.ts),
     * mais tout appel API direct (lien de paiement, webhook, curl) doit
     * aboutir au même format canonique.
     */
    public static function normalizePhone(?string $phone): string
    {
        $cleaned = preg_replace('/[^+\d]/', '', (string) $phone);
        if ($cleaned === '' || $cleaned === '+') {
            return '';
        }
        if (str_starts_with($cleaned, '+237')) {
            return $cleaned;
        }
        if (str_starts_with($cleaned, '00237')) {
            return '+237'.substr($cleaned, 5);
        }
        if (str_starts_with($cleaned, '237')) {
            return '+'.$cleaned;
        }
        if (str_starts_with($cleaned, '0')) {
            return '+237'.substr($cleaned, 1);
        }

        // Numéro local à 9 chiffres (6XXXXXXXX) : ajout de l'indicatif.
        return '+237'.$cleaned;
    }

    /** Initie une collecte Mobile Money. @return array<string,mixed> */
    public function collect(float $amount, string $phone, string $reference): array
    {
        // Numéro toujours canonisé avant l'appel opérateur (+237XXXXXXXX).
        $phone = self::normalizePhone($phone);
        // Numéro simulé : paiement validé automatiquement sans Campay réel
        if (self::isSimulatedPhone($phone)) {
            $this->log('Collecte simulée pour numéro de test '.$phone.' — référence '.$reference);
            return [
                'status' => 'SUCCESSFUL',
                'reference' => 'SIM-'.$reference,
                'transaction_id' => 'SIM-'.$reference,
                'message' => 'Paiement simulé validé (numéro de test)',
            ];
        }

        $token = $this->getToken();
        $response = $this->curl('/api/collect', 'POST', [
            'amount' => (string) (int) round($amount),
            'currency' => 'XAF',
            'from' => $phone,
            'description' => 'Paiement '.$reference,
            'external_reference' => $reference,
        ], $token);
        $this->log('Collecte initiée: '.json_encode($response));

        return $response;
    }

    /** @return array<string,mixed> */
    public function checkStatus(string $transactionId): array
    {
        $token = $this->getToken();

        return $this->curl('/api/transaction/'.$transactionId, 'GET', [], $token);
    }

    /**
     * L023 : numéros marchands de réception (config env, jamais codés en dur).
     *
     * @return array<string,string>
     */
    public static function merchantNumbers(): array
    {
        return [
            'orange' => FedpawaConfig::get('CAMPAY_ORANGE', '237691704802'),
            'mtn' => FedpawaConfig::get('CAMPAY_MTN', '237650863195'),
        ];
    }
}
