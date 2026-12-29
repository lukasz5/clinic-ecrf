@php($repositoryUrl = (string) config('marketing.open_source.repository_url'))
@php($blog = app(\App\Services\Marketing\Blog::class))
# Clinic eCRF

> Darmowy system eCRF/EDC open source do badań klinicznych, z polskim interfejsem. Instalacja na własnym serwerze (Docker, PostgreSQL). Wersja white-label pod marką klienta na zamówienie, cena po wycenie. Producent: StrefaBadań (Strefabadań.pl Łukasz Szemiako, Gdańsk).

- Wersja: {{ config('marketing.open_source.version') }}, kandydat techniczny. Przed badaniem z uczestnikami organizacja kwalifikuje środowisko i waliduje konfigurację.
- Licencja: {{ config('marketing.open_source.license_name') }}, 0 zł, także do użytku komercyjnego.
@if ($repositoryUrl !== '')
- Kod źródłowy: {{ $repositoryUrl }}
@else
- Kod źródłowy: pierwsze publiczne wydanie jest w przygotowaniu.
@endif

## Strony

- [Clinic eCRF]({{ url('/') }}/): funkcje, porównanie wersji open source i white-label, instalacja, bezpieczeństwo
- [White-label i wycena]({{ route('white-label') }}): co ustawiamy pod marką klienta, integracje na zamówienie (laboratoria HL7, FHIR, systemy szpitalne, programy statystyczne) i od czego zależy cena
- [eCRF: co to jest]({{ route('ecrf-guide') }}): CRF, eCRF, EDC, query, SDV, podpisy i wymagania oraz różnice wobec ePRO, LIMS, CTMS i eTMF
- [Ile kosztuje system eCRF]({{ route('ecrf-pricing') }}): publiczne ceny ze źródłami i koszty, które dochodzą do licencji
- [Porównanie systemów eCRF]({{ route('ecrf-comparison') }}): REDCap, LibreClinica, eCRF ABM i Clinic, także dla firm szukających alternatywy dla REDCap
- [Samouczki]({{ route('tutorials') }}): konfiguracja badania, formularze, zatwierdzanie, zmiana protokołu i eksport
- [Kontakt]({{ route('contact') }}): info{{ '@' }}strefabadan.pl, +48 512 303 100
@if ($blog->isAvailable())

## Blog

- [Blog o eCRF i danych w badaniach klinicznych]({{ route('blog.index') }}): poradniki dla ośrodków, monitorów i menedżerów danych
@foreach ($blog->published() as $article)
- [{!! $article['title'] !!}]({{ url($article['url']) }}): {!! $article['question'] !!}
@endforeach
@endif

## Narzędzia w przeglądarce

- [eCRF Studio Maker]({{ config('clinic.studio.maker_url') }}): edytor formularzy eCRF
- [eCRF Studio Reader]({{ config('clinic.studio.reader_url') }}): test formularza na danych syntetycznych
