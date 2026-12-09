<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a write safe to retry.
 *
 * The mobile app queues writes made offline and replays them when the
 * connection returns. A request that timed out on the phone may still have
 * been committed here, so the replay would create a second quote or order.
 * The app sends one `Idempotency-Key` per logical write; the first response
 * for that key is stored and returned as-is to every repeat.
 *
 * Scoped by the signed-in user (the bearer token, or IP, when there is none),
 * method and path, so a key can never surface another user's response. By user
 * rather than by token: the phone may log in again between the first attempt and
 * the replay, and a new token must not turn a retry into a second order.
 *
 * Only successful (2xx) responses are stored. A failure — validation, a missing
 * dependency, "update the app", "confirm the supply top-up" — wrote nothing, so
 * the retry has to run again against the state of the world it finds. Storing it
 * would replay the old refusal for a day and strand the queued operation.
 */
class IdempotentRequest
{
    private const TTL_SECONDS = 86400;

    private const LOCK_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '' || strlen($key) > 100 || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $scope = $this->scope($request);
        $cacheKey = 'idem:'.sha1($scope.'|'.$request->method().'|'.$request->path().'|'.$key);

        if ($stored = Cache::get($cacheKey)) {
            return $this->replay($stored);
        }

        $lock = Cache::lock($cacheKey.':lock', self::LOCK_SECONDS);

        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'الطلب نفسه قيد المعالجة، أعد المحاولة بعد قليل',
            ], 409);
        }

        try {
            // Another attempt may have finished while this one waited.
            if ($stored = Cache::get($cacheKey)) {
                return $this->replay($stored);
            }

            $response = $next($request);
            $status = $response->getStatusCode();

            if ($status >= 200 && $status < 300) {
                Cache::put($cacheKey, [
                    'status' => $status,
                    'content' => $response->getContent(),
                    'type' => $response->headers->get('Content-Type', 'application/json'),
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * Who a key belongs to: the signed-in user, else the raw token, else the IP.
     * A failed lookup (database unreachable, token store missing) falls back to
     * the token rather than failing the request here — authentication reports
     * that problem properly further down.
     */
    private function scope(Request $request): string
    {
        try {
            $user = $request->user('sanctum');
        } catch (\Throwable) {
            $user = null;
        }

        return $user
            ? 'user:'.$user->getAuthIdentifier()
            : ($request->bearerToken() ?: 'ip:'.$request->ip());
    }

    /**
     * @param  array{status:int, content:string|false, type:string}  $stored
     */
    private function replay(array $stored): Response
    {
        return response((string) $stored['content'], $stored['status'])
            ->header('Content-Type', $stored['type'])
            ->header('Idempotent-Replayed', 'true');
    }
}
