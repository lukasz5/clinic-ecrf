@inject('brand', 'App\Support\Branding')
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', $brand->name()) · {{ $brand->titleSuffix() }}</title>
    @include('partials.brand-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('partials.brand-style')
</head>
<body>
    <a class="skip-link" href="#main-content">Przejdź do głównej treści</a>
    <header class="border-b border-slate-200 bg-white/95 backdrop-blur">
        <div class="shell relative flex min-h-16 items-center justify-between gap-4">
            <a href="{{ auth()->check() ? route('dashboard') : route('login') }}" class="flex items-center gap-3">
                <img src="{{ $brand->logoUrl() }}" alt="" aria-hidden="true" class="size-9 shrink-0 object-contain">
                <span>
                    <span class="block text-sm font-semibold leading-tight text-ink">{{ $brand->name() }}</span>
                    @if($brand->organization() !== '')<span class="block text-[11px] text-slate-500">{{ $brand->organization() }}</span>@endif
                </span>
            </a>
            @auth
                <nav class="hidden items-center gap-1 md:flex" aria-label="Główna nawigacja">
                    <a class="nav-link" href="{{ route('dashboard') }}" aria-current="{{ request()->routeIs('dashboard') ? 'page' : 'false' }}">Pulpit</a>
                    <a class="nav-link" href="{{ route('studies.index') }}" aria-current="{{ request()->routeIs('studies.*', 'profile-a.*', 'regulated.*') ? 'page' : 'false' }}">Badania</a>
                    @if(auth()->user()->canAdministerTenant())<a class="nav-link" href="{{ route('tenant.users.index') }}" aria-current="{{ request()->routeIs('tenant.users.*') ? 'page' : 'false' }}">Użytkownicy</a>@endif
                </nav>
                <div class="flex items-center gap-3">
                    <div class="hidden text-right sm:block">
                        <div class="text-sm font-medium text-slate-700">{{ auth()->user()->name }}</div>
                        <div class="text-xs text-slate-500">{{ auth()->user()->tenant?->name }}</div>
                    </div>
                    <form method="post" action="{{ route('logout') }}">
                        @csrf
                        <button class="btn-secondary" type="submit">Wyloguj</button>
                    </form>
                    <details class="mobile-menu md:hidden">
                        <summary class="mobile-menu-trigger" aria-label="Otwórz lub zamknij główną nawigację">
                            <span aria-hidden="true">Menu</span>
                        </summary>
                        <nav class="mobile-menu-panel" aria-label="Główna nawigacja mobilna">
                            <a class="nav-link" href="{{ route('dashboard') }}" aria-current="{{ request()->routeIs('dashboard') ? 'page' : 'false' }}">Pulpit</a>
                            <a class="nav-link" href="{{ route('studies.index') }}" aria-current="{{ request()->routeIs('studies.*', 'profile-a.*', 'regulated.*') ? 'page' : 'false' }}">Badania</a>
                            @if(auth()->user()->canAdministerTenant())<a class="nav-link" href="{{ route('tenant.users.index') }}" aria-current="{{ request()->routeIs('tenant.users.*') ? 'page' : 'false' }}">Użytkownicy</a>@endif
                        </nav>
                    </details>
                </div>
            @endauth
        </div>
    </header>

    <main id="main-content" class="shell py-8" tabindex="-1">
        @if (session('status'))
            <div class="alert-success mb-6" role="status" aria-live="polite" aria-atomic="true">{{ session('status') }}</div>
        @endif
        @if (session('invitation_url'))
            <div class="mb-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status" aria-live="polite" aria-atomic="true">
                <div class="font-semibold">Jednorazowo wyświetlony link zaproszenia</div>
                <p class="mt-1">Przekaż go właściwej osobie bezpiecznym kanałem. Link wygaśnie po 72 godzinach.</p>
                <label for="invitation-url">Jednorazowy adres zaproszenia</label>
                <input id="invitation-url" class="mt-1 font-mono text-xs" readonly value="{{ session('invitation_url') }}">
            </div>
        @endif
        @if ($errors->any())
            <section id="error-summary" class="alert-error mb-6" role="alert" aria-live="assertive" aria-atomic="true" tabindex="-1" aria-labelledby="error-summary-heading">
                <h2 id="error-summary-heading" class="font-semibold">Nie udało się wykonać operacji.</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </section>
        @endif
        @yield('content')
    </main>
    <footer class="shell space-y-1 pb-8 text-xs text-slate-600">
        @auth<p>Godziny podano w strefie {{ \App\Support\ClinicTime::zone() }}, chyba że strona wskazuje strefę czasową ośrodka.</p>@endauth
        @include('partials.brand-contact')
    </footer>
</body>
</html>
