<?php

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;

function changes(int $since): array
{
    return test()->getJson('/api/v1/catalog/changes?since='.$since)->assertOk()->json('data');
}

function headRevision(): int
{
    return (int) (DB::table('catalog_revisions')->max('id') ?? 0);
}

it('asks for a full download when the app has no revision yet', function () {
    Product::factory()->create();

    $data = changes(0);

    expect($data['reset'])->toBeTrue()
        ->and($data['revision'])->toBe(headRevision());
});

it('reports a product saved since the revision', function () {
    $product = Product::factory()->create();
    $rev = headRevision();

    $product->update(['price' => 99]);
    $data = changes($rev);

    expect($data['reset'])->toBeFalse()
        ->and($data['upserted'])->toBe([$product->id])
        ->and($data['deleted'])->toBe([]);
});

it('catches a raw update that bypasses the model', function () {
    $product = Product::factory()->create();
    $rev = headRevision();

    DB::table('products')->where('id', $product->id)->update(['stock_quantity' => 3]);

    expect(changes($rev)['upserted'])->toBe([$product->id]);
});

it('catches a stock increment that bypasses model events', function () {
    $product = Product::factory()->create(['stock_quantity' => 1]);
    $rev = headRevision();

    $product->increment('stock_quantity', 5);

    expect(changes($rev)['upserted'])->toBe([$product->id]);
});

it('reports a deleted product as deleted', function () {
    $product = Product::factory()->create();
    $rev = headRevision();

    $product->delete();
    $data = changes($rev);

    expect($data['deleted'])->toBe([$product->id])
        ->and($data['upserted'])->toBe([]);
});

it('reports a variant change against its product', function () {
    $product = Product::factory()->create();
    $rev = headRevision();

    ProductVariant::create(['product_id' => $product->id, 'sku' => 'V-1', 'price' => 10, 'stock_quantity' => 2]);

    expect(changes($rev)['upserted'])->toBe([$product->id]);
});

it('keeps only the latest change for a product that changed several times', function () {
    $product = Product::factory()->create();
    $rev = headRevision();

    $product->update(['price' => 5]);
    $product->update(['price' => 6]);
    $product->delete();

    $data = changes($rev);
    expect($data['deleted'])->toBe([$product->id])
        ->and($data['upserted'])->toBe([]);
});

it('asks for a full download when the app is ahead of this server', function () {
    Product::factory()->create();

    expect(changes(headRevision() + 1000)['reset'])->toBeTrue();
});

it('filters the product list by ids, capped at 100', function () {
    $a = Product::factory()->create(['is_active' => true]);
    $b = Product::factory()->create(['is_active' => true]);
    Product::factory()->create(['is_active' => true]);

    $ids = collect($this->getJson("/api/v1/products?ids={$a->id},{$b->id}&per_page=100")->assertOk()->json('data'))
        ->pluck('id')
        ->sort()
        ->values()
        ->all();

    expect($ids)->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

it('asks for a full download when the change log was pruned past the app revision', function () {
    $product = Product::factory()->create();
    $product->update(['price' => 1]);
    $product->update(['price' => 2]);
    $product->update(['price' => 3]);
    $oldest = (int) DB::table('catalog_revisions')->min('id');
    $head = headRevision();

    // Rows up to and including the app's revision are pruned away.
    DB::table('catalog_revisions')->where('id', '<', $head - 1)->delete();

    expect(changes($oldest - 5)['reset'])->toBeTrue()
        ->and(changes($head - 1)['reset'])->toBeFalse();
});

it('prunes change-log rows older than the retention window and keeps recent ones', function () {
    $product = Product::factory()->create();
    $product->update(['price' => 1]);
    $old = (int) DB::table('catalog_revisions')->min('id');
    DB::table('catalog_revisions')->where('id', $old)->update(['created_at' => now()->subDays(40)]);
    $recent = (int) DB::table('catalog_revisions')->max('id');

    $this->artisan('catalog:prune-revisions')->assertSuccessful();

    expect(DB::table('catalog_revisions')->where('id', $old)->exists())->toBeFalse()
        ->and(DB::table('catalog_revisions')->where('id', $recent)->exists())->toBeTrue();
});
