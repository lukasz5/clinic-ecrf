# Audit trail i historia zmian

Audit trail dokumentuje działania wpływające na badanie, dane, dostęp i procesy regulowane. Wpis zawiera aktora, czas, typ operacji, obiekt, źródło i dane potrzebne do odtworzenia decyzji.

## Jakie działania trafiają do historii

Historia obejmuje między innymi:

- utworzenie i zmianę konfiguracji badania,
- zapis oraz korektę danych CRF,
- powód zmiany i wcześniejszą oraz nową wartość,
- query i ich kolejne zdarzenia,
- zgody i kwalifikację,
- przeglądy, podpisy i blokady,
- zmiany dostępu,
- eksporty i archiwizację,
- działania integracyjne i regulowane.

## Otwórz historię badania

Na karcie badania przejdź do sekcji `Historia działań w badaniu` i wybierz `Pobierz dane JSON`. Program nie ma ekranu do przeglądania ani filtrowania wpisów, dlatego według czasu, użytkownika, typu działania i obiektu filtrujesz pobrany plik we własnym narzędziu. Zakres danych w pliku zależy od uprawnienia do szczegółów audytu.

## Zweryfikuj łańcuch integralności

W tej samej sekcji wybierz `Sprawdź integralność`. Weryfikacja sprawdza powiązanie kolejnych wpisów za pomocą hashy. Wynik zapisuje zakres kontroli i wskazuje ewentualną przerwę. Weryfikację wykonuj:

- przed blokadą bazy,
- przed kluczowym eksportem,
- podczas przeglądu okresowego,
- po zdarzeniu bezpieczeństwa,
- w ramach przygotowania do audytu lub inspekcji.

## Przegląd audit trail

Osoba przeglądająca powinna ocenić:

- działania o podwyższonym ryzyku,
- zmiany po podpisie albo blokadzie,
- powtarzalne korekty jednego pola,
- operacje administracyjne i nadania dostępu,
- awaryjne odślepienia,
- eksporty oraz zmiany polityk retencji.

Wynik przeglądu udokumentuj w zatwierdzonym formularzu organizacji.

## Ochrona danych w historii

Payload audit trail może zawierać dane kliniczne. Dostęp przyznawaj rolom, które potrzebują szczegółów do monitoringu, Data Management, Safety, audytu lub inspekcji. Eksport historii przechowuj zgodnie z klasą `audit evidence` i aktywnym legal hold.
