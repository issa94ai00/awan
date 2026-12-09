<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\TwoFactorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

/** Opt-in two-factor sign-in for the signed-in user. */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactorService $twoFactor)
    {
    }

    /** Starts enrolment: returns a fresh secret to add to an authenticator app. */
    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($this->twoFactor->enabled($user)) {
            return $this->fail('المصادقة الثنائية مفعّلة بالفعل.');
        }

        $secret = $this->twoFactor->generateSecret();
        $user->forceFill(['two_factor_secret' => Crypt::encryptString($secret), 'two_factor_confirmed_at' => null])->save();

        return response()->json(['success' => true, 'data' => [
            'secret' => $secret,
            'otpauth_uri' => $this->twoFactor->otpauthUri($user, $secret),
        ]]);
    }

    /** Finishes enrolment with a code from the app; returns the recovery codes once. */
    public function confirm(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string']);
        $user = $request->user();
        $secret = $this->twoFactor->secretFor($user);

        if (! $secret || $user->two_factor_confirmed_at) {
            return $this->fail('ابدأ الإعداد أولاً.');
        }
        if (! $this->twoFactor->verify($secret, $request->code)) {
            return $this->fail('الرمز غير صحيح.');
        }

        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = $this->twoFactor->issueRecoveryCodes($user);

        app(AuditService::class)->log('two_factor_enabled', 'user', $user->id, 'تفعيل المصادقة الثنائية', null, null, 'security');

        return response()->json(['success' => true, 'data' => ['recovery_codes' => $codes]]);
    }

    public function disable(Request $request): JsonResponse
    {
        $request->validate(['password' => 'required|string', 'code' => 'required|string']);
        $user = $request->user();

        if (! Hash::check($request->password, $user->password) || ! $this->twoFactor->challenge($user, $request->code)) {
            return $this->fail('كلمة المرور أو الرمز غير صحيح.');
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        app(AuditService::class)->log('two_factor_disabled', 'user', $user->id, 'تعطيل المصادقة الثنائية', null, null, 'security');

        return response()->json(['success' => true, 'data' => null]);
    }

    private function fail(string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => null], 422);
    }
}
