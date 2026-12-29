@extends('layouts.marketing')

@php
    // Ceny i warunki sprawdzone u źródeł w dniu $checkedAt. Przy zmianie ceny popraw obie wartości.
    $checkedAt = '29 grudnia 2026';
    $systems = [
        ['Clinic eCRF', 'Otwarta licencja AGPL-3.0', '0 zł za licencję, także w badaniu komercyjnym', url('/').'/#oferta', 'opis wersji'],
        ['LibreClinica', 'Otwarta licencja LGPL-3.0', '0 zł za licencję', 'https://github.com/reliatec-gmbh/LibreClinica', 'repozytorium'],
        ['REDCap', 'Umowa licencyjna dla organizacji non-profit', '0 zł dla organizacji przyjętej do konsorcjum', 'https://projectredcap.org/about/faq/', 'pytania i odpowiedzi REDCap'],
        ['eCRF ABM', 'Dostęp dla beneficjentów konkursów Agencji Badań Medycznych', '0 zł dla beneficjentów', 'https://abm.gov.pl/pl/dla-beneficjenta/ecrf-abm/informacje-podstawowe/2551,Informacje-podstawowe.html', 'informacje ABM'],
        ['OpenClinica', 'Abonament miesięczny', '750 USD w planie Launch (jedno badanie, do 150 uczestników i 3 ośrodków), 3000 USD za badanie w planie Core przy umowie na 12 miesięcy', 'https://www.openclinica.com/pricing/', 'cennik OpenClinica'],
        ['Castor', 'Wycena po rozmowie i analizie protokołu', 'Podawana w ofercie', 'https://www.castoredc.com/pricing/', 'opis wyceny Castor'],
    ];

    $costs = [
        ['Serwer i kopie zapasowe', 'Twój serwer albo chmura i kopie w drugim miejscu', 'To samo środowisko albo utrzymanie po naszej stronie'],
        ['Instalacja i administracja', 'Czas Twojego zespołu IT: Docker, domena z HTTPS, aktualizacje', 'Pozycja w wycenie'],
        ['Formularze i wizyty', 'Czas osoby, która zna protokół i układa formularze w eCRF Studio', 'Przygotowujemy je z protokołu, Ty zatwierdzasz'],
        ['Walidacja', 'Praca działu jakości na podstawie planu z repozytorium', 'Dokumenty i testy uzgodnione w umowie, zatwierdza je Twoja organizacja'],
        ['Integracje', 'Mapowanie danych i test z nadawcą, na przykład z laboratorium', 'Pozycja w wycenie, zależna od dostawcy drugiego systemu'],
        ['Zmiany w trakcie badania', 'Każda poprawka protokołu to nowa wersja formularza, testy i zatwierdzenie', 'Zakres i czas reakcji zapisane w umowie'],
    ];

    $articleGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'TechArticle',
        'headline' => 'Ile kosztuje system eCRF',
        'description' => 'Modele rozliczeń systemów eCRF, ceny podane publicznie przez dostawców i koszty, które dochodzą do licencji.',
        'inLanguage' => 'pl-PL',
        'datePublished' => '2026-12-29',
        'dateModified' => config('marketing.updated_at.ecrf-pricing'),
        'mainEntityOfPage' => ['@id' => route('ecrf-pricing').'#strona'],
        'image' => asset('images/marketing/og-clinic-ecrf.png'),
        'author' => ['@id' => config('marketing.publisher.organization_id')],
        'publisher' => ['@id' => config('marketing.publisher.organization_id')],
    ];
    $crumbGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Clinic eCRF', 'item' => url('/').'/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Ile kosztuje eCRF', 'item' => route('ecrf-pricing')],
        ],
    ];
@endphp

@section('title', 'Ile kosztuje system eCRF: licencja, wdrożenie, opieka | Clinic')
@section('description', 'Ile kosztuje eCRF: systemy z licencją za 0 zł, ceny z publicznych cenników i koszty, które dochodzą do licencji: serwer, formularze, walidacja i opieka.')
@section('og-title', 'Ile kosztuje system eCRF')
@section('og-description', 'Publiczne ceny ze źródłami i koszty, które dochodzą do licencji.')
@section('og-type', 'article')

@push('structured-data')
<script type="application/ld+json">{!! json_encode($articleGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
<script type="application/ld+json">{!! json_encode($crumbGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / Ile kosztuje eCRF</nav>
            <h1 class="page-title mt-5 max-w-3xl">Ile kosztuje system eCRF</h1>
            <p class="lead mt-6">Licencja może kosztować 0 zł albo kilka tysięcy dolarów miesięcznie za jedno badanie. Za 0 zł działają Clinic eCRF i LibreClinica, a w organizacjach non-profit także REDCap. Osobno liczysz serwer, formularze, walidację i opiekę.</p>
            <p class="small muted mt-5">Zespół StrefyBadań, ceny sprawdzone {{ $checkedAt }}</p>
        </div>
    </header>

    <section class="wrap py-12 lg:py-16" aria-labelledby="ceny-tytul">
        <h2 class="section-title" id="ceny-tytul">Ceny, które dostawcy podają publicznie</h2>
        <table class="grid-table stack-table mt-8">
            <caption class="sr-only">Sposób rozliczenia i publiczne ceny systemów eCRF</caption>
            <thead><tr><th scope="col" class="w-1/6">System</th><th scope="col" class="w-1/4">Za co płacisz</th><th scope="col">Cena</th><th scope="col" class="w-1/5">Źródło</th></tr></thead>
            <tbody>
                @foreach ($systems as [$system, $model, $price, $source, $label])
                    <tr><th scope="row">{{ $system }}</th><td data-col="Za co płacisz">{{ $model }}</td><td data-col="Cena">{{ $price }}</td><td data-col="Źródło"><a class="text-link" href="{{ $source }}" @unless(str_starts_with($source, url('/'))) rel="noopener" @endunless>{{ $label }}</a></td></tr>
                @endforeach
            </tbody>
        </table>
        <p class="small muted mt-5">Stan na {{ $checkedAt }}, ceny z cenników w walucie dostawcy. Clinic eCRF to nasz program. Zauważysz nieaktualną cenę? <a class="text-link" href="{{ route('contact') }}">Napisz, poprawimy</a>.</p>
    </section>

    <section class="band band-ice" aria-labelledby="koszty-tytul">
        <div class="wrap">
            <h2 class="section-title" id="koszty-tytul">Co dochodzi do licencji</h2>
            <p class="section-lead">Darmowy program też wymaga pracy. Część wykona Twój zespół, część możesz zlecić. Tak wygląda ten podział w Clinic.</p>
            <table class="grid-table stack-table mt-10">
                <caption class="sr-only">Koszty wdrożenia Clinic eCRF: własna instalacja i wersja na zamówienie</caption>
                <thead><tr><th scope="col" class="w-1/4">Pozycja</th><th scope="col" class="w-[37%]">Instalujesz samodzielnie</th><th scope="col">Zlecasz nam</th></tr></thead>
                <tbody>
                    @foreach ($costs as [$item, $own, $ordered])
                        <tr><th scope="row">{{ $item }}</th><td data-col="Instalujesz samodzielnie">{{ $own }}</td><td data-col="Zlecasz nam">{{ $ordered }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="mt-6 max-w-2xl">Zlecenie wyceniamy po rozmowie o protokole. <a class="text-link" href="{{ route('white-label') }}#wycena">Opisz badanie i poproś o wycenę</a>.</p>
        </div>
    </section>

    <div class="wrap py-12 lg:py-20">
        <article class="prose-doc">
            <h2 id="wybor" class="!mt-0">Abonament czy własna instalacja</h2>
            <p>Abonament liczy się prosto. OpenClinica Core za 3000 USD miesięcznie to 36&nbsp;000 USD za rok jednego badania. W tej cenie serwer i aktualizacje są po stronie dostawcy.</p>
            <p>Przy własnej instalacji płacisz głównie czasem ludzi, i to na początku: za uruchomienie, procedury i walidację. Dlatego przy jednym krótkim badaniu abonament bywa tańszy. Własny serwer zaczyna się opłacać, gdy prowadzisz kilka badań naraz albo gdy dane muszą zostać w organizacji.</p>

            <h2 id="oferty">Jak porównać oferty</h2>
            <p>Sprowadź każdą ofertę do kosztu całego badania, od pierwszego formularza do archiwum. Dostawcy liczą różnie, więc zapytaj o to samo każdego:</p>
            <ul>
                <li>Czy cena dotyczy badania, ośrodka, uczestnika czy konta?</li>
                <li>Ile kosztuje poprawka formularza po zmianie protokołu?</li>
                <li>Które dokumenty walidacyjne są w cenie?</li>
                <li>Ile zapłacisz za dostęp do danych po zamknięciu bazy?</li>
                <li>W jakim formacie i za ile dostaniesz pełny eksport z historią zmian?</li>
            </ul>

            <h2 id="grant">eCRF w budżecie grantu ABM</h2>
            <p>W konkursie ABM/2025/1 na niekomercyjne badania kliniczne zakup i prowadzenie karty obserwacji klinicznej mieszczą się w kosztach projektu. Jest wyjątek: gdy korzystasz z <a href="https://abm.gov.pl/pl/dla-beneficjenta/ecrf-abm/informacje-podstawowe/2551,Informacje-podstawowe.html" rel="noopener">bezpłatnego eCRF ABM</a>, zakup eCRF jest kosztem niekwalifikowalnym. Tak mówi <a href="https://www.abm.gov.pl/download/1/9141/RegulaminKonkursu-NBK25sig.pdf" rel="noopener">regulamin konkursu, punkt 3.2.4</a>. Każdy nabór ma własne zasady, więc sprawdź regulamin tego, w którym składasz wniosek.</p>

            <h2 id="dane">Co przygotować do wyceny</h2>
            <p>Najszybciej wycenia się badanie opisane liczbami: ile jest formularzy, wizyt, ośrodków i uczestników, jak długo potrwa zbieranie danych, które systemy trzeba podłączyć i kto odpowiada za walidację. Szkic protokołu wystarczy.</p>
            <p>Różnice między systemami z licencją za 0 zł opisujemy w <a href="{{ route('ecrf-comparison') }}">porównaniu systemów eCRF</a>.</p>
        </article>
    </div>
</main>
@endsection
