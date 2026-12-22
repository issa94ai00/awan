<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deletes catalogue change-log rows older than the retention window.
 *
 * An app whose revision was pruned past gets `reset: true` from
 * /catalog/changes and downloads the whole catalogue again, so pruning is safe.
 */
class CatalogPruneRevisions extends Command
{
    protected $signature = 'catalog:prune-revisions {--days=30 : Keep changes from this many days}';

    protected $description = 'Delete old rows from the catalogue change log';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = DB::table('catalog_revisions')
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->info("Pruned {$deleted} catalogue revisions older than {$days} days.");

        return self::SUCCESS;
    }
}
