@extends('layouts.app')
@section('title', 'Nowe hasło')
@section('content')
<div class="mx-auto max-w-md"><section class="card card-body">
    <div class="eyebrow">Odzyskiwanie dostępu</div><h1 class="mt-2 text-2xl font-semibold text-ink">Ustaw nowe hasło</h1>
    <form class="mt-6 space-y-4" method="post" action="{{ route('password.update') }}">@csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div><label for="email">E-mail</label><input id="email" type="email" name="email" value="{{ old('email', $email) }}" required></div>
        <div><label for="password">Nowe hasło</label><input id="password" type="password" name="password" autocomplete="new-password" required><p class="mt-1 text-xs text-slate-500">Minimum 14 znaków, małe i wielkie litery, liczba oraz symbol.</p></div>
        <div><label for="password_confirmation">Powtórz hasło</label><input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password" required></div>
        <button class="btn-primary w-full" type="submit">Zmień hasło</button>
    </form>
</section></div>
@endsection
