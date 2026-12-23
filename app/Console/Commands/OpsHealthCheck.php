<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Daily health check. Findings go to the application log only (no e-mail),
 * as a `ops.health` warning per problem, so they show up in the existing log
 * review. Nothing is changed by this command.
 */
class OpsHealthCheck extends Command
{
    protected $signature = 'ops:health-check';

    protected $description = 'Check error log, failed jobs, queue backlog, backups and scheduler; log problems';

    public function handle(): int
    {
        $problems = [];

        // 1. Error-level entries in yesterday's log file.
        $logFile = storage_path('logs/laravel-'.now()->subDay()->format('Y-m-d').'.log');
        if (File::exists($logFile)) {
            $errors = preg_match_all('/'.preg_quote(app()->environment(), '/').'\.(ERROR|CRITICAL|ALERT|EMERGENCY): /', File::get($logFile));
            if ($errors > 0) {
                $problems['errors_yesterday'] = $errors;
            }
        }

        // 2. Failed jobs.
        $failed = DB::table('failed_jobs')->count();
        if ($failed > 0) {
            $problems['failed_jobs'] = $failed;
        }

        // 3. Queue backlog: a job waiting more than 15 minutes means the worker is stalled.
        $oldest = DB::table('jobs')->min('created_at');
        if ($oldest && now()->timestamp - (int) $oldest > 15 * 60) {
            $problems['queue_stalled_since'] = date('Y-m-d H:i', (int) $oldest);
        }

        // 4. Newest database backup older than 26 hours.
        $backups = glob(storage_path('app/backups/*.sql.gz')) ?: [];
        $newest = $backups ? max(array_map('filemtime', $backups)) : 0;
        if ($newest === 0 || now()->timestamp - $newest > 26 * 3600) {
            $problems['backup_stale'] = $newest ? date('Y-m-d H:i', $newest) : 'none';
        }

        // 5. Scheduler heartbeat: the cron entry runs every minute and appends to scheduler.log.
        $sched = storage_path('logs/scheduler.log');
        if (File::exists($sched) && now()->timestamp - filemtime($sched) > 15 * 60) {
            $problems['scheduler_stale'] = date('Y-m-d H:i', filemtime($sched));
        }

        if ($problems === []) {
            $this->info('ok');
            Log::info('ops.health ok');

            return self::SUCCESS;
        }

        foreach ($problems as $check => $value) {
            Log::warning('ops.health', ['check' => $check, 'value' => $value]);
            $this->warn("{$check}: {$value}");
        }

        return self::SUCCESS;
    }
}
