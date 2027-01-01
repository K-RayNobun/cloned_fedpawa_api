<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hiérarchie de rôles (mandat partenaire 2027-01-01) :
 *
 *     admin  >  partenaire  >  client
 *
 * Le rôle vit dans clients.role ('admin' | 'partenaire' | 'client') ; un
 * compte de la table admins est toujours traité comme 'admin'.
 *
 * Modes (paramètres middleware « mode,role ») :
 *  - « min,partenaire » : admin OU partenaire (liste blanche partenaire,
 *    l'admin ne perd jamais l'accès — test T11) ;
 *  - « min,admin »      : admin seul (équivalent CheckAdminRole) ;
 *  - « exact,client »   : CLIENT SEUL — bloque admin ET partenaire
 *    (souscription : « seul le client peut souscrire », mandat 2027-01-01) ;
 *  - « exclu,partenaire »: bloque UNIQUEMENT le partenaire (espace client
 *    fermé pour lui, l'admin reste autorisé).
 *
 * Refus par défaut pour toute route non déclarée : 403 (règle d'or du
 * SPEC-COMPTE-PARTENAIRE §9 — masquer un onglet n'est pas une sécurité).
 */
class CheckRole
{
    /** Niveaux de la hiérarchie. */
    private const NIVEAUX = [
        'client' => 0,
        'partenaire' => 1,
        'admin' => 2,
    ];

    public function handle(Request $request, Closure $next, string $mode = 'min', string $role = 'partenaire'): Response
    {
        $user = $request->user('sanctum');
        if (! $user) {
            return response()->json(['error' => 'Connexion requise', 'login_required' => true], 401);
        }

        $requesterRole = self::roleOf($user);

        switch ($mode) {
            case 'min':
                $ok = (self::NIVEAUX[$requesterRole] ?? 0) >= (self::NIVEAUX[$role] ?? 99);
                break;
            case 'exact':
                $ok = $requesterRole === $role;
                break;
            case 'exclu':
                $ok = $requesterRole !== $role;
                break;
            default:
                $ok = false;
        }

        if (! $ok) {
            $message = self::messageRefus($mode, $role);

            return response()->json([
                'error' => $message,
                'forbidden' => true,
                'role' => $requesterRole,
            ], 403);
        }

        return $next($request);
    }

    /**
     * Rôle effectif d'un utilisateur Sanctum : la table admins prime
     * (un admin de la table dédiée est toujours 'admin'), sinon
     * clients.role ('partenaire' | 'admin' | 'client' par défaut).
     */
    public static function roleOf($user): string
    {
        if (! $user || empty($user->email)) {
            return 'client';
        }
        $email = (string) $user->email;

        if (DB::table('admins')->where('email', $email)->exists()) {
            return 'admin';
        }

        $role = DB::table('clients')->where('email', $email)->value('role');

        return in_array((string) $role, ['admin', 'partenaire'], true)
            ? (string) $role
            : 'client';
    }

    private static function messageRefus(string $mode, string $role): string
    {
        if ($mode === 'exact' && $role === 'client') {
            return 'Seuls les comptes clients peuvent souscrire à un service. Cette action n\'est pas disponible pour votre type de compte.';
        }
        if ($mode === 'exclu' && $role === 'partenaire') {
            return 'Accès réservé à votre rôle. L\'espace client n\'est pas accessible avec un compte partenaire.';
        }

        return 'Accès réservé à votre rôle.';
    }
}
