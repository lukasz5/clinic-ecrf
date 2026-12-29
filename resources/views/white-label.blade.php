@extends('layouts.marketing')

@php
    $settings = [
        ['Nazwa i logo', 'W nagłówku programu, na ekranie logowania, w tytułach kart przeglądarki i w ikonie strony.'],
        ['Kolor przewodni', 'Przyciski i zaznaczenia w kolorze Twojej marki. Dobieramy odcień tak, żeby tekst był czytelny.'],
        ['Adres', 'Własna domena, na przykład ecrf.twoja-organizacja.pl, z certyfikatem HTTPS.'],
        ['Wiadomości e-mail', 'Zaproszenia, kody logowania i zmiana hasła wychodzą z nazwą Twojej organizacji i Twoim adresem pomocy.'],
        ['Formularze i wizyty', 'Układamy je z protokołu, a Twój zespół sprawdza i zatwierdza.'],
        ['Role i ośrodki', 'Konta, zakresy dostępu i ośrodki gotowe na dzień szkolenia.'],
    ];

    $integrations = [
        ['Laboratorium (LIS)', 'Odbiór wyników HL7 v2 (ORU^R01) z potwierdzeniem przyjęcia', 'Połączenie z siecią laboratorium, mapowanie kodów badań i jednostek, test na próbnych wynikach'],
        ['System szpitala lub gabinetu (HIS, EDM)', 'Odbiór danych FHIR R4', 'Połączenie przez FHIR, HL7, API albo pliki, zależnie od tego, co udostępnia dostawca'],
        ['Program statystyczny (R, SAS, SPSS, Stata)', 'Eksport CSV i CDISC ODM-XML 1.3.2 z historią zmian', 'Zbiór w układzie z planu analizy, ze słownikiem zmiennych i etykietami, gotowy do wczytania'],
        ['Inne oprogramowanie medyczne', 'Interfejs, który przyjmuje dowody zgody (eConsent) i ankiety uczestnika (ePRO)', 'Ekran przeglądu dowodów oraz nowe połączenie z CTMS, urządzeniem, rejestrem lub aplikacją, według dokumentacji dostawcy'],
    ];

    $pricing = [
        ['Liczba badań i formularzy', 'Rejestr z trzema formularzami wymaga mniej pracy niż badanie interwencyjne z trzydziestoma.'],
        ['Miejsce instalacji', 'Twój serwer, Twoja chmura albo środowisko utrzymywane przez nas.'],
        ['Integracje', 'Liczba systemów do podłączenia i sposób, w jaki ich dostawcy udostępniają dane.'],
        ['Dokumenty walidacyjne', 'Zakres testów i raportów ustalamy z Twoim działem jakości.'],
        ['Opieka po starcie', 'Aktualizacje, kopie, czasy reakcji i zmiany w formularzach w trakcie badania.'],
    ];

    $serviceGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'Service',
        'name' => 'Clinic eCRF white-label',
        'serviceType' => 'Wdrożenie systemu eCRF pod marką klienta',
        'description' => 'Instalacja, oznaczenie marką klienta, przygotowanie formularzy, integracje z laboratorium, systemem szpitalnym i programem statystycznym oraz utrzymanie systemu eCRF Clinic. Cena po indywidualnej wycenie.',
        'url' => route('white-label'),
        'areaServed' => 'PL',
        'provider' => ['@id' => config('marketing.publisher.organization_id')],
    ];
@endphp

@section('title', 'eCRF white-label: system pod marką Twojej organizacji | Clinic')
@section('description', 'System eCRF z Twoją nazwą, logo i domeną. Przygotowujemy formularze i integracje: laboratoria HL7, FHIR, programy statystyczne. Poproś o wycenę.')
@section('og-title', 'System eCRF pod marką Twojej organizacji')
@section('og-description', 'Wpisz nazwę, wybierz kolor i zobacz program jako swój. Potem poproś o wycenę.')

@push('structured-data')
<script type="application/ld+json">{!! json_encode($serviceGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start">
    <section class="band-ice brandbox" data-brand-preview>
        <div class="wrap grid items-center gap-12 py-12 lg:grid-cols-[1fr_1.1fr] lg:gap-16 lg:py-20">
            <div>
                <h1 class="page-title">System eCRF pod marką Twojej organizacji</h1>
                <p class="lead mt-6">Ośrodki i sponsor logują się do systemu z Twoją nazwą i logo. Instalujemy program, konfigurujemy go zgodnie z protokołem i utrzymujemy. Cenę ustalamy po określeniu zakresu prac.</p>
                <div class="mt-8 grid gap-5 rounded-xl border border-line bg-white p-5 sm:p-6">
                    <div>
                        <label for="brand-name">Nazwa organizacji</label>
                        <input id="brand-name" type="text" maxlength="36" placeholder="np. Instytut Badań Serca" autocomplete="off" data-brand-name>
                    </div>
                    <fieldset>
                        <legend class="mb-1.5 text-[0.9375rem] font-semibold text-ink">Kolor</legend>
                        <div class="brand-swatches">
                            @foreach ([['#0f766e', 'Morski'], ['#1f4e8c', 'Granat'], ['#7a2e5d', 'Śliwka'], ['#b3401a', 'Cegła']] as [$hex, $label])
                                <label><input type="radio" name="brand-preview-color" value="{{ $hex }}" data-brand-color @checked($loop->first)><span style="--swatch: {{ $hex }}">{{ $label }}</span></label>
                            @endforeach
                            <input type="color" value="#0f766e" aria-label="Własny kolor" data-brand-custom>
                        </div>
                    </fieldset>
                    <p class="small muted">Podgląd działa w Twojej przeglądarce. Nazwę i kolor dołączymy do formularza wyceny niżej na tej stronie.</p>
                </div>
            </div>

            <div class="sheet" aria-label="Podgląd programu z Twoją marką">
                <div class="app-bar">
                    <span class="flex min-w-0 items-center gap-3"><span class="app-mark" data-brand-initial>T</span><span class="min-w-0"><strong class="block truncate leading-tight text-ink" data-brand-text>Twoja organizacja</strong><span class="small muted">System eCRF</span></span></span>
                    <span class="small muted hidden sm:block">Anna Kowalska, monitor</span>
                </div>
                <div class="grid gap-6 p-5 sm:grid-cols-[1.15fr_1fr] sm:p-7">
                    <div>
                        <p class="sub-title font-semibold text-ink">Zaloguj się</p>
                        <p class="small muted mt-1">Konto w systemie <span data-brand-text>Twoja organizacja</span></p>
                        <div class="mt-4 grid gap-3" aria-hidden="true">
                            <div class="rounded-lg border border-line px-3 py-2.5 text-[0.9375rem] text-muted">Adres e-mail</div>
                            <div class="rounded-lg border border-line px-3 py-2.5 text-[0.9375rem] text-muted">Hasło</div>
                            <span class="app-button">Zaloguj się</span>
                        </div>
                    </div>
                    <div class="self-start rounded-lg border border-line bg-white p-4">
                        <p class="small muted">Wiadomość e-mail</p>
                        <p class="mt-1 text-[0.9375rem] font-semibold leading-snug text-ink">Zaproszenie do systemu <span data-brand-text>Twoja organizacja</span></p>
                        <div class="mt-3 grid gap-2" aria-hidden="true"><span class="app-line w-full"></span><span class="app-line w-5/6"></span><span class="app-line w-2/3"></span></div>
                        <span class="app-button mt-4 w-full text-[0.9375rem]" aria-hidden="true">Aktywuj konto</span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="band" aria-labelledby="ustawienia-tytul">
        <div class="wrap">
            <h2 class="section-title" id="ustawienia-tytul">Co ustawiamy dla Twojej organizacji</h2>
            <dl class="mt-10 grid gap-x-12 gap-y-8 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($settings as [$term, $text])
                    <div class="border-t-2 border-teal pt-4"><dt class="sub-title font-semibold text-ink">{{ $term }}</dt><dd class="mt-2">{{ $text }}</dd></div>
                @endforeach
            </dl>
        </div>
    </section>

    <section class="band band-ice" id="integracje" aria-labelledby="integracje-tytul">
        <div class="wrap">
            <h2 class="section-title" id="integracje-tytul">Połączymy eCRF z&nbsp;oprogramowaniem, którego używasz</h2>
            <p class="section-lead">Podłączamy dowolny system medyczny, który wymienia dane przez API, HL7, FHIR lub pliki. Zakres i testy z dostawcą opisujemy w wycenie.</p>
            <table class="grid-table stack-table mt-10">
                <caption class="sr-only">Integracje Clinic eCRF: zakres programu i prace na zamówienie</caption>
                <thead><tr><th scope="col" class="w-1/4">Z czym łączymy</th><th scope="col" class="w-[32%]">Program ma już dziś</th><th scope="col">Przygotujemy na zamówienie</th></tr></thead>
                <tbody>
                    @foreach ($integrations as [$system, $today, $custom])
                        <tr><th scope="row">{{ $system }}</th><td data-col="Program ma już dziś">{{ $today }}</td><td data-col="Przygotujemy na zamówienie">{{ $custom }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="mt-6 max-w-2xl">Dane z zewnątrz czekają na sprawdzenie. Uprawniona osoba porównuje je z formularzem i decyduje o wpisaniu, a historia zmian zapisuje źródło.</p>
        </div>
    </section>

    <section class="band" aria-labelledby="cena-tytul">
        <div class="wrap grid gap-10 lg:grid-cols-[1fr_1.5fr] lg:gap-16">
            <div>
                <h2 class="section-title" id="cena-tytul">Od czego zależy cena</h2>
                <p class="mt-4">Za sam program płacisz 0 zł w obu wersjach. Wycena obejmuje naszą pracę: przygotowanie, instalację i opiekę. Ceny innych systemów zebraliśmy na stronie <a class="text-link" href="{{ route('ecrf-pricing') }}">ile kosztuje eCRF</a>.</p>
                <p class="mt-4">Masz własny zespół IT? <a class="text-link" href="{{ url('/') }}/#instalacja">Zainstaluj wersję open source</a> i ustaw nazwę oraz kolor samodzielnie.</p>
            </div>
            <dl class="border-t border-line">
                @foreach ($pricing as [$term, $text])
                    <div class="grid gap-1 border-b border-line py-4 sm:grid-cols-[14rem_1fr] sm:gap-6"><dt class="font-semibold text-ink">{{ $term }}</dt><dd>{{ $text }}</dd></div>
                @endforeach
            </dl>
        </div>
    </section>

    <section class="band band-ice" aria-labelledby="przebieg-tytul">
        <div class="wrap">
            <h2 class="section-title" id="przebieg-tytul">Od rozmowy do pierwszego uczestnika</h2>
            <ol class="mt-10 grid gap-x-10 gap-y-8 md:grid-cols-2 lg:grid-cols-4">
                @foreach ([
                    ['Rozmowa i pokaz', 'Pokazujemy program na przykładowym badaniu i omawiamy Twój protokół.'],
                    ['Wycena', 'Otrzymujesz listę prac, cenę i termin. Wspólnie ustalamy podział zadań.'],
                    ['Przygotowanie', 'Instalujemy system z Twoją marką, układamy formularze i wizyty, testujemy je razem na danych syntetycznych.'],
                    ['Odbiór i start', 'Twoja organizacja zatwierdza walidację, szkolimy ośrodki i otwieramy zbieranie danych.'],
                ] as [$step, $text])
                    <li class="border-l-2 border-line pl-5"><span class="comb" aria-hidden="true"><span>{{ $loop->iteration }}</span></span><h3 class="sub-title mt-3">{{ $step }}</h3><p class="mt-2">{{ $text }}</p></li>
                @endforeach
            </ol>
        </div>
    </section>

    <section class="band" id="wycena" aria-labelledby="wycena-tytul">
        <div class="wrap grid gap-10 lg:grid-cols-[1fr_1.6fr] lg:gap-16">
            <div>
                <h2 class="section-title" id="wycena-tytul">Poproś o wycenę</h2>
                <p class="mt-4">Podaj informacje, które już masz. Formularz ułoży wiadomość, którą sprawdzisz i wyślesz z własnej poczty albo z WhatsAppa.</p>
                <p class="mt-4">Wystarczą informacje o projekcie. Dane uczestników zostaw w swojej organizacji.</p>
                <p class="mt-6"><a class="text-link" href="mailto:info@strefabadan.pl">info@strefabadan.pl</a><br><a class="text-link" href="https://wa.me/48512303100" rel="noopener">+48 512 303 100</a></p>
            </div>
            <form class="grid gap-5 rounded-xl border border-line bg-white p-5 sm:grid-cols-2 sm:p-8" data-contact-form data-contact-email="info@strefabadan.pl" data-contact-whatsapp="48512303100">
                <input type="hidden" name="subject" value="Wycena wersji white-label">
                <input type="hidden" name="brand_name" value="" data-line="Nazwa w systemie">
                <input type="hidden" name="brand_color" value="#0f766e" data-line="Kolor">
                <div><label for="quote-name">Imię i nazwisko</label><input id="quote-name" name="name" autocomplete="name" required data-line="Imię i nazwisko"></div>
                <div><label for="quote-organization">Organizacja</label><input id="quote-organization" name="organization" autocomplete="organization" required data-line="Organizacja"></div>
                <div><label for="quote-email">E-mail</label><input id="quote-email" type="email" name="email" autocomplete="email" required data-line="E-mail"></div>
                <div><label for="quote-phone">Telefon (opcjonalnie)</label><input id="quote-phone" type="tel" name="phone" autocomplete="tel" data-line="Telefon"></div>
                <div>
                    <label for="quote-type">Rodzaj badania</label>
                    <select id="quote-type" name="study_type" data-line="Rodzaj badania">
                        <option>Rejestr lub badanie obserwacyjne</option>
                        <option>Badanie produktu leczniczego</option>
                        <option>Badanie wyrobu medycznego lub IVD</option>
                        <option>Kilka badań, system dla całej organizacji</option>
                    </select>
                </div>
                <div>
                    <label for="quote-hosting">Miejsce instalacji</label>
                    <select id="quote-hosting" name="hosting" data-line="Miejsce instalacji">
                        <option>Do ustalenia</option>
                        <option>Nasz serwer</option>
                        <option>Nasza chmura</option>
                        <option>Utrzymanie po stronie StrefyBadań</option>
                    </select>
                </div>
                <div><label for="quote-sites">Liczba ośrodków</label><input id="quote-sites" type="number" min="1" inputmode="numeric" name="sites" data-line="Liczba ośrodków"></div>
                <div><label for="quote-start">Planowany start</label><input id="quote-start" name="start" placeholder="np. marzec 2027" data-line="Planowany start"></div>
                <div class="sm:col-span-2"><label for="quote-integrations">Integracje (opcjonalnie)</label><input id="quote-integrations" name="integrations" placeholder="np. laboratorium przez HL7, system szpitalny, SAS" data-line="Integracje"></div>
                <div class="sm:col-span-2"><label for="quote-message">Co jeszcze powinniśmy wiedzieć</label><textarea id="quote-message" name="message" rows="5" placeholder="Liczba formularzy, wymagania działu jakości" required></textarea></div>
                <div class="flex flex-col gap-3 sm:col-span-2 sm:flex-row">
                    <button class="button button-main" type="submit" name="channel" value="email">Przygotuj e-mail</button>
                    <button class="button button-quiet" type="submit" name="channel" value="whatsapp">Przygotuj wiadomość WhatsApp</button>
                </div>
                <p class="small sm:col-span-2" data-contact-status role="status" hidden>Wiadomość jest gotowa. Sprawdź ją i wyślij w otwartym oknie.</p>
            </form>
        </div>
    </section>
</main>
@endsection
