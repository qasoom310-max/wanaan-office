<?php

namespace App\Office;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One tap from one office to another, already signed in. The office you leave writes a
 * pass (who you are, which office, valid one minute, usable once), signed with a key
 * made from the one every office shares (OFFICES_KEY); the office you enter checks it and
 * signs you in as the same person: same email AND same password, so an account made or
 * reset in one office never opens another. Without the key, the switch just opens the
 * other office's sign-in page.
 */
class OfficeSwitch
{
    public const VALID_SECONDS = 60;

    /** @return array<string, array{name: string, path: string}> the other offices */
    public static function others(): array
    {
        return array_filter((array) config('office.offices'), fn (string $office): bool => $office !== config('office.profile'), ARRAY_FILTER_USE_KEY);
    }

    public static function ready(): bool
    {
        return strlen((string) config('office.offices_key')) >= 32;
    }

    /** A key for one use only, made from the shared one: a leak of one never gives the other. */
    public static function keyFor(string $purpose): string
    {
        return hash_hmac('sha256', $purpose, (string) config('office.offices_key'));
    }

    /** What ties a pass to the password: changes when it is changed or reset. */
    private static function passwordMark(string $passwordHash): string
    {
        return hash_hmac('sha256', $passwordHash, self::keyFor('password-mark'));
    }

    public function pass(User $user, string $to, ?int $expires = null): string
    {
        $body = rtrim(strtr(base64_encode((string) json_encode([
            'email' => $user->email, 'mark' => self::passwordMark((string) $user->getAuthPassword()),
            'to' => $to, 'exp' => $expires ?? time() + self::VALID_SECONDS, 'once' => Str::random(24),
        ])), '+/', '-_'), '=');

        return $body.'.'.hash_hmac('sha256', $body, self::keyFor('switch'));
    }

    /** The person the pass vouches for, or null when it is forged, old, used, for another office, or the password differs. */
    public function check(string $pass): ?User
    {
        if (! self::ready() || ! str_contains($pass, '.')) {
            return null;
        }
        [$body, $signature] = explode('.', $pass, 2);
        if (! hash_equals(hash_hmac('sha256', $body, self::keyFor('switch')), $signature)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        if (! is_array($data) || ($data['to'] ?? null) !== config('office.profile') || ! is_int($data['exp'] ?? null) || $data['exp'] < time()
            || ! is_string($data['email'] ?? null) || ! is_string($data['mark'] ?? null) || ! is_string($data['once'] ?? null)) {
            return null;
        }
        $user = User::where('email', $data['email'])->whereNull('disabled_at')->first();
        if ($user === null || ! hash_equals(self::passwordMark((string) $user->getAuthPassword()), $data['mark'])) {
            return null;
        }

        // Usable once.
        return Cache::add('office-switch:'.$data['once'], true, self::VALID_SECONDS * 2) ? $user : null;
    }
}
