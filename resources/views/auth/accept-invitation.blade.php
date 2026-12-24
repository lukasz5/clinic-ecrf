@inject('brand', 'App\Support\Branding')
<!doctype html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Aktywacja konta · {{ $brand->name() }}</title>
    @include('partials.brand-head')
    @vite(['resources/css/app.css'])
    @include('partials.brand-style')
</head>
<body class="min-h-screen bg-slate-950">
    <main class="grid min-h-screen place-items-center bg-slate-50 p-6 sm:p-12">
        <div class="w-full max-w-lg">
            <div class="card card-body">
                <div class="eyebrow">Zaproszenie do organizacji</div>
                <h1 class="mt-2 text-2xl font-semibold tracking-tight text-ink">Aktywuj indywidualne konto</h1>
                <p class="mt-2 text-sm leading-6 text-slate-500">
                    {{ $invitation->name }} · {{ $invitation->email }}<br>
                    Organizacja: {{ $invitation->tenant->name }}
                </p>
                @if ($errors->any())<div id="invitation-error" class="alert-error mt-5" role="alert" aria-live="assertive" aria-atomic="true">{{ $errors->first() }}</div>@endif
                <form class="mt-6 space-y-4" method="post" action="{{ route('invitations.store', ['token' => $token]) }}">
                    @csrf
                    <div><label for="password">Hasło</label><input id="password" type="password" name="password" autocomplete="new-password" minlength="14" required autofocus aria-describedby="password-rules{{ $errors->any() ? ' invitation-error' : '' }}" @if($errors->any()) aria-invalid="true" @endif></div>
                    <div><label for="password_confirmation">Powtórz hasło</label><input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" minlength="14" required></div>
                    <p id="password-rules" class="text-xs leading-5 text-slate-500">Minimum 14 znaków, mała i wielka litera, cyfra oraz znak specjalny.</p>
                    <button class="btn-primary w-full" type="submit">Aktywuj konto</button>
                </form>
            </div>
            <div class="mt-5 space-y-1 text-center text-xs text-slate-600">@include('partials.brand-contact')</div>
        </div>
    </main>
</body>
</html>
