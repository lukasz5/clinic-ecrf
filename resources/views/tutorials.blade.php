@extends('layouts.marketing')

@section('title', 'Samouczki Clinic eCRF | Przygotuj badanie krok po kroku')
@section('description', 'Cztery samouczki Clinic eCRF: konfiguracja badania, formularze w Studio, testy i zatwierdzanie pakietu oraz zmiana protokołu i eksport danych.')
@section('og-title', 'Samouczki Clinic eCRF')
@section('og-description', 'Poznaj kolejność pracy od pustego badania do kontrolowanej konfiguracji i eksportu.')

@section('content')
<main id="start">
    <header class="band-ice">
        <div class="wrap py-10 lg:py-16">
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / Samouczki</nav>
            <h1 class="page-title mt-5 max-w-3xl">Przygotuj badanie krok po kroku.</h1>
            <p class="lead mt-6">Zacznij od przykładowego protokołu, przygotuj formularz i sprawdź reguły. Potem przejdź przegląd konfiguracji z drugą uprawnioną osobą.</p>
            <p class="mt-4 max-w-3xl">Całą próbę przeprowadź na danych syntetycznych, na własnej instalacji testowej. Maker i Reader otworzysz od razu w przeglądarce. Zrzuty ekranu pochodzą z programu i pokazują fikcyjne badania; kliknij obraz, aby go powiększyć.</p>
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
                    <li>Otwórz <strong>Badania</strong>. W sekcji <strong>Nowe badanie</strong> wpisz własny testowy kod, numer protokołu, tytuł i sponsora, a następnie wybierz rodzaj badania. Uzupełnij planowaną liczbę uczestników i czas obserwacji.
                        <x-tutorial-screenshot name="nowe-badanie" alt="Lista syntetycznych badań i formularz Nowe badanie" caption="Wpisz kod, numer protokołu i plan badania w formularzu „Nowe badanie”." width="1265" height="1369" />
                    </li>
                    <li>Wybierz <strong>Utwórz badanie</strong>. Na stronie badania dodaj ośrodek: kod, nazwę, kraj i strefę czasową.
                        <x-tutorial-screenshot name="karta-badania" alt="Karta fikcyjnego rejestru z jednym ośrodkiem i odnośnikami do konfiguracji" caption="Po utworzeniu badania korzystaj z jego karty: tu znajdziesz konfigurację, wersje pakietów i nadzór." width="2041" height="1193" />
                    </li>
                    <li>W sekcji <strong>Użytkownicy, role i szkolenia</strong> przypisz istniejące konta zespołu do badania lub ośrodka. Zaplanuj osobne konta autora i niezależnego recenzenta.</li>
                    <li>Zarejestruj wersję dokumentu zgody z językiem, zakresem i sumą kontrolną właściwego pliku. Przekaż ją uprawnionej drugiej osobie do zatwierdzenia.</li>
                    <li>Po publikacji formularza z samouczka 2 dodaj wizytę w <strong>Harmonogramie protokołu</strong>. W przykładzie ustaw dzień 30, okno 5 dni przed i 5 dni po oraz przypisz opublikowany formularz.</li>
                    <li>Otwórz <strong>Konfiguracja funkcji regulowanych</strong> i wybierz profil oraz funkcje potrzebne protokołowi. Przekaż wersję roboczą do niezależnej aktywacji.
                        <x-tutorial-screenshot name="profil-regulowany" alt="Konfiguracja profilu i funkcji regulowanych w wersji roboczej" caption="Dobierz profil i funkcje do protokołu. Wersję roboczą przekazujesz do niezależnej aktywacji." width="2041" height="1193" />
                    </li>
                </ol>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> osobna wersja robocza badania z ośrodkiem, rolami, zgodą i harmonogramem. Uruchomienie zbierania danych pozostaje późniejszym krokiem.</p>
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
                    <li>Zapisz raport próby i wyeksportuj pakiet. W panelu badania odszukaj <strong>Import z bezpłatnego eCRF Studio</strong>, wybierz plik i użyj <strong>Importuj draft</strong>.</li>
                    <li>Przekaż definicję drugiej uprawnionej osobie do przeglądu i publikacji. Opublikowana wersja otrzyma własną sumę kontrolną.
                        <x-tutorial-screenshot name="wersje-formularzy" alt="Opublikowane wersje formularzy i podgląd zapisanej definicji" caption="Sprawdź status „Opublikowany”, numer wersji i sumę kontrolną definicji przed przypisaniem do wizyt." width="1265" height="712" />
                    </li>
                    <li>Przy formularzu wybierz <strong>Test reguł</strong>. Podaj syntetyczne wartości, uruchom symulację i porównaj obliczenia oraz ustalenia z oczekiwaniami protokołu.
                        <x-tutorial-screenshot name="test-regul" alt="Panel Test reguł z syntetycznym przypadkiem i wynikiem obliczeń" caption="W panelu „Test reguł” porównaj dane po obliczeniach i wykonane reguły z oczekiwanym wynikiem." width="2041" height="1193" />
                    </li>
                    <li>Przypisz opublikowany formularz do odpowiednich wizyt. Dla tabel powtarzalnych i zaawansowanych obliczeń przygotuj definicję v3 w Clinic eCRF i sprawdź ją w panelu testowania reguł; wizualny Maker projektuje formularze v2.</li>
                </ol>
                <div class="flex flex-wrap gap-3">
                    <a class="button button-main" href="{{ config('clinic.studio.maker_url') }}">Otwórz Maker</a>
                    <a class="button button-quiet" href="{{ config('clinic.studio.reader_url') }}">Otwórz Reader</a>
                </div>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> przetestowana, niezależnie opublikowana wersja formularza, gotowa do włączenia do konfiguracji badania.</p>
            </div>
        </article>

        <article id="zatwierdzenie" class="guide-card">
            <div class="grid gap-5">
                <p class="small muted">Samouczek 3 · autor i niezależny recenzent</p>
                <h2 class="section-title">Przejrzyj i zatwierdź pakiet konfiguracji</h2>
                <ol class="max-w-4xl list-decimal space-y-4 pl-6">
                    <li>Na stronie badania wybierz <strong>Wersje konfiguracji badania</strong>. W sekcji <strong>Co obejmie nowy pakiet</strong> sprawdź protokół, ośrodki, formularze, wizyty i zgody.
                        <x-tutorial-screenshot name="podglad-pakietu" alt="Podgląd zawartości nowego pakietu konfiguracji i brakujących zatwierdzeń" caption="Sekcja „Co obejmie nowy pakiet” wskazuje zawartość i wersje robocze wymagające zatwierdzenia." width="2056" height="1202" />
                    </li>
                    <li>Uzupełnij wskazane wymagania przygotowania. Sprawdź zatwierdzenia profilu, wymaganych mapowań i polityk retencji zgodnie z wybranym zakresem badania.</li>
                    <li>Wybierz <strong>Utwórz pakiet konfiguracji</strong>. Przekaż pakiet osobie z odpowiednimi uprawnieniami do niezależnego przeglądu.</li>
                    <li>Recenzent porównuje pełną konfigurację z protokołem, wynikami testów i oczekiwanym zakresem. Po przeglądzie potwierdza hasłem <strong>Zatwierdź niezależnie</strong> albo odrzuca pakiet z uzasadnieniem.
                        <x-tutorial-screenshot name="pakiet-zatwierdzony" alt="Historia pakietów z niezależnie zatwierdzoną konfiguracją" caption="Po decyzji recenzenta sprawdź status w historii pakietów. Uruchomienie badania pozostaje osobnym krokiem." width="2056" height="1146" />
                    </li>
                    <li>Dla docelowego środowiska przygotuj dokumenty w <strong>Kwalifikacja i raporty walidacji</strong>. Wymagane przeglądy QA i sponsora wykonują uprawnione, odrębne osoby.</li>
                    <li>Po wymaganym odbiorze konfiguracji i środowiska przejdź do kontrolowanego uruchomienia badania i aktywacji ośrodków. Weryfikuj lokalne zgody, przygotowanie personelu i właściwego głównego badacza.</li>
                </ol>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> utrwalony pakiet konfiguracji z historią decyzji. Akceptacja pakietu i uruchomienie zbierania danych są osobnymi etapami.</p>
            </div>
        </article>

        <article id="zmiana-i-eksport" class="guide-card">
            <div class="grid gap-5">
                <p class="small muted">Samouczek 4 · zespół zarządzania danymi</p>
                <h2 class="section-title">Zmień protokół i zachowaj odtwarzalność danych</h2>
                <ol class="max-w-4xl list-decimal space-y-4 pl-6">
                    <li>Wybierz <strong>Zmiany protokołu i nadzór</strong>. Przygotuj poprawkę z opisem i oceną wpływu na formularze, wizyty, zgody oraz już zebrane dane.</li>
                    <li>Przygotuj zmienioną konfigurację oraz docelowy pakiet związany z poprawką. Sprawdź <strong>Porównanie zmian</strong> i pełną zawartość pakietu.
                        <x-tutorial-screenshot name="porownanie-poprawki" alt="Poprawka protokołu z historią decyzji i tabelą Porównanie zmian" caption="W poprawce odszukaj „Porównanie zmian”. Ten przykład pokazuje już opublikowaną poprawkę i historię decyzji." width="1265" height="712" />
                    </li>
                    <li>Przeprowadź testy oraz niezależny odbiór poprawki. Uprawniona osoba zatwierdza docelowy pakiet, a kontrolowane przełączenie wprowadza nową wersję protokołu.
                        <x-tutorial-screenshot name="historia-konfiguracji" alt="Historia konfiguracji z aktywnym protokołem 2 i zastąpionym protokołem 1" caption="Po kontrolowanym przełączeniu nowy pakiet jest aktywny, a wcześniejsza konfiguracja pozostaje w historii." width="2056" height="1202" />
                    </li>
                    <li>Jeżeli poprawka wymaga ponownej zgody, zarejestruj i zatwierdź właściwą wersję dokumentu. Zespół obsługuje zadania ponownego uzyskania zgody przed dalszym wymaganym zbieraniem danych.</li>
                    <li>Po wymaganym przeglądzie danych przygotuj eksport w panelu zarządzania danymi. Zachowaj paczkę wraz z jej sumą kontrolną przekazaną zatwierdzonym kanałem.
                        <x-tutorial-screenshot name="przeglad-danych" alt="Zadania i kontrola danych: błędy, ostrzeżenia i zadania operacyjne" caption="Przed eksportem przejrzyj zadania i ustalenia kontroli danych. Zrzut pokazuje etap przeglądu poprzedzający eksport." width="1265" height="1318" />
                    </li>
                    <li>Sprawdź paczkę dostarczonym weryfikatorem poza aplikacją. W ramach odbioru porównaj dane, metadane, wcześniejsze wersje konfiguracji i historię zmian.</li>
                </ol>
                <p class="rounded-xl bg-ice p-4"><strong>Rezultat:</strong> kontrolowana zmiana z zachowaną historią oraz eksport, którego integralność odbiorca może sprawdzić niezależnie.</p>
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
