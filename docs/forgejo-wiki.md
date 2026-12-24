# Publikacja dokumentacji Clinic eCRF w Forgejo Wiki

Źródłem całej wiki są pliki z katalogu `docs/wiki`. Obejmują podręcznik użytkownika, dokumentację techniczną i operacyjną, wymagania normatywne oraz centrum dokumentów prawnych. Forgejo przechowuje wiki w osobnym repozytorium Git o nazwie `<repozytorium>.wiki.git`. Workflow `.forgejo/workflows/sync-wiki.yml` sprawdza dokumentację i publikuje ją po zmianie na gałęzi `main` albo `master`. Można go również uruchomić ręcznie przez `workflow_dispatch`.

## Kontrola lokalna

Przed zatwierdzeniem zmian uruchom:

```bash
npm run wiki:check
```

Walidator sprawdza pełny katalog wymaganych stron, pojedynczy nagłówek H1, minimalną zawartość, odnośniki lokalne, osiągalność każdej strony z menu bocznego oraz zasadę redakcyjną wykluczającą em dash. Ten sam test jest częścią głównego CI aplikacji.

## Warstwy publikowanej wiki

- dokumentacja użytkowa opisuje procesy widoczne dla ról badania,
- dokumentacja techniczna opisuje architekturę, konfigurację, wdrożenie, bezpieczeństwo i runbook,
- dokumentacja normatywna mapuje źródła na kontrolki i wymagane dowody,
- dokumenty prawne zachowują jawny status wersji i zatwierdzenia.

Plik `Home.md` jest punktem wejścia, `Mapa-dokumentacji.md` prowadzi odbiorcę do właściwej warstwy, a `Zarzadzanie-dokumentacja-i-wersjami.md` określa właścicieli i cykl przeglądu.

## Konfiguracja jednorazowa

1. Włącz Wiki w ustawieniach repozytorium eCRF w Forgejo.
2. Utwórz pierwszą stronę w interfejsie, aby powstało repozytorium wiki.
3. Utwórz token albo klucz wdrożeniowy z prawem zapisu do repozytorium wiki.
4. Dodaj sekret repozytorium `WIKI_REMOTE_URL`.
5. Dla SSH dodaj `WIKI_SSH_PRIVATE_KEY` i `WIKI_SSH_KNOWN_HOSTS`.

Przykład HTTPS:

```text
https://<uzytkownik>:<token>@<forgejo-host>/<owner>/<repo>.wiki.git
```

Przykład SSH:

```text
ssh://git@<forgejo-host>:<port>/<owner>/<repo>.wiki.git
```

`WIKI_SSH_KNOWN_HOSTS` zawiera zweryfikowany klucz hosta pozyskany z zaufanego kanału. Tokeny, klucze prywatne i adresy z danymi logowania pozostają w sekretach Forgejo.

## Zasady stron

- `Home.md` jest stroną startową.
- `_Sidebar.md` zawiera wspólną nawigację.
- `_Footer.md` zawiera kontakt i informację o źródle.
- Nazwa pliku jest trwałym identyfikatorem strony.
- Odnośniki między stronami są względne i używają sluga bez rozszerzenia.
- Instrukcje użytkowe opisują aktualny interfejs i procesy aplikacji.
- Dokumenty prawne mają status projektu do czasu zatwierdzenia i podpisania właściwej wersji.
- Wrażliwe dane, sekrety, konfiguracja infrastruktury i prywatne dowody walidacyjne pozostają poza publiczną wiki.

## Przegląd publikacyjny dokumentów prawnych

Przed pierwszą publikacją właściciel dokumentu:

1. zatwierdza Regulamin i warunki handlowe,
2. uzupełnia dane Administratora w podpisywanej DPA,
3. wpisuje produkcyjnych podprocesorów, regiony i transfery,
4. potwierdza okresy retencji, RTO, RPO i czasy SLA,
5. porównuje politykę cookies ze skanem produkcyjnej domeny,
6. potwierdza politykę prywatności z rejestrem czynności,
7. zapisuje wersję, datę obowiązywania i akceptację prawną.

## Weryfikacja po publikacji

Po pierwszej synchronizacji właściciel dokumentacji:

1. otwiera stronę `Home` w Forgejo Wiki,
2. sprawdza menu boczne i po jednym procesie z każdej warstwy,
3. potwierdza, że commit wiki odpowiada commitowi źródłowemu,
4. weryfikuje, że w repozytorium wiki nie pozostały strony usunięte ze źródła,
5. zapisuje wynik przeglądu publikacyjnego w zgłoszeniu wydania.

Workflow usuwa poprzednią zawartość roboczej kopii repozytorium wiki przed kopiowaniem `docs/wiki`, dlatego usunięcie strony ze źródła usuwa ją również przy następnej publikacji.

## Publikacja ręczna

Gdy Actions nie są dostępne:

```bash
git clone <WIKI_REMOTE_URL> /tmp/clinic-ecrf-wiki
rsync -av --delete docs/wiki/ /tmp/clinic-ecrf-wiki/
cd /tmp/clinic-ecrf-wiki
git add .
git commit -m "Aktualizacja podręcznika eCRF z repozytorium"
git push
```

## Najczęstsze problemy

| Objaw | Co sprawdzić |
| --- | --- |
| `repository does not exist` | Czy Wiki jest włączona, utworzono pierwszą stronę i adres kończy się na `.wiki.git` |
| `Permission denied (publickey)` | Czy klucz publiczny ma prawo zapisu i ustawiono prywatny klucz |
| `Host key verification failed` | Czy sekret known hosts zawiera zweryfikowany klucz właściwego hosta i portu |
| Walidacja zgłasza brak strony | Czy slug odnośnika odpowiada nazwie pliku |
| Workflow pomija publikację | Czy ustawiono `WIKI_REMOTE_URL` i zmiana mieści się w obserwowanych ścieżkach |
