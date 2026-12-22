<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Support\ImageStore;
use App\Support\ProductIdentifiers;
use App\Models\Product;
use App\Models\Category;
use App\Models\WarehouseInventory;
use App\Services\Inventory\InventoryService;
use App\Services\ProductExcelService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ProductController extends Controller
{
    /**
     * Expand a set of selected classification ids to the ids a product filter
     * should actually match: the categories themselves plus their subcategories.
     *
     * A parent section (Bahsas, say) holds no products of its own — every item
     * is filed under one of its subcategories — so a literal `whereIn` on the
     * parent id alone returns nothing, which reads to the user as "this
     * classification is empty". The taxonomy is two levels deep, so one child
     * lookup covers the whole subtree.
     *
     * @param  array<int, mixed>  $ids
     * @return array<int, int>
     */
    private function categoryFilterIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if (empty($ids)) {
            return [0];
        }

        $children = Category::query()->whereIn('parent_id', $ids)->pluck('id')->all();

        return array_values(array_unique(array_merge($ids, $children)));
    }

    /**
     * Whether this request lists each variant as its own product.
     *
     * Only when asked, with `expand_variants=1` — a line picker on an order or
     * receipt does, to pick one size. The storefront lists a product once
     * however many sizes it has, and the shopper picks the size on the
     * product's page; admin screens edit a product and its variants together.
     */
    private function expandsVariants(Request $request): bool
    {
        return $request->boolean('expand_variants', false);
    }

    private function isAdminRequest(Request $request): bool
    {
        return $request->routeIs('api.admin.*') || $request->is('*admin*');
    }

    /**
     * Build the shared filtered product query.
     *
     * Columns are qualified with `products.` throughout: with expanded variants
     * the query joins `product_variants`, which has its own sku, barcode, price,
     * size and color.
     */
    private function baseQuery(Request $request): Builder
    {
        $query = Product::query()
            ->with('category');

        $expand = $this->expandsVariants($request);
        if ($expand) {
            $query->withVariantRows();
        }

        // A storefront card for a product with sizes shows their price range
        // and how many there are.
        if ($request->boolean('with_variants') || (! $expand && ! $this->isAdminRequest($request))) {
            $query->with('variants');
        }

        if ($this->isAdminRequest($request)) {
            if ($request->has('is_active')) {
                $query->where('products.is_active', $request->boolean('is_active'));
            }
        } else {
            // Public frontend only gets active products
            $query->where('products.is_active', 1);
        }

        if (! $this->applyCategoryFilter($query, $request)) {
            // No such category -> empty result
            return $query->whereRaw('1 = 0');
        }

        // Filter by featured. Admin screens also ask for the opposite
        // (`featured=0`); the storefront only ever narrows to featured ones.
        if ($request->boolean('featured')) {
            $query->where('products.is_featured', 1);
        } elseif ($this->isAdminRequest($request) && $request->has('featured') && $request->filled('featured')) {
            $query->where('products.is_featured', 0);
        }

        $this->applyStockFilters($query, $request);
        $this->applyPriceFilter($query, $request, $expand);
        $this->applySearch($query, $request, $expand);

        return $query;
    }


    /** Narrows to the requested category (and its descendants); false when the slug names none. */
    private function applyCategoryFilter(Builder $query, Request $request): bool
    {
        // Filter by category_id (single value or array, for multi-classification
        // filtering) or category_slug
        if ($request->filled('category_id')) {
            $query->whereIn('products.category_id', $this->categoryFilterIds((array) $request->category_id));
        } elseif ($request->filled('category_slug')) {
            $cat = Category::where('slug', $request->category_slug)->first();
            if ($cat) {
                $query->whereIn('products.category_id', $cat->descendantIds());
            } else {
                return false;
            }
        }

        return true;
    }

    /** Stock availability filters (flag for the storefront, counted quantity for admin). */
    private function applyStockFilters(Builder $query, Request $request): void
    {
        $expand = $this->expandsVariants($request);

        // Filter by stock availability. The storefront means it the way its
        // card badge does, which also asks the listed size for stock.
        if ($request->boolean('in_stock')) {
            $this->isAdminRequest($request)
                ? $query->where('products.in_stock', 1)
                : $query->storefrontInStock($expand);
        }

        // Admin: by the counted quantity rather than the in_stock flag, which
        // can say "available" for a product with nothing on the shelf.
        if ($this->isAdminRequest($request) && $request->filled('stock_level')) {
            $low = self::lowStockSql();
            match ($request->get('stock_level')) {
                'available' => $query->where('products.stock_quantity', '>', 0),
                'low' => $query->where('products.stock_quantity', '>', 0)->whereRaw("products.stock_quantity <= {$low}"),
                'out' => $query->where(fn ($q) => $q->whereNull('products.stock_quantity')->orWhere('products.stock_quantity', '<=', 0)),
                default => null,
            };
        }
    }

    /** Price range filter, accepting min_price/price_min and max_price/price_max. */
    private function applyPriceFilter(Builder $query, Request $request, bool $expand): void
    {
        // Price range (accept both min_price/price_min and max_price/price_max).
        // A variant row is filtered by the price it is listed at, a storefront
        // product by the lowest price it is sold at.
        $priceColumn = match (true) {
            $expand => DB::raw('('.Product::variantRowPriceSql().')'),
            ! $this->isAdminRequest($request) => DB::raw('('.Product::lowestPriceSql().')'),
            default => 'products.price',
        };
        $minPrice = $request->get('min_price') ?? $request->get('price_min');
        if ($minPrice !== null && $minPrice !== '') {
            $query->where($priceColumn, '>=', (float) $minPrice);
        }
        $maxPrice = $request->get('max_price') ?? $request->get('price_max');
        if ($maxPrice !== null && $maxPrice !== '') {
            $query->where($priceColumn, '<=', (float) $maxPrice);
        }
    }

    /** Name, brand, model, SKU and barcode search, plus variant codes where they apply. */
    private function applySearch(Builder $query, Request $request, bool $expand): void
    {
        // Search by name, brand, model, SKU or barcode — a purchasing screen
        // looking up a product by its code needs this as much as a shopper
        // searching by name does. With expanded variants a variant's own code
        // or size finds it too.
        if ($request->filled('search')) {
            $columns = [
                'products.name_ar', 'products.name_en', 'products.brand',
                'products.model', 'products.sku', 'products.barcode',
            ];

            if ($expand) {
                array_push($columns, 'pv.sku', 'pv.barcode', 'pv.size', 'pv.color');
            } elseif (! $this->isAdminRequest($request)) {
                // A shopper searching by one size's code finds its product.
                array_push($columns, 'variants.sku', 'variants.barcode', 'variants.size', 'variants.color');
            }

            $query->whereSearch($columns, $request->search);
        } elseif (! $expand && ! $this->isAdminRequest($request)) {
            // Browsing lists products sharing a name in a category once.
            $query->storefrontGrouped($request->boolean('in_stock'));
        }
    }

    /**
     * Set the manual print priority of products inside one classification.
     *
     * Takes the product ids in the order they should read and writes that
     * position to `sort_order`. Positions are per-classification: `catalogue`
     * ordering groups by category first, so two categories both starting at 1
     * never interleave.
     *
     * Ids that do not belong to `category_id` are ignored rather than
     * rejected — a product moved to another classification in a second tab
     * should not fail the whole drag.
     */
    public function reorder(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'category_id' => 'nullable|integer|exists:categories,id',
                'product_ids' => 'required|array|min:1',
                'product_ids.*' => 'integer',
            ]);

            $categoryId = $validated['category_id'] ?? null;
            $ids = array_values(array_unique(array_map('intval', $validated['product_ids'])));

            $owned = Product::whereIn('id', $ids)
                ->when($categoryId === null,
                    fn ($q) => $q->whereNull('category_id'),
                    fn ($q) => $q->where('category_id', $categoryId))
                ->pluck('id')
                ->all();
            $owned = array_flip($owned);

            $position = 0;
            $updated = 0;
            DB::transaction(function () use ($ids, $owned, &$position, &$updated) {
                foreach ($ids as $id) {
                    if (!isset($owned[$id])) {
                        continue;
                    }
                    $position++;
                    $updated += Product::where('id', $id)->update(['sort_order' => $position]);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'تم تحديث ترتيب المنتجات بنجاح',
                'data' => ['updated' => $updated],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في التحقق من البيانات',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطأ في تحديث ترتيب المنتجات',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all products with optional filters
     */
    /**
     * The quantity at or below which a product counts as running low: its own
     * minimum when one is set, otherwise 10 (what the admin list has always
     * coloured amber).
     */
    private static function lowStockSql(): string
    {
        return 'COALESCE(NULLIF(products.min_stock, 0), 10)';
    }

    /**
     * @return array<string, int>
     */
    private function adminSummary(): array
    {
        $low = self::lowStockSql();

        $row = DB::table('products')->selectRaw(
            'COUNT(*) as total,'
            . ' SUM(is_active = 1) as active,'
            . ' SUM(is_active = 0) as inactive,'
            . ' SUM(is_featured = 1) as featured,'
            . ' SUM(COALESCE(stock_quantity, 0) <= 0) as out_of_stock,'
            . " SUM(stock_quantity > 0 AND stock_quantity <= {$low}) as low_stock"
        )->first();

        return array_map('intval', (array) $row);
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->baseQuery($request);

        // Delta sync re-fetches just the products that changed (see
        // CatalogChangesController). At most 100 ids per request.
        if ($request->filled('ids')) {
            $ids = array_slice(array_values(array_unique(array_filter(
                array_map('intval', explode(',', (string) $request->query('ids'))),
            ))), 0, 100);
            $query->whereIn('products.id', $ids ?: [0]);
        }
        $expand = $this->expandsVariants($request);
        // `products` has no sale_price column (the resource's sale fields are
        // always empty), so sorting by it was a 500 — sort by the list price.
        $priceSql = $expand ? Product::variantRowPriceSql() : 'products.price';

        // Per-page with max cap
        $perPage = (int) $request->get('per_page', 12);
        $perPage = $perPage > 0 ? min($perPage, 100) : 12;

        // Sort options — sanitize inputs
        $sortBy = 'created_at';
        $sortOrder = 'desc';
        $useRawSort = false;
        $rawSortQuery = '';

        // The storefront listing sorts like a category page does (unpriced
        // rows last, names in the shopper's language), so /products and
        // /category/{slug} read the same under the same sort.
        $storefrontSort = ! $this->isAdminRequest($request)
            && in_array($request->get('sort'), ['newest', 'price_asc', 'price_desc', 'name'], true);

        if ($storefrontSort) {
            $query->storefrontSort($request->get('sort'), $expand, $request->get('lang'));
        } elseif ($request->filled('sort')) {
            $sortVal = $request->get('sort');
            switch ($sortVal) {
                case 'price_asc':
                    $useRawSort = true;
                    $rawSortQuery = $priceSql . ' asc';
                    break;
                case 'price_desc':
                    $useRawSort = true;
                    $rawSortQuery = $priceSql . ' desc';
                    break;
                case 'name_asc':
                    $sortBy = 'name_ar';
                    $sortOrder = 'asc';
                    break;
                case 'name_desc':
                    $sortBy = 'name_ar';
                    $sortOrder = 'desc';
                    break;
                // The order a price list reads in: sections in the order the
                // classifications are arranged, and within a section the manual
                // priority the admin set by dragging rows. Correlated subquery
                // rather than a join, because `categories` shares column names
                // (is_active, slug, sort_order, name_ar) with `products` and a
                // join would make every unqualified filter above ambiguous.
                case 'catalogue':
                    $useRawSort = true;
                    $rawSortQuery = 'COALESCE((SELECT c.sort_order FROM categories c WHERE c.id = products.category_id), 999999) asc'
                        . ', products.category_id asc'
                        . ', products.sort_order asc'
                        . ', products.name_ar asc'
                        . ', products.id asc';
                    break;
                case 'latest':
                default:
                    $sortBy = 'created_at';
                    $sortOrder = 'desc';
                    break;
            }
        } else {
            $allowedSorts = ['name_ar', 'name_en', 'price', 'created_at', 'stock_quantity', 'cost_price'];
            $sortByInput = $request->get('sort_by', 'created_at');
            $sortOrderInput = strtolower($request->get('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
            if (in_array($sortByInput, $allowedSorts, true)) {
                if ($sortByInput === 'price') {
                    $useRawSort = true;
                    $rawSortQuery = $priceSql . ' ' . $sortOrderInput;
                } else {
                    $sortBy = $sortByInput;
                    $sortOrder = $sortOrderInput;
                }
            }
        }

        // storefrontSort() has already ordered the query, ending on a stable
        // id order of its own.
        if (! $storefrontSort) {
            if ($useRawSort) {
                $query->orderByRaw($rawSortQuery);
            } else {
                $query->orderBy('products.' . $sortBy, $sortOrder);
            }
        }

        // Keep a product's variants next to each other and in the order they
        // were entered, so pages don't shuffle them between requests.
        if ($expand && ! $storefrontSort) {
            $query->orderBy('products.id')->orderBy('pv.id');
        }

        $products = $query->paginate($perPage);

        if (! $expand && ! $this->isAdminRequest($request)) {
            Product::attachStorefrontSiblings($products->items());
        }

        $response = [
            'success' => true,
            'message' => 'Products retrieved successfully',
            'data' => ProductResource::collection($products->items()),
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'has_more_pages' => $products->hasMorePages(),
            ]
        ];

        // The admin list opens with catalogue-wide counts, unaffected by the
        // filters, so the cards read the same whatever is being searched.
        if ($this->isAdminRequest($request) && $request->boolean('with_summary')) {
            $response['summary'] = $this->adminSummary();
        }

        return response()->json($response);
    }

    /**
     * Get product details by slug
     */
    public function show(Request $request, $product): JsonResponse
    {
        if (! $product instanceof Product) {
            $product = Product::where('id', $product)
                ->orWhere('slug', $product)
                ->firstOrFail();
        }

        $isAdmin = $request->is('*admin*') || $request->routeIs('api.admin.*');

        // Public frontend must not reach inactive products; the admin editor
        // opens them all the time (a disabled product still needs editing).
        if (! $isAdmin) {
            abort_unless((int) ($product->is_active ?? 0) === 1, 404);
        }

        $product->load('category');

        // The admin form's Variants tab edits these rows; the public page
        // offers them as the sizes/colours to pick from.
        $product->load('variants');

        // The public page offers products sharing this one's name in its
        // category as its sizes.
        if (! $isAdmin) {
            Product::attachStorefrontSiblings([$product]);
        }

        if ($request->filled('variant_id') || $request->filled('variant')) {
            $variantId = (int) ($request->input('variant_id') ?: $request->input('variant'));
            $variant = $product->variants->firstWhere('id', $variantId);
            if (! $variant) {
                $existsElsewhere = \App\Models\ProductVariant::where('id', $variantId)->exists();
                if ($existsElsewhere) {
                    abort(404, 'المتغير المحدد لا يتبع هذا المنتج');
                }
                abort(404, 'المتغير المحدد غير موجود');
            }
            $product->setVariantRow($variant);
        }

        return response()->json([
            'success' => true,
            'message' => 'Product retrieved successfully',
            'data' => new ProductResource($product)
        ]);
    }

    /**
     * Get related products for a specific product
     */
    public function related(Request $request, $product): JsonResponse
    {
        if (! $product instanceof Product) {
            $product = Product::where('id', $product)
                ->orWhere('slug', $product)
                ->firstOrFail();
        }

        abort_unless((int) ($product->is_active ?? 0) === 1, 404);

        $related_products = Product::query()
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->where('is_active', 1)
            ->with(['category', 'variants'])
            ->inRandomOrder()
            ->limit(4)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Related products retrieved successfully',
            'data' => ProductResource::collection($related_products)
        ]);
    }

    /**
     * Store a new product (Admin)
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name_ar' => 'required|string|max:255',
            'name_en' => 'nullable|string|max:255',
            'slug' => 'nullable|string|max:255|unique:products,slug',
            'category_id' => 'required|exists:categories,id',
            'price' => 'required|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0',
            'currency' => 'required|string|max:3',
            'stock_quantity' => 'required|integer|min:0',
            'min_stock' => 'nullable|integer|min:0',
            'max_stock' => 'nullable|integer|min:0',
            'reorder_point' => 'nullable|integer|min:0',
            'pack_quantity' => 'nullable|integer|min:1',
            'weight' => 'nullable|numeric|min:0',
            'length' => 'nullable|numeric|min:0',
            'width' => 'nullable|numeric|min:0',
            'height' => 'nullable|numeric|min:0',
            'color' => 'nullable|string|max:100',
            'size' => 'nullable|string|max:100',
            'description_ar' => 'nullable|string',
            'description_en' => 'nullable|string',
            'short_description_ar' => 'nullable|string|max:500',
            'short_description_en' => 'nullable|string|max:500',
            'brand' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'sku' => 'nullable|string|max:255|unique:products,sku',
            'barcode' => 'nullable|string|max:255',
            'cost_price' => 'nullable|numeric|min:0',
            'tax_rate' => 'nullable|numeric|min:0|max:100',
            'taxable' => 'boolean',
            'unit' => 'nullable|string|max:50',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'show_price' => 'boolean',
            'sort_order' => 'nullable|integer|min:0',
            'in_stock' => 'boolean',
            'image_main' => 'nullable|string|max:2048',
            'image_gallery' => 'nullable|array',
            'image_gallery.*' => 'nullable|string|max:2048',
            'seo_title' => 'nullable|string|max:255',
            'seo_description' => 'nullable|string',
            'seo_keywords' => 'nullable|string'
        ]);

        // Slug and SKU are the catalogue's plumbing, not something an admin
        // should have to invent: 1,600 of the products already in the table
        // carry no SKU at all, and demanding one to add the next product only
        // teaches people to type junk. The slug is derived when it is left
        // blank; a blank SKU stays blank.
        $validated['slug'] = ProductIdentifiers::uniqueSlug(
            $this->blankToNull($validated['slug'] ?? null) ?? ($validated['name_ar'] ?? null),
            $validated['name_en'] ?? null
        );
        $validated['sku'] = $this->blankToNull($validated['sku'] ?? null);
        $validated['name_en'] = $this->blankToNull($validated['name_en'] ?? null);

        $validated['image_main'] = image_path($validated['image_main'] ?? null);
        $validated['image_gallery'] = array_key_exists('image_gallery', $validated)
            ? json_encode($this->normalizeGallery($validated['image_gallery']))
            : null;

        $product = Product::create($validated);
        $product->load('category');

        return response()->json([
            'success' => true,
            'message' => 'Product created successfully',
            'data' => new ProductResource($product)
        ], 201);
    }

    /**
     * Update a product (Admin)
     */
    public function update(Request $request, $product): JsonResponse
    {
        if (! $product instanceof Product) {
            $product = Product::where('id', $product)
                ->orWhere('slug', $product)
                ->firstOrFail();
        }

        $validated = $request->validate($this->updateRules($product));

        $validated = $this->normalizeUpdateInput($validated, $product);

        // What the product shows now, read before the update overwrites it, so
        // the files it stops showing can be swept once the new state is saved.
        $imagesBefore = ImageStore::paths([$product->image_main, $product->image_gallery]);

        // Editing the stock figure on the product form is a stock count, not a
        // field edit: writing stock_quantity straight through would leave the
        // warehouse rows the WMS reads untouched and no record of who changed
        // what. The difference is booked as an adjustment instead, and the
        // service keeps the product total in step.
        $countedQuantity = $validated['stock_quantity'] ?? null;
        $targetWarehouseId = $validated['warehouse_id'] ?? null;
        unset($validated['stock_quantity'], $validated['warehouse_id']);

        $difference = $this->stockDifference($product, $countedQuantity, $targetWarehouseId);
        if ($difference instanceof JsonResponse) {
            return $difference;
        }

        try {
            DB::transaction(function () use ($product, $validated, $difference, $targetWarehouseId) {
                $product->update($validated);

                if ($difference !== null && $difference !== 0) {
                    app(InventoryService::class)->adjust(
                        $product->id,
                        $difference,
                        $targetWarehouseId,
                        [
                            'source' => 'stock_count',
                            'reason' => 'تعديل الرصيد من بطاقة المنتج',
                            'reference' => $product->sku ?? ('#' . $product->id),
                        ]
                    );
                }
            });
        } catch (\App\Exceptions\ClosedPeriodException $e) {
            // Has its own render() with the closed-period detail the screen
            // needs to point the user at it; catching it into the generic
            // handler below would flatten that down to a bare message.
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'data' => null,
            ], 422);
        }

        $product->refresh();

        // Pruned after the commit, never inside it: the row is the record of
        // what the product shows, and a file that refuses to delete must not
        // roll back an otherwise good save.
        ImageStore::forgetReplaced($imagesBefore, [$product->image_main, $product->image_gallery]);

        $product->load('category');

        return response()->json([
            'success' => true,
            'message' => 'Product updated successfully',
            'data' => new ProductResource($product)
        ]);
    }

    /** Validation rules for editing a product. @return array<string, mixed> */
    private function updateRules(Product $product): array
    {
        return [
            'name_ar' => 'sometimes|required|string|max:255',
            'name_en' => 'sometimes|nullable|string|max:255',
            'slug' => 'sometimes|nullable|string|max:255|unique:products,slug,' . $product->id,
            'category_id' => 'sometimes|required|exists:categories,id',
            'price' => 'sometimes|required|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0',
            'currency' => 'sometimes|required|string|max:3',
            'stock_quantity' => 'sometimes|required|integer|min:0',
            'warehouse_id' => 'sometimes|nullable|integer|exists:warehouses,id',
            'min_stock' => 'sometimes|nullable|integer|min:0',
            'max_stock' => 'sometimes|nullable|integer|min:0',
            'reorder_point' => 'sometimes|nullable|integer|min:0',
            'pack_quantity' => 'sometimes|nullable|integer|min:1',
            'weight' => 'sometimes|nullable|numeric|min:0',
            'length' => 'sometimes|nullable|numeric|min:0',
            'width' => 'sometimes|nullable|numeric|min:0',
            'height' => 'sometimes|nullable|numeric|min:0',
            'color' => 'sometimes|nullable|string|max:100',
            'size' => 'sometimes|nullable|string|max:100',
            'description_ar' => 'nullable|string',
            'description_en' => 'nullable|string',
            'short_description_ar' => 'sometimes|nullable|string|max:500',
            'short_description_en' => 'sometimes|nullable|string|max:500',
            'brand' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'sku' => 'sometimes|nullable|string|max:255|unique:products,sku,' . $product->id,
            'barcode' => 'sometimes|nullable|string|max:255',
            'cost_price' => 'sometimes|nullable|numeric|min:0',
            'tax_rate' => 'sometimes|nullable|numeric|min:0|max:100',
            'taxable' => 'sometimes|boolean',
            'unit' => 'sometimes|nullable|string|max:50',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'show_price' => 'boolean',
            'sort_order' => 'sometimes|nullable|integer|min:0',
            'in_stock' => 'boolean',
            'image_main' => 'nullable|string|max:2048',
            'image_gallery' => 'nullable|array',
            'image_gallery.*' => 'nullable|string|max:2048',
            'seo_title' => 'nullable|string|max:255',
            'seo_description' => 'nullable|string',
            'seo_keywords' => 'nullable|string'
        ];
    }

    /**
     * Keeps blank slug/sku/name as "unchanged" or null and folds image URLs back
     * to their stored relative form.
     *
     * @return array<string, mixed>
     */
    private function normalizeUpdateInput(array $validated, Product $product): array
    {
        // Saving an existing product used to fail on fields nobody had touched:
        // `sku` was "sometimes|required", so the 1,600 products stored without
        // one could not be edited at all, and a blank slug meant a 422 rather
        // than "keep the slug it already has". Neither is the admin's problem.
        if (array_key_exists('slug', $validated)) {
            if ($this->blankToNull($validated['slug']) === null) {
                // A product's slug is its public URL. Clearing the field means
                // "no change", never "mint a new address for this page".
                unset($validated['slug']);
            } else {
                $validated['slug'] = ProductIdentifiers::uniqueSlug(
                    $validated['slug'],
                    $validated['name_ar'] ?? $product->name_ar,
                    $product->id
                );
            }
        }

        foreach (['sku', 'name_en'] as $optional) {
            if (array_key_exists($optional, $validated)) {
                $validated[$optional] = $this->blankToNull($validated[$optional]);
            }
        }

        // The form is handed image_url()'s absolute URLs and posts them back
        // unchanged, so an untouched image round-tripped into the row as
        // "https://host/images_items/x.svg" — host baked in, and no longer the
        // path any other reader (the model accessors, the import, the sitemap)
        // expects. Both fields are folded back to their stored relative form.
        if (array_key_exists('image_main', $validated)) {
            $validated['image_main'] = image_path($validated['image_main']);
        }

        if (array_key_exists('image_gallery', $validated)) {
            $validated['image_gallery'] = json_encode($this->normalizeGallery($validated['image_gallery']));
        }

        return $validated;
    }

    /**
     * The stock count's difference, against the named warehouse's row when one
     * is given and the product's total otherwise; a refusal when the new count
     * is below what is reserved there.
     */
    private function stockDifference(Product $product, ?int $countedQuantity, $targetWarehouseId): int|JsonResponse|null
    {
        // A caller that names a warehouse (the products screen's quick edit,
        // which shows the count for one warehouse at a time) is recounting
        // that warehouse specifically, not the company-wide total — so the
        // difference is against what that warehouse row currently holds, not
        // against `product.stock_quantity` summed across all of them.
        $difference = null;

        if ($countedQuantity !== null) {
            if ($targetWarehouseId) {
                $row = WarehouseInventory::where('warehouse_id', $targetWarehouseId)
                    ->where('product_id', $product->id)
                    ->whereNull('product_variant_id')
                    ->first();

                $currentAtWarehouse = $row ? (int) $row->quantity : 0;
                $reservedAtWarehouse = $row ? (int) $row->reserved_quantity : 0;

                // Caught here, before anything is written, rather than left to
                // the database's negative-balance trigger: that fires mid
                // transaction and would otherwise leave the other field edits
                // on this same request saved while the count silently failed.
                if ((int) $countedQuantity < $reservedAtWarehouse) {
                    return response()->json([
                        'success' => false,
                        'message' => sprintf(
                            'الكمية الجديدة (%d) أقل من المحجوز لطلبات قائمة في هذا المستودع (%d). عالج الطلبات أولاً أو صحّح الجرد في مستودع آخر.',
                            $countedQuantity,
                            $reservedAtWarehouse
                        ),
                        'data' => null,
                    ], 422);
                }

                $difference = (int) $countedQuantity - $currentAtWarehouse;
            } else {
                $difference = (int) $countedQuantity - (int) $product->stock_quantity;
            }
        }

        return $difference;
    }

    /**
     * Delete a product (Admin)
     */
    /**
     * Hand the form the next free code, for admins who do want one.
     *
     * Sequential numbering has to come from the server: the browser cannot
     * know which codes are taken.
     */
    public function nextSku(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => ['sku' => ProductIdentifiers::nextSku()],
        ]);
    }

    /**
     * An emptied text field means "no value", not the empty string — which
     * would otherwise collide with the next emptied field on a unique index.
     */
    private function blankToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Fold a posted gallery back to the relative paths the column stores.
     *
     * Blanks (an upload that failed but stayed in the picker's list) and
     * duplicates (the same file dropped twice, or a gallery entry that is also
     * the main image) are dropped rather than written out as empty <img> src
     * values on the storefront.
     */
    private function normalizeGallery(?array $gallery): array
    {
        return collect($gallery ?? [])
            ->map(function ($image) {
                if (is_array($image)) {
                    $image = $image['url'] ?? $image['path'] ?? null;
                }

                return is_string($image) ? image_path($image) : null;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function destroy($product): JsonResponse
    {
        if (! $product instanceof Product) {
            $product = Product::where('id', $product)
                ->orWhere('slug', $product)
                ->firstOrFail();
        }

        // Two things follow a deleted product off the edge with it, both by
        // ON DELETE CASCADE: the stock it is holding, and — worse — every
        // stock movement ever recorded against it. The movements are the
        // audit trail behind inventory valuation and the accounting health
        // checks, and nothing warns that deleting a catalogue row erases
        // them. A product with a history is retired by deactivating it, which
        // takes it out of the catalogue and leaves the record standing.
        $onHand = (float) DB::table('warehouse_inventory')
            ->where('product_id', $product->id)
            ->sum('quantity');

        if ($onHand > 0) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف صنف ما زال في المخزون. أخرج الكمية أو سوِّها أولاً، أو عطّل الصنف بدل حذفه.',
                'data' => ['reason' => 'has_stock', 'stock_on_hand' => $onHand],
            ], 422);
        }

        $movements = DB::table('stock_movements')->where('product_id', $product->id)->count();

        if ($movements > 0) {
            return response()->json([
                'success' => false,
                'message' => 'لهذا الصنف سجل حركة مخزنية ('.$movements.' حركة) سيُمحى معه نهائياً. عطّل الصنف بدل حذفه ليبقى سجلّه سليماً.',
                'data' => ['reason' => 'has_history', 'movements' => $movements],
            ], 422);
        }

        $images = ImageStore::paths([$product->image_main, $product->image_gallery]);

        $product->delete();

        ImageStore::forget($images);

        return response()->json([
            'success' => true,
            'message' => 'Product deleted successfully',
            'data' => null
        ]);
    }

    /**
     * Export filtered products to an xlsx file (Admin)
     */
    public function export(Request $request, ProductExcelService $excel): Response
    {
        $products = $this->baseQuery($request)
            ->limit(50000)
            ->get();

        $binary = $excel->exportProducts($products);

        $filename = 'products-' . now()->format('Y-m-d') . '.xlsx';

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Import products from an uploaded xlsx file (Admin)
     */
    public function import(Request $request, ProductExcelService $excel): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|max:10240',
        ]);

        $file = $request->file('file');
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
            return response()->json([
                'success' => false,
                'message' => 'The file must be an xlsx file.',
                'data' => null,
            ], 422);
        }

        $result = $excel->importFile($file);

        return response()->json([
            'success' => true,
            'message' => 'Products imported successfully',
            'data' => $result,
        ]);
    }
}
