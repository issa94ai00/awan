<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $slug = (string) $request->query('category', '');

        $counts = Product::where('is_active', true)
            ->selectRaw('category_id, count(*) c')
            ->groupBy('category_id')
            ->pluck('c', 'category_id');

        $tree = Category::whereNull('parent_id')
            ->with(['children' => fn ($c) => $c->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get()
            ->map(function ($cat) use ($counts) {
                $children = $cat->children
                    ->map(fn ($ch) => ['slug' => $ch->slug, 'name' => $ch->name_ar, 'count' => (int) ($counts[$ch->id] ?? 0)])
                    ->filter(fn ($ch) => $ch['count'] > 0)
                    ->values();

                return [
                    'id' => $cat->id,
                    'slug' => $cat->slug,
                    'name' => $cat->name_ar,
                    'children' => $children,
                    'count' => (int) ($counts[$cat->id] ?? 0) + $children->sum('count'),
                ];
            })
            ->filter(fn ($cat) => $cat['count'] > 0)
            ->values();

        $active = $slug !== '' ? Category::where('slug', $slug)->first() : null;

        $products = Product::query()
            ->where('is_active', true)
            ->with(['variants:id,product_id,size,price', 'category:id,name_ar'])
            ->when($active, function ($query) use ($active) {
                $ids = Category::where('parent_id', $active->id)->pluck('id')->push($active->id);
                $query->whereIn('category_id', $ids);
            })
            ->when($q !== '', function ($query) use ($q) {
                $query->where(fn ($w) => $w->where('name_ar', 'like', "%{$q}%")
                    ->orWhere('name_en', 'like', "%{$q}%")
                    ->orWhere('sku', 'like', "%{$q}%"));
            })
            ->orderBy('sort_order')
            ->paginate(24)
            ->withQueryString();

        return view('catalog', [
            'tree' => $tree,
            'products' => $products,
            'active' => $active,
            'q' => $q,
            'total' => $counts->sum(),
        ]);
    }
}
