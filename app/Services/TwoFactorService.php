<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Time-based one-time passwords (RFC 6238: SHA-1, 6 digits, 30 s) with
 * single-use recovery codes. The secret is stored encrypted; recovery codes
 * are stored hashed.
 */
class TwoFactorService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(): string
    {
        $secret = '';
        foreach (str_split(random_bytes(20)) as $byte) {
            $secret .= self::ALPHABET[ord($byte) % 32];
        }

        return $secret;
    }

    public function otpauthUri(User $user, string $secret): string
    {
        return sprintf('otpauth://totp/%s:%s?secret=%s&issuer=%s&digits=6&period=30',
            rawurlencode('Awaan ERP'), rawurlencode($user->email), $secret, rawurlencode('Awaan ERP'));
    }

    public function code(string $secret, ?int $timestamp = null): string
    {
        $counter = intdiv($timestamp ?? time(), 30);
        $hash = hash_hmac('sha1', pack('J', $counter), $this->base32Decode($secret), true);
        $offset = ord($hash[19]) & 0xf;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Accepts the current code and one step either side for clock drift. */
    public function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        $code = preg_replace('/\s+/', '', $code);
        $now = $timestamp ?? time();
        foreach ([-30, 0, 30] as $drift) {
            if (hash_equals($this->code($secret, $now + $drift), $code)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int,string> plain recovery codes (shown once) */
    public function issueRecoveryCodes(User $user): array
    {
        $plain = collect(range(1, 8))->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery_codes' => json_encode(array_map(fn ($c) => Hash::make($c), $plain))])->save();

        return $plain;
    }

    /** Checks a TOTP code or burns a recovery code. */
    public function challenge(User $user, string $input): bool
    {
        $secret = $this->secretFor($user);
        if ($secret && $this->verify($secret, $input)) {
            return true;
        }

        $hashes = json_decode((string) $user->two_factor_recovery_codes, true) ?: [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check(trim($input), $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => json_encode(array_values($hashes))])->save();

                return true;
            }
        }

        return false;
    }

    public function secretFor(User $user): ?string
    {
        return $user->two_factor_secret ? Crypt::decryptString($user->two_factor_secret) : null;
    }

    public function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && $user->two_factor_secret !== null;
    }

    private function base32Decode(string $s): string
    {
        $bits = '';
        foreach (str_split(strtoupper($s)) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
