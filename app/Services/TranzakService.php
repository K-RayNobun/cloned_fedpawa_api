<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Intégration Tranzak — paiement bancaire en ligne (Collection API).
 * Documentation : https://docs.developer.tranzak.me/
 *
 * Flux :
 *   1. POST /auth/token {appId, appKey} → bearer token (cache ~90 % de
 *      expiresIn — le point /auth/token est rate-limité, ne jamais
 *      générer un token à chaque requête) ;
 *   2. POST /xp021/v1/request/create → requête de paiement web redirect
 *      (renvoie requestId + links.paymentAuthUrl à ouvrir au client) ;
 *   3. GET  /xp021/v1/request/details?requestId=… → statut
 *      (PENDING / SUCCESSFUL / PAYMENT_IN_PROGRESS / CANCELLED / FAILED…).
 *
 * Configuration (clés d'environnement — il suffit de les renseigner en
 * production, aucun changement de code requis) :
 *   TRANZAK_ENABLED=true|false      — active la passerelle (défaut false) ;
 *   TRANZAK_APP_ID=…                — appId du portail développeur Tranzak ;
 *   TRANZAK_APP_KEY=SAND_… / PROD_… — appKey (préfixée SAND_ sandbox / PROD_ production) ;
 *   TRANZAK_MODE=sandbox|production — base URL (défaut sandbox) ;
 *   TRANZAK_RETURN_URL=…            — page de retour après paiement
 *                                     (défaut : APP_URL + /souscription/signature-paiement).
 */
class TranzakService
{
    private const BASE_PRODUCTION = 'https://dsapi.tranzak.me';
    private const BASE_SANDBOX = 'https://sandbox.dsapi.tranzak.me';

    /** Cache du bearer token (90 % de la validité, cf. doc Tranzak). */
    private const TOKEN_CACHE_KEY = 'tranzak.auth_token';

    public function __construct()
    {
    }

    public function isEnabled(): bool
    {
        return FedpawaConfig::bool('TRANZAK_ENABLED', false)
            && trim((string) config('tranzak.app_id')) !== ''
            && trim((string) config('tranzak.app_key')) !== '';
    }

    private function baseUrl(): string
    {
        return strtolower(trim((string) config('tranzak.mode', 'sandbox'))) === 'production'
            ? self::BASE_PRODUCTION
            : self::BASE_SANDBOX;
    }

    /** Bearer token Tranzak (mis en cache conformément à la documentation). */
    public function getToken(): ?string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $appId = (string) config('tranzak.app_id');
        $appKey = (string) config('tranzak.app_key');
        if ($appId === '' || $appKey === '') {
            return null;
        }

        try {
            $response = Http::acceptJson()
                ->post($this->baseUrl() . '/auth/token', [
                    'appId' => $appId,
                    'appKey' => $appKey,
                ]);
            $body = $response->json();
            if (! ($body['success'] ?? false)) {
                Log::error('Tranzak token refusé', ['body' => $body]);

                return null;
            }
            $token = (string) ($body['data']['token'] ?? '');
            $expiresIn = (int) ($body['data']['expiresIn'] ?? 7200); // secondes
            if ($token === '') {
                return null;
            }
            // Conserver le token ~90 % de sa validité (recommandation Tranzak).
            Cache::put(self::TOKEN_CACHE_KEY, $token, now()->addSeconds((int) floor($expiresIn * 0.9)));

            return $token;
        } catch (\Throwable $e) {
            Log::error('Tranzak token erreur réseau : ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Crée une requête de paiement (web redirect) et renvoie
     * [requestId, paymentAuthUrl, response brut].
     *
     * @return array{request_id: string, url: string, mch_ref: string}|null
     */
    public function createPaymentRequest(float $montant, string $description, string $mchRef, ?string $returnUrl = null): ?array
    {
        $token = $this->getToken();
        if ($token === null) {
            return null;
        }

        $returnUrl ??= (string) config('tranzak.return_url') ?: rtrim((string) config('app.url'), '/') . '/souscription/signature-paiement';

        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $token,
                    'X-App-ID' => (string) config('tranzak.app_id'),
                ])
                ->post($this->baseUrl() . '/xp021/v1/request/create', [
                    'amount' => (int) round($montant),
                    'currencyCode' => 'XAF',
                    'description' => mb_substr($description, 0, 255),
                    'mchTransactionRef' => mb_substr($mchRef, 0, 64),
                    'returnUrl' => $returnUrl,
                ]);

            $body = $response->json();
            if (! ($body['success'] ?? false)) {
                Log::error('Tranzak createPaymentRequest refusé', [
                    'body' => $body,
                    'mch_ref' => $mchRef,
                ]);

                return null;
            }

            $requestId = (string) ($body['data']['requestId'] ?? '');
            $url = (string) ($body['data']['links']['paymentAuthUrl'] ?? '');
            if ($requestId === '' || $url === '') {
                return null;
            }

            return [
                'request_id' => $requestId,
                'url' => $url,
                'mch_ref' => $mchRef,
            ];
        } catch (\Throwable $e) {
            Log::error('Tranzak createPaymentRequest erreur réseau : ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Détails d'une requête de paiement (statut Tranzak brut :
     * PENDING, SUCCESSFUL, PAYMENT_IN_PROGRESS, CANCELLED, FAILED…).
     */
    public function getRequestDetails(string $requestId): ?array
    {
        $token = $this->getToken();
        if ($token === null) {
            return null;
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $token,
                    'X-App-ID' => (string) config('tranzak.app_id'),
                ])
                ->get($this->baseUrl() . '/xp021/v1/request/details', [
                    'requestId' => $requestId,
                ]);

            $body = $response->json();
            if (! ($body['success'] ?? false)) {
                return null;
            }

            return is_array($body['data'] ?? null) ? $body['data'] : null;
        } catch (\Throwable $e) {
            Log::error('Tranzak getRequestDetails erreur réseau : ' . $e->getMessage());

            return null;
        }
    }
}
