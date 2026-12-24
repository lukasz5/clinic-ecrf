# Własna marka instalacji

Nazwę, logo i kolor aplikacji ustawia się w pliku `.env`. Nie ma do tego ekranu
administracyjnego ani tabeli w bazie. Instalacja bez tych ustawień zachowuje
markę Clinic eCRF.

## Ustawienia

| Zmienna | Wartość domyślna | Zasady |
| --- | --- | --- |
| `CLINIC_BRAND_NAME` | `Clinic eCRF` | Nazwa produktu, do 60 znaków, w jednym wierszu. |
| `CLINIC_BRAND_ORGANIZATION` | `StrefaBadań` | Wiersz pod nazwą i końcówka tytułu karty, do 120 znaków. Pusta wartość ukrywa wiersz. |
| `CLINIC_BRAND_LOGO` | `images/brand/strefabadan-mark.svg` | Plik SVG, PNG, WebP lub JPG w katalogu `public/`. Najlepiej kwadratowy. |
| `CLINIC_BRAND_FAVICON` | `favicon-512.png` | Plik PNG, SVG lub ICO w katalogu `public/`. |
| `CLINIC_BRAND_PRIMARY_COLOR` | `#087c61` | Kolor szesnastkowy, np. `"#1f4e9c"`. Zapisz go w cudzysłowie, bo `#` rozpoczyna komentarz. |
| `CLINIC_BRAND_SUPPORT_EMAIL` | brak | Adres pomocy na ekranie logowania, w stopce i w wiadomościach. |
| `CLINIC_BRAND_POWERED_BY` | brak | Dodatkowy wiersz w stopce, np. `Oparte na Clinic eCRF`. |

Nadawcę wiadomości ustawiają osobno `MAIL_FROM_NAME` i `MAIL_FROM_ADDRESS`.
Ustaw własne wartości, bo przykładowe wskazują na StrefaAnkiet.

## Przykład

```dotenv
CLINIC_BRAND_NAME="Omega eCRF"
CLINIC_BRAND_ORGANIZATION="Klinika Omega"
CLINIC_BRAND_LOGO=storage/branding/logo.svg
CLINIC_BRAND_FAVICON=storage/branding/favicon.png
CLINIC_BRAND_PRIMARY_COLOR="#1f4e9c"
CLINIC_BRAND_SUPPORT_EMAIL=pomoc@omega.example
MAIL_FROM_NAME="Omega eCRF"
MAIL_FROM_ADDRESS=ecrf@omega.example
```

Przyciski Maker i Reader na stronie badania prowadzą domyślnie do
`clinic.strefaankiet.pl`. Żeby używać kopii dołączonej do instalacji, ustaw
`CLINIC_STUDIO_MAKER_URL=/studio/maker/index.html` i
`CLINIC_STUDIO_READER_URL=/studio/reader/index.html`. Same narzędzia zachowują
znak StrefaBadań.

## Pliki logo i ikony

Pliki można trzymać w dwóch miejscach:

- w katalogu `public/`, np. `public/branding/logo.svg`; ścieżka to wtedy
  `branding/logo.svg`, a obrazy Docker trzeba zbudować ponownie;
- w katalogu `storage/app/public/`, np. `storage/app/public/branding/logo.svg`;
  ścieżka to wtedy `storage/branding/logo.svg`. Obrazy Docker nie wymagają
  przebudowy. Poza Dockerem wykonaj raz `php artisan storage:link`.

W Dockerze katalog `storage/` jest wolumenem, więc plik trzeba zapisać z wnętrza
kontenera `app`:

```bash
docker compose exec -T app sh -c \
  'mkdir -p storage/app/public/branding && cat > storage/app/public/branding/logo.svg' < logo.svg
```

Adresy zewnętrzne nie są przyjmowane.

## Sprawdzenie

```bash
php artisan config:clear
php artisan clinic:branding
```

Polecenie pokazuje obowiązujące wartości i kończy się błędem, gdy którąś
odrzucono. Zamiast odrzuconej wartości działa domyślna. W produkcji po zmianie
`.env` uruchom kontenery ponownie, aby odczytały nowe ustawienia.

## Kolor i czytelność

Przyciski mają dokładnie podany kolor. Tekst na nich jest biały albo ciemny,
zależnie od tego, co daje kontrast co najmniej 4,5:1. Linki i drobny tekst
używają odcienia przyciemnionego do tego samego progu, więc przy jasnym kolorze
marki będą od niego ciemniejsze.

## Czego te ustawienia nie zmieniają

- identyfikatorów technicznych: przestrzeni nazw i pola `Originator` w ODM-XML,
  rozszerzeń E2B, nazw plików w eksporcie i nazwy produktu w API możliwości;
- strony informacyjnej i dokumentów prawnych StrefaBadań. Działają tylko przy
  `CLINIC_PUBLIC_MARKETING_ONLY=true`, więc Twoja instalacja ich nie pokazuje.
  Własny regulamin i informację o prywatności udostępnij uczestnikom i zespołowi
  osobno.
