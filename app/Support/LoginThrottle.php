<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Pembatas percobaan login (web, API lama, aplikasi Android).
 * - 5 kali gagal per username+IP per menit
 * - 20 kali gagal per username per 15 menit (menahan tebakan dari banyak IP)
 */
class LoginThrottle
{
    private const PER_IP_MAX = 5;
    private const PER_IP_DECAY = 60;
    private const PER_USER_MAX = 20;
    private const PER_USER_DECAY = 900;

    private static function keys(Request $request, string $username): array
    {
        $u = Str::lower(trim($username));
        return ['login:' . $u . '|' . $request->ip(), 'login-user:' . $u];
    }

    /** Detik tunggu bila sedang diblokir, atau 0 bila boleh mencoba. */
    public static function blockedFor(Request $request, string $username): int
    {
        [$ipKey, $userKey] = self::keys($request, $username);
        if (RateLimiter::tooManyAttempts($ipKey, self::PER_IP_MAX)) {
            return RateLimiter::availableIn($ipKey);
        }
        if (RateLimiter::tooManyAttempts($userKey, self::PER_USER_MAX)) {
            return RateLimiter::availableIn($userKey);
        }
        return 0;
    }

    public static function failed(Request $request, string $username): void
    {
        [$ipKey, $userKey] = self::keys($request, $username);
        RateLimiter::hit($ipKey, self::PER_IP_DECAY);
        RateLimiter::hit($userKey, self::PER_USER_DECAY);
    }

    public static function succeeded(Request $request, string $username): void
    {
        [$ipKey, $userKey] = self::keys($request, $username);
        RateLimiter::clear($ipKey);
        RateLimiter::clear($userKey);
    }

    public static function message(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));
        return "Terlalu banyak percobaan login. Silakan coba lagi dalam {$minutes} menit.";
    }
}
