# Retencja, legal hold i archiwizacja

## Ustal politykę retencji

W karcie badania otwórz `Przechowywanie i archiwizacja`. Dla każdej klasy rekordów przygotuj osobną politykę, na przykład:

- dane kliniczne i archiwum,
- historia zmian i operacji,
- dokumenty istotne,
- dowody działania integracji,
- dane dotyczące bezpieczeństwa.

Wersja polityki określa okres w latach i wymóg WORM. Osoba przygotowująca zapisuje wersję roboczą, a niezależna osoba zatwierdza ją po ponownym uwierzytelnieniu.

Okres retencji powinien wynikać z protokołu, umowy, obowiązujących regulacji, lokalizacji badania i decyzji sponsora.

## Włącz legal hold

Legal hold zabezpiecza dane objęte postępowaniem, kontrolą, incydentem lub innym obowiązkiem prawnym. Wskaż zakres całego badania, uczestnika albo rekordu, w uzasadnieniu podaj podstawę i identyfikator sprawy, a potem wybierz `Włącz blokadę`.

Aktywna blokada usunięcia ma pierwszeństwo przed planowym usuwaniem. Zwolnienie wykonuje uprawniona osoba po ponownym uwierzytelnieniu i podaniu uzasadnienia.

## Utwórz kopię archiwalną

1. Przygotuj kontrolowany eksport badania.
2. Wybierz eksport w sekcji `Nowa kopia archiwalna`.
3. Wybierz `Skopiuj i zweryfikuj`, aby zapisać pakiet w zatwierdzonym repozytorium.
4. Zachowaj manifest, SHA-256 i cutoff audit trail.
5. Pobierz dowód blokady zmian od dostawcy repozytorium.

Repozytorium archiwalne powinno być niezależne od bieżącego storage aplikacji.

## Potwierdź WORM

Niezależny weryfikator podaje dostawcę, identyfikator wersji obiektu, identyfikator receipt, podpis receipt, tryb `COMPLIANCE`, termin retencji i własne hasło. System weryfikuje dowód i zapisuje go przy checkpointcie.

Suma kontrolna potwierdza spójność pliku. WORM zapewnia mechanizm blokady zmian po stronie zatwierdzonego repozytorium.

## Zmień zamknięte badanie na Archived

> Archiwizacja wymaga zamkniętego badania, a zamknięcie wymaga blokady bazy z zatwierdzonym podsumowaniem zamknięcia. Wszystkie trzy operacje wykonasz na ekranie `Zamknięcie badania`, który opisuje strona [Badania i protokół](Badania-i-protokol). Kopię archiwalną eksportu możesz utworzyć wcześniej.

1. Formalnie zamknij badanie po bieżącym database lock i zatwierdzonym closeout snapshot.
2. Dopiero po zamknięciu utwórz nowy eksport całego badania. Jego manifest wiąże eksport z bieżącym closeout i `lock_generation`.
3. Skopiuj ten eksport do archiwum i zapisz zweryfikowany receipt WORM.
4. Uprawniony maker przygotowuje immutable archive request, podaje uzasadnienie i ponownie wpisuje hasło.
5. Inna uprawniona osoba sprawdza closeout, eksport, checkpoint oraz podpis receipt, składa oświadczenie i ponownie się uwierzytelnia.
6. Dopiero ta transakcja zmienia status `Closed` na `Archived` i zapisuje powiązane zdarzenia audit trail.

System odrzuca eksport sprzed formalnego closeout, eksport uczestnika, nieaktualną generację lock, niezatwierdzoną politykę `clinical_data_archive`, niekompletny checkpoint oraz self-approval. Lokalna weryfikacja podpisu skonfigurowanego adaptera jest kontrolą techniczną; nie zastępuje kwalifikacji dostawcy, umowy, SOP chain of custody ani testu odtworzenia.

## Przeglądy okresowe

- Sprawdzaj terminy retencji i aktywne legal hold.
- Weryfikuj dostępność archiwum oraz czytelność manifestu.
- Wykonuj próbne odtworzenie według planu walidacji.
- Potwierdzaj ważność receipt i podpisów dostawcy.
- Dokumentuj migrację archiwum do nowej technologii.

## Zakończenie umowy

Plan wyjścia powinien określać format eksportu, odbiorcę, termin przekazania, okres przejściowy, potwierdzenie kompletności, usunięcie kopii roboczych oraz zakres danych zachowanych na podstawie prawa lub legal hold. Powiązane postanowienia zawiera [DPA](DPA-umowa-powierzenia).
