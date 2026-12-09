<?php

namespace App\Console\Commands;

use App\Models\FieldLocationPing;
use App\Models\Setting;
use Illuminate\Console\Command;

class FieldPruneLocations extends Command
{
    protected $signature = 'field:prune-locations';

    protected $description = 'Delete location pings older than the retention window (field_location_retention_days, default 30)';

    public function handle(): int
    {
        $days = max(1, (int) Setting::get('field_location_retention_days', 30));
        $deleted = FieldLocationPing::where('recorded_at', '<', now()->subDays($days))->delete();
        $this->info("Deleted {$deleted} location pings older than {$days} days.");

        return self::SUCCESS;
    }
}
