<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Mandat 2026-12 : paramètre de site clé/valeur éditable depuis le
 * dashboard admin (section « Paramètres »). Lecture mise en cache 60 s,
 * invalidée à l'écriture — pas de hit SQL par requête.
 */
class Setting extends Model
{
    public const CREATED_AT = null;
    public const UPDATED_AT = 'updated_at';

    protected $fillable = ['key', 'value'];

    /** Clés pilotées par le dashboard admin (allow-list). */
    public const KEYS = [
        'email_verification_enabled',
        'payment_link_email_enabled',
        'show_fees_tables',
        'bank_transfer_mode',
    ];

    /** Lecture (cache 60 s, dégradation gracieuse si table absente). */
    public static function get(string $key, ?string $default = null): ?string
    {
        try {
            $value = Cache::remember("setting:$key", 60, static function () use ($key) {
                return self::query()->where('key', $key)->value('value');
            });
        } catch (\Throwable $e) {
            return $default;
        }

        return $value === null ? $default : (string) $value;
    }

    /** Écriture + invalidation du cache. */
    public static function put(string $key, string $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget("setting:$key");
    }

    /**
     * Vérification e-mail activée sur tout le site ? (DÉFAUT : désactivée
     * — mandat 2026-12-24 : expérience directe pour des utilisateurs
     * sérieux et pressés ; l'admin l'active à la demande pour remettre
     * les barrières de sécurité.) Désactivée : aucun gating, aucun e-mail
     * de vérification, /me renvoie email_verified=true pour tous.
     */
    public static function emailVerificationEnabled(): bool
    {
        return self::get('email_verification_enabled', '0') === '1';
    }

    /**
     * Envoi du lien de paiement par e-mail activé ? (DÉFAUT : désactivé —
     * mandat 2026-12-24.) Désactivé : après le formulaire, le client voit
     * DIRECTEMENT la facture + le formulaire de paiement sur la page de la
     * phase 2 (même URL, pas de lien e-mail à usage unique). Activé :
     * parcours historique — lien e-mail -> page dynamique /paiement/[token].
     */
    public static function paymentLinkEmailEnabled(): bool
    {
        return self::get('payment_link_email_enabled', '0') === '1';
    }

    /**
     * Afficher les tableaux des frais administratifs sur les pages services
     * (création, fiscalité, OAPI, contrats) ? (DÉFAUT : affichés — mandat
     * client ; l'admin peut les masquer depuis le dashboard → Paramètres.)
     */
    public static function showFeesTables(): bool
    {
        return self::get('show_fees_tables', '1') === '1';
    }

    /**
     * Mode de collecte du virement bancaire : 'manual' (virement vers le
     * compte FEDPAWA + preuve validée par l'équipe — DÉFAUT) ou 'tranzak'
     * (paiement bancaire en ligne via l'API Tranzak).
     */
    public static function bankTransferMode(): string
    {
        $mode = self::get('bank_transfer_mode', 'manual');

        return $mode === 'tranzak' ? 'tranzak' : 'manual';
    }
}
