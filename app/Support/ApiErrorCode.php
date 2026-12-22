<?php

namespace App\Support;

/**
 * Stable, machine-readable code for an API error, derived from its HTTP status.
 *
 * Clients branch on the code, not on the Arabic/English message text, which can
 * change. A response that already carries its own `code` (such as
 * `session_revoked`) keeps it.
 */
final class ApiErrorCode
{
    public static function forStatus(int $status): string
    {
        return match (true) {
            $status === 401 => 'unauthenticated',
            $status === 403 => 'forbidden',
            $status === 404 => 'not_found',
            $status === 405 => 'method_not_allowed',
            $status === 409 => 'conflict',
            $status === 422 => 'validation',
            $status === 426 => 'upgrade_required',
            $status === 429 => 'rate_limited',
            $status >= 500 => 'server_error',
            default => 'http_error',
        };
    }
}
