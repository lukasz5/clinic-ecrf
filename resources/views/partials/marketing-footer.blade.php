@php($repositoryUrl = (string) config('marketing.open_source.repository_url'))
@php($updatedAt = config('marketing.updated_at.'.request()->route()?->getName()))
<footer class="band-ice border-t border-line">
    <div class="wrap grid gap-10 py-14 sm:grid-cols-2 lg:grid-cols-[1.5fr_1fr_1fr_1.2fr]">
        <div>
            <p class="font-semibold text-ink">Clinic eCRF</p>
            <p class="small mt-2 max-w-xs">Darmowy system eCRF open source do badań klinicznych. Produkt StrefyBadań.</p>
            <p class="small muted mt-4">Wersja {{ config('marketing.open_source.version') }}, licencja {{ config('marketing.open_source.license_name') }}</p>
        </div>
        <nav class="small grid content-start gap-1" aria-label="Clinic eCRF">
            <p class="mb-1 font-semibold text-ink">Program</p>
            <a class="py-1 hover:text-teal" href="{{ url('/') }}/#funkcje">Funkcje</a>
            <a class="py-1 hover:text-teal" href="{{ url('/') }}/#instalacja">Instalacja</a>
            <a class="py-1 hover:text-teal" href="{{ route('white-label') }}">eCRF white-label</a>
            <a class="py-1 hover:text-teal" href="{{ config('clinic.studio.maker_url') }}">eCRF Studio Maker</a>
            <a class="py-1 hover:text-teal" href="{{ config('clinic.studio.reader_url') }}">eCRF Studio Reader</a>
            @if ($repositoryUrl !== '')
                <a class="py-1 hover:text-teal" href="{{ $repositoryUrl }}" rel="noopener">Kod źródłowy</a>
            @endif
        </nav>
        <nav class="small grid content-start gap-1" aria-label="Wiedza">
            <p class="mb-1 font-semibold text-ink">Wiedza</p>
            <a class="py-1 hover:text-teal" href="{{ route('ecrf-guide') }}">eCRF: co to jest</a>
            <a class="py-1 hover:text-teal" href="{{ route('ecrf-pricing') }}">Ile kosztuje eCRF</a>
            <a class="py-1 hover:text-teal" href="{{ route('ecrf-comparison') }}">Porównanie systemów</a>
            <a class="py-1 hover:text-teal" href="{{ route('tutorials') }}">Samouczki</a>
            @if (app(\App\Services\Marketing\Blog::class)->isAvailable())
                <a class="py-1 hover:text-teal" href="{{ route('blog.index') }}">Blog o eCRF</a>
            @endif
            <a class="py-1 hover:text-teal" href="https://strefaankiet.pl/">StrefaAnkiet</a>
            <a class="py-1 hover:text-teal" href="https://strefabadan.pl">StrefaBadań</a>
        </nav>
        <address class="small grid content-start gap-1 not-italic">
            <p class="mb-1 font-semibold text-ink">Kontakt</p>
            <a class="py-1 hover:text-teal" href="mailto:info@strefabadan.pl">info@strefabadan.pl</a>
            <a class="py-1 hover:text-teal" href="https://wa.me/48512303100" rel="noopener">+48 512 303 100 (telefon i WhatsApp)</a>
            <p class="py-1">Strefabadań.pl Łukasz Szemiako<br>Wały Jagiellońskie 28/30, lok. 2<br>80-853 Gdańsk<br>NIP 9571090805, REGON 366301057</p>
            <p class="flex flex-wrap gap-x-4">
                <a class="py-1 hover:text-teal" href="https://www.facebook.com/strefabadan" rel="noopener">Facebook</a>
                <a class="py-1 hover:text-teal" href="https://www.instagram.com/strefabadan/" rel="noopener">Instagram</a>
                <a class="py-1 hover:text-teal" href="https://x.com/strefabadan" rel="noopener">X</a>
            </p>
        </address>
    </div>
    <div class="border-t border-line">
        <div class="wrap small flex flex-col gap-3 py-5 md:flex-row md:items-center md:justify-between">
            <p>© {{ now()->year }} Strefabadań.pl</p>
            @if ($updatedAt)
                <p>Treść strony z <time datetime="{{ $updatedAt }}">{{ \Illuminate\Support\Carbon::parse($updatedAt)->locale('pl')->translatedFormat('j F Y') }}</time></p>
            @endif
            <nav class="flex flex-wrap gap-x-5 gap-y-1" aria-label="Dokumenty prawne">
                <a class="py-1 hover:text-teal" href="/legal/terms">Regulamin</a>
                <a class="py-1 hover:text-teal" href="/legal/privacy">Prywatność</a>
                <a class="py-1 hover:text-teal" href="/legal/cookies">Cookies</a>
                <a class="py-1 hover:text-teal" href="/legal/dpa">Powierzenie danych</a>
                <a class="py-1 hover:text-teal" href="/legal/support-sla">Wsparcie</a>
                @if (request()->routeIs('landing'))
                    <button class="cursor-pointer py-1 hover:text-teal" type="button" data-analytics-consent-settings>Ustawienia cookies</button>
                @endif
            </nav>
        </div>
    </div>
</footer>
