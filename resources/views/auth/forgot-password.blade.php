@extends('layouts.app')
@section('title', 'Reset hasła')
@section('content')
<div class="mx-auto max-w-md"><section class="card card-body">
    <div class="eyebrow">Odzyskiwanie dostępu</div><h1 class="mt-2 text-2xl font-semibold text-ink">Zresetuj hasło</h1>
    <p class="mt-2 text-sm text-slate-500">Link jest jednorazowy. Dla bezpieczeństwa odpowiedź nie ujawnia, czy adres istnieje w systemie.</p>
    <form class="mt-6 space-y-4" method="post" action="{{ route('password.email') }}">@csrf
        <div><label for="email">E-mail</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autofocus></div>
        <button class="btn-primary w-full" type="submit">Wyślij link resetujący</button>
    </form>
</section></div>
@endsection
