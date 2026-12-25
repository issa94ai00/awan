<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>مجموعة بحصاص التجارية</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --bg:#0B111E; --line:#1f2a40; --text:#F8FAFC; --muted:#94A3B8; --accent:#F97316; --accent-dark:#EA580C; }
        * { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:'Cairo',sans-serif; background:var(--bg); color:var(--text); min-height:100vh; display:flex; flex-direction:column; align-items:center; justify-content:center; padding:24px 16px; text-align:center; }
        h1 { font-size:clamp(1.8rem,6vw,2.6rem); font-weight:800; line-height:1.4; }
        h1 span { color:var(--accent); }
        small { display:block; letter-spacing:.2em; color:var(--muted); font-weight:700; font-size:.75rem; margin:4px 0 36px; }
        .actions { display:flex; flex-wrap:wrap; gap:12px; justify-content:center; }
        a { display:inline-block; background:var(--accent); color:#0B111E; font-weight:800; font-size:1.1rem; padding:.85rem 2rem; border-radius:12px; text-decoration:none; transition:background .2s; }
        a:hover, a:focus-visible { background:var(--accent-dark); }
        a.ghost { background:transparent; color:var(--text); border:1px solid var(--line); }
        a.ghost:hover, a.ghost:focus-visible { background:rgba(249,115,22,.12); border-color:var(--accent); }
        footer { position:fixed; bottom:16px; color:var(--muted); font-size:.8rem; }
    </style>
</head>
<body>
    <h1>مجموعة <span>بحصاص</span> التجارية</h1>
    <small>BAHSAS COMMERCIAL GROUP</small>
    <div class="actions">
        <a href="{{ route('catalog') }}">عرض الكتالوج</a>
        <a class="ghost" href="{{ url('/admin') }}">الدخول إلى لوحة التحكم</a>
    </div>
    <footer>© {{ date('Y') }} مجموعة بحصاص التجارية</footer>
</body>
</html>
