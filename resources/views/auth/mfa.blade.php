@extends('layouts.app')
@section('title', 'Potwierdź logowanie')
@section('content')
<div class="mx-auto max-w-md">
    <section class="card card-body">
        <div class="eyebrow">Drugi składnik</div>
        <h1 class="mt-2 text-2xl font-semibold text-ink">Potwierdź logowanie</h1>
        <p class="mt-2 text-sm text-slate-500">Wpisz sześciocyfrowy kod wysłany na adres przypisany do konta. Kod jest ważny przez 10 minut.</p>
        <form class="mt-6 space-y-4" method="post" action="{{ route('mfa.verify') }}">
            @csrf
            <div><label for="code">Kod jednorazowy</label><input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></div>
            <button class="btn-primary w-full" type="submit">Potwierdź i przejdź do systemu</button>
        </form>
    </section>
</div>
@endsection
