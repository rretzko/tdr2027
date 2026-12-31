<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One failed-password counter per account per IP, shared by every way to
 * sign in with a password (TDR Login, StudentFolder Login, Fortify's
 * POST /login).
 *
 * The key is the account the identifier resolves to, not the text typed:
 * lookups normalize what they're given (trimmed, lower-cased email; the
 * phone's digits only), so a key on the raw text gave each spelling of the
 * same account — "201-555-1234", "(201) 555 1234", " jane@x.com" — its own
 * fresh five tries, i.e. unlimited guesses.
 */
final class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    public static function key(string $identifier, ?User $user, ?string $ip): string
    {
        $subject = $user !== null
            ? 'user:'.$user->id
            : 'id:'.self::normalize($identifier);

        return 'login|'.$subject.'|'.$ip;
    }

    /**
     * @throws ValidationException
     */
    public static function ensureNotLimited(string $key, string $field): void
    {
        if (! RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return;
        }

        event(new Lockout(request()));

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            $field => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public static function hit(string $key): void
    {
        RateLimiter::hit($key, self::DECAY_SECONDS);
    }

    public static function clear(string $key): void
    {
        RateLimiter::clear($key);
    }

    /**
     * The same normalization the lookups apply, for identifiers that match
     * no account (so a typo'd address still has one counter, not many).
     */
    private static function normalize(string $identifier): string
    {
        $identifier = trim($identifier);

        if (str_contains($identifier, '@')) {
            return Str::transliterate(Str::lower($identifier));
        }

        return (string) preg_replace('/\D/', '', $identifier);
    }
}
