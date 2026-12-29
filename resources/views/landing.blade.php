@extends('layouts.marketing')

@php
    $repositoryUrl = (string) config('marketing.open_source.repository_url');
    $licenseName = config('marketing.open_source.license_name');
    $licenseUrl = config('marketing.open_source.license_url');
    $version = config('marketing.open_source.version');

    $offer = [
        ['Cena', '<span class="price">0 zł</span> za licencję, także w badaniu komercyjnym', '<span class="price">wycena</span> po rozmowie o zakresie'],
        ['Program', 'Cała wersja '.$version.', dowolna liczba badań, ośrodków i kont', 'Ten sam program, przygotowany pod Twoją organizację'],
        ['Nazwa, logo i kolor', 'Ustawiasz w pliku konfiguracji', 'Konfigurujemy razem z domeną, ekranem logowania i wiadomościami e-mail'],
        ['Instalacja', 'Wykonuje Twój zespół IT według instrukcji', 'Wykonujemy na Twoim serwerze albo w wybranej chmurze'],
        ['Formularze badania', 'Budujesz w eCRF Studio', 'Przygotowujemy z protokołu, Ty zatwierdzasz'],
        ['Integracje', 'Odbiór HL7 v2 i FHIR R4, eksport CSV i CDISC ODM-XML', 'Podłączamy laboratorium, system szpitalny, program statystyczny i inne oprogramowanie medyczne'],
        ['Walidacja', 'Prowadzisz ją na podstawie planu z repozytorium', 'Przygotowujemy dokumenty i testy uzgodnione w umowie'],
        ['Pomoc', 'Dokumentacja i zgłoszenia w repozytorium', 'Stały kontakt i czasy reakcji zapisane w umowie'],
    ];

    $modules = [
        ['Bezpieczeństwo uczestników', 'Rejestr zdarzeń niepożądanych na karcie uczestnika oraz podgląd spraw, terminów i komunikatów E2B(R3)', 'Formularze do prowadzenia spraw, procedury pharmacovigilance i własna brama do EudraVigilance'],
        ['Produkt badany', 'Podgląd zestawów pod zaślepioną etykietą: ośrodek, ważność i status', 'Formularze do wydań, zwrotów i odślepienia oraz lista zestawów od statystyka'],
        ['Wyroby medyczne i IVD', 'Podgląd wyrobów i incydentów, a w badaniach IVD także próbek, analizatorów i wyników', 'Formularze do rejestracji oraz plan badania klinicznego lub plan badania działania'],
        ['Dane z laboratorium i szpitala', 'Lista danych odebranych przez FHIR R4 i HL7 v2. Uprawniona osoba sprawdza je i dopiero wtedy wpisuje do formularza albo odrzuca', 'Połączenie zakładane na serwerze, uzgodnione mapowanie i test z nadawcą'],
        ['Zgody i ankiety uczestnika', 'Decyzje o zgodzie zapisywane przez ośrodek na karcie uczestnika', 'Zewnętrzna aplikacja eConsent lub ePRO i ekran do przeglądu przesłanych dowodów'],
    ];

    $facts = [
        ['Rodzaj', 'system eCRF/EDC do badań klinicznych'],
        ['Licencja', $licenseName.', 0 zł'],
        ['Wersja', $version.', kandydat techniczny'],
        ['Instalacja', 'własny serwer lub chmura, Docker, PostgreSQL 17'],
        ['Język', 'polski'],
        ['Wymiana danych', 'HL7 v2, FHIR R4, CSV, CDISC ODM-XML 1.3.2'],
        ['Producent', 'StrefaBadań, Gdańsk'],
    ];

    $softwareGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'SoftwareApplication',
        '@id' => url('/').'/#program',
        'name' => 'Clinic eCRF',
        'applicationCategory' => 'BusinessApplication',
        'applicationSubCategory' => 'Electronic Data Capture (EDC), eCRF',
        'operatingSystem' => 'Linux, Docker',
        'softwareVersion' => $version,
        'description' => 'System eCRF open source do zbierania, wyjaśniania, podpisywania i blokowania danych w badaniach klinicznych.',
        'url' => url('/').'/',
        'inLanguage' => 'pl-PL',
        'license' => $licenseUrl,
        'isAccessibleForFree' => true,
        'image' => asset('images/marketing/product/dashboard.webp?v=20261224'),
        'publisher' => ['@id' => config('marketing.publisher.organization_id')],
        'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'PLN', 'description' => 'Licencja open source'],
    ];
    if ($repositoryUrl !== '') {
        $softwareGraph['downloadUrl'] = $repositoryUrl;
        $softwareGraph['sameAs'] = $repositoryUrl;
    }
@endphp

@section('title', 'Darmowy system eCRF open source do badań klinicznych | Clinic')
@section('description', 'Clinic eCRF: formularze, wizyty, zapytania do danych, podpisy i eksport. Instalujesz na własnym serwerze, licencja 0 zł. White-label na zamówienie.')
@section('og-title', 'Darmowy system eCRF open source do badań klinicznych')
@section('og-description', 'Program instalujesz na własnym serwerze, licencja kosztuje 0 zł. Wersję pod marką Twojej organizacji przygotujemy na zamówienie.')

@push('structured-data')
<script type="application/ld+json">{!! json_encode($softwareGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <section class="band-ice">
        <div class="wrap grid items-center gap-12 py-12 lg:grid-cols-[1.08fr_1fr] lg:gap-16 lg:py-20">
            <div>
                <h1 class="page-title">Darmowy system eCRF open source do badań klinicznych</h1>
                <p class="lead mt-6">Clinic eCRF to program do zbierania danych w badaniach klinicznych. Prowadzi zespół od protokołu, przez wizyty i formularze, aż do podpisanych danych i eksportu. Instalujesz go na własnym serwerze, a licencja kosztuje 0 zł. Wersję z nazwą i logo Twojej organizacji przygotujemy na zamówienie.</p>
                <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                    @if ($repositoryUrl !== '')
                        <a class="button button-main" href="{{ $repositoryUrl }}" rel="noopener">Pobierz kod źródłowy</a>
                    @else
                        <a class="button button-main" href="#instalacja">Zobacz, jak zainstalować</a>
                    @endif
                    <a class="button button-quiet" href="{{ route('white-label') }}">Zamów wersję white-label</a>
                </div>
                <p class="small muted mt-5">Wersja {{ $version }}, licencja {{ $licenseName }}.@if ($repositoryUrl === '') Pierwsze publiczne wydanie kodu jest w przygotowaniu.@endif</p>
            </div>

            <div>
                <div class="sheet" data-crf-demo>
                    <div class="sheet-head"><p class="sheet-title">Wizyta 2: parametry życiowe</p><span class="tag">W toku</span></div>
                    <div class="sheet-ids">
                        <div><span class="sheet-label">Ośrodek i uczestnik</span><span class="comb" role="img" aria-label="PL01, uczestnik 0042"><span>P</span><span>L</span><span>0</span><span>1</span><span class="gap"></span><span>0</span><span>0</span><span>4</span><span>2</span></span></div>
                        <div><span class="sheet-label">Data wizyty</span><span class="comb" role="img" aria-label="14 stycznia 2027"><span>1</span><span>4</span><span class="gap"></span><span>0</span><span>1</span><span class="gap"></span><span>2</span><span>7</span></span></div>
                    </div>
                    <div class="sheet-fields">
                        <div class="sheet-field">
                            <label for="demo-systolic">Ciśnienie skurczowe, mm[Hg]</label>
                            <span class="hint" id="demo-systolic-hint">Zakres w protokole: 90–160. Wpisz 190.</span>
                            <input id="demo-systolic" type="number" inputmode="numeric" min="90" max="160" value="128" aria-describedby="demo-systolic-hint" autocomplete="off" data-crf-value>
                        </div>
                    </div>
                    <div class="sheet-reason" data-crf-reason hidden>
                        <p class="small font-semibold text-ink">Podaj powód zmiany, żeby zapisać</p>
                        <div class="choices">
                            <button class="button button-quiet" type="button" data-crf-choice="błąd przepisania">Błąd przepisania</button>
                            <button class="button button-quiet" type="button" data-crf-choice="wynik ponownego pomiaru">Ponowny pomiar</button>
                        </div>
                    </div>
                    <div class="sheet-query" data-crf-query aria-live="polite" hidden><strong>Zapytanie od monitora.</strong> Proszę potwierdzić wartość <span data-crf-query-value>190</span> mm[Hg] w dokumentacji źródłowej.</div>
                    <div class="sheet-log">
                        <p class="small font-semibold text-ink">Historia zmian</p>
                        <ol data-crf-log aria-live="polite">
                            <li><span>09:12</span><span>koordynator: pierwszy zapis, 128</span></li>
                        </ol>
                    </div>
                </div>
                <p class="small muted mt-3">Uproszczony model na przykładowych danych. Wpisane liczby zostają w Twojej przeglądarce.</p>
            </div>
        </div>
    </section>

    <section class="band" id="oferta" aria-labelledby="oferta-tytul">
        <div class="wrap">
            <h2 class="section-title" id="oferta-tytul">Zainstaluj za darmo albo zamów wersję pod własną marką</h2>
            <p class="section-lead">W obu wersjach działa ten sam program. Różnica polega na tym, kto go instaluje, konfiguruje i utrzymuje.</p>
            <table class="grid-table stack-table mt-10">
                <caption class="sr-only">Porównanie wersji open source i white-label</caption>
                <thead><tr><th scope="col" class="w-1/5"><span class="sr-only">Zakres</span></th><th scope="col" class="w-2/5">Open source</th><th scope="col" class="is-ours w-2/5">White-label</th></tr></thead>
                <tbody>
                    @foreach ($offer as [$label, $open, $custom])
                        <tr><th scope="row">{{ $label }}</th><td data-col="Open source">{!! $open !!}</td><td data-col="White-label" class="is-ours">{!! $custom !!}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                <a class="button button-main" href="{{ route('white-label') }}#wycena">Poproś o wycenę</a>
                <a class="button button-quiet" href="{{ route('white-label') }}">Zobacz podgląd ze swoją nazwą</a>
            </div>
        </div>
    </section>

    <section class="band band-ice" id="funkcje" aria-labelledby="funkcje-tytul">
        <div class="wrap">
            <h2 class="section-title" id="funkcje-tytul">Dane z badania w jednym, uporządkowanym procesie.</h2>
            <p class="section-lead">Program pilnuje kolejności: zbieranie danych zaczyna się po zatwierdzeniu konfiguracji, uczestnika włączasz po zarejestrowaniu zgody, a formularz blokujesz po zamknięciu zapytań i złożeniu podpisów.</p>

            <div class="mt-10">
                <div class="stage">
                    <div>
                        <h3 class="sub-title">Przygotowanie protokołu</h3>
                        <p class="mt-3">Opisujesz badanie, ośrodki, dokumenty zgody i harmonogram wizyt. Formularze mają wersje, a każdą publikację zatwierdza druga osoba.</p>
                        <ul class="ticks">
                            <li>pola z typami, jednostkami, zakresami i warunkami</li>
                            <li>reguły między polami, na przykład ciśnienie skurczowe wyższe od rozkurczowego</li>
                            <li>poprawka protokołu z porównaniem zmian i ponowną zgodą</li>
                        </ul>
                    </div>
                    <figure class="shot"><img src="{{ asset('images/marketing/product/study-overview.webp?v=20261224') }}" alt="Karta badania klinicznego: status protokołu, gotowość do zbierania danych i przejścia do konfiguracji, zmian protokołu oraz eksportu" width="1280" height="720" loading="lazy" decoding="async"><figcaption>Karta badania ze statusem i przejściami do konfiguracji. Dane fikcyjne.</figcaption></figure>
                </div>
                <div class="stage">
                    <div>
                        <h3 class="sub-title">Wizyty i wpisywanie danych</h3>
                        <p class="mt-3">Koordynator i badacz widzą uczestników swojego ośrodka pod pseudonimem. Formularz od razu sprawdza wymagane pola i zakresy, a korekta zapisanej wartości wymaga powodu.</p>
                        <ul class="ticks">
                            <li>kwalifikacja, świadoma zgoda i wizyty w terminach z protokołu</li>
                            <li>częściowe daty i powody braku odpowiedzi</li>
                            <li>historia zmian do pobrania: poprzednia wartość, autor, czas i powód</li>
                        </ul>
                    </div>
                    <figure class="shot"><img src="{{ asset('images/marketing/product/subject-form.webp?v=20261224') }}" alt="Formularz eCRF z parametrami życiowymi: ciśnienie skurczowe, rozkurczowe i częstość rytmu serca" width="1280" height="720" loading="lazy" decoding="async"><figcaption>Formularz eCRF na wizycie bazowej. Dane fikcyjne.</figcaption></figure>
                </div>
                <div class="stage">
                    <div>
                        <h3 class="sub-title">Zapytania do danych, SDV i przegląd</h3>
                        <p class="mt-3">Monitor zadaje pytanie przy konkretnym polu, ośrodek odpowiada, a cała korespondencja zostaje przy danych. Lista zadań pokazuje, które zapytania czekają na odpowiedź, a które na ocenę.</p>
                        <ul class="ticks">
                            <li>zapytanie z odpowiedzią, oceną i możliwością ponownego otwarcia</li>
                            <li>weryfikacja z dokumentacją źródłową (SDV) i przegląd danych (SDR)</li>
                            <li>odchylenia od protokołu z osobą odpowiedzialną i terminem oraz okresowy przegląd uprawnień</li>
                        </ul>
                    </div>
                    <figure class="shot"><img src="{{ asset('images/marketing/product/dashboard.webp?v=20261224') }}" alt="Pulpit badań klinicznych z liczbą badań, uczestników, zapytań do danych i zdarzeń bezpieczeństwa" width="1280" height="720" loading="lazy" decoding="async"><figcaption>Pulpit z badaniami w zakresie użytkownika. Dane fikcyjne.</figcaption></figure>
                </div>
                <div class="stage">
                    <div>
                        <h3 class="sub-title">Podpisy, blokady i eksport</h3>
                        <p class="mt-3">Badacz i osoba z zarządzania danymi podpisują formularz osobno, po ponownym wpisaniu hasła. Podpis dotyczy konkretnej wersji danych, a odblokowanie wymaga wniosku i decyzji drugiej osoby.</p>
                        <ul class="ticks">
                            <li>blokada podpisanego formularza oraz wstrzymanie zmian u uczestnika lub w całym badaniu</li>
                            <li>zamknięcie badania krok po kroku: lista przeszkód, podsumowanie zatwierdzane przez drugą osobę, blokada bazy</li>
                            <li>eksport CSV i CDISC ODM-XML 1.3.2 z historią zmian</li>
                            <li>suma kontrolna paczki i podgląd danych w pliku HTML</li>
                        </ul>
                    </div>
                    <figure class="shot"><img class="aspect-video object-cover object-top" src="{{ asset('images/marketing/tutorials-20261224/przeglad-danych-960.webp') }}" alt="Zadania i kontrola danych: otwarte zapytania, weryfikacja SDV i SDR, odblokowania, formularze do podpisu i eksporty" width="960" height="707" loading="lazy" decoding="async"><figcaption>Podpisy, odblokowania i zadania w jednym widoku. Dane fikcyjne.</figcaption></figure>
                </div>
            </div>

            <h3 class="sub-title mt-14">Moduły włączane według protokołu</h3>
            <p class="mt-2 max-w-2xl">Są częścią programu i mają osobne uprawnienia. W wersji {{ $version }} część z nich ma na ekranach tylko podgląd, a pełną obsługę przygotowuje się podczas wdrożenia.</p>
            <table class="grid-table stack-table mt-6">
                <thead><tr><th scope="col" class="w-1/4">Moduł</th><th scope="col">Co jest na ekranach</th><th scope="col" class="w-1/3">Czego wymaga wdrożenie</th></tr></thead>
                <tbody>
                    @foreach ($modules as [$name, $does, $needs])
                        <tr><th scope="row">{{ $name }}</th><td data-col="Co jest na ekranach">{{ $does }}</td><td data-col="Czego wymaga wdrożenie">{{ $needs }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="band" id="studio" aria-labelledby="studio-tytul">
        <div class="wrap grid items-center gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <h2 class="section-title" id="studio-tytul">Zaprojektuj pierwszy formularz w przeglądarce</h2>
                <p class="section-lead">eCRF Studio jest bezpłatne i działa od razu po otwarciu strony. W Makerze układasz pytania, warunki i zakresy. W Readerze wypełniasz gotowy formularz przykładowymi danymi i sprawdzasz reguły.</p>
                <p class="mt-4">Projekt zostaje w Twojej przeglądarce. Zapisujesz go jako plik <code class="whitespace-nowrap">clinic-crf-package.v1</code>, a potem wczytujesz do Clinic jako wersję roboczą.</p>
                <div class="mt-7 flex flex-col gap-3 sm:flex-row">
                    <a class="button button-main" href="{{ config('clinic.studio.maker_url') }}">Zaprojektuj formularz</a>
                    <a class="button button-quiet" href="{{ config('clinic.studio.reader_url') }}">Przetestuj w Readerze</a>
                </div>
            </div>
            <figure class="shot"><img src="{{ asset('images/marketing/tutorials-20261224/maker-pole-960.webp') }}" alt="eCRF Studio Maker: struktura formularza, ustawienia pola i podgląd wizyty" width="960" height="535" loading="lazy" decoding="async"><figcaption>eCRF Studio Maker: ustawienia pola i podgląd obok.</figcaption></figure>
        </div>
    </section>

    <section class="band band-ice" id="instalacja" aria-labelledby="instalacja-tytul">
        <div class="wrap grid gap-12 lg:grid-cols-[1fr_1.15fr] lg:gap-16">
            <div>
                <h2 class="section-title" id="instalacja-tytul">Instalacja na Twoim serwerze</h2>
                <p class="section-lead">Docker Compose uruchamia program, bazę PostgreSQL 17, Redis i zadania w tle. Po kilku poleceniach logujesz się pod adresem <code class="whitespace-nowrap">127.0.0.1:8088</code> i sprawdzasz program na danych syntetycznych.</p>
                <ul class="ticks mt-6">
                    <li>Linux albo macOS z Dockerem i Compose V2</li>
                    <li>PHP 8.4 z Composerem, potrzebne do przygotowania pakietów</li>
                    <li>w środowisku produkcyjnym: domena z HTTPS, kopie zapasowe poza serwerem i administrator</li>
                </ul>
                <p class="mt-6">Potrzebujesz pomocy? <a class="text-link" href="{{ route('white-label') }}">Zainstalujemy program za Ciebie</a> i ustawimy go pod Twoją organizację.</p>
            </div>
            <div class="min-w-0">
                <div class="code">
                    <div class="code-head"><span>Środowisko próbne</span><button type="button" data-copy="polecenia">Kopiuj</button></div>
<pre id="polecenia" tabindex="0" aria-label="Polecenia instalacji">@if ($repositoryUrl !== '')<span class="c"># kod źródłowy</span>
git clone {{ $repositoryUrl }} clinic-ecrf
cd clinic-ecrf

@endif<span class="c"># konfiguracja i klucz szyfrujący</span>
cp .env.example .env
composer install
php artisan key:generate

<span class="c"># program i baza</span>
docker compose up -d --build app postgres redis
docker compose exec app php artisan migrate --force

<span class="c"># strona i zadania w tle</span>
docker compose up -d

<span class="c"># konto administratora, hasło podasz po uruchomieniu</span>
docker compose exec app php artisan \
  clinic:bootstrap-admin admin@example.org \
  --tenant=acme --tenant-name="ACME Research"</pre>
                </div>
                @if ($repositoryUrl === '')
                    <p class="small mt-4">Repozytorium udostępnimy razem z pierwszym publicznym wydaniem. <a class="text-link" href="{{ route('contact') }}">Napisz do nas</a>, a powiadomimy Cię o premierze.</p>
                @endif
            </div>
        </div>
    </section>

    <section class="band" id="bezpieczenstwo" aria-labelledby="bezpieczenstwo-tytul">
        <div class="wrap grid gap-12 lg:grid-cols-2 lg:gap-16">
            <div>
                <h2 class="section-title" id="bezpieczenstwo-tytul">Dane uczestników zostają w Twojej organizacji</h2>
                <p class="section-lead">Cały program działa na Twojej infrastrukturze. Dostęp dla nas otwierasz dopiero wtedy, gdy zlecasz opiekę i podpisujesz umowę powierzenia.</p>
                <ul class="ticks mt-6">
                    <li>osobne konta z rolą przypisaną do badania i ośrodka oraz logowanie dwuskładnikowe</li>
                    <li>odpowiedzi z formularzy zaszyfrowane w bazie</li>
                    <li>historia zmian połączona skrótami SHA-256, więc weryfikacja wykrywa usunięty lub przestawiony wpis</li>
                    <li>zaszyfrowane kopie zapasowe i kontrola ich odtworzenia</li>
                </ul>
            </div>
            <div class="self-start rounded-xl border border-line bg-copy p-6 sm:p-8">
                <h3 class="sub-title">Zanim włączysz pierwszego uczestnika</h3>
                <p class="mt-3">Wersja {{ $version }} to kandydat techniczny. Przed badaniem z udziałem uczestników program wymaga walidacji w Twojej organizacji.</p>
                <p class="mt-3">Jeden element pozostaje na razie poza ekranami programu: wypełnianie tabel z powtarzalnymi wierszami, na przykład listy leków. Uwzględnij to w planie badania.</p>
                <p class="mt-3">Organizacja prowadząca badanie kwalifikuje środowisko, waliduje konfigurację, szkoli zespół i ocenia ryzyko dla danych osobowych. Zgodność z GCP potwierdza ten proces, a program dostarcza do niego materiał.</p>
                <p class="mt-3">W repozytorium znajdziesz plan walidacji, macierz wymagań UE i opis testów. W wersji white-label przygotujemy te dokumenty razem z Tobą.</p>
            </div>
        </div>
    </section>

    <section class="band band-ice" aria-labelledby="pytania-tytul">
        <div class="wrap grid gap-10 lg:grid-cols-[1fr_1.7fr] lg:gap-16">
            <div>
                <h2 class="section-title" id="pytania-tytul">Pytania przed startem</h2>
                <p class="mt-4">Dopiero wybierasz system? Zobacz <a class="text-link" href="{{ route('ecrf-comparison') }}">porównanie z REDCap, LibreClinica i eCRF ABM</a> albo zacznij od wyjaśnienia, <a class="text-link" href="{{ route('ecrf-guide') }}">czym jest eCRF</a>.</p>
                <h3 class="sub-title mt-10">Clinic eCRF w skrócie</h3>
                <dl class="small mt-3 border-t border-line">
                    @foreach ($facts as [$term, $fact])
                        <div class="grid grid-cols-[8.5rem_1fr] gap-4 border-b border-line py-2.5"><dt class="muted">{{ $term }}</dt><dd class="text-ink">{{ $fact }}</dd></div>
                    @endforeach
                </dl>
            </div>
            <div class="faq border-t border-line">
                <details open><summary>Czy program jest naprawdę darmowy?</summary><div><p>Tak. Licencja kosztuje 0 zł, także w badaniu komercyjnym i przy dowolnej liczbie ośrodków, uczestników i kont. Po Twojej stronie zostają serwer, administracja i walidacja. <a class="text-link" href="{{ route('ecrf-pricing') }}">Ile kosztuje system eCRF</a></p></div></details>
                <details><summary>Co oznacza licencja {{ $licenseName }}?</summary><div><p>Możesz używać programu, kopiować go i zmieniać. Jeżeli udostępniasz innym zmienioną wersję, także przez internet, udostępniasz im również jej kod źródłowy na tej samej licencji. <a class="text-link" href="{{ $licenseUrl }}" rel="noopener">Pełny tekst licencji</a></p></div></details>
                <details><summary>Czy eCRF może działać na własnym serwerze?</summary><div><p>Tak, każda instalacja Clinic działa w ten sposób. Program, baza i kopie zapasowe są na serwerze Twojej organizacji albo w chmurze, którą wybierzesz. Potrzebujesz Linuksa z Dockerem, a w badaniu także domeny z HTTPS i administratora.</p></div></details>
                <details><summary>Czy Clinic eCRF jest zwalidowany?</summary><div><p>Wersja {{ $version }} to kandydat techniczny przed walidacją. Przeprowadza ją organizacja odpowiedzialna za badanie, na swoim serwerze i ze swoją konfiguracją. W repozytorium jest plan walidacji, macierz wymagań UE i opis testów, od których możesz zacząć.</p></div></details>
                <details><summary>W jakich badaniach się sprawdzi?</summary><div><p>Najszybciej zaczniesz od rejestru albo badania obserwacyjnego, bo cały przebieg od wizyty do eksportu ma swoje ekrany. Badanie produktu leczniczego lub wyrobu medycznego wymaga wdrożenia modułów z tabeli wyżej. Profil badania określa, które z nich są włączone.</p></div></details>
                <details><summary>Od czego zależy cena wersji white-label?</summary><div><p>Od liczby badań i formularzy, miejsca instalacji, integracji, zakresu dokumentów walidacyjnych i oczekiwanej opieki po starcie. Po krótkiej rozmowie dostajesz wycenę z listą prac i terminem. <a class="text-link" href="{{ route('white-label') }}#wycena">Opisz swoje badanie</a></p></div></details>
                <details><summary>Czy mogę zacząć od wersji darmowej i później zamówić white-label?</summary><div><p>Tak. To ten sam program i ta sama baza, więc zebrane dane i konfiguracja zostają na miejscu.</p></div></details>
                <details><summary>Kto tworzy Clinic eCRF?</summary><div><p>StrefaBadań, czyli firma Łukasza Szemiako z Gdańska. Rozwija też StrefęAnkiet do badań ankietowych i Strefę Labu dla laboratoriów. <a class="text-link" href="https://strefabadan.pl">Strona firmy</a></p></div></details>
            </div>
        </div>
    </section>

    <section class="band">
        <div class="wrap flex flex-col gap-8 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <h2 class="section-title">Porozmawiajmy o Twoim badaniu</h2>
                <p class="section-lead">Opisz protokół, liczbę ośrodków i planowany termin włączenia pierwszego uczestnika. Doradzimy, czy wystarczy wersja darmowa.</p>
            </div>
            <div class="flex flex-col gap-3 sm:flex-row">
                <a class="button button-main" href="{{ route('contact') }}">Napisz do nas</a>
                <a class="button button-quiet" href="{{ route('tutorials') }}">Przejdź samouczki</a>
            </div>
        </div>
    </section>
</main>
@endsection
