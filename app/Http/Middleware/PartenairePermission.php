<?php

namespace App\Http\Middleware;

use App\Services\PartenairePermissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Garde de permission partenaire (mandat 2027-01-01) : bloque un
 * PARTENAIRE quand l'administrateur a désactivé la capacité concernée
 * dans son dashboard (Paramètres → Accès des partenaires).
 *
 * L'ADMIN passe TOUJOURS (il ne perd jamais l'accès — test T11) ; un
 * client est déjà refusé en amont par CheckRole min:partenaire.
 *
 * Usage : ->middleware(PartenairePermission::class.':tab_publications')
 */
class PartenairePermission
{
    public function handle(Request $request, Closure $next, string $cle): Response
    {
        $user = $request->user('sanctum');
        if (! $user) {
            return response()->json(['error' => 'Connexion requise', 'login_required' => true], 401);
        }

        if (CheckRole::roleOf($user) === 'partenaire' && ! PartenairePermissions::autorise($cle)) {
            $label = PartenairePermissions::DEFINITIONS[$cle]['label'] ?? $cle;

            return response()->json([
                'error' => "Accès désactivé pour les partenaires : « {$label} ». Contactez l'administrateur.",
                'forbidden' => true,
                'permission' => $cle,
            ], 403);
        }

        return $next($request);
    }
}
