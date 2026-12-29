@extends('layouts.marketing')

@php
    $contactGraph = [
        '@context' => 'https://schema.org',
        '@type' => 'ContactPage',
        '@id' => route('contact').'#strona',
        'name' => 'Kontakt z zespołem Clinic eCRF',
        'url' => route('contact'),
        'mainEntity' => ['@id' => config('marketing.publisher.organization_id')],
    ];
@endphp

@section('title', 'Kontakt i wycena systemu eCRF | Clinic eCRF')
@section('description', 'Zapytaj o wersję open source, wdrożenie white-label lub formularze do badania. E-mail info@strefabadan.pl, telefon i WhatsApp +48 512 303 100.')
@section('og-title', 'Kontakt z zespołem Clinic eCRF')
@section('og-description', 'Porozmawiajmy o systemie eCRF do Twojego badania.')

@push('structured-data')
<script type="application/ld+json">{!! json_encode($contactGraph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

@section('content')
<main id="start" class="band-ice">
    <div class="wrap grid gap-10 py-10 lg:grid-cols-[1fr_1.5fr] lg:gap-16 lg:py-20">
        <div>
            <nav class="crumbs" aria-label="Ścieżka"><a href="{{ url('/') }}/">Clinic eCRF</a> / Kontakt</nav>
            <h1 class="page-title mt-5">Porozmawiajmy o Twoim badaniu.</h1>
            <p class="lead mt-6">Opisz krótko protokół, liczbę ośrodków i termin. Odpiszemy z propozycją następnego kroku.</p>
            <dl class="mt-8 grid gap-5 border-t border-line pt-6">
                <div><dt class="small muted">E-mail</dt><dd><a class="text-link" href="mailto:info@strefabadan.pl">info@strefabadan.pl</a></dd></div>
                <div><dt class="small muted">Telefon i WhatsApp</dt><dd><a class="text-link" href="https://wa.me/48512303100" rel="noopener">+48 512 303 100</a></dd></div>
                <div><dt class="small muted">Adres</dt><dd>Wały Jagiellońskie 28/30, lok. 2, 80-853 Gdańsk</dd></div>
            </dl>
            <p class="mt-6">Zamawiasz wersję pod swoją marką? Skorzystaj z <a class="text-link" href="{{ route('white-label') }}#wycena">formularza wyceny</a>.</p>
        </div>

        <form class="grid content-start gap-5 rounded-xl border border-line bg-white p-5 sm:grid-cols-2 sm:p-8" id="formularz" data-contact-form data-contact-email="info@strefabadan.pl" data-contact-whatsapp="48512303100">
            <div><label for="contact-name">Imię i nazwisko</label><input id="contact-name" name="name" autocomplete="name" required data-line="Imię i nazwisko"></div>
            <div><label for="contact-organization">Organizacja</label><input id="contact-organization" name="organization" autocomplete="organization" data-line="Organizacja"></div>
            <div><label for="contact-email">E-mail</label><input id="contact-email" type="email" name="email" autocomplete="email" required data-line="E-mail"></div>
            <div><label for="contact-phone">Telefon (opcjonalnie)</label><input id="contact-phone" type="tel" name="phone" autocomplete="tel" data-line="Telefon"></div>
            <div class="sm:col-span-2">
                <label for="contact-subject">Temat rozmowy</label>
                <select id="contact-subject" name="subject">
                    <option>Wersja open source</option>
                    <option>Wdrożenie white-label</option>
                    <option>Formularze do badania</option>
                    <option>Integracja z innym systemem</option>
                    <option>Pokaz programu</option>
                    <option>Inny temat</option>
                </select>
            </div>
            <div class="sm:col-span-2"><label for="contact-message">Wiadomość</label><textarea id="contact-message" name="message" rows="7" placeholder="Rodzaj badania, liczba ośrodków, oczekiwany termin" required></textarea></div>
            <p class="small sm:col-span-2">Formularz przygotuje wiadomość, którą sprawdzisz i wyślesz z własnej poczty albo z WhatsAppa. Pisz o projekcie; dane uczestników zostaw w swojej organizacji.</p>
            <div class="flex flex-col gap-3 sm:col-span-2 sm:flex-row">
                <button class="button button-main" type="submit" name="channel" value="email">Przygotuj e-mail</button>
                <button class="button button-quiet" type="submit" name="channel" value="whatsapp">Przygotuj wiadomość WhatsApp</button>
            </div>
            <p class="small sm:col-span-2" data-contact-status role="status" hidden>Wiadomość jest gotowa. Sprawdź ją i wyślij w otwartym oknie.</p>
            <noscript><p class="small sm:col-span-2">Napisz bezpośrednio na <a class="text-link" href="mailto:info@strefabadan.pl">info@strefabadan.pl</a>.</p></noscript>
        </form>
    </div>
</main>
@endsection
