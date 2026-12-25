<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'en' ? 'ltr' : 'rtl' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    
    @php
        $locale = app()->getLocale();
        $defaultSiteName = $locale === 'en' ? (get_setting('site_name_en') ?: 'Awaan Altakadom') : (get_setting('site_name') ?: 'أوان التقدم');
        $defaultTagline = $locale === 'en' ? (get_setting('site_tagline_en') ?: 'Building a Better Tomorrow') : (get_setting('site_tagline') ?: 'نبني معاً غد سورية الأجمل');
        $defaultDesc = $locale === 'en' 
            ? (get_setting('meta_description_en') ?: (get_setting('site_description_en') ?: 'At Awan Al Taqaddam, we offer building supplies that combine global quality with modern design.')) 
            : (get_setting('meta_description') ?: (get_setting('site_description') ?: 'نحن في أوان التقدم نقدم مستلزمات البناء التي تجمع بين الجودة العالمية والعصرية في التصميم.'));
        $defaultKeywords = $locale === 'en' 
            ? (get_setting('meta_keywords_en') ?: 'building materials, Syria, Damascus') 
            : (get_setting('meta_keywords') ?: 'أفضل تاجر مواد بناء, أوان التقدم, سوريا, دمشق');
        $defaultTitle = $locale === 'en' ? (get_setting('meta_title_en') ?: ($defaultSiteName . ' - ' . $defaultTagline)) : (get_setting('meta_title') ?: ($defaultSiteName . ' - ' . $defaultTagline));

        // Resolved once so every tag below stays consistent.
        $pageTitle = $seo_title ?? $defaultTitle;
        $pageDesc = $seo_description ?? $defaultDesc;
        // image_url() resolves both storage-relative and public-relative settings.
        $pageImage = $seo_image ?? (get_setting('og_image') ? image_url(get_setting('og_image')) : asset('assets/images/logo.png'));
        // Canonical must ignore the query string: /products?category=x is the same
        // document as /products and would otherwise be indexed several times over.
        $canonicalUrl = url()->current();
        $ogType = $seo_og_type ?? 'website';
        $heroBgUrl = get_setting('hero_bg') ? image_url(get_setting('hero_bg')) : null;
    @endphp

    <!-- Dynamic Meta Tags -->
    <title>{{ $pageTitle }}</title>
    <meta name="description" content="{{ $pageDesc }}">
    <meta name="keywords" content="{{ $seo_keywords ?? $defaultKeywords }}">
    <meta name="robots" content="{{ $seo_robots ?? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1' }}">

    <!-- Open Graph / Facebook -->
    <meta property="og:type" content="{{ $ogType }}">
    <meta property="og:site_name" content="{{ $defaultSiteName }}">
    <meta property="og:url" content="{{ $canonicalUrl }}">
    <meta property="og:title" content="{{ $pageTitle }}">
    <meta property="og:description" content="{{ $pageDesc }}">
    <meta property="og:image" content="{{ $pageImage }}">
    <meta property="og:image:alt" content="{{ $pageTitle }}">
    <meta property="og:locale" content="{{ $locale === 'en' ? 'en_US' : 'ar_SY' }}">
    <meta property="og:locale:alternate" content="{{ $locale === 'en' ? 'ar_SY' : 'en_US' }}">

    <!-- Twitter -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:url" content="{{ $canonicalUrl }}">
    <meta name="twitter:title" content="{{ $pageTitle }}">
    <meta name="twitter:description" content="{{ $pageDesc }}">
    <meta name="twitter:image" content="{{ $pageImage }}">

    <!-- Canonical URL -->
    <link rel="canonical" href="{{ $canonicalUrl }}">

    <!-- Language alternates: the same URL serves both locales via the session switcher -->
    <link rel="alternate" hreflang="ar" href="{{ $canonicalUrl }}">
    <link rel="alternate" hreflang="en" href="{{ $canonicalUrl }}">
    <link rel="alternate" hreflang="x-default" href="{{ $canonicalUrl }}">

    <meta name="theme-color" content="{{ get_setting('theme_primary_color') ?: '#1e3a8a' }}">

    <!-- Favicon -->
    <link rel="icon" type="image/x-icon" href="{{ get_setting('favicon') ? image_url(get_setting('favicon')) : asset('assets/images/favicon.ico') }}">

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Almarai:wght@300;400;700;800&family=Cairo:wght@300;400;500;600;700;800&family=El+Messiri:wght@400;500;600;700&family=Inter:wght@300;400;500;600;700&family=Outfit:wght@300;400;500;600;700;800&family=Readex+Pro:wght@300;400;500;600;700&family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    <!-- Font Awesome 6 (Free) -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    @if($heroBgUrl)
    {{-- The hero image is the LCP element on the home page; fetch it with the stylesheets. --}}
    <link rel="preload" as="image" href="{{ $heroBgUrl }}" fetchpriority="high">
    @endif
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    
    <!-- JSON-LD Structured Data -->
    @if(!empty($seo_json_ld))
        {!! $seo_json_ld !!}
    @else
    @php
        // Built in PHP so empty settings drop out entirely rather than emitting
        // placeholder "#" values, which make the sameAs block invalid.
        $orgJsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            'name' => $defaultSiteName,
            'description' => $defaultDesc,
            'url' => url('/'),
            'logo' => get_setting('site_logo') ? image_url(get_setting('site_logo')) : asset('assets/images/logo.png'),
            'contactPoint' => [
                '@type' => 'ContactPoint',
                'telephone' => get_setting('contact_phone') ?: '00963962889577',
                'email' => get_setting('contact_email') ?: 'awaanaltakadom@gmail.com',
                'contactType' => 'customer service',
                'areaServed' => ['SY', 'SA'],
                'availableLanguage' => ['Arabic', 'English'],
            ],
            'address' => [
                '@type' => 'PostalAddress',
                'addressLocality' => $locale === 'en' ? 'Damascus' : 'دمشق',
                'addressCountry' => 'SY',
            ],
        ];

        $sameAs = array_values(array_filter([
            get_setting('facebook'),
            get_setting('instagram'),
            get_setting('twitter'),
            get_setting('linkedin'),
            get_setting('youtube'),
        ]));

        if ($sameAs) {
            $orgJsonLd['sameAs'] = $sameAs;
        }
    @endphp
    <script type="application/ld+json">{!! json_encode($orgJsonLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    @endif

    {{-- Site-wide search action, so the brand can surface a sitelinks searchbox.
         Tagged data-schema="site" so the SPA's JSON-LD manager can tell the
         stable, every-page schema apart from per-page Product/Organization blocks. --}}
    <script type="application/ld+json" data-schema="site">{!! json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => $defaultSiteName,
        'url' => url('/'),
        'inLanguage' => $locale === 'en' ? 'en' : 'ar',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    
    <style>
        :root {
            /* Default fallback values (matching abc.sql) */
            --el-color-primary: #1e3a8a;
            --primary-dark: #1e3a8a;
            --mobile-primary: #1e3a8a;
            --info-color: #1e3a8a;
            --accent-blue: #1e3a8a;

            --el-color-primary-light-3: #3b82f6;
            --mobile-primary-light: #3b82f6;
            --accent-blue-light: #3b82f6;

            --primary-dark-light: #1e1b4b;
            --mobile-primary-dark: #1e1b4b;
            --accent-blue-dark: #1e1b4b;

            --el-color-success: #06b6d4;
            --mobile-secondary: #06b6d4;
            --success-color: #06b6d4;

            --mobile-secondary-light: #67e8f9;

            --accent-gold: #f59e0b;
            --el-color-warning: #f59e0b;
            --mobile-accent: #f59e0b;
            --warning-color: #f59e0b;

            --mobile-accent-light: #fbbf24;

            /* Dynamic settings values */
            @if(get_setting('theme_primary_color'))
                --el-color-primary: {{ get_setting('theme_primary_color') }} !important;
                --primary-dark: {{ get_setting('theme_primary_color') }} !important;
                --mobile-primary: {{ get_setting('theme_primary_color') }};
                --info-color: {{ get_setting('theme_primary_color') }};
                --accent-blue: {{ get_setting('theme_primary_color') }};
            @endif
            @if(get_setting('theme_primary_light_color'))
                --el-color-primary-light-3: {{ get_setting('theme_primary_light_color') }} !important;
                --mobile-primary-light: {{ get_setting('theme_primary_light_color') }};
                --accent-blue-light: {{ get_setting('theme_primary_light_color') }};
            @endif
            @if(get_setting('theme_primary_dark_color'))
                --primary-dark-light: {{ get_setting('theme_primary_dark_color') }} !important;
                --mobile-primary-dark: {{ get_setting('theme_primary_dark_color') }};
                --accent-blue-dark: {{ get_setting('theme_primary_dark_color') }};
            @endif
            @if(get_setting('theme_secondary_color'))
                --el-color-success: {{ get_setting('theme_secondary_color') }} !important;
                --mobile-secondary: {{ get_setting('theme_secondary_color') }};
                --success-color: {{ get_setting('theme_secondary_color') }};
            @endif
            @if(get_setting('theme_secondary_light_color'))
                --mobile-secondary-light: {{ get_setting('theme_secondary_light_color') }};
            @endif
            @if(get_setting('theme_accent_color'))
                --accent-gold: {{ get_setting('theme_accent_color') }} !important;
                --el-color-warning: {{ get_setting('theme_accent_color') }} !important;
                --mobile-accent: {{ get_setting('theme_accent_color') }};
                --warning-color: {{ get_setting('theme_accent_color') }};
            @endif
            @if(get_setting('theme_accent_light_color'))
                --mobile-accent-light: {{ get_setting('theme_accent_light_color') }};
            @endif
        }
        @if(request()->is('admin', 'admin/*', 'login'))
        /* Bahsas identity for the admin SPA (matches landing + catalog). */
        :root {
            --el-color-primary: #F97316 !important;
            --el-color-primary-light-3: #FB9D5C !important;
            --el-color-primary-light-5: #FCB98B !important;
            --el-color-primary-light-7: #FDD5B9 !important;
            --el-color-primary-light-8: #FEE3D0 !important;
            --el-color-primary-light-9: #FEF1E8 !important;
            --el-color-primary-dark-2: #C75C12 !important;
            --mobile-primary: #F97316 !important;
            --mobile-primary-light: #FB923C !important;
            --mobile-primary-dark: #0B111E !important;
            --accent-blue: #F97316 !important;
            --accent-blue-light: #FB923C !important;
            --accent-blue-dark: #0B111E !important;
            --info-color: #F97316 !important;
            --primary-dark: #0B111E !important;
            --primary-dark-light: #1f2a40 !important;
            --accent-gold: #F97316 !important;
            --bg-light: #f3f5fa !important;
            --admin-gradient-primary: linear-gradient(135deg, #F97316 0%, #EA580C 100%) !important;
        }
        body { font-family: 'Cairo', sans-serif; }
        @endif
        @if($heroBgUrl)
        .hero {
            background: linear-gradient(135deg, rgba(255, 255, 255, 0.85), rgba(96, 96, 96, 0.9)), url('{{ $heroBgUrl }}') center/cover no-repeat !important;
        }
        @endif
    </style>
</head>
<body>
    <div id="app"></div>
    <noscript>
        <h1>{{ $pageTitle }}</h1>
        <p>{{ $pageDesc }}</p>
        <ul>
            <li><a href="{{ route('home') }}">{{ $locale === 'en' ? 'Home' : 'الرئيسية' }}</a></li>
            <li><a href="{{ route('categories.index') }}">{{ $locale === 'en' ? 'Categories' : 'الفئات' }}</a></li>
            <li><a href="{{ route('products.index') }}">{{ $locale === 'en' ? 'Products' : 'المنتجات' }}</a></li>
            <li><a href="{{ route('about') }}">{{ $locale === 'en' ? 'About Us' : 'من نحن' }}</a></li>
            <li><a href="{{ route('vision') }}">{{ $locale === 'en' ? 'Our Vision' : 'رؤيتنا' }}</a></li>
            <li><a href="{{ route('contact') }}">{{ $locale === 'en' ? 'Contact Us' : 'اتصل بنا' }}</a></li>
        </ul>
        {{-- The page's own categories/products, so each URL carries distinct,
             crawlable content without running the SPA. --}}
        @if(!empty($seo_links))
        <ul>
            @foreach($seo_links as $link)
            <li><a href="{{ $link['url'] }}">{{ $link['label'] }}</a></li>
            @endforeach
        </ul>
        @endif
    </noscript>
    <script>
        // Pass system data to Vue app
        window.systemData = {
            locale: '{{ app()->getLocale() }}',
            direction: '{{ config('app.direction', 'rtl') }}',
            settings: {
                site_name: {!! json_encode(get_setting('site_name') ?? 'أوان التقدم') !!},
                site_name_en: {!! json_encode(get_setting('site_name_en') ?? 'Awaan Altakadom') !!},
                site_tagline: {!! json_encode(get_setting('site_tagline') ?? 'نبني معاً غد سورية الأجمل') !!},
                site_tagline_en: {!! json_encode(get_setting('site_tagline_en') ?? 'Building a better tomorrow') !!},
                site_logo: {!! json_encode(get_setting('site_logo') ? image_url(get_setting('site_logo')) : asset('assets/images/logo.png')) !!},
                site_description: {!! json_encode(get_setting('site_description') ?? 'نحن في أوان التقدم نقدم مستلزمات البناء التي تجمع بين الجودة العالمية والعصرية في التصميم، لنكون شريكك الأمثل في مشاريعك الإنشائية.') !!},
                site_description_en: {!! json_encode(get_setting('site_description_en') ?? 'At Awan Al Taqaddam, we offer building supplies that combine global quality with modern design, to be your ideal partner in your construction projects.') !!},
                show_site_name: {{ get_setting('show_site_name') ?? '1' }},
                show_product_price: {{ get_setting('show_product_price') ?? '0' }},
                {{-- Settings → Numbers & decimals; read by resources/js/utils/numberFormat.js. --}}
                @foreach(number_format_settings() as $numberKey => $numberValue)
                {{ $numberKey }}: {!! json_encode($numberValue, JSON_UNESCAPED_UNICODE) !!},
                @endforeach
                default_currency: {!! json_encode(base_currency_code()) !!},
                default_language: {!! json_encode(get_setting('default_language') ?? 'ar') !!},
                timezone: {!! json_encode(get_setting('timezone') ?? 'Asia/Riyadh') !!},
                contact_phone: {!! json_encode(get_setting('contact_phone') ?? '00963962889577') !!},
                contact_whatsapp: {!! json_encode(get_setting('contact_whatsapp') ?? '00963962889577') !!},
                contact_email: {!! json_encode(get_setting('contact_email') ?? 'awaanaltakadom@gmail.com') !!},
                contact_address: {!! json_encode(get_setting('contact_address') ?? "المملكة العربية السعوديه - الرياض\r\nالفرع2: سوريا - دمشق") !!},
                address: {!! json_encode(get_setting('address') ?? "المملكة العربية السعوديه - الرياض\r\nالفرع2: سوريا - دمشق") !!},
                contact_branches: {!! json_encode(get_setting('contact_branches') ?? '') !!},
                address_en: {!! json_encode(get_setting('address_en') ?? "Kingdom of Saudi Arabia - Riyadh\r\nSyria - Damascus") !!},
                working_hours: {!! json_encode(get_setting('working_hours') ?? 'السبت الى الخميس 08:00-22:00') !!},
                facebook: {!! json_encode(get_setting('facebook') ?? 'https://www.facebook.com/share/18AcYpks2o/') !!},
                contact_facebook: {!! json_encode(get_setting('contact_facebook') ?? 'https://www.facebook.com/share/18AcYpks2o/') !!},
                instagram: {!! json_encode(get_setting('instagram') ?? 'https://www.instagram.com/awaan_altakadm.co?igsh=MjQydTZmZTkweXg3') !!},
                contact_instagram: {!! json_encode(get_setting('contact_instagram') ?? 'https://www.instagram.com/awaan_altakadm.co?igsh=MjQydTZmZTkweXg3') !!},
                twitter: {!! json_encode(get_setting('twitter') ?? 'https://x.com/awaan') !!},
                contact_twitter: {!! json_encode(get_setting('contact_twitter') ?? 'https://x.com/awaan') !!},
                youtube: {!! json_encode(get_setting('youtube') ?? 'https://youtube.com/awaan') !!},
                contact_youtube: {!! json_encode(get_setting('contact_youtube') ?? 'https://youtube.com/awaan') !!},
                linkedin: {!! json_encode(get_setting('linkedin') ?? 'https://linkedin.com/awaan') !!},
                contact_linkedin: {!! json_encode(get_setting('contact_linkedin') ?? 'https://linkedin.com/awaan') !!},
                meta_title: {!! json_encode(get_setting('meta_title') ?? '') !!},
                meta_title_en: {!! json_encode(get_setting('meta_title_en') ?? '') !!},
                meta_description: {!! json_encode(get_setting('meta_description') ?? '') !!},
                meta_description_en: {!! json_encode(get_setting('meta_description_en') ?? '') !!},
                meta_keywords: {!! json_encode(get_setting('meta_keywords') ?? 'مواد بناء, مضخات مياه, خلاطات حمامات, أكسسوارات صحية, كلادينج, قواطع جبسية, أدوات, مشابك, علاقات معدنية, أنظمة تثبيت ورفع') !!},
                meta_keywords_en: {!! json_encode(get_setting('meta_keywords_en') ?? '') !!},
                theme_primary_color: {!! json_encode(get_setting('theme_primary_color') ?? '#1e3a8a') !!},
                theme_primary_light_color: {!! json_encode(get_setting('theme_primary_light_color') ?? '#3b82f6') !!},
                theme_primary_dark_color: {!! json_encode(get_setting('theme_primary_dark_color') ?? '#1e1b4b') !!},
                theme_secondary_color: {!! json_encode(get_setting('theme_secondary_color') ?? '#06b6d4') !!},
                theme_secondary_light_color: {!! json_encode(get_setting('theme_secondary_light_color') ?? '#67e8f9') !!},
                theme_accent_color: {!! json_encode(get_setting('theme_accent_color') ?? '#f59e0b') !!},
                theme_accent_light_color: {!! json_encode(get_setting('theme_accent_light_color') ?? '#fbbf24') !!},
                theme_font_family: {!! json_encode(get_setting('theme_font_family') ?? 'Cairo') !!},
                theme_border_radius: {!! json_encode(get_setting('theme_border_radius') ?? '14px') !!},
                theme_hero_align: {!! json_encode(get_setting('theme_hero_align') ?? 'center') !!},
                theme_hero_overlay_opacity: {!! json_encode(get_setting('theme_hero_overlay_opacity') ?? '0.5') !!},
                theme_navbar_bg_color: {!! json_encode(get_setting('theme_navbar_bg_color') ?? '#1e3a8a') !!},
                theme_navbar_text_color: {!! json_encode(get_setting('theme_navbar_text_color') ?? '#ffffff') !!},
                theme_navbar_scrolled_bg_color: {!! json_encode(get_setting('theme_navbar_scrolled_bg_color') ?? '#1e3a8a') !!},
                theme_navbar_scrolled_text_color: {!! json_encode(get_setting('theme_navbar_scrolled_text_color') ?? '#ffffff') !!},
                theme_navbar_transparency: {{ get_setting('theme_navbar_transparency') ?? '25' }},
                theme_footer_bg_color: {!! json_encode(get_setting('theme_footer_bg_color') ?? '#1e1b4b') !!},
                theme_footer_text_color: {!! json_encode(get_setting('theme_footer_text_color') ?? '#e2e8f0') !!},
                theme_footer_layout: {!! json_encode(get_setting('theme_footer_layout') ?? 'multicolumn') !!},
                theme_page_header_bg_color: {!! json_encode(get_setting('theme_page_header_bg_color') ?? 'linear-gradient(135deg, #1e3a8a, #3b82f6)') !!},
                theme_page_header_text_color: {!! json_encode(get_setting('theme_page_header_text_color') ?? '#ffffff') !!},
                theme_hero_btn_bg_color: {!! json_encode(get_setting('theme_hero_btn_bg_color') ?? 'linear-gradient(135deg, #1e3a8a, #3b82f6)') !!},
                theme_hero_btn_text_color: {!! json_encode(get_setting('theme_hero_btn_text_color') ?? '#ffffff') !!},
                theme_hero_btn_secondary_bg_color: {!! json_encode(get_setting('theme_hero_btn_secondary_bg_color') ?? 'rgba(255, 255, 255, 0.1)') !!},
                theme_hero_btn_secondary_text_color: {!! json_encode(get_setting('theme_hero_btn_secondary_text_color') ?? '#1e3a8a') !!},
                theme_cart_btn_bg_color: {!! json_encode(get_setting('theme_cart_btn_bg_color') ?? '#1e3a8a') !!},
                theme_cart_btn_text_color: {!! json_encode(get_setting('theme_cart_btn_text_color') ?? '#ffffff') !!},
                theme_custom_css: {!! json_encode(get_setting('theme_custom_css') ?? '') !!},
                hero_bg: {!! json_encode(get_setting('hero_bg') ? image_url(get_setting('hero_bg')) : '') !!},
                favicon: {!! json_encode(get_setting('favicon') ? image_url(get_setting('favicon')) : asset('assets/images/favicon.ico')) !!},
                og_image: {!! json_encode(get_setting('og_image') ? image_url(get_setting('og_image')) : '') !!},
                google_analytics: {!! json_encode(get_setting('google_analytics') ?? '') !!},
                email_notifications: {{ get_setting('email_notifications') ?? '1' }},
                sms_notifications: {{ get_setting('sms_notifications') ?? '0' }},
                push_notifications: {{ get_setting('push_notifications') ?? '0' }},
                system_notifications: {{ get_setting('system_notifications') ?? '1' }},
                about_title: {!! json_encode(get_setting('about_title') ?? 'من نحن') !!},
                about_title_en: {!! json_encode(get_setting('about_title_en') ?? 'About Us') !!},
                about_description: {!! json_encode(get_setting('about_description') ?? 'نحن في أوان التقدم نقدم مستلزمات البناء التي تجمع بين الجودة العالمية والعصرية في التصميم، لنكون شريكك الأمثل في مشاريعك الإنشائية.') !!},
                about_description_en: {!! json_encode(get_setting('about_description_en') ?? 'We at Awaan Al-Takadom provide building materials that combine global quality with modern design, making us your ideal partner for your construction projects.') !!},
                about_story: {!! json_encode(get_setting('about_story') ?? 'في عالم متسارع يتطلب البناء فيه الجمع بين القوة والجمال، ولدت أوان التقدم.لم نكن نريد مجرد توريد مواد بناء، بل أردنا تغيير الطريقة التي تُبنى بها المشاريع. انطلقنا برؤية واضحة: سد الفجوة بين الجودة العالمية الصارمة والتصاميم العصرية الحديثة.كل حجر، وكل قطعة، وكل مادة نوفرها اليوم هي نتاج بحث دقيق وشراكات عالمية. نحن لا نبيع مستلزمات إنشائية فحسب، بل نقدم لعملائنا ومطورينا الطمأنينة والأمان لتبديل المخططات الورقية إلى واقع ملموس يدوم لأجيال.اليوم، نفخر بأننا لسنا مجرد موردين، بل الشريك الأمثل لقصص نجاح معمارية تزيّن حاضرنا وتبني مستقبلك.') !!},
                about_story_en: {!! json_encode(get_setting('about_story_en') ?? "In a fast-paced world where construction requires a combination of strength and beauty, Awan Progress was born. We didn't just want to supply building materials, we wanted to change the way projects are built. We set out with a clear vision: to bridge the gap between stringent international quality and modern, contemporary designs. Every stone, every piece, and every material we offer today is the result of meticulous research and global partnerships. We do not just sell construction supplies, but we also provide our customers and developers with the reassurance and security to turn paper plans into a tangible reality that will last for generations. Today, we are proud to be not just suppliers, but rather the ideal partner for architectural success stories that decorate our present and build your future.") !!},
                about_values: {!! json_encode(get_setting('about_values') ?? "نختار منتجاتنا بعناية من أفضل الموردين العالميين.\nنبحث عن أحدث التقنيات والحلول العصرية.\nنبني علاقات طويلة الأمد مبنية على الشفافية.\nفريق متخصص جاهز لتقديم الدعم في كل خطوة.") !!},
                about_values_en: {!! json_encode(get_setting('about_values_en') ?? "We carefully select our products from the best global suppliers.\nWe seek the latest technologies and modern solutions.\nWe build long-term relationships based on transparency.\nA specialized team ready to provide support at every step.") !!},
                about_services: {!! json_encode(get_setting('about_services') ?? "أدوات صحية وعصرية: تشكيلة راقية من أطقم الحمامات والخلاطات التي تدمج بين كفاءة استهلاك المياه وجمال التصميم الحديث.\r\nأنظمة إضاءة ذكية: حلول إنارة داخلية وخارجية متطورة توفر الطاقة وتمنح المباني لمسة معمارية ساحرة.\r\nسيراميك وبورسلان فاخر: أرضيات وجدران بألوان ونقشات عصرية تحاكي أحدث صيحات الديكور العالمي وتتحمل الاستخدام الشاق.\r\nمواد عزل وحماية: مستلزمات عزل مائي وحراري عالية الكفاءة لحماية المنشآت من التغيرات المناخية وضمان استدامتها.\r\nاجهات زجاجية وكلادينج: حلول متكاملة لكسوة المباني الخارجية تمنح المشاريع التجارية والسكنية مظهراً مستقبلياً فخماً.\r\nاستشارات وتوريد للمشاريع: خدمة دعم فني متخصصة لمساعدة المقاولين في اختيار المواد الأنسب وتوريدها بدقة وفي الموعد.") !!},
                about_services_en: {!! json_encode(get_setting('about_services_en') ?? "Modern Sanitary Ware: A refined selection of bathroom fixtures and mixers that blend water efficiency with modern design aesthetics.\r\nSmart Lighting Systems: Advanced indoor and outdoor lighting solutions that save energy and give buildings a stunning architectural touch.\r\nPremium Ceramics & Porcelain: Floors and walls with modern colors and patterns that mimic the latest global decor trends and withstand heavy use.\r\nInsulation & Protection Materials: High-efficiency waterproofing and thermal insulation materials to protect structures from climate changes and ensure sustainability.\r\nGlass Facades & Cladding: Integrated building exterior cladding solutions that give commercial and residential projects a luxurious futuristic look.\r\nProject Consulting & Supply: Specialized technical support service to help contractors select the most suitable materials and supply them accurately and on time.") !!},
                about_years: {{ get_setting('about_years') ?? '15' }},
                about_projects: {{ get_setting('about_projects') ?? '1000' }},
                about_customers: {{ get_setting('about_customers') ?? '5000' }},
                about_partners: {{ get_setting('about_partners') ?? '200' }},
                vision_title: {!! json_encode(get_setting('vision_title') ?? 'هويتنا ورؤيتنا') !!},
                vision_title_en: {!! json_encode(get_setting('vision_title_en') ?? 'Our Identity & Vision') !!},
                vision_description: {!! json_encode(get_setting('vision_description') ?? 'نسعى لأن نكون الخيار الأول في سوق مستلزمات البناء في سورية والمنطقة، من خلال تقديم منتجات عالمية بمعايير جودة عالية وخدمة لا مثيل لها.') !!},
                vision_description_en: {!! json_encode(get_setting('vision_description_en') ?? 'We aspire to be the first choice in the building materials market in Syria and the region, by providing global products with high quality standards and unparalleled service.') !!},
                vision_feature_1_title: {!! json_encode(get_setting('vision_feature_1_title') ?? 'جودة عالمية') !!},
                vision_feature_1_title_en: {!! json_encode(get_setting('vision_feature_1_title_en') ?? 'Global Quality') !!},
                vision_feature_1_description: {!! json_encode(get_setting('vision_feature_1_description') ?? 'نعمل مع أكبر الموردين العالميين لتقديم مستلزمات بناء تلبي أعلى معايير الجودة الدولية. كل منتج نقدمه يخضع لعمليات فحص ورقابة صارمة لضمان التميز.') !!},
                vision_feature_1_description_en: {!! json_encode(get_setting('vision_feature_1_description_en') ?? "We work with the world's largest suppliers to provide building materials that meet the highest international quality standards. Every product we offer undergoes strict inspection and quality control processes.") !!},
                vision_feature_2_title: {!! json_encode(get_setting('vision_feature_2_title') ?? 'تصميم عصري') !!},
                vision_feature_2_title_en: {!! json_encode(get_setting('vision_feature_2_title_en') ?? 'Modern Design') !!},
                vision_feature_2_description: {!! json_encode(get_setting('vision_feature_2_description') ?? 'نواكب أحدث صرحات التصميم المعماري والديكور الداخلي لنقدم لكم منتجات تجمع بين الجمال والوظيفية. نؤمن بأن التصميم الجيد يبدأ باختيار المواد المناسبة.') !!},
                vision_feature_2_description_en: {!! json_encode(get_setting('vision_feature_2_description_en') ?? "We keep pace with the latest architectural and interior design trends to offer you products that combine beauty and functionality. We believe that good design starts with choosing the right materials.") !!},
                vision_feature_3_title: {!! json_encode(get_setting('vision_feature_3_title') ?? 'شراكة موثوقة') !!},
                vision_feature_3_title_en: {!! json_encode(get_setting('vision_feature_3_title_en') ?? 'Trusted Partnership') !!},
                vision_feature_3_description: {!! json_encode(get_setting('vision_feature_3_description') ?? 'نبني مع شركائنا علاقات استراتيجية طويلة الأمد ترتكز على الثقة والشفافية والمنفعة المشتركة. نرى أنفسنا شريكاً حقيقياً في نجاح مشاريعكم الإنشائية.') !!},
                vision_feature_3_description_en: {!! json_encode(get_setting('vision_feature_3_description_en') ?? "We build long-term strategic relationships with our partners based on trust, transparency, and mutual benefit. We see ourselves as a true partner in the success of your construction projects.") !!},
            },
            // Single source of truth for money: base = accounting currency (= default_currency).
            currencies: {
                base: {!! json_encode(base_currency_code()) !!},
                list: {!! json_encode(active_currencies()) !!},
            },
        };
    </script>
</body>
</html>
