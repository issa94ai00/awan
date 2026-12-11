<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Throwable;

/**
 * Writes docs/field-api-contract.md from the live `api/v1/field` routes and the
 * validation rules in their controllers, so the app team's contract cannot
 * drift from the code (tests/Feature/FieldContractTest.php fails if it does).
 */
class FieldContract extends Command
{
    protected $signature = 'field:contract {--check : Exit non-zero if the committed file is out of date}';

    protected $description = 'Generate the Awaan POS field API contract (docs/field-api-contract.md)';

    public static function path(): string
    {
        return base_path('docs/field-api-contract.md');
    }

    public function handle(): int
    {
        $markdown = $this->render();

        if ($this->option('check')) {
            return is_file(self::path()) && file_get_contents(self::path()) === $markdown ? self::SUCCESS : self::FAILURE;
        }

        file_put_contents(self::path(), $markdown);
        $this->info('Wrote '.self::path());

        return self::SUCCESS;
    }

    public function render(): string
    {
        $out = [];
        $out[] = "# Awaan POS — Field API contract\n";
        $out[] = "Generated from the live routes and controller validation rules by `php artisan field:contract` (see `app/Console/Commands/FieldContract.php`). Do not edit by hand.\n";
        $out[] = "## Conventions\n";
        $out[] = "- Base URL: `/api/v1/field`. All routes require `Authorization: Bearer <Sanctum token>` (from `POST /api/v1/auth/login`).";
        $out[] = "- `X-App-Version: <semver>` on every request. Builds below the server's `field_min_app_version` get HTTP **426** with `code: app_update_required` and `min_version`.";
        $out[] = "- `X-Device-Time: <ISO-8601>` on every request. The server stores it beside its own time and answers with `X-Server-Time` and `X-Clock-Skew-Seconds`.";
        $out[] = "- `Idempotency-Key: <string ≤100>` on every write queued offline. The first response is stored for the same token + method + path + key and replayed on retries; 5xx and 401/408/409/419/429 are never stored. A request still in flight returns **409** — retry later.";
        $out[] = "- Envelope: `{ success: bool, message?: string, data: ... }`. Validation failures are **422** with `errors`. Missing permission is **403**.";
        $out[] = "- Order refusals (422) carry `data.reason`: `insufficient_stock`, `supply_confirmation_required` (answer by resending with `supply_from_main: true`, same `Idempotency-Key`), `variant_required`, `variant_mismatch`. Only 2xx responses are stored under a key, so a corrected retry with the same key runs again.";
        $out[] = "- `GET /field/me` returns `data.settings.require_variant`. When true (admin setting `field_require_variant`), every order and preview line for a product that has variants must send `product_variant_id`.";
        $out[] = "- Rate limits: `POST /auth/login` is limited per account and address (a 429 carries `code: rate_limited`, `retry_after` seconds and a `Retry-After` header); every `/field/*` route is limited per signed-in user (" . \App\Support\RateLimits::FIELD_PER_USER . " per minute, sized for an offline-queue replay). On 429 wait `retry_after` and resend the same operation with the same `Idempotency-Key` — a 429 is never stored.";
        $out[] = "- A 401 with `code: session_revoked` means an admin ended this phone's session (lost or stolen device): wipe local data and sign out. Any other 401 is an ordinary expired or invalid token.";
        $out[] = "- `GET /field/me` also returns `data.settings.arrival_radius_m` (setting `field_arrival_radius_m`, 0 = off). When above 0, a check-in farther than that from the customer's saved location is refused with 422 `data.reason: too_far` — unless `data.settings.arrival_strict` is false (setting `field_arrival_strict`), in which case it is accepted and flagged `is_remote_checkin: true`. Every check-in with a known customer location stores `distance_m`.";
        $out[] = "- Permission names below are Spatie permissions; admins bypass them.\n";
        $out[] = "## Endpoints\n";

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/field'))
            ->sortBy(fn ($r) => $r->uri().implode('|', $r->methods()));

        $rules = function (string $class, string $method): array {
            try {
                $m = new ReflectionMethod($class, $method);
            } catch (Throwable) {
                return [];
            }
            $src = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
            // Rules may sit in a helper such as `$this->storeRules()`; read its `return [...]`.
            if (preg_match('/\$this->(\w+Rules)\(\)/', $src, $helper)) {
                try {
                    $h = new ReflectionMethod($class, $helper[1]);
                    $src = implode('', array_slice(file($h->getFileName()), $h->getStartLine() - 1, $h->getEndLine() - $h->getStartLine() + 1));
                    $src = preg_replace('/\]\s*;\s*\}\s*$/s', ']);', preg_replace('/return\s*\[/', 'validate([', $src, 1));
                } catch (Throwable) {
                }
            }
            if (! preg_match('/(?:validate|Validator::make)\((?:[^\[]*?)\[(.*?)\]\s*\)+\s*;/s', $src, $mm)) {
                return [];
            }
            preg_match_all("/'([\w.*]+)'\s*=>\s*(?:'([^']*)'|\[([^\]]*)\])/", $mm[1], $all, PREG_SET_ORDER);

            return collect($all)->mapWithKeys(fn ($x) => [$x[1] => $x[2] !== '' ? $x[2] : trim(preg_replace("/['\s]+/", ' ', $x[3] ?? ''))])->all();
        };

        foreach ($routes as $route) {
            $methods = implode('|', array_diff($route->methods(), ['HEAD']));
            $uri = '/'.str_replace('api/v1/', '', $route->uri());
            $action = $route->getActionName();
            $perm = collect($route->gatherMiddleware())->filter(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'))->map(fn ($m) => substr($m, 11))->implode(', ');

            $out[] = "### `{$methods} {$uri}`\n";
            if ($perm) {
                $out[] = "Permission: `{$perm}`\n";
            }
            if (str_contains($action, '@')) {
                [$class, $fn] = explode('@', $action);
                $out[] = 'Handler: `'.class_basename($class)."::{$fn}`\n";
                $r = $rules($class, $fn);
                if ($r) {
                    $out[] = "| Field | Rules |\n|---|---|";
                    foreach ($r as $field => $rule) {
                        $out[] = "| `{$field}` | `".str_replace('|', '\\|', $rule)."` |";
                    }
                    $out[] = '';
                }
            }
        }

        return implode("\n", $out)."\n";
    }
}
