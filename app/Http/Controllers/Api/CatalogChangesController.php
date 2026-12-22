<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tells the app which products changed since its last sync.
 *
 * The app stores the `revision` it was given and sends it back as `since`. The
 * reply lists the product ids that were saved (`upserted`, re-fetch them from
 * `/products?ids=`) and the ids that were removed (`deleted`). The latest change
 * wins when a product changed several times in between.
 *
 * `reset: true` means the app should download the whole catalogue instead: it
 * has no revision yet (`since=0`), it is ahead of this server, its revision is
 * older than the change log still kept, or too much changed to be worth listing.
 */
class CatalogChangesController extends Controller
{
    /** Past this many changed rows, a full download is cheaper than a list. */
    private const MAX_ROWS = 5000;

    public function index(Request $request): JsonResponse
    {
        $since = max(0, (int) $request->query('since', 0));
        $head = (int) (DB::table('catalog_revisions')->max('id') ?? 0);

        // Rows older than the oldest one kept (after pruning) are gone, so an app
        // behind that point cannot be brought up to date by a list.
        $oldest = (int) (DB::table('catalog_revisions')->min('id') ?? 0);

        if ($since === 0 || $since > $head || ($oldest > 0 && $since < $oldest - 1)) {
            return $this->reply($head, reset: true);
        }

        $rows = DB::table('catalog_revisions')
            ->where('id', '>', $since)
            ->where('id', '<=', $head)
            ->orderBy('id')
            ->get(['product_id', 'op']);

        if ($rows->count() > self::MAX_ROWS) {
            return $this->reply($head, reset: true);
        }

        $latest = [];
        foreach ($rows as $row) {
            $latest[(int) $row->product_id] = $row->op;
        }

        return $this->reply(
            $head,
            upserted: array_keys(array_filter($latest, fn (string $op) => $op === 'upsert')),
            deleted: array_keys(array_filter($latest, fn (string $op) => $op === 'delete')),
        );
    }

    /**
     * @param  list<int>  $upserted
     * @param  list<int>  $deleted
     */
    private function reply(int $revision, bool $reset = false, array $upserted = [], array $deleted = []): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => '',
            'data' => [
                'revision' => $revision,
                'reset' => $reset,
                'upserted' => array_values($upserted),
                'deleted' => array_values($deleted),
            ],
        ]);
    }
}
