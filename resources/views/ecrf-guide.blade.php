@extends('layouts.marketing')

@php
    $neighbours = [
        ['EDC', 'Zbieranie i wyjaśnianie danych uczestników. Formularze eCRF są jego częścią.', 'Tak, to główna funkcja'],
        ['ePRO', 'Ankiety, które uczestnik wypełnia sam, na przykład w telefonie.', 'Osobna aplikacja. Clinic ma interfejs do odbioru odpowiedzi, ekran przeglądu powstaje przy wdrożeniu'],
        ['eConsent', 'Świadoma zgoda w formie elektronicznej.', 'Ośrodek zapisuje decyzję o zgodzie na karcie uczestnika. Sam podpis zbiera osobna aplikacja'],
        ['LIMS', 'Praca laboratorium: próbki, badania i wyniki.', 'Lista wyników odebranych przez HL7 v2, do sprawdzenia przed wpisaniem. Połączenie zakłada się na serwerze'],
        ['RTSM lub IWRS', 'Losowy przydział do grup i wydawanie produktu badanego.', 'Podgląd zestawów pod zaślepioną etykietą. Wydania i lista randomizacyjna wymagają wdrożenia'],
        ['CTMS', 'Zarządzanie badaniem: ośrodki, wizyty monitorujące, terminy i budżet.', 'Osobny system'],
        ['eTMF', 'Elektroniczna dokumentacja podstawowa badania.', 'Osobny system'],
    ];
    $articleGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'TechArticle',
        'headline' => 'eCRF: co to jest i jak działa w badaniu klinicznym',
        'description' => 'Czym jest eCRF, czym różni się od CRF i EDC, jak przebiega query i SDV oraz jakie wymagania stawiają GCP, Part 11 i RODO.',
        'inLanguage' => 'pl-PL',
        'datePublished' => '2026-12-24',
        'dateModified' => config('marketing.updated_at.ecrf-guide'),
        'mainEntityOfPage' => ['@id' => route('ecrf-guide').'#strona'],
        'image' => asset('images/marketing/og-clinic-ecrf.png'),
        'author' => ['@id' => config('marketing.publisher.organization_id')],
        'publisher' => ['@id' => config('marketing.publisher.organization_id')],
    ];
    $crumbGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Clinic eCRF', 'item' => url('/').'/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'eCRF: co to jest', 'item' => route('ecrf-guide')],
        ],
    ];
@endphp

@section('title', 'eCRF: co to jest i jak działa w badaniu klinicznym | Clinic')
@section('description', 'eCRF to elektroniczna karta obserwacji klinicznej. Zobacz, czym różni się od CRF i EDC, jak przebiega query i SDV oraz czego wymagają GCP i RODO.')
@section('og-title', 'eCRF: co to jest i jak działa w badaniu klinicznym')
@section('og-description', 'Proste wyjaśnienie: CRF, eCRF, EDC, query, SDV, podpisy i wymagania.')
@section('og-type', 'article')

@push('structured-data')
<script type="application/ld+json">{!! json_encode($articleGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
<script type="application/ld+json">{!! json_encode($crumbGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / eCRF: co to jest</nav>
            <h1 class="page-title mt-5 max-w-3xl">eCRF: co to jest i jak działa w badaniu klinicznym</h1>
            <p class="lead mt-6"><strong>eCRF</strong> (electronic Case Report Form) to elektroniczna karta obserwacji klinicznej: zestaw formularzy, w których ośrodek zapisuje dane uczestnika wymagane przez protokół badania.</p>
            <p class="small muted mt-5">Zespół StrefyBadań, 29 grudnia 2026</p>
        </div>
    </header>

    <div class="wrap grid gap-12 py-12 lg:grid-cols-[1fr_17rem] lg:gap-20 lg:py-20">
        <article class="prose-doc min-w-0 [&>h2:first-child]:mt-0">
            <h2 id="roznice">CRF, eCRF i EDC: czym się różnią</h2>
            <p>eCRF to formularze, a EDC to system, w którym te formularze działają. CRF jest ich papierowym poprzednikiem.</p>
            <p><strong>CRF</strong> (Case Report Form) to karta obserwacji klinicznej. Dawniej była papierowa: ośrodek wypełniał strony z kratkami na cyfry, a kopie szły do sponsora.</p>
            <p><strong>eCRF</strong> to ta sama karta w programie. Formularz sprawdza zakresy od razu przy wpisywaniu, a poprawka zostawia ślad.</p>
            <p><strong>EDC</strong> (Electronic Data Capture) to cały system: eCRF, konta i role, harmonogram wizyt, zapytania do danych, podpisy, blokada bazy i eksport. W codziennej rozmowie „system eCRF” i „system EDC” zwykle znaczą to samo.</p>

            <h2 id="inne-systemy">eCRF obok ePRO, LIMS, CTMS i eTMF</h2>
            <p>Badanie korzysta zwykle z kilku programów. Tabela pokazuje, czym zajmuje się każdy z nich i co z tego obejmuje Clinic eCRF.</p>
            <table class="grid-table stack-table mt-6">
                <caption class="sr-only">Systemy używane w badaniu klinicznym i zakres Clinic eCRF</caption>
                <thead><tr><th scope="col" class="w-1/6">System</th><th scope="col">Do czego służy</th><th scope="col" class="w-2/5">W Clinic eCRF</th></tr></thead>
                <tbody>
                    @foreach ($neighbours as [$system, $purpose, $clinic])
                        <tr><th scope="row">{{ $system }}</th><td data-col="Do czego służy">{{ $purpose }}</td><td data-col="W Clinic eCRF">{{ $clinic }}</td></tr>
                    @endforeach
                </tbody>
            </table>

            <h2 id="zawartosc">Co zawiera eCRF</h2>
            <p>Zakres wynika z protokołu. Typowe formularze to:</p>
            <ul>
                <li>kryteria włączenia i wyłączenia oraz świadoma zgoda,</li>
                <li>dane demograficzne i wywiad,</li>
                <li>parametry życiowe, badanie przedmiotowe i wyniki laboratoryjne,</li>
                <li>podanie produktu badanego i leki towarzyszące,</li>
                <li>zdarzenia niepożądane,</li>
                <li>zakończenie udziału w badaniu.</li>
            </ul>
            <p>Uczestnik występuje pod kodem, na przykład PL01-0042. Listę, która łączy kod z osobą, przechowuje ośrodek.</p>

            <h2 id="droga">Droga jednej wartości, od pomiaru do bazy</h2>
            <p>Przykład: ciśnienie skurczowe z drugiej wizyty.</p>
            <ol>
                <li><strong>Zapis.</strong> Pielęgniarka mierzy ciśnienie i zapisuje wynik w dokumentacji źródłowej. Koordynator przepisuje 190 do eCRF.</li>
                <li><strong>Kontrola automatyczna.</strong> Protokół przewiduje zakres 90–160, więc formularz oznacza wartość do sprawdzenia.</li>
                <li><strong>Query.</strong> Monitor lub zespół danych zadaje zapytanie przy tym polu. Ośrodek zagląda do dokumentacji i odpowiada albo poprawia wartość, podając powód.</li>
                <li><strong>SDV.</strong> Monitor porównuje wpis z dokumentacją źródłową (Source Data Verification).</li>
                <li><strong>Podpis.</strong> Badacz potwierdza formularz podpisem elektronicznym.</li>
                <li><strong>Blokada.</strong> Po zamknięciu zapytań baza zostaje zablokowana i trafia do analizy statystycznej.</li>
            </ol>
            <p>Każdy krok zostaje w historii zmian (audit trail): kto, kiedy, jaka była poprzednia wartość i dlaczego się zmieniła.</p>

            <h2 id="role">Kto pracuje w systemie eCRF</h2>
            <ul>
                <li><strong>Koordynator i badacz</strong> wpisują dane, odpowiadają na zapytania i podpisują formularze.</li>
                <li><strong>Monitor (CRA)</strong> sprawdza zgodność ze źródłem i zadaje zapytania.</li>
                <li><strong>Data manager</strong> buduje formularze, pilnuje kompletności i przygotowuje blokadę bazy.</li>
                <li><strong>Sponsor i CRO</strong> nadzorują ośrodki i zatwierdzają zmiany.</li>
                <li><strong>Statystyk</strong> otrzymuje zamknięty zbiór z opisem zmiennych.</li>
            </ul>

            <h2 id="wymagania">Jakie wymagania obowiązują</h2>
            <ul>
                <li><a href="https://www.ema.europa.eu/en/ich-e6-good-clinical-practice-scientific-guideline" rel="noopener">ICH E6(R3)</a>, czyli zasady dobrej praktyki klinicznej. W UE zasady ogólne i Aneks 1 stosuje się od 23 lipca 2025 r., a Aneks 2 od 15 stycznia 2027 r.</li>
                <li><a href="https://www.ema.europa.eu/en/documents/regulatory-procedural-guideline/guideline-computerised-systems-and-electronic-data-clinical-trials_en.pdf" rel="noopener">Wytyczna EMA o systemach skomputeryzowanych</a> w badaniach klinicznych: walidacja, historia zmian, kontrola dostępu i kopie.</li>
                <li><a href="https://www.ecfr.gov/current/title-21/chapter-I/subchapter-A/part-11" rel="noopener">21 CFR Part 11</a>, gdy dane trafią do amerykańskiej FDA: zapisy i podpisy elektroniczne.</li>
                <li><a href="https://eur-lex.europa.eu/eli/reg/2014/536/oj" rel="noopener">Rozporządzenie 536/2014</a> dla badań produktów leczniczych w UE oraz RODO dla danych osobowych.</li>
            </ul>
            <p>Te przepisy dotyczą całego procesu, a program jest jego częścią. Organizacja waliduje system w swoim zastosowaniu, szkoli ludzi i prowadzi procedury.</p>

            <h2 id="wybor">Jak wybrać system eCRF</h2>
            <p>Zadaj dostawcy albo swojemu działowi IT te pytania:</p>
            <ul>
                <li>Czy licencja obejmuje nasz rodzaj badania, także komercyjny?</li>
                <li>Gdzie fizycznie leżą dane i kto ma do nich dostęp?</li>
                <li>Kto zmieni formularz po poprawce protokołu i ile to potrwa?</li>
                <li>Jakie dokumenty walidacyjne dostaniemy, a jakie przygotujemy sami?</li>
                <li>W jakim formacie wyeksportujemy dane i historię zmian po zakończeniu badania?</li>
            </ul>
            <p>Cztery rozwiązania zestawiliśmy w <a href="{{ route('ecrf-comparison') }}">porównaniu systemów eCRF</a>, a ceny i koszty wdrożenia na stronie <a href="{{ route('ecrf-pricing') }}">ile kosztuje eCRF</a>. Chcesz najpierw zobaczyć formularz w działaniu? Otwórz <a href="{{ config('clinic.studio.maker_url') }}">eCRF Studio Maker</a> i ułóż własny w przeglądarce.</p>

            <h2 id="slownik">Krótki słownik</h2>
            <dl class="mt-4">
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">Query</dt><dd>zapytanie do danych, które wymaga odpowiedzi ośrodka.</dd></div>
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">SDV</dt><dd>porównanie wpisu z dokumentacją źródłową.</dd></div>
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">SDR</dt><dd>szerszy przegląd dokumentacji źródłowej pod kątem jakości i zgodności z protokołem.</dd></div>
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">Audit trail</dt><dd>historia zmian.</dd></div>
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">Database lock</dt><dd>zamknięcie bazy przed analizą.</dd></div>
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">ePRO</dt><dd>ankiety wypełniane elektronicznie przez uczestnika.</dd></div>
                <div class="grid gap-x-6 border-t border-line py-3 sm:grid-cols-[9rem_1fr]"><dt class="font-semibold text-ink">CDISC ODM</dt><dd>format wymiany danych i definicji formularzy.</dd></div>
            </dl>
        </article>

        <aside class="self-start lg:sticky lg:top-28">
            <nav class="small grid gap-2 border-l-2 border-line pl-5" aria-label="Spis treści">
                <p class="font-semibold text-ink">W tym tekście</p>
                <a class="hover:text-teal" href="#roznice">CRF, eCRF i EDC</a>
                <a class="hover:text-teal" href="#inne-systemy">ePRO, LIMS, CTMS, eTMF</a>
                <a class="hover:text-teal" href="#zawartosc">Co zawiera eCRF</a>
                <a class="hover:text-teal" href="#droga">Query, SDV i podpis</a>
                <a class="hover:text-teal" href="#role">Kto pracuje w systemie</a>
                <a class="hover:text-teal" href="#wymagania">GCP, Part 11, RODO</a>
                <a class="hover:text-teal" href="#wybor">Jak wybrać system</a>
                <a class="hover:text-teal" href="#slownik">Słownik</a>
            </nav>
            <div class="mt-8 rounded-xl border border-line bg-ice p-5">
                <p class="font-semibold text-ink">Clinic eCRF</p>
                <p class="small mt-2">Darmowy system open source na Twój serwer. Wersja pod Twoją marką na zamówienie.</p>
                <a class="button button-main mt-4 w-full" href="{{ url('/') }}/">Poznaj program</a>
            </div>
        </aside>
    </div>
</main>
@endsection
