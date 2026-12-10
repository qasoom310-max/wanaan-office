<?php

namespace App\Office;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * One tap from one office to another, already signed in. The office you leave writes a
 * pass (who you are, which office, valid one minute, usable once), signed with the key
 * every office shares (OFFICES_KEY); the office you enter checks it and signs you in as
 * the same person, by email. Without the key, the switch just opens the other office's
 * sign-in page.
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

    public function pass(string $email, string $to): string
    {
        $body = rtrim(strtr(base64_encode((string) json_encode(['email' => $email, 'to' => $to, 'exp' => time() + self::VALID_SECONDS, 'once' => Str::random(24)])), '+/', '-_'), '=');

        return $body.'.'.hash_hmac('sha256', $body, (string) config('office.offices_key'));
    }

    /** The email the pass vouches for, or null when it is forged, old, used, or for another office. */
    public function check(string $pass): ?string
    {
        if (! self::ready() || ! str_contains($pass, '.')) {
            return null;
        }
        [$body, $signature] = explode('.', $pass, 2);
        if (! hash_equals(hash_hmac('sha256', $body, (string) config('office.offices_key')), $signature)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        if (! is_array($data) || ($data['to'] ?? null) !== config('office.profile') || ! is_int($data['exp'] ?? null) || $data['exp'] < time() || ! is_string($data['email'] ?? null) || ! is_string($data['once'] ?? null)) {
            return null;
        }

        // Usable once.
        return Cache::add('office-switch:'.$data['once'], true, self::VALID_SECONDS * 2) ? $data['email'] : null;
    }
}
