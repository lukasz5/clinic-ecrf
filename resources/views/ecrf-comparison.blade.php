@extends('layouts.marketing')

@php
    $rows = [
        ['Licencja', 'AGPL-3.0, open source', 'Umowa z Vanderbilt University, kod dostępny dla członków konsorcjum', 'LGPL-3.0, open source', 'System prowadzony przez Agencję Badań Medycznych'],
        ['Dla kogo', 'Każda organizacja, także komercyjna', 'Instytucje non-profit należące do konsorcjum, na własne badania', 'Każda organizacja', 'Beneficjenci konkursów ABM, badania niekomercyjne'],
        ['Koszt programu', '0 zł', '0 zł dla członków konsorcjum', '0 zł', '0 zł dla beneficjentów'],
        ['Gdzie działa', 'Twój serwer lub chmura', 'Serwer instytucji', 'Twój serwer lub chmura', 'System Polskiej Sieci Badań Klinicznych'],
        ['Własna marka', 'Tak: ustawienia lub wersja white-label', 'Licencja obejmuje użytek wewnętrzny', 'Po zmianach w kodzie', 'System wspólny dla projektów ABM'],
        ['Język programu', 'Polski', 'Angielski i tłumaczenia przygotowane przez instytucje', 'Angielski i japoński', 'Potwierdź w ABM'],
        ['Technologia', 'PHP 8.4, PostgreSQL 17, Docker', 'PHP 8.1, MySQL lub MariaDB', 'Java 11, Tomcat 9, PostgreSQL', 'Po stronie ABM'],
        ['Dojrzałość', 'Młody projekt, wersja 0.6.2', 'Ponad 8600 instytucji w 167 krajach', 'Następca OpenClinica 3, rozwijany od 2019 r.', 'Używany w projektach finansowanych przez ABM'],
    ];
    $articleGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'TechArticle',
        'headline' => 'Który bezpłatny system eCRF wybrać',
        'description' => 'Porównanie Clinic eCRF, REDCap, LibreClinica i eCRF ABM: licencja, dostępność dla firm, miejsce danych, język i technologia.',
        'inLanguage' => 'pl-PL',
        'datePublished' => '2026-12-24',
        'dateModified' => config('marketing.updated_at.ecrf-comparison'),
        'mainEntityOfPage' => ['@id' => route('ecrf-comparison').'#strona'],
        'image' => asset('images/marketing/og-clinic-ecrf.png'),
        'author' => ['@id' => config('marketing.publisher.organization_id')],
        'publisher' => ['@id' => config('marketing.publisher.organization_id')],
    ];
    $crumbGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Clinic eCRF', 'item' => url('/').'/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Porównanie systemów eCRF', 'item' => route('ecrf-comparison')],
        ],
    ];
@endphp

@section('title', 'Systemy eCRF: REDCap, LibreClinica, eCRF ABM i Clinic')
@section('description', 'Porównanie bezpłatnych systemów eCRF: licencja, dla kogo, gdzie działają dane i kiedy który wybrać. REDCap, LibreClinica, eCRF ABM i Clinic eCRF.')
@section('og-title', 'Który bezpłatny system eCRF wybrać')
@section('og-description', 'REDCap, LibreClinica, eCRF ABM i Clinic obok siebie, ze źródłami.')

@push('structured-data')
<script type="application/ld+json">{!! json_encode($articleGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
<script type="application/ld+json">{!! json_encode($crumbGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / Porównanie systemów eCRF</nav>
            <h1 class="page-title mt-5 max-w-3xl">Który bezpłatny system eCRF wybrać</h1>
            <p class="lead mt-6">To zależy, kto prowadzi badanie. Firma i CRO mogą użyć Clinic eCRF lub LibreClinica, bo otwarta licencja obejmuje badania komercyjne. REDCap jest dla organizacji non-profit, a eCRF ABM dla projektów finansowanych przez Agencję Badań Medycznych.</p>
            <p class="small muted mt-5">Zespół StrefyBadań, stan na 29 grudnia 2026. Clinic to nasz program, dlatego przy pozostałych podajemy źródła.</p>
        </div>
    </header>

    <section class="wrap py-12 lg:py-16" aria-label="Tabela porównawcza">
        <div class="table-scroll">
            <table class="grid-table stack-table lg:min-w-[60rem]">
                <caption class="sr-only">Porównanie Clinic eCRF, REDCap, LibreClinica i eCRF ABM</caption>
                <thead><tr><th scope="col">Cecha</th><th scope="col" class="is-ours">Clinic eCRF</th><th scope="col">REDCap</th><th scope="col">LibreClinica</th><th scope="col">eCRF ABM</th></tr></thead>
                <tbody>
                    @foreach ($rows as [$feature, $clinic, $redcap, $libre, $abm])
                        <tr><th scope="row">{{ $feature }}</th><td data-col="Clinic eCRF" class="is-ours">{{ $clinic }}</td><td data-col="REDCap">{{ $redcap }}</td><td data-col="LibreClinica">{{ $libre }}</td><td data-col="eCRF ABM">{{ $abm }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="small muted mt-5">Stan na 29 grudnia 2026. Źródła: <a class="text-link" href="https://projectredcap.org/join/termsofuse/" rel="noopener">warunki licencji REDCap</a>, <a class="text-link" href="https://projectredcap.org/about/faq/" rel="noopener">pytania i odpowiedzi</a> oraz <a class="text-link" href="https://projectredcap.org/software/requirements/" rel="noopener">wymagania REDCap</a>, <a class="text-link" href="https://github.com/reliatec-gmbh/LibreClinica" rel="noopener">repozytorium LibreClinica</a>, <a class="text-link" href="https://abm.gov.pl/pl/dla-beneficjenta/ecrf-abm/informacje-podstawowe/2551,Informacje-podstawowe.html" rel="noopener">informacje ABM o systemie eCRF</a>. Zauważysz pomyłkę? <a class="text-link" href="{{ route('contact') }}">Napisz, poprawimy</a>.</p>
    </section>

    <section class="band band-ice" aria-labelledby="kiedy-tytul">
        <div class="wrap">
            <h2 class="section-title" id="kiedy-tytul">Który system do jakiego badania</h2>
            <div class="mt-10 grid gap-x-14 gap-y-10 md:grid-cols-2">
                <div><h3 class="sub-title">REDCap</h3><p class="mt-2">Dobry wybór, gdy Twoja uczelnia lub szpital już należy do konsorcjum i ma administratora. Ankiety i proste rejestry uruchomisz szybko. Licencja dotyczy badań własnych instytucji, więc usługi dla zewnętrznych klientów wymagają innego systemu.</p></div>
                <div><h3 class="sub-title">eCRF ABM</h3><p class="mt-2">Pierwszy wybór dla projektów dofinansowanych w konkursach Agencji Badań Medycznych. Beneficjent korzysta bezpłatnie, w pakiecie jest randomizacja i zarządzanie lekiem badanym. Konfigurację badania prowadzi beneficjent.</p></div>
                <div><h3 class="sub-title">LibreClinica</h3><p class="mt-2">Rozsądny wybór, gdy masz zespół znający Javę i badania prowadzone wcześniej w OpenClinica 3. Kod jest otwarty, a dokumentacja zawiera opisy testów przydatne przy walidacji.</p></div>
                <div><h3 class="sub-title">Clinic eCRF</h3><p class="mt-2">Dla sponsora, CRO lub ośrodka, który chce polskiego programu na własnym serwerze i swobody w badaniach komercyjnych. To młody projekt, więc zaplanuj czas na walidację albo <a class="text-link" href="{{ route('white-label') }}">zamów przygotowanie u nas</a>.</p></div>
            </div>
        </div>
    </section>

    <section class="band" aria-labelledby="redcap-tytul">
        <div class="wrap grid gap-10 lg:grid-cols-[1fr_1.7fr] lg:gap-16">
            <div>
                <h2 class="section-title" id="redcap-tytul">Szukasz alternatywy dla REDCap?</h2>
                <p class="mt-4">Odpowiedzi opieramy na warunkach licencji i oficjalnych stronach projektów. Koszty poza licencją opisujemy osobno: <a class="text-link" href="{{ route('ecrf-pricing') }}">ile kosztuje eCRF</a>.</p>
            </div>
            <div class="faq border-t border-line">
                <details open><summary>Które z tych systemów są open source?</summary><div><p>Clinic eCRF na licencji AGPL-3.0 i LibreClinica na licencji LGPL-3.0. REDCap ma własną licencję, a dostęp do kodu daje umowa z Vanderbilt University. <a class="text-link" href="https://projectredcap.org/about/faq/" rel="noopener">Zespół REDCap sam odróżnia go od open source</a>.</p></div></details>
                <details open><summary>Co zamiast REDCap, gdy badanie prowadzi firma?</summary><div><p>Clinic eCRF albo LibreClinica, jeśli chcesz mieć system na własnym serwerze. Licencję REDCap dostają tylko organizacje non-profit, a firmy <a class="text-link" href="https://projectredcap.org/about/faq/" rel="noopener">zespół REDCap kieruje do płatnej usługi REDCap Cloud</a>. Clinic ma polski interfejs i krótką historię. LibreClinica jest dojrzalsza, działa po angielsku i wymaga środowiska Java.</p></div></details>
                <details open><summary>Czy uczelnia może użyć REDCap w badaniu opłacanym przez firmę?</summary><div><p>Tak, jeżeli to badanie własne uczelni. <a class="text-link" href="https://projectredcap.org/join/termsofuse/" rel="noopener">Warunki licencji</a> dopuszczają finansowanie przez firmy, a wykluczają użycie programu do świadczenia usług innym podmiotom.</p></div></details>
            </div>
        </div>
    </section>

    <section class="band band-ice">
        <div class="wrap flex flex-col gap-8 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <h2 class="section-title">Sprawdź na własnym formularzu</h2>
                <p class="section-lead">Ułóż jeden formularz ze swojego protokołu w eCRF Studio. W kilkanaście minut sprawdzisz, czy taki sposób pracy Ci odpowiada.</p>
            </div>
            <div class="flex flex-col gap-3 sm:flex-row">
                <a class="button button-main" href="{{ config('clinic.studio.maker_url') }}">Otwórz eCRF Studio</a>
                <a class="button button-quiet" href="{{ url('/') }}/">Poznaj Clinic eCRF</a>
            </div>
        </div>
    </section>
</main>
@endsection
