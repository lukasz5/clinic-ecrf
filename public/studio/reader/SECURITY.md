# Polityka bezpieczeństwa

Bezpieczeństwo StrefaBadań eCRF Studio obejmuje kod Makera, Readera, pakiet
`clinic-crf-contract`, proces budowania oraz referencyjną konfigurację hostingu.

## Wspierane wersje

Poprawki bezpieczeństwa otrzymuje najnowsza opublikowana linia minor. W okresie
przed wydaniem 1.0 wspierane jest wyłącznie najnowsze wydanie. Starszy fork może
nie zawierać aktualnych zabezpieczeń nawet wtedy, gdy nadal się uruchamia.

| Wersja | Wsparcie |
| --- | --- |
| najnowsze wydanie | tak |
| wcześniejsze wydania pre-1.0 | nie |
| niewydany branch główny | tylko najlepsze starania |

## Prywatne zgłoszenie podatności

Nie publikuj exploita, danych testowych ani szczegółów umożliwiających
wykorzystanie luki w publicznym issue. Wyślij zgłoszenie na
`security@strefaankiet.pl`. Jeżeli adres jest chwilowo niedostępny, użyj danych
kontaktowych na [clinic.strefaankiet.pl](https://clinic.strefaankiet.pl) i
wyraźnie oznacz wiadomość jako prywatne zgłoszenie bezpieczeństwa.

Podaj, o ile to możliwe:

- komponent i wersję/commit;
- wpływ oraz realistyczny scenariusz ataku;
- minimalne kroki reprodukcji lub bezpieczny proof of concept;
- przeglądarkę, system i sposób hostowania;
- proponowaną poprawkę albo ograniczenie skutków;
- sposób bezpiecznego kontaktu i zgodę lub brak zgody na publiczne podziękowanie.

Nie dołączaj rzeczywistych danych pacjentów, uczestników badania, danych o
zdrowiu, danych logowania ani tajemnic organizacji. Użyj minimalnej syntetycznej
definicji.

## Oczekiwany przebieg

- potwierdzenie odbioru: docelowo do 3 dni roboczych;
- wstępna kwalifikacja: docelowo do 7 dni roboczych;
- ustalenie planu poprawki i koordynowanej publikacji: zależnie od ryzyka;
- informacja o zamknięciu i wydaniu poprawki po zakończeniu procesu.

Terminy są celami operacyjnymi, a nie gwarancją. Krytyczna luka umożliwiająca
wykonanie kodu, trwałe zapisanie danych Readera lub nieoczekiwany transfer danych
ma pierwszeństwo przed zwykłym harmonogramem wydania.

## Szczególnie ważne klasy problemów

- XSS lub wykonanie treści z importowanej definicji;
- ominięcie limitów rozmiaru/głębokości albo denial of service przez plik;
- zapis odpowiedzi Readera w browser storage, cache, logach lub backendzie;
- nieudokumentowane połączenie sieciowe, telemetria lub wysłanie definicji;
- pominięcie walidacji kontraktu albo zaakceptowanie nieznanej wersji;
- dependency confusion, podatność procesu build/release lub ujawniony sekret;
- możliwość pomylenia testowego formularza z opublikowanym formularzem badania;
- mechanizm, który mógłby umożliwić importerowi pełnego eCRF ominięcie draftu,
  rewalidacji albo zatwierdzenia.

## Poza zakresem

- ataki wolumetryczne na hosting, którego nie obsługuje projekt;
- socjotechnika, spam i fizyczny dostęp do urządzenia użytkownika;
- luki wyłącznie w niewspieranej, zmodyfikowanej wersji forka;
- brak funkcji typowej dla regulowanego EDC — Studio nie deklaruje takiego
  przeznaczenia;
- sam fakt, że dane wpisane do zwykłej strony są widoczne osobie mającej dostęp
  do tej samej aktywnej sesji i urządzenia.

Nie wykonuj testów na cudzych systemach ani hostingu bez zgody, nie pobieraj
danych innych osób i nie powoduj niedostępności. Badania prowadzone w dobrej
wierze na własnej instancji, z minimalnym wpływem i odpowiedzialnym zgłoszeniem,
będą traktowane jako pomoc projektowi.

## Obowiązki operatora forka

Statyczny charakter aplikacji zmniejsza powierzchnię ataku, ale jej nie usuwa.
Operator odpowiada za HTTPS, CSP i pozostałe nagłówki, zależności, logi serwera,
retencję, kontrolę dostępu do hostingu, aktualizacje oraz jasną informację o
każdym dodanym backendzie lub narzędziu analitycznym.
