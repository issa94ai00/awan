<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\SpecialOffer;

/** Counts for the catalog-only admin dashboard. */
class CatalogStatsController extends Controller
{
    public function __invoke()
    {
        $today = now()->toDateString();

        return response()->json(['data' => [
            'categories' => Category::count(),
            'root_categories' => Category::whereNull('parent_id')->count(),
            'products' => Product::count(),
            'active_products' => Product::where('is_active', true)->count(),
            'featured_products' => Product::where('is_featured', true)->count(),
            'without_image' => Product::where(fn ($q) => $q->whereNull('image_main')->orWhere('image_main', ''))->count(),
            'offers' => SpecialOffer::where('is_active', true)
                ->where(fn ($q) => $q->whereNull('start_date')->orWhereDate('start_date', '<=', $today))
                ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
                ->count(),
            'latest' => Product::with('category:id,name_ar')->latest()->take(8)
                ->get(['id', 'name_ar', 'sku', 'image_main', 'category_id', 'is_active', 'created_at']),
        ]]);
    }
}
