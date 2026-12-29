# Procesy regulowane

Panel procesów regulowanych obsługuje profile A, B, C, D i MIXED. Zakres funkcji jest aktywowany dla konkretnego badania i łączony z rolą, szkoleniem oraz dodatkowym uprawnieniem. Otworzysz go z karty badania odnośnikiem `Konfiguracja funkcji regulowanych`.

> W wersji 0.6.0 panel ma formularze do wyboru profilu i do dodatkowych uprawnień. Sprawy PV, komunikaty E2B(R3), zestawy produktu badanego, wyroby i próbki pokazuje na listach tylko do odczytu. Procesy opisane niżej działają po stronie serwera i do codziennej pracy wymagają wdrożenia.

## Skonfiguruj profil

Administrator wybiera profil i funkcje, na przykład:

- CTR i nadzór nad bezpieczeństwem,
- lokalny draft oraz ledger E2B(R3),
- RTSM i rozliczanie produktu leczniczego,
- procesy wyrobów medycznych MDR,
- badania działania według IVDR.

`Zapisz wersję roboczą` tworzy nową wersję. Inna osoba sprawdza konfigurację i wybiera `Aktywuj niezależnie`.

## Nadaj dodatkowy dostęp

Wniosek zawiera użytkownika, zakres, ośrodek, referencję szkolenia i termin ważności. Druga osoba sprawdza zgodność z rolą i delegacją. Dodatkowy grant rozszerza dostęp wyłącznie w zatwierdzonym zakresie.

## CTR i PV

Moduł prowadzi sprawy Safety, terminy, uzupełnienia, uzgodnienia PV oraz dowody działań. Politykę terminów sponsor waliduje względem protokołu i właściwych wymagań. Pakiety CTIS są przygotowywane, zatwierdzane i wiązane z ręcznie zarejestrowanym receipt.

## E2B(R3)

Proces obejmuje draft, niezależne zatwierdzenie, kolejkę, wynik transportu i ACK albo NACK. Zewnętrzny adapter odpowiada za właściwy kanał transmisji. Dowody transportu są rejestrowane jako niezmienne receipts.

## RTSM i IMP

Moduł przydziela wcześniej przygotowane zestawy według FEFO i prowadzi accountability. Etykieta zaślepiona jest widoczna w zwykłym przebiegu. Odślepienie planowe wymaga niezależnej decyzji, a awaryjne odślepienie korzysta z ponownego uwierzytelnienia, MFA i późniejszego przeglądu.

## MDR

Proces obejmuje rejestr wyrobów, UDI-DI, klasę ryzyka, accountability, problemy oraz incydenty. Osobny evidence spine prowadzi plany, punkty końcowe, jurysdykcje, artefakty, zatwierdzenia, ręczne zgłoszenia i receipts.

## IVDR

Proces prowadzi analizatory, próbki, łańcuch przekazania i wyniki punktów końcowych badania działania. Każde przekazanie próbki aktualizuje dowód integralności.

## Odpowiedzialność operacyjna

Clinic eCRF porządkuje dane, decyzje i dowody. Sponsor określa właściwe procedury, kwalifikację systemu, walidację integracji, wymagane zgłoszenia oraz role odpowiedzialne za decyzje regulacyjne.
