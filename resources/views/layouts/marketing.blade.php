@php
    $marketingAnalyticsId = trim((string) config('marketing.google_analytics.measurement_id'));
    $marketingAnalyticsHost = strtolower(trim((string) config('marketing.google_analytics.host')));
    $marketingAnalyticsEnabled = request()->routeIs('landing')
        && strtolower(request()->getHost()) === $marketingAnalyticsHost
        && preg_match('/^G-[A-Z0-9]+$/', $marketingAnalyticsId) === 1;
    $canonical = request()->routeIs('landing') ? url('/').'/' : url()->current();
    $organizationId = config('marketing.publisher.organization_id');
    $founderId = config('marketing.publisher.founder_id');
    $updatedAt = config('marketing.updated_at.'.request()->route()?->getName());
    $siteGraph = [
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'Organization',
                '@id' => $organizationId,
                'name' => 'Strefabadań.pl',
                'alternateName' => 'StrefaBadań',
                'legalName' => 'Strefabadań.pl Łukasz Szemiako',
                'url' => 'https://strefabadan.pl/',
                'logo' => asset('favicon-512.png'),
                'email' => 'info@strefabadan.pl',
                'telephone' => '+48 512 303 100',
                'taxID' => '9571090805',
                'address' => [
                    '@type' => 'PostalAddress',
                    'streetAddress' => 'Wały Jagiellońskie 28/30, lok. 2',
                    'postalCode' => '80-853',
                    'addressLocality' => 'Gdańsk',
                    'addressCountry' => 'PL',
                ],
                'founder' => ['@id' => $founderId],
                'sameAs' => [
                    'https://www.facebook.com/strefabadan',
                    'https://www.instagram.com/strefabadan/',
                    'https://x.com/strefabadan',
                    'https://www.youtube.com/channel/UCq3-EYxWvpS5EkbVEAT4thw',
                ],
            ],
            [
                '@type' => 'Person',
                '@id' => $founderId,
                'name' => 'Łukasz Szemiako',
                'url' => 'https://lukasz.szemiako.pl/',
                'sameAs' => ['https://www.linkedin.com/in/%C5%82ukasz-szemiako-b0a0b2309'],
                'worksFor' => ['@id' => $organizationId],
            ],
            [
                '@type' => 'WebSite',
                '@id' => url('/').'/#witryna',
                'name' => 'Clinic eCRF',
                'url' => url('/').'/',
                'inLanguage' => 'pl-PL',
                'publisher' => ['@id' => $organizationId],
            ],
        ],
    ];
    if ($updatedAt) {
        $siteGraph['@graph'][] = [
            '@type' => 'WebPage',
            '@id' => $canonical.'#strona',
            'url' => $canonical,
            'name' => html_entity_decode($__env->yieldContent('title'), ENT_QUOTES | ENT_HTML5),
            'inLanguage' => 'pl-PL',
            'dateModified' => $updatedAt,
            'isPartOf' => ['@id' => url('/').'/#witryna'],
            'publisher' => ['@id' => $organizationId],
        ];
    }
@endphp
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Clinic eCRF: darmowy system open source do badań klinicznych')</title>
    <meta name="description" content="@yield('description', 'Clinic eCRF porządkuje zbieranie, weryfikację i zatwierdzanie danych w badaniach klinicznych.')">
    <meta name="theme-color" content="#ffffff">
    <link rel="canonical" href="{{ $canonical }}">
    <meta property="og:site_name" content="Clinic eCRF">
    <meta property="og:locale" content="pl_PL">
    <meta property="og:type" content="@yield('og-type', 'website')">
    <meta property="og:title" content="@yield('og-title', 'Clinic eCRF: darmowy system open source do badań klinicznych')">
    <meta property="og:description" content="@yield('og-description', 'Jedno uporządkowane środowisko dla sponsora, CRO i ośrodków badawczych.')">
    <meta property="og:url" content="{{ $canonical }}">
    <meta property="og:image" content="{{ asset('images/marketing/og-clinic-ecrf.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Clinic eCRF: darmowy system open source do badań klinicznych">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="{{ asset('favicon-512.png') }}?v=strefabadan-20260713" type="image/png" sizes="512x512">
    <link rel="shortcut icon" href="{{ asset('favicon.ico') }}?v=strefabadan-20260713" type="image/x-icon">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}?v=strefabadan-20260713" sizes="180x180">
    @if ($marketingAnalyticsEnabled)
        <meta
            name="marketing-analytics"
            content="{{ $marketingAnalyticsId }}"
            data-host="{{ $marketingAnalyticsHost }}"
            data-page-title="Clinic eCRF landing"
        >
    @endif
    @stack('head')
    @vite(['resources/css/site.css', 'resources/js/site.js'])
    <script type="application/ld+json">{!! json_encode($siteGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
    @stack('structured-data')
</head>
<body>
    <a class="fixed left-4 top-4 z-[60] -translate-y-24 rounded-lg bg-ink px-4 py-3 font-semibold text-white focus:translate-y-0" href="#start">Przejdź do treści</a>
    @include('partials.marketing-header')
    @yield('content')
    @include('partials.marketing-footer')
    @if ($marketingAnalyticsEnabled)
        @include('partials.analytics-consent')
    @endif
</body>
</html>
