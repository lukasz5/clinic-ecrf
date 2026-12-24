@inject('brand', 'App\Support\Branding')
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Logowanie · {{ $brand->name() }}</title>
    @include('partials.brand-head')
    @vite(['resources/css/app.css'])
    @include('partials.brand-style')
</head>
<body class="min-h-screen bg-slate-950">
    <main class="grid min-h-screen lg:grid-cols-[1.1fr_0.9fr]">
        <section class="hidden overflow-hidden p-12 text-white lg:flex lg:flex-col lg:justify-between" style="background: radial-gradient(circle at 18% 18%, var(--brand-panel-start, #11866c) 0, var(--brand-panel-middle, #123c38) 35%, var(--brand-panel-end, #101c1e) 75%);">
            <div class="flex items-center gap-3">
                <img src="{{ $brand->logoUrl() }}" alt="" aria-hidden="true" class="size-11 shrink-0 object-contain">
                <div><div class="font-semibold">{{ $brand->name() }}</div><div class="text-sm text-white/75">{{ $brand->organization() !== '' ? $brand->organization().' · ' : '' }}dane kliniczne</div></div>
            </div>
            <div class="max-w-2xl">
                <div class="eyebrow {{ $brand->isDefault('primary_color') ? '!text-emerald-300' : '!text-white/85' }}">Dane kliniczne pod kontrolą</div>
                <h1 class="mt-5 text-5xl font-semibold leading-[1.08] tracking-tight">Od protokołu do blokady bazy, z pełną historią decyzji.</h1>
                <p class="mt-6 max-w-xl text-lg leading-8 text-white/75">Jedno środowisko do prowadzenia formularzy eCRF, kontroli wersji, wyjaśniania danych, składania podpisów i przygotowania bezpiecznych eksportów.</p>
            </div>
            <p class="text-xs text-white/70">Użycie w badaniu wymaga kwalifikacji środowiska, testów akceptacyjnych i udokumentowanej walidacji.</p>
        </section>
        <section class="flex items-center justify-center bg-slate-50 p-6 sm:p-12">
            <div class="w-full max-w-md">
                <div class="mb-8 flex items-center gap-3 lg:hidden"><img src="{{ $brand->logoUrl() }}" alt="" aria-hidden="true" class="size-10 shrink-0 object-contain"><div><div class="text-xl font-semibold text-ink">{{ $brand->name() }}</div>@if($brand->organization() !== '')<div class="text-sm text-slate-500">{{ $brand->organization() }}</div>@endif</div></div>
                <div class="card card-body">
                    <div class="eyebrow">Bezpieczny dostęp</div>
                    <h2 class="mt-2 text-2xl font-semibold tracking-tight text-ink">Zaloguj się</h2>
                    <p class="mt-2 text-sm leading-6 text-slate-500">Użyj indywidualnego konta. Działania na danych klinicznych są przypisywane do użytkownika.</p>
                    @if ($errors->any())<div id="login-error" class="alert-error mt-5" role="alert" aria-live="assertive" aria-atomic="true">{{ $errors->first() }}</div>@endif
                    <form class="mt-6 space-y-4" method="post" action="{{ route('login') }}">
                        @csrf
                        <div><label for="email">Adres e-mail</label><input id="email" type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus @if($errors->any()) aria-invalid="true" aria-describedby="login-error" @endif></div>
                        <div><label for="password">Hasło</label><input id="password" type="password" name="password" autocomplete="current-password" required></div>
                        <div class="text-right"><a class="text-xs font-medium text-clinic-700 hover:underline" href="{{ route('password.request') }}">Nie pamiętam hasła</a></div>
                        <label class="!mb-0 flex items-center gap-2 !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="remember" value="1"> Zapamiętaj tę sesję</label>
                        <button class="btn-primary w-full" type="submit">Zaloguj się</button>
                    </form>
                </div>
                <div class="mt-5 space-y-1 text-center text-xs text-slate-600">@include('partials.brand-contact')</div>
            </div>
        </section>
    </main>
</body>
</html>
