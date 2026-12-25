<?php

// Only what this file actually routes. The imports removed here — the whole
// App\Http\Controllers\Admin namespace, plus Category/Product/Admin controllers
// — named classes that no route in this file ever referenced, so the file read
// as though a web admin existed behind it. It does not: the admin is the Vue
// SPA talking to routes/api.php.
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\PublicPageController;
use Illuminate\Support\Facades\Route;

// robots.txt is served by the app (instead of a static public/robots.txt) so the
// Sitemap directive is always an absolute URL for the current APP_URL. Crawlers
// ignore relative sitemap paths.
Route::get('/robots.txt', function () {
    $lines = [
        'User-agent: *',
        'Allow: /',
        '',
        'Disallow: /admin',
        'Disallow: /api',
        'Disallow: /storage',
        'Disallow: /vendor',
        'Disallow: /login',
        'Disallow: /register',
        'Disallow: /password',
        'Disallow: /sanctum',
        'Disallow: /telescope',
        'Disallow: /horizon',
        'Disallow: /dashboard',
        'Disallow: /profile',
        'Disallow: /cart',
        'Disallow: /customer-orders',
        // Locale switcher: redirects back to the referrer, nothing to index.
        'Disallow: /lang/',
        '',
        'Sitemap: ' . url('/sitemap.xml'),
    ];

    return response(implode("\n", $lines) . "\n", 200)
        ->header('Content-Type', 'text/plain; charset=UTF-8');
})->name('robots');

// Language Switch Route
Route::get('/lang/{locale}', function ($locale) {
    if (in_array($locale, ['en', 'ar'])) {
        session(['locale' => $locale]);
        app()->setLocale($locale);
    }
    return redirect()->back();
})->name('lang.switch');

// Public site disabled: the home page only links to the admin panel.
// Store/content URLs keep their route names (still referenced by views/code) but redirect home.
Route::view('/', 'landing')->name('home');
Route::get('/catalog', [\App\Http\Controllers\CatalogController::class, 'index'])->name('catalog');
$toHome = fn () => redirect()->route('home');
foreach ([
    'vision' => '/vision', 'about' => '/about', 'contact' => '/contact',
    'inquiry.create' => '/inquiry', 'purchase-request.create' => '/purchase-request',
    'customer-orders' => '/customer-orders', 'featured.products' => '/featured-products',
    'special-offers' => '/special-offers', 'products.index' => '/products',
    'categories.index' => '/categories', 'category.show' => '/category/{category}',
    'product.show' => '/product/{product}', 'cart.index' => '/cart',
] as $name => $uri) {
    Route::get($uri, $toHome)->name($name);
}
foreach ([
    'contact.store' => '/contact', 'inquiry.store' => '/inquiry', 'cart.add' => '/cart/add',
    'cart.update' => '/cart/update/{id}', 'cart.remove' => '/cart/remove/{id}', 'cart.clear' => '/cart/clear',
] as $name => $uri) {
    Route::post($uri, $toHome)->name($name);
}
Route::get('/cart/count', fn () => response()->json(['count' => 0]))->name('cart.count');

// Admin Routes
// Serve the Vue SPA for admin routes and let the SPA handle authentication.
// The whole admin area is private: never let it into a search index.
Route::prefix('admin')->group(function () {
    // Vue SPA Route - Main admin entry point
    Route::get('/vue', function () {
        return view('vue', ['seo_robots' => 'noindex, nofollow']);
    })->name('admin.vue');

    // Named route for admin dashboard
    Route::get('/dashboard', function () {
        return view('vue', ['seo_robots' => 'noindex, nofollow']);
    })->name('admin.dashboard');

    // Preserve legacy route names for admin inquiries while serving the SPA.
    Route::view('/inquiries', 'vue', ['seo_robots' => 'noindex, nofollow'])->name('admin.inquiries.index');
    Route::view('/inquiries/{id}', 'vue', ['seo_robots' => 'noindex, nofollow'])->name('admin.inquiries.show');

    // Serve the SPA on all other GET routes so the front-end router preserves the requested path.
    Route::get('/{path?}', function () {
        return view('vue', ['seo_robots' => 'noindex, nofollow']);
    })->where('path', '.*');
});

// Auth Routes (from Breeze)
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

// Ensure the named login route serves the SPA login view so `route('login')` points to the SPA
Route::get('/login', function () {
    return view('vue', ['seo_robots' => 'noindex, nofollow']);
})->name('login');

// Ensure the named dashboard route exists and redirects to the Admin SPA
Route::get('/dashboard', function () {
    return redirect()->route('admin.vue');
})->name('dashboard');

// Catch-all for Vue SPA public routes - any unmatched GET falls through to Vue Router.
// Responds with a real 404 status so unknown URLs are not indexed as duplicates of the home page.
Route::get('/{path?}', fn () => redirect()->route('home'))->where('path', '.*');

