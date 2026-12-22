<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

use App\Http\Middleware\IdempotentRequest;
use App\Http\Middleware\IsAdmin;
use App\Http\Middleware\LoadSettings;
use App\Http\Middleware\TrackVisitors;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\DenySalesScoped;
use App\Http\Middleware\DenySalesRep;
use App\Http\Middleware\EnsureCanEditProducts;
use App\Http\Middleware\EnsureCanManageOrders;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureMaster;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SetLocale;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => IsAdmin::class,
            'permission' => CheckPermission::class,
            'manage_orders' => EnsureCanManageOrders::class,
            'role' => RequireRole::class,
            'feature' => EnsureFeatureEnabled::class,
            'master' => EnsureMaster::class,
            'not_sales_scoped' => DenySalesScoped::class,
            'not_sales_rep' => DenySalesRep::class,
            'edit_products' => EnsureCanEditProducts::class,
            'field_gate' => \App\Http\Middleware\FieldAppGate::class,
        ]);
        $middleware->web(append: [
            SetLocale::class,
            LoadSettings::class,
            TrackVisitors::class,
        ]);
        // The API routes sit inside a group that applies the `web` stack (for
        // SetLocale, LoadSettings and the session the cart needs), which drags
        // CSRF verification along with it. Every write from the admin SPA then
        // failed with "CSRF token mismatch", because it authenticates with a
        // Sanctum bearer token and carries no CSRF token.
        //
        // Exempting the API is the right boundary: CSRF defends cookie-based
        // requests the browser attaches automatically, whereas a bearer token
        // has to be read from storage and set deliberately, which a cross-site
        // attacker cannot do.
        // Writes replayed by the mobile app's offline queue carry an
        // Idempotency-Key; repeats get the first response back.
        $middleware->api(prepend: [
            IdempotentRequest::class,
        ]);
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Every API error carries a stable `code` and the `success` flag of the
        // envelope, so the app can branch without parsing message text. Responses
        // that already set their own code (session_revoked) are left as they are.
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            if (! $request->is('api/*') || ! $response instanceof \Illuminate\Http\JsonResponse) {
                return $response;
            }
            // A plain 401 stays code-less: the app tells `session_revoked` apart by
            // the presence of a code, so an ordinary expired token must not get one.
            if ($response->getStatusCode() === 401) {
                return $response;
            }
            $body = $response->getData(true);
            if (! is_array($body) || array_key_exists('code', $body)) {
                return $response;
            }
            // Existing keys win; only missing ones are added.
            $body = $body + [
                'success' => false,
                'code' => \App\Support\ApiErrorCode::forStatus($response->getStatusCode()),
            ];
            $response->setData($body);

            return $response;
        });

        // A token an admin revoked ("revoke sessions" on the team screen) answers
        // 401 `session_revoked`, so the field app can wipe a lost phone's data.
        // Every other missing/expired token keeps the framework's plain 401.
        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, \Illuminate\Http\Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }
            $bearer = (string) $request->bearerToken();
            $id = str_contains($bearer, '|') ? (int) strstr($bearer, '|', true) : 0;
            if ($id > 0 && \Illuminate\Support\Facades\DB::table('revoked_sessions')->where('token_id', $id)->exists()) {
                return response()->json([
                    'success' => false,
                    'code' => 'session_revoked',
                    'message' => 'تم إنهاء هذه الجلسة من الإدارة.',
                    'data' => null,
                ], 401);
            }

            return null;
        });
    })->create();
