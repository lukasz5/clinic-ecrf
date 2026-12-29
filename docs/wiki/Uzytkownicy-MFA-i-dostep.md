# Użytkownicy, MFA i dostęp

## Zaproś użytkownika

Administrator organizacji tworzy zaproszenie w sekcji `Zaproś osobę`, podając imię i nazwisko oraz adres e-mail. Po aktywacji konto otrzymuje podstawową rolę członka organizacji; rolę organizacyjną administrator może zmienić później w `Użytkownikach`. System wysyła jednorazowy link pocztą elektroniczną i pokazuje go administratorowi jeden raz. Link jest ważny przez 72 godziny. Jeżeli wiadomość nie dotarła, przekaż link zatwierdzonym, bezpiecznym kanałem.

Po aktywacji konta dodaj członkostwo w badaniu z rolą, zakresem ośrodka i informacją o szkoleniu. Własnego szkolenia nie można potwierdzić, robi to inna uprawniona osoba.

## Zarządzaj kontem

W `Użytkownicy` administrator może zmienić rolę organizacyjną albo status aktywności. Każda zmiana wymaga powodu. Konto osoby kończącej współpracę dezaktywuj w terminie określonym w procedurze offboardingu, zachowując jej wcześniejsze wpisy audit trail.

## MFA

MFA może być wymagane przy logowaniu oraz operacjach podwyższonego ryzyka, takich jak awaryjne odślepienie. Drugim składnikiem jest sześciocyfrowy kod wysyłany na adres e-mail konta. Kod jest jednorazowy i ważny przez 10 minut. Aplikacje uwierzytelniające i klucze sprzętowe nie są obsługiwane w wersji 0.6.2. Wymóg kodu przy logowaniu włącza administrator środowiska, w ustawieniach domyślnych jest wyłączony.

Program nie ma ekranu do zmiany adresu e-mail konta. Gdy użytkownik traci dostęp do skrzynki, administrator potwierdza tożsamość zgodnie z procedurą, dezaktywuje dotychczasowe konto i zaprasza osobę na nowy adres.

## Ponowne uwierzytelnienie

Podpis, decyzja o odblokowaniu, zatwierdzenie polityki oraz inne operacje krytyczne wymagają ponownego podania hasła, a w wybranych procesach także MFA. Ponowne uwierzytelnienie wiąże decyzję z konkretną osobą i czasem.

## Zmiana roli lub ośrodka

1. Sprawdź zatwierdzoną delegację i szkolenie.
2. Zmień członkostwo w badaniu.
3. Zapisz zmianę i sprawdź jej wpis w historii działań.
4. Zweryfikuj widoczny zakres na koncie użytkownika.
5. Uwzględnij zmianę w najbliższym przeglądzie dostępu.

## Offboarding

- Dezaktywuj konto organizacji.
- Zakończ członkostwa i dodatkowe granty.
- Odbierz sekrety integracyjne i dostęp infrastrukturalny.
- Przenieś otwarte zadania.
- Zachowaj historię działań i dowód wykonania procedury.

## Zgłoszenie podejrzanego dostępu

Użytkownik niezwłocznie kontaktuje się z administratorem i kanałem bezpieczeństwa organizacji. Administrator zabezpiecza konto, analizuje logi, ocenia zakres danych i uruchamia procedurę incydentową.
