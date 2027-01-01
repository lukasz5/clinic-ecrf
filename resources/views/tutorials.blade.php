@extends('layouts.marketing')

@section('title', 'Samouczki Clinic eCRF | Przygotuj badanie krok po kroku')
@section('description', 'Cztery samouczki Clinic eCRF: konfiguracja badania, formularze w Studio, zatwierdzanie pakietu oraz zmiana protokołu i eksport danych.')
@section('og-title', 'Samouczki Clinic eCRF')
@section('og-description', 'Poznaj kolejność pracy od pustego badania do kontrolowanej konfiguracji i eksportu.')

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / Samouczki</nav>
            <h1 class="page-title mt-5 max-w-3xl">Przygotuj badanie krok po kroku.</h1>
            <p class="lead mt-6">Zacznij od przykładowego protokołu, przygotuj formularz i sprawdź reguły. Potem przejdź przegląd konfiguracji z drugą uprawnioną osobą.</p>
            <p class="mt-4 max-w-3xl">Całą próbę przeprowadź na danych syntetycznych, na własnej instalacji testowej. Maker i Reader otworzysz od razu w przeglądarce. Zrzuty ekranu pochodzą z wersji 0.5.1 i pokazują fikcyjne badania; kliknij obraz, aby go powiększyć.</p>
            <nav class="mt-8 flex flex-wrap gap-3" aria-label="Wybierz samouczek">
                <a class="button button-quiet" href="#pierwsze-badanie">1. Konfiguracja badania</a>
                <a class="button button-quiet" href="#formularz">2. Formularz i reguły</a>
                <a class="button button-quiet" href="#zatwierdzenie">3. Przegląd pakietu</a>
                <a class="button button-quiet" href="#zmiana-i-eksport">4. Zmiana i eksport</a>
            </nav>
        </div>
    </header>

    <div class="wrap grid gap-8 py-12 lg:py-16">
        <article id="pierwsze-badanie" class="guide-card">
            <div class="grid gap-5">
                <p class="small muted">Samouczek 1 · administrator badania</p>
                <h2 class="section-title">Od pustego rekordu do planu badania</h2>
                <p class="max-w-3xl">Przykład: fikcyjny rejestr obserwacyjny z jednym ośrodkiem i wizytą po 30 dniach. Dla kolejnego protokołu przygotujesz odrębny harmonogram, formularze i zespół.</p>
                <ol class="max-w-4xl list-decimal space-y-4 pl-6">
                    <li>Otwórz <strong>Badania</strong>. W sekcji <strong>Nowe badanie</strong> wpisz testowy kod, numer protokołu, pełny tytuł i sponsora. Nazwa skrócona, faza, obszar terapeutyczny, numer CTIS i planowane daty są opcjonalne.
                        <x-tutorial-screenshot name="nowe-badanie" alt="Lista fikcyjnych badań i wypełniony formularz Nowe badanie" caption="Formularz „Nowe badanie” znajdziesz obok listy badań." width="1920" height="1633" />
                    </li>
                    <li>Wybierz <strong>Utwórz badanie</strong>. Na karcie badania dodaj ośrodek: kod, nazwę, kraj i strefę czasową. Sekcja <strong>Przygotowanie badania</strong> wskazuje kolejny krok.
                        <x-tutorial-screenshot name="karta-badania" alt="Karta fikcyjnego rejestru z ośmioma krokami przygotowania i przejściami do konfiguracji" caption="Karta badania prowadzi przez osiem kroków, od dodania ośrodka do jego aktywacji." width="1920" height="1515" />
                    </li>
                    <li>W sekcji <strong>Użytkownicy, role i szkolenia</strong> przypisz konta zespołu do badania lub ośrodka i potwierdź szkolenia. Potrzebujesz co najmniej dwóch przeszkolonych osób w roli administratora sponsora lub menedżera danych oraz badacza. Twoje szkolenie potwierdza druga osoba.</li>
                    <li>Zarejestruj wersję dokumentu zgody z językiem, zakresem i sumą kontrolną SHA-256 właściwego pliku. Druga uprawniona osoba wybiera <strong>Zatwierdź niezależnie</strong>.</li>
                    <li>Po publikacji formularza z samouczka 2 dodaj wizytę w sekcji <strong>Harmonogram protokołu</strong>. W przykładzie ustaw dzień 30, okno 5 dni przed i 5 dni po oraz przypisz opublikowany formularz.</li>
                    <li>Otwórz <strong>Konfiguracja funkcji regulowanych</strong> i wybierz profil. Dla rejestru wystarczy sam profil A. Zapisz wersję roboczą, a druga osoba wybiera <strong>Aktywuj niezależnie</strong>.
                        <x-tutorial-screenshot name="profil-regulowany" alt="Konfiguracja profilu i funkcji regulowanych w wersji roboczej" caption="Dobierz profil do protokołu. Wersję roboczą aktywuje inna osoba niż jej autor." width="1920" height="1918" />
                    </li>
                </ol>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> wersja robocza badania z ośrodkiem, rolami, zgodą i harmonogramem. Zbieranie danych uruchomisz po zatwierdzeniu pakietu z samouczka 3.</p>
            </div>
        </article>

        <article id="formularz" class="guide-card">
            <div class="grid gap-5">
                <p class="small muted">Samouczek 2 · projektant formularza</p>
                <h2 class="section-title">Zaprojektuj formularz i sprawdź reguły</h2>
                <p class="max-w-3xl">Przygotuj prosty formularz wizyty z polem liczbowym, listą odpowiedzi i warunkiem wyświetlania dodatkowego pytania.</p>
                <ol class="max-w-4xl list-decimal space-y-4 pl-6">
                    <li>Otwórz <strong>eCRF Studio Maker</strong>. Nadaj formularzowi kod i nazwę, dodaj sekcje oraz pola. Ustal pola wymagane, dopuszczalne zakresy i jednostki.
                        <x-tutorial-screenshot name="maker-pole" alt="Maker: struktura formularza, ustawienia pola i podgląd wizyty" caption="W Makerze wybierz pole w strukturze. Ustaw typ, wymaganie, zakres i jednostkę; podgląd jest po prawej." width="2041" height="1138" />
                    </li>
                    <li>Ustaw warunek dodatkowego pytania. Przejdź formularz w <strong>Readerze</strong> na danych syntetycznych: poprawna odpowiedź, wartość poza zakresem, puste wymagane pole i obie ścieżki warunku.
                        <x-tutorial-screenshot name="reader-qa" alt="Reader: panel QA syntetycznego formularza z wynikiem reguły cross-field" caption="Panel QA pokazuje odwiedzone pola, błędy walidacji i wyniki reguł dla syntetycznego scenariusza." width="1265" height="712" />
                    </li>
                    <li>Zapisz raport próby i wyeksportuj pakiet. Na karcie badania odszukaj <strong>Import z bezpłatnego eCRF Studio</strong>, wybierz plik i użyj <strong>Importuj wersję roboczą</strong>. Serwer ponownie sprawdzi definicję i wskaże błędy.</li>
                    <li>Druga uprawniona osoba otwiera <strong>Przejrzyj definicję</strong>, porównuje pola i reguły z raportem z Readera, a potem wybiera <strong>Opublikuj</strong>. Publikuje zawsze inna osoba niż autor.
                        <x-tutorial-screenshot name="wersje-formularzy" alt="Lista wersji formularzy z opublikowaną definicją i formularz nowej wersji" caption="Przed przypisaniem do wizyt sprawdź status „Opublikowany”, numer wersji i sumę kontrolną." width="1920" height="1080" />
                    </li>
                    <li>Wróć do samouczka 1 i przypisz opublikowany formularz do wizyty w harmonogramie.</li>
                </ol>
                <p class="max-w-4xl">Reguły sprawdzasz w Readerze, zanim wczytasz pakiet do badania. Wizualny Maker projektuje formularze v2. Formularz z tabelą, na przykład listą leków, wklejasz na karcie badania w sekcji <strong>Nowa wersja CRF</strong> jako definicję v3 w formacie JSON. Reader otwiera definicje v1 i v2, a formularz z tabelą sprawdź w osobnym badaniu testowym na danych syntetycznych. Wiersze tabeli ośrodek dodaje i poprawia w formularzu uczestnika.</p>
                <div class="flex flex-wrap gap-3">
                    <a class="button button-main" href="{{ config('clinic.studio.maker_url') }}">Otwórz Maker</a>
                    <a class="button button-quiet" href="{{ config('clinic.studio.reader_url') }}">Otwórz Reader</a>
                </div>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> formularz sprawdzony w Readerze i opublikowany przez drugą osobę, gotowy do włączenia do konfiguracji badania.</p>
            </div>
        </article>

        <article id="zatwierdzenie" class="guide-card">
            <div class="grid gap-5">
                <p class="small muted">Samouczek 3 · autor i niezależny recenzent</p>
                <h2 class="section-title">Przejrzyj i zatwierdź pakiet konfiguracji</h2>
                <ol class="max-w-4xl list-decimal space-y-4 pl-6">
                    <li>Na stronie badania wybierz <strong>Wersje konfiguracji badania</strong>. W sekcji <strong>Co obejmie nowy pakiet</strong> sprawdź liczbę opublikowanych formularzy, wizyt i zatwierdzonych zgód oraz aktywny profil.
                        <x-tutorial-screenshot name="podglad-pakietu" alt="Podgląd zawartości nowego pakietu konfiguracji i przycisk Utwórz pakiet konfiguracji" caption="„Co obejmie nowy pakiet” liczy tylko zatwierdzone elementy. Wersje robocze ekran wymienia osobno." width="1920" height="1080" />
                    </li>
                    <li>Jeżeli ekran wymienia błędy lub wersje robocze, wróć do karty badania i je uzupełnij. Mapowania i zasady retencji zatwierdź wcześniej, jeżeli Twoje badanie ich używa.</li>
                    <li>Wybierz <strong>Utwórz pakiet konfiguracji</strong>. Pakiet czeka teraz na przegląd innego administratora sponsora lub menedżera danych.</li>
                    <li>Recenzent otwiera <strong>Przejrzyj utrwaloną konfigurację</strong> i porównuje ją z protokołem. Po przeglądzie wpisuje hasło i wybiera <strong>Zatwierdź niezależnie</strong>. Ekran służy tylko do zatwierdzenia, dlatego uwagi zbierz, zanim utworzysz pakiet.
                        <x-tutorial-screenshot name="pakiet-do-zatwierdzenia" alt="Historia pakietów z konfiguracją oczekującą na przegląd, polem hasła i przyciskiem Zatwierdź niezależnie" caption="Pakiet oczekujący na przegląd na koncie recenzenta. Po decyzji status zmienia się na „Zatwierdzona”." width="1920" height="1843" />
                    </li>
                    <li>Kwalifikację środowiska i walidację udokumentuj poza programem, według planu z repozytorium i procedur Twojej organizacji.</li>
                    <li>Na karcie badania zaznacz pięć potwierdzeń w sekcji <strong>Gotowość badania</strong> i wybierz <strong>Uruchom badanie</strong>. Potem wskaż głównego badacza, potwierdź gotowość ośrodka i wybierz <strong>Aktywuj ośrodek</strong>.</li>
                </ol>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> zatwierdzony pakiet konfiguracji, uruchomione badanie i aktywny ośrodek. Możesz zarejestrować pierwszego fikcyjnego uczestnika.</p>
            </div>
        </article>

        <article id="zmiana-i-eksport" class="guide-card">
            <div class="grid gap-5">
                <p class="small muted">Samouczek 4 · zespół zarządzania danymi</p>
                <h2 class="section-title">Zmień protokół i zachowaj odtwarzalność danych</h2>
                <ol class="max-w-4xl list-decimal space-y-4 pl-6">
                    <li>Wybierz <strong>Zmiany protokołu i nadzór</strong>. W sekcji <strong>Nowa poprawka</strong> podaj tytuł, numer wersji, podsumowanie i nowy zapis protokołu. Opisz wpływ na zgodę, zbieranie danych, bezpieczeństwo, działania operacyjne i integracje.</li>
                    <li>Wybierz <strong>Utwórz poprawkę i porównanie zmian</strong>, a na stronie poprawki sprawdź tabelę <strong>Porównanie zmian</strong>.
                        <x-tutorial-screenshot name="porownanie-poprawki" alt="Poprawka protokołu z historią decyzji i tabelą Porównanie zmian" caption="Tabela „Porównanie zmian” powstaje automatycznie. Ten przykład pokazuje już opublikowaną poprawkę." width="1920" height="1785" />
                    </li>
                    <li>W <strong>Wersjach konfiguracji badania</strong> utwórz pakiet dla tej poprawki i przekaż go drugiej osobie do zatwierdzenia. Następnie przeprowadź poprawkę przez testy, testy akceptacyjne i publikację. Testy akceptacyjne i publikację potwierdza inna osoba niż autor.
                        <x-tutorial-screenshot name="historia-konfiguracji" alt="Historia konfiguracji z aktywnym protokołem 2 i zastąpionym protokołem 1" caption="Po publikacji poprawki nowy pakiet jest aktywny, a wcześniejsza konfiguracja zostaje w historii." width="1920" height="2161" />
                    </li>
                    <li>Jeżeli poprawka wymaga ponownej zgody, wcześniej zarejestruj i zatwierdź nową wersję dokumentu. Po publikacji zadania pojawią się na liście <strong>Ponowne zgody uczestników</strong>, a decyzję zapisujesz na karcie uczestnika.</li>
                    <li>Otwórz <strong>Kontrola i eksport danych</strong>. Rozstrzygnij zadania z listy, wybierz <strong>Utwórz eksport badania</strong>, a po zakończeniu pobierz paczkę i zapisz jej sumę SHA-256.
                        <x-tutorial-screenshot name="przeglad-danych" alt="Zadania i kontrola danych: wskaźniki, lista zadań i sekcja kontrolowanych eksportów" caption="Lista zadań pokazuje, że formularz czeka jeszcze na zatwierdzenie danych. Eksport utworzysz przyciskiem u góry." width="1920" height="1414" />
                    </li>
                    <li>Oblicz sumę SHA-256 pobranego pliku ZIP i porównaj ją z wartością na ekranie. Po rozpakowaniu porównaj sumy plików z listą w <code>manifest.json</code>. W paczce są dane w CSV, JSON i CDISC ODM-XML, zapytania, podpisy i historia zmian.</li>
                </ol>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> nowa wersja protokołu z zachowaną historią oraz eksport, którego sumy kontrolne odbiorca może sprawdzić samodzielnie.</p>
            </div>
        </article>

        <aside class="guide-card" aria-labelledby="tutorials-next">
            <div class="grid gap-4">
                <h2 id="tutorials-next" class="sub-title">Przełóż te kroki na swój protokół</h2>
                <p class="max-w-4xl">Dobór funkcji, integracji, dokumentów i scenariuszy odbioru zależy od rodzaju badania. Przed pracą na rzeczywistych danych zespół potwierdza kwalifikację środowiska, walidację konfiguracji oraz wymagane akceptacje.</p>
                <a class="button button-main justify-self-start" href="{{ route('contact') }}">Omów konfigurację badania</a>
            </div>
        </aside>
    </div>
</main>
@endsection
