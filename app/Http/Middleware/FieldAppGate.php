<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Guards the field API (ERP-24):
 *  - refuses app builds older than the `field_min_app_version` setting (HTTP 426);
 *  - reads the phone's clock from `X-Device-Time` so writes can store it beside
 *    the server's, and reports the skew to the app on every response.
 */
class FieldAppGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $min = trim((string) Setting::get('field_min_app_version', ''));
        $version = trim((string) $request->header('X-App-Version', ''));

        if ($min !== '' && ($version === '' || version_compare($version, $min, '<'))) {
            return response()->json([
                'success' => false,
                'code' => 'app_update_required',
                'message' => 'يلزم تحديث التطبيق إلى الإصدار '.$min.' أو أحدث للمتابعة.',
                'min_version' => $min,
                'data' => null,
            ], 426);
        }

        $device = null;
        if ($raw = $request->header('X-Device-Time')) {
            try {
                $device = Carbon::parse($raw);
            } catch (Throwable) {
                $device = null;
            }
        }
        $request->attributes->set('device_time', $device);

        $response = $next($request);

        $response->headers->set('X-Server-Time', now()->toIso8601String());
        if ($device) {
            $response->headers->set('X-Clock-Skew-Seconds', (string) now()->diffInSeconds($device, false));
        }

        return $response;
    }
}
