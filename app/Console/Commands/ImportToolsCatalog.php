<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Models\WarehouseInventory;
use App\Support\ProductIdentifiers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportToolsCatalog extends Command
{
    protected $signature = 'tools:import-catalog
                            {--file=scripts/tools_catalog.json : Path to the catalog JSON}
                            {--fresh : Remove previously imported tools products (TL- SKUs) before re-importing}';

    protected $description = 'Import hardware/tools products from file_with_images.html (parsed JSON) with variants';

    private const PARENT_SLUG = 'tools';

    /** slug => [name_ar, name_en, sort] */
    private const SUBCATEGORIES = [
        'tools-abrasives' => ['فراشي وديسكات وأحجار وورق سنبادج', 'Brushes, Discs & Abrasives', 1],
        'tools-building-measuring' => ['أدوات بناء وقياس', 'Building & Measuring Tools', 2],
        'tools-welding-safety' => ['لحام وأدوات سلامة', 'Welding & Safety', 3],
        'tools-locks-hardware' => ['أقفال وأغلاق ومفصلات وخردوات', 'Locks, Latches & Hardware', 4],
        'tools-carpentry' => ['أدوات نجارة ومبارد', 'Carpentry Tools & Files', 5],
        'tools-pliers-electrician' => ['بانسات ومفكات فحص وأدوات كهربائي', 'Pliers & Electrician Tools', 6],
        'tools-hand-tools' => ['مفاتيح ومفكات ومطارق وأطقم عدة', 'Wrenches, Screwdrivers & Tool Sets', 7],
        'tools-plumbing' => ['أدوات سباكة وبواري', 'Plumbing Tools', 8],
        'tools-painting' => ['أدوات دهان', 'Painting Tools', 9],
        'tools-pneumatic-auto' => ['عدد هواء وسيارات ورافعات', 'Pneumatic, Automotive & Lifting', 10],
        'tools-power-tools' => ['عدد كهربائية وبطارية', 'Power Tools', 11],
        'tools-saws-garden' => ['مناشير ومقصات وأدوات زراعية', 'Saws, Shears & Garden Tools', 12],
        'tools-scales' => ['موازين إلكترونية', 'Electronic Scales', 13],
        'tools-workshop-equipment' => ['معدات ورشات', 'Workshop Equipment', 14],
        'tools-power-accessories' => ['ريش ولقم وملحقات مثاقب', 'Drill Bits & Power Tool Accessories', 15],
        'tools-ladders' => ['سلالم', 'Ladders', 16],
    ];

    public function handle(): int
    {
        $file = base_path($this->option('file'));
        $data = is_file($file) ? json_decode(file_get_contents($file), true) : null;

        if (! is_array($data) || empty($data)) {
            $this->error("ملف البيانات غير موجود أو غير صالح: {$file}");
            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $ids = Product::where('sku', 'like', 'TL-%')->pluck('id');
            ProductVariant::whereIn('product_id', $ids)->delete();
            WarehouseInventory::whereIn('product_id', $ids)->delete();
            Product::whereIn('id', $ids)->delete();
            $this->warn('تم حذف ' . $ids->count() . ' منتج سابق.');
        }

        $warehouse = Warehouse::where('code', 'WH-001')->first() ?? Warehouse::first();
        $products = 0;
        $variants = 0;
        $skipped = 0;

        DB::beginTransaction();
        try {
            $categories = $this->ensureCategories();
            $bar = $this->output->createProgressBar(count($data));

            foreach ($data as $item) {
                $sku = sprintf('TL-%04d', $item['n']);
                if (Product::where('sku', $sku)->exists()) {
                    $skipped++;
                    $bar->advance();
                    continue;
                }

                $nameAr = trim($item['name_ar']);
                $price = (float) $item['price'];
                $pack = $item['pack'] ?? null;
                $stock = $pack ?: 0;

                $product = Product::create([
                    'category_id' => $categories[$item['category_slug']] ?? null,
                    'name_ar' => $nameAr,
                    'slug' => ProductIdentifiers::uniqueSlug($nameAr, $sku),
                    'price' => $price,
                    'cost_price' => round($price * 0.85, 2),
                    'unit' => $item['unit'] ?? 'قطعة',
                    'pack_quantity' => $pack,
                    'stock_quantity' => $stock,
                    'sku' => $sku,
                    'image_main' => $item['image_main'] ?? null,
                    'show_price' => (bool) $item['show_price'],
                    'in_stock' => true,
                    'is_active' => true,
                    'sort_order' => $item['n'],
                ]);
                $products++;
                $this->recordStock($warehouse, $product->id, null, $stock);

                foreach ($item['variants'] as $k => $v) {
                    $vPrice = (float) $v['price'];
                    $vStock = (int) ($v['pack'] ?? 0);
                    $specs = array_values(array_filter([
                        $v['size'] ? ['label' => 'القياس', 'value' => $v['size']] : null,
                        $v['pack'] ? ['label' => 'التعبئة', 'value' => $v['pack'] . ' بالكرتونة'] : null,
                    ]));

                    $variant = ProductVariant::create([
                        'product_id' => $product->id,
                        'sku' => $sku . '-' . ($k + 1),
                        'price' => $vPrice,
                        'cost_price' => round($vPrice * 0.85, 2),
                        'stock_quantity' => $vStock,
                        'size' => $v['size'],
                        'specs' => ProductVariant::normaliseSpecs($specs ?: null),
                    ]);
                    $variants++;
                    $this->recordStock($warehouse, $product->id, $variant->id, $vStock);
                }

                $bar->advance();
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error("\nخطأ أثناء الاستيراد: " . $e->getMessage());
            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine(2);
        $this->info("✓ منتجات: {$products} | متغيرات: {$variants} | متجاوزة (موجودة): {$skipped}");

        return self::SUCCESS;
    }

    private function recordStock(?Warehouse $warehouse, int $productId, ?int $variantId, int $qty): void
    {
        if (! $warehouse) {
            return;
        }

        WarehouseInventory::updateOrCreate(
            ['warehouse_id' => $warehouse->id, 'product_id' => $productId, 'product_variant_id' => $variantId],
            ['quantity' => $qty, 'available_quantity' => $qty, 'cost_basis' => 'FIFO']
        );
    }

    /** @return array<string, int> */
    private function ensureCategories(): array
    {
        $parent = Category::where('slug', self::PARENT_SLUG)->firstOrFail();
        $result = ['sanitary' => Category::where('slug', 'sanitary')->value('id')];

        foreach (self::SUBCATEGORIES as $slug => [$ar, $en, $sort]) {
            $cat = Category::firstOrCreate(
                ['slug' => $slug],
                [
                    'name_ar' => $ar,
                    'name_en' => $en,
                    'description' => $ar,
                    'description_ar' => $ar,
                    'description_en' => $en,
                    'icon' => 'fa-screwdriver-wrench',
                    'sort_order' => $sort,
                    'is_active' => true,
                    'parent_id' => $parent->id,
                ]
            );
            $result[$slug] = $cat->id;
        }

        return $result;
    }
}
