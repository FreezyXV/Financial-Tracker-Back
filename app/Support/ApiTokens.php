<?php

namespace App\Support;

use App\Models\User;
use Laravel\Sanctum\NewAccessToken;

/**
 * Émission des jetons d'API, avec capacités limitées et expiration.
 *
 * - « app » : jeton de l'application web (toutes les routes utilisateur).
 * - « jarvis:read » : jeton de l'assistant Jarvis, lecture seule du snapshot agrégé.
 *
 * Les anciens jetons à capacité « * » restent valides (Sanctum leur accorde toutes les capacités).
 */
class ApiTokens
{
    public const APP = 'app';

    public const JARVIS_READ = 'jarvis:read';

    public static function issueAppToken(User $user): NewAccessToken
    {
        return $user->createToken('api-token', [self::APP], now()->addDays(self::days('sanctum.app_token_ttl_days', 30)));
    }

    public static function issueJarvisToken(User $user): NewAccessToken
    {
        return $user->createToken('jarvis', [self::JARVIS_READ], now()->addDays(self::days('sanctum.jarvis_token_ttl_days', 90)));
    }

    private static function days(string $key, int $default): int
    {
        return max(1, (int) config($key, $default));
    }
}
