<?php

namespace App\Support;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Request limits for the API, registered once at boot.
 *
 * - `login`: password and second-factor guessing. The second factor is checked
 *   inside the login call, so this one limit covers both.
 * - `sensitive`: actions a stolen token could abuse to learn a secret
 *   (changing the password, confirming 2FA enrolment).
 * - `field`: the Awaan POS app. Generous on purpose: after hours offline the
 *   phone replays its whole queue in one burst, and a limit that cut the burst
 *   would strand legitimate writes. It exists to stop a runaway client or a
 *   scraper, not to pace a rep.
 *
 * Every refusal is a 429 in the app's usual envelope with `Retry-After`, which
 * the idempotency middleware never stores, so the queued write simply retries.
 */
class RateLimits
{
    public const LOGIN_PER_ACCOUNT_AND_IP = 5;   // per minute

    public const LOGIN_PER_ACCOUNT = 15;         // per minute, from anywhere

    public const LOGIN_PER_IP = 60;              // per minute; an office shares one address

    public const SENSITIVE_PER_USER = 10;        // per minute

    public const FIELD_PER_USER = 240;           // per minute

    public const FIELD_PER_IP = 60;              // per minute, unauthenticated

    public static function register(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $account = Str::lower(trim((string) ($request->input('email') ?: $request->input('phone') ?: '')));

            return [
                self::limit(self::LOGIN_PER_ACCOUNT_AND_IP, 'محاولات دخول كثيرة. حاول بعد قليل.')->by("login:{$account}|{$request->ip()}"),
                self::limit(self::LOGIN_PER_ACCOUNT, 'محاولات دخول كثيرة لهذا الحساب. حاول بعد قليل.')->by("login-account:{$account}"),
                self::limit(self::LOGIN_PER_IP, 'محاولات كثيرة من هذا العنوان. حاول بعد قليل.')->by("login-ip:{$request->ip()}"),
            ];
        });

        RateLimiter::for('sensitive', fn (Request $request) => self::limit(
            self::SENSITIVE_PER_USER, 'محاولات كثيرة. حاول بعد قليل.'
        )->by('sensitive:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('field', function (Request $request) {
            $user = $request->user();

            return $user
                ? self::limit(self::FIELD_PER_USER, 'طلبات كثيرة جداً. أعد المحاولة بعد لحظات.')->by('field:'.$user->getAuthIdentifier())
                : self::limit(self::FIELD_PER_IP, 'طلبات كثيرة جداً. أعد المحاولة بعد لحظات.')->by('field-ip:'.$request->ip());
        });
    }

    private static function limit(int $perMinute, string $message): Limit
    {
        return Limit::perMinute($perMinute)->response(fn (Request $request, array $headers) => response()->json([
            'success' => false,
            'code' => 'rate_limited',
            'message' => $message,
            'retry_after' => (int) ($headers['Retry-After'] ?? 60),
            'data' => null,
        ], 429, $headers));
    }
}
