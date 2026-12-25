@php
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ','), '0'), '.');
    $title = $active?->name_ar ?? 'جميع المنتجات';
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>كتالوج المنتجات — مجموعة بحصاص التجارية</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --navy-1:#0a0f1e; --navy-2:#0d1526; --navy-3:#0f1a2e;
            --accent:#F97316; --accent-dark:#EA580C; --accent-soft:rgba(249,115,22,.14); --accent-border:rgba(249,115,22,.34);
            --sb-text:rgba(203,213,225,.7); --sb-strong:rgba(241,245,249,.95);
            --bg:#f3f5fa; --surface:#fff; --line:#e2e8f0; --ink:#0f172a; --ink-soft:#334155; --mute:#64748b;
            --shadow:0 4px 6px -1px rgba(0,0,0,.05),0 2px 4px -1px rgba(0,0,0,.03);
            --shadow-hover:0 20px 25px -5px rgba(0,0,0,.08),0 10px 10px -5px rgba(0,0,0,.03);
        }
        *{box-sizing:border-box;margin:0;padding:0}
        body{font-family:'Cairo',sans-serif;background:var(--bg);color:var(--ink);-webkit-font-smoothing:antialiased}
        a{color:inherit;text-decoration:none}
        .layout{display:flex;min-height:100vh}

        /* Sidebar — same structure as the admin panel */
        .sidebar{width:280px;flex-shrink:0;position:sticky;top:0;height:100vh;overflow-y:auto;color:var(--sb-text);
            background:radial-gradient(120% 45% at 50% -8%,rgba(249,115,22,.10),transparent 60%),
                       linear-gradient(180deg,var(--navy-1) 0%,var(--navy-2) 50%,var(--navy-3) 100%);
            border-left:1px solid rgba(255,255,255,.05);scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.12) transparent}
        .sb-head{display:flex;align-items:center;gap:.7rem;padding:1.1rem 1.15rem;min-height:68px;border-bottom:1px solid rgba(255,255,255,.06)}
        .mark{width:40px;height:40px;border-radius:12px;display:grid;place-items:center;font-weight:800;font-size:1.15rem;color:#fff;
            background:linear-gradient(135deg,var(--accent) 0%,var(--accent-dark) 100%);border:1px solid rgba(255,255,255,.14);
            box-shadow:0 6px 18px -4px rgba(249,115,22,.45),inset 0 1px 0 rgba(255,255,255,.25)}
        .brand b{display:block;color:var(--sb-strong);font-size:1rem;font-weight:700}
        .brand small{display:block;font-size:.62rem;letter-spacing:.18em;font-weight:600;color:var(--sb-text)}
        .sb-sec{padding:1rem 1.25rem .4rem;font-size:.68rem;font-weight:700;letter-spacing:.08em;color:rgba(148,163,184,.55)}
        .nav{list-style:none;padding:0 .75rem 1rem}
        .nav a{display:flex;align-items:center;justify-content:space-between;gap:.5rem;padding:.55rem .85rem;margin:2px 0;border-radius:10px;
            font-size:.88rem;font-weight:500;transition:background .15s,color .15s;border:1px solid transparent}
        .nav a:hover{background:rgba(255,255,255,.05);color:var(--sb-strong)}
        .nav a.on{background:var(--accent-soft);border-color:var(--accent-border);color:#fff}
        .nav .cnt{font-size:.7rem;font-weight:700;padding:1px 8px;border-radius:999px;background:rgba(255,255,255,.07);color:var(--sb-text)}
        .nav a.on .cnt{background:var(--accent);color:#fff}
        .nav .sub{list-style:none;margin:2px 0 6px;padding-right:.9rem;border-right:1px solid rgba(255,255,255,.07)}
        .nav .sub a{font-size:.8rem;padding:.42rem .75rem}
        .nav .parent{font-weight:700;color:var(--sb-strong)}
        .sb-foot{padding:1rem 1.25rem 1.5rem}
        .sb-foot a{display:block;text-align:center;font-size:.8rem;font-weight:700;padding:.6rem;border-radius:10px;
            border:1px solid rgba(255,255,255,.1);color:var(--sb-strong)}
        .sb-foot a:hover{border-color:var(--accent-border);background:var(--accent-soft)}

        /* Main */
        main{flex:1;min-width:0;display:flex;flex-direction:column}
        .topbar{position:sticky;top:0;z-index:20;background:rgba(255,255,255,.92);backdrop-filter:blur(8px);border-bottom:1px solid var(--line);
            display:flex;align-items:center;gap:1rem;padding:.8rem 1.5rem;min-height:68px}
        .menu-btn{display:none;width:40px;height:40px;border-radius:10px;border:1px solid var(--line);background:#fff;cursor:pointer;font-size:1.2rem}
        .crumb{font-size:.75rem;color:var(--mute)}
        .crumb a:hover{color:var(--accent-dark)}
        .topbar h1{font-size:1.15rem;font-weight:800;line-height:1.3}
        .search{margin-inline-start:auto;position:relative;flex:0 1 340px}
        .search input{width:100%;font:inherit;font-size:.88rem;padding:.6rem 2.4rem .6rem 1rem;border:1px solid var(--line);border-radius:12px;background:#f8fafc;outline:none;transition:border .15s,box-shadow .15s}
        .search input:focus{border-color:var(--accent);box-shadow:0 0 0 3px var(--accent-soft);background:#fff}
        .search svg{position:absolute;right:.8rem;top:50%;transform:translateY(-50%);color:var(--mute)}
        .content{padding:1.5rem;flex:1}
        .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:1rem;margin-bottom:1.5rem}
        .stat{background:var(--surface);border:1px solid var(--line);border-radius:16px;padding:1rem 1.2rem;box-shadow:var(--shadow);display:flex;align-items:center;gap:.9rem}
        .stat i{width:42px;height:42px;border-radius:12px;display:grid;place-items:center;background:var(--accent-soft);color:var(--accent-dark);font-style:normal;font-weight:800}
        .stat b{display:block;font-size:1.3rem;font-weight:800;line-height:1.2}
        .stat span{font-size:.78rem;color:var(--mute)}

        .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:1.1rem}
        .card{background:var(--surface);border:1px solid rgba(226,232,240,.8);border-radius:16px;box-shadow:var(--shadow);overflow:hidden;
            display:flex;flex-direction:column;transition:transform .25s,box-shadow .25s;cursor:pointer;text-align:right;font:inherit;color:inherit}
        .card:hover{transform:translateY(-3px);box-shadow:var(--shadow-hover)}
        .card:focus-visible{outline:3px solid var(--accent-border);outline-offset:2px}
        .thumb{aspect-ratio:1/1;background:#f8fafc;display:grid;place-items:center;border-bottom:1px solid var(--line);position:relative}
        .thumb img{width:100%;height:100%;object-fit:contain;padding:12px}
        .thumb .ph{color:#cbd5e1;font-size:2rem;font-weight:800}
        .tag{position:absolute;top:10px;right:10px;font-size:.66rem;font-weight:700;padding:2px 9px;border-radius:999px;background:rgba(15,23,42,.75);color:#fff}
        .body{padding:.85rem 1rem 1rem;display:flex;flex-direction:column;gap:.45rem;flex:1}
        .cat{font-size:.7rem;font-weight:700;color:var(--accent-dark)}
        .name{font-size:.95rem;font-weight:700;line-height:1.5;color:var(--ink)}
        .chips{display:flex;flex-wrap:wrap;gap:4px}
        .chips span{font-size:.7rem;padding:1px 8px;border-radius:6px;background:#f1f5f9;color:var(--ink-soft);direction:ltr;unicode-bidi:isolate}
        .foot{margin-top:auto;display:flex;align-items:end;justify-content:space-between;padding-top:.5rem;border-top:1px dashed var(--line)}
        .price small{display:block;font-size:.68rem;color:var(--mute)}
        .price b{font-size:1.1rem;font-weight:800;color:var(--ink)}
        .price em{font-style:normal;font-size:.8rem;font-weight:700;color:var(--mute)}
        .sku{font-size:.68rem;color:var(--mute);direction:ltr}

        .empty{background:var(--surface);border:1px dashed var(--line);border-radius:16px;padding:3rem 1rem;text-align:center;color:var(--mute)}
        .pager{display:flex;flex-wrap:wrap;justify-content:center;gap:6px;margin:2rem 0 .5rem}
        .pager a,.pager span{min-width:38px;height:38px;padding:0 .7rem;display:grid;place-items:center;border-radius:10px;font-size:.85rem;font-weight:700;
            background:#fff;border:1px solid var(--line);color:var(--ink-soft)}
        .pager a:hover{border-color:var(--accent);color:var(--accent-dark)}
        .pager .on{background:var(--accent);border-color:var(--accent);color:#fff}
        .pager .off{opacity:.4}
        footer.site{padding:1rem 1.5rem;font-size:.75rem;color:var(--mute);text-align:center;border-top:1px solid var(--line)}

        /* Modal */
        dialog{border:none;border-radius:20px;padding:0;width:min(760px,calc(100vw - 32px));max-height:calc(100vh - 48px);box-shadow:0 30px 60px -12px rgba(2,6,23,.45)}
        dialog::backdrop{background:rgba(10,15,30,.6);backdrop-filter:blur(3px)}
        .m-wrap{display:grid;grid-template-columns:260px 1fr}
        .m-img{background:#f8fafc;display:grid;place-items:center;border-left:1px solid var(--line);padding:16px}
        .m-img img{width:100%;max-height:300px;object-fit:contain}
        .m-body{padding:1.4rem;overflow:auto;max-height:calc(100vh - 48px)}
        .m-body h2{font-size:1.2rem;font-weight:800;line-height:1.5;margin:.2rem 0 .6rem}
        .m-close{position:absolute;top:12px;left:12px;width:36px;height:36px;border-radius:10px;border:1px solid var(--line);background:#fff;cursor:pointer;font-size:1.1rem}
        table{width:100%;border-collapse:collapse;font-size:.85rem;margin-top:.8rem}
        th{background:var(--navy-3);color:#fff;font-weight:700;padding:.55rem .7rem;text-align:right}
        th:first-child{border-radius:0 10px 0 0} th:last-child{border-radius:10px 0 0 0}
        td{padding:.5rem .7rem;border-bottom:1px solid var(--line)}
        tr:nth-child(even) td{background:#f8fafc}
        td.num{font-weight:700;direction:ltr;text-align:left}
        .meta{display:flex;flex-wrap:wrap;gap:.4rem;font-size:.75rem}
        .meta span{padding:2px 10px;border-radius:999px;background:#f1f5f9;color:var(--ink-soft)}

        .overlay{display:none}
        @media (max-width:960px){
            .sidebar{position:fixed;right:0;top:0;z-index:50;transform:translateX(100%);transition:transform .25s}
            body.open .sidebar{transform:none}
            body.open .overlay{display:block;position:fixed;inset:0;z-index:40;background:rgba(10,15,30,.55)}
            .menu-btn{display:grid;place-items:center}
        }
        @media (max-width:640px){
            .topbar{flex-wrap:wrap;padding:.7rem 1rem}
            .search{flex:1 1 100%;order:3}
            .content{padding:1rem}
            .grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:.7rem}
            .body{padding:.7rem}
            .name{font-size:.85rem}
            .m-wrap{grid-template-columns:1fr}
            .m-img{border-left:none;border-bottom:1px solid var(--line)}
            .m-img img{max-height:200px}
            .stats{grid-template-columns:repeat(2,1fr)}
        }
    </style>
</head>
<body>
<div class="overlay" onclick="document.body.classList.remove('open')"></div>
<div class="layout">
    <aside class="sidebar" aria-label="الفئات">
        <div class="sb-head">
            <div class="mark">ب</div>
            <div class="brand"><b>مجموعة بحصاص التجارية</b><small>BAHSAS · CATALOG</small></div>
        </div>
        <div class="sb-sec">الفئات</div>
        <ul class="nav">
            <li><a href="{{ route('catalog') }}" class="{{ $active ? '' : 'on' }}"><span>جميع المنتجات</span><span class="cnt">{{ $total }}</span></a></li>
            @foreach ($tree as $cat)
                <li>
                    <a href="{{ route('catalog', ['category' => $cat['slug']]) }}" class="parent {{ $active?->slug === $cat['slug'] ? 'on' : '' }}">
                        <span>{{ $cat['name'] }}</span><span class="cnt">{{ $cat['count'] }}</span>
                    </a>
                    @if ($cat['children']->isNotEmpty())
                        <ul class="sub">
                            @foreach ($cat['children'] as $ch)
                                <li><a href="{{ route('catalog', ['category' => $ch['slug']]) }}" class="{{ $active?->slug === $ch['slug'] ? 'on' : '' }}">
                                    <span>{{ $ch['name'] }}</span><span class="cnt">{{ $ch['count'] }}</span>
                                </a></li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>
        <div class="sb-foot"><a href="{{ route('home') }}">← الصفحة الرئيسية</a></div>
    </aside>

    <main>
        <header class="topbar">
            <button class="menu-btn" type="button" aria-label="الفئات" onclick="document.body.classList.add('open')">☰</button>
            <div>
                <div class="crumb"><a href="{{ route('catalog') }}">الكتالوج</a>@if ($active) / {{ $active->name_ar }}@endif</div>
                <h1>{{ $title }}</h1>
            </div>
            <form class="search" method="get" action="{{ route('catalog') }}" role="search">
                @if ($active)<input type="hidden" name="category" value="{{ $active->slug }}">@endif
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="q" value="{{ $q }}" placeholder="ابحث باسم المنتج أو الكود…">
            </form>
        </header>

        <div class="content">
            <div class="stats">
                <div class="stat"><i>#</i><div><b>{{ number_format($products->total()) }}</b><span>{{ $q !== '' ? 'نتيجة بحث' : 'منتج في هذه الفئة' }}</span></div></div>
                <div class="stat"><i>▦</i><div><b>{{ $tree->sum(fn ($c) => max(1, $c['children']->count())) }}</b><span>فئة</span></div></div>
                <div class="stat"><i>⇅</i><div><b>{{ $products->currentPage() }} / {{ max(1, $products->lastPage()) }}</b><span>الصفحة</span></div></div>
            </div>

            @if ($products->isEmpty())
                <div class="empty">لا توجد منتجات مطابقة{{ $q !== '' ? ' لـ «'.$q.'»' : '' }}.</div>
            @else
                <div class="grid">
                    @foreach ($products as $p)
                        @php
                            $img = $p->image_main ? image_url($p->image_main) : null;
                            $sizes = $p->variants->pluck('size')->filter()->values();
                            $data = [
                                'name' => $p->name_ar, 'sku' => $p->sku, 'cat' => $p->category?->name_ar, 'img' => $img,
                                'unit' => $p->unit, 'pack' => $p->pack_quantity, 'show' => (bool) $p->show_price,
                                'price' => $fmt($p->price),
                                'v' => $p->variants->map(fn ($v) => [$v->size ?? '—', (float) $v->price > 0 && $p->show_price ? $fmt($v->price) : null])->values(),
                            ];
                        @endphp
                        <button type="button" class="card" data-p='@json($data)'>
                            <div class="thumb">
                                @if ($img)<img src="{{ $img }}" alt="{{ $p->name_ar }}" loading="lazy" onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'ph',textContent:'ب'}))">
                                @else<span class="ph">ب</span>@endif
                                @if ($p->variants->count() > 1)<span class="tag">{{ $p->variants->count() }} قياسات</span>@endif
                            </div>
                            <div class="body">
                                <div class="cat">{{ $p->category?->name_ar }}</div>
                                <div class="name">{{ $p->name_ar }}</div>
                                @if ($sizes->isNotEmpty())
                                    <div class="chips">
                                        @foreach ($sizes->take(4) as $s)<span>{{ $s }}</span>@endforeach
                                        @if ($sizes->count() > 4)<span>+{{ $sizes->count() - 4 }}</span>@endif
                                    </div>
                                @endif
                                <div class="foot">
                                    <div class="price">
                                        @if ($p->show_price && $p->price > 0)
                                            <small>{{ $p->variants->count() > 1 ? 'يبدأ من' : 'السعر' }}</small><b>${{ $fmt($p->price) }}</b> <em>/ {{ $p->unit }}</em>
                                        @else
                                            <small>السعر</small><em>عند الطلب</em>
                                        @endif
                                    </div>
                                    <div class="sku">{{ $p->sku }}</div>
                                </div>
                            </div>
                        </button>
                    @endforeach
                </div>

                @if ($products->hasPages())
                    @php
                        $cur = $products->currentPage(); $last = $products->lastPage();
                        $pages = collect([1, $last])->merge(range(max(1, $cur - 2), min($last, $cur + 2)))->unique()->sort()->values();
                    @endphp
                    <nav class="pager" aria-label="الصفحات">
                        @if ($products->onFirstPage())<span class="off">›</span>@else<a href="{{ $products->previousPageUrl() }}" aria-label="السابق">›</a>@endif
                        @foreach ($pages as $i => $pg)
                            @if ($i > 0 && $pg - $pages[$i - 1] > 1)<span class="off">…</span>@endif
                            @if ($pg == $cur)<span class="on">{{ $pg }}</span>@else<a href="{{ $products->url($pg) }}">{{ $pg }}</a>@endif
                        @endforeach
                        @if ($products->hasMorePages())<a href="{{ $products->nextPageUrl() }}" aria-label="التالي">‹</a>@else<span class="off">‹</span>@endif
                    </nav>
                @endif
            @endif
        </div>
        <footer class="site">© {{ date('Y') }} مجموعة بحصاص التجارية — الأسعار بالدولار الأمريكي وقابلة للتغيير</footer>
    </main>
</div>

<dialog id="pd" aria-labelledby="pd-name">
    <button class="m-close" type="button" aria-label="إغلاق" onclick="this.closest('dialog').close()">✕</button>
    <div class="m-wrap">
        <div class="m-img" id="pd-img"></div>
        <div class="m-body">
            <div class="cat" id="pd-cat"></div>
            <h2 id="pd-name"></h2>
            <div class="meta" id="pd-meta"></div>
            <div id="pd-table"></div>
        </div>
    </div>
</dialog>

<script>
(function () {
    const dlg = document.getElementById('pd');
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    document.querySelectorAll('.card').forEach(card => card.addEventListener('click', () => {
        const p = JSON.parse(card.dataset.p);
        document.getElementById('pd-img').innerHTML = p.img ? `<img src="${esc(p.img)}" alt="${esc(p.name)}">` : '<span class="ph" style="font-size:3rem">ب</span>';
        document.getElementById('pd-cat').textContent = p.cat || '';
        document.getElementById('pd-name').textContent = p.name;
        document.getElementById('pd-meta').innerHTML =
            `<span>الكود: ${esc(p.sku)}</span><span>الوحدة: ${esc(p.unit)}</span>` + (p.pack ? `<span>التعبئة: ${esc(p.pack)}</span>` : '');
        const rows = p.v.length ? p.v : [['—', p.show && p.price !== '0' ? p.price : null]];
        document.getElementById('pd-table').innerHTML = '<table><thead><tr><th>القياس / النوع</th><th>السعر</th></tr></thead><tbody>' +
            rows.map(([s, pr]) => `<tr><td>${esc(s)}</td><td class="num">${pr ? '$' + esc(pr) : 'عند الطلب'}</td></tr>`).join('') + '</tbody></table>';
        dlg.showModal();
    }));
    dlg.addEventListener('click', e => { if (e.target === dlg) dlg.close(); });
})();
</script>
</body>
</html>
