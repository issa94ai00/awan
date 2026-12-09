<?php

use Carbon\Carbon;
use App\Http\Controllers\Api\AccountingReportController;

/**
 * bucketFor() was moved off Carbon onto plain date arithmetic for speed. This
 * holds it to the old Carbon answer across every bucket edge and a DST month.
 */
function carbonBucket(string $due, string $asOf): string
{
    $days = Carbon::parse($asOf)->diffInDays(Carbon::parse($due), false);
    if ($days >= 0) {
        return 'current';
    }
    $o = abs($days);

    return match (true) {
        $o <= 30 => '1_30', $o <= 60 => '31_60', $o <= 90 => '61_90', default => 'over_90',
    };
}

it('buckets exactly as the Carbon implementation did', function () {
    $m = new ReflectionMethod(AccountingReportController::class, 'bucketFor');
    $m->setAccessible(true);
    $controller = app(AccountingReportController::class);

    foreach (['2026-12-09', '2026-03-29', '2026-10-25', '2027-01-01'] as $asOf) {
        for ($offset = -120; $offset <= 20; $offset++) {
            $due = Carbon::parse($asOf)->addDays($offset)->toDateString();
            expect($m->invoke($controller, $due, $asOf))->toBe(carbonBucket($due, $asOf), "$due as of $asOf");
        }
    }

    expect($m->invoke($controller, null, '2026-12-09'))->toBe('current');
    expect($m->invoke($controller, '2026-12-09 14:30:00', '2026-12-09'))->toBe('current');
});
