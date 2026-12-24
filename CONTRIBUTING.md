# Jak współtworzyć Clinic eCRF

Przyjmujemy poprawki, testy, tłumaczenia i dokumentację. Przy większej zmianie
otwórz najpierw zgłoszenie i opisz problem użytkownika.

## Zanim wyślesz zmianę

1. Używaj wyłącznie danych wymyślonych od zera. Anonimizowane dane z prawdziwego
   badania też są wykluczone.
2. Podatności zgłaszaj prywatnie, zgodnie z [SECURITY.md](SECURITY.md).
3. Do nowej logiki dodaj test poprawny, test odmowy i przypadek graniczny. Do
   poprawki błędu dodaj test, który bez niej nie przechodzi.
4. Historia zmian, podpisy, zgody i opublikowane formularze są niezmienne. Zmiana,
   która dotyka tych zasad, wymaga opisu wpływu na walidację.
5. Uruchom:

```bash
php artisan test
vendor/bin/pint --test
npm run check
```

Zmiany w triggerach i ograniczeniach bazy sprawdź także na PostgreSQL
(`phpunit.pgsql.xml`).

## Licencja wkładu

Wysyłając zmianę, potwierdzasz, że masz prawo ją udostępnić i zgadzasz się na jej
rozpowszechnianie na warunkach AGPL-3.0. Nie przesyłaj treści, słowników ani
kwestionariuszy, których licencja na to nie pozwala.
