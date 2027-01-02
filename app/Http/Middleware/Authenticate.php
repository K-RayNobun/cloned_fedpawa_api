<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;

/**
 * API stateless (tests-supervisors BUG-1) : aucune route « login »
 * n'existe côté API — le redirectTo() du framework lève
 * RouteNotFound → 500 + stack trace. En retournant null pour toute
 * requête api/*, Sanctum lève AuthenticationException, convertie en
 * 401 JSON par le handler (bootstrap/app.php).
 */
class Authenticate extends \Illuminate\Auth\Middleware\Authenticate
{
    /**
     * Correction #10 : les jetons créés sur App\Models\Admin (login admin)
     * ne sont pas résolus par le guard sanctum (provider 'users'). On les
     * résout ici AVANT la vérification — ainsi toutes les routes
     * auth:sanctum acceptent l'admin (l'ancien ResolveAdminToken souffrait
     * de l'ordre des middlewares : Authenticate tournait avant lui → 401).
     */
    protected function authenticate($request, array $guards): void
    {
        $plain = $request->bearerToken();
        if ($plain) {
            $token = \Laravel\Sanctum\PersonalAccessToken::findToken($plain);
            if ($token && $token->tokenable instanceof \App\Models\Admin) {
                app('auth')->guard('sanctum')->setUser($token->tokenable);

                return;
            }
        }

        parent::authenticate($request, $guards);
    }

    protected function redirectTo(Request $request): ?string
    {

        if ($request->is('api/*')) {
            return null;
        }

        return parent::redirectTo($request);
    }
}
