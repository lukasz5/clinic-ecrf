@extends('layouts.app')
@section('title', 'Pulpit')
@section('content')
<div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
    <div><div class="eyebrow">Twój przegląd</div><h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Pulpit badań klinicznych</h1><p class="mt-2 text-sm text-slate-500">Najważniejsze informacje i sprawy wymagające Twojej uwagi.</p></div>
    <a class="btn-primary" href="{{ route('studies.index') }}">Przejdź do badań</a>
</div>

<div class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
    <div class="metric"><div class="text-sm text-slate-500">Badania</div><div class="metric-value">{{ $metrics['studies'] }}</div></div>
    <div class="metric"><div class="text-sm text-slate-500">Uczestnicy</div><div class="metric-value">{{ $metrics['subjects'] }}</div></div>
    <div class="metric"><div class="text-sm text-slate-500">Zapytania do danych</div><div class="metric-value">{{ $metrics['open_queries'] }}</div></div>
    <div class="metric"><div class="text-sm text-slate-500">Otwarte zdarzenia bezpieczeństwa</div><div class="metric-value">{{ $metrics['open_safety'] }}</div></div>
</div>

<div class="mt-7 grid gap-6 xl:grid-cols-[1.5fr_0.8fr]">
    <section class="card overflow-hidden">
        <div class="card-body flex items-center justify-between"><div><h2 class="section-title">Badania w Twoim zakresie</h2><p class="mt-1 text-sm text-slate-500">Wybierz badanie, aby przejść do szczegółów.</p></div></div>
        <div class="overflow-x-auto"><table><thead><tr><th scope="col">Kod / protokół</th><th scope="col">Status</th><th scope="col">Ośrodki</th><th scope="col">Uczestnicy</th></tr></thead><tbody>
            @forelse ($studies as $study)
                <tr><td><a class="font-semibold text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">{{ $study->code }}</a><div class="mt-1 text-xs text-slate-500">{{ $study->protocol_number }}</div></td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($study->status) }}</span></td><td>{{ $study->sites_count }}</td><td>{{ $study->subjects_count }}</td></tr>
            @empty <tr><td colspan="4" class="py-10 text-center text-slate-600">@if(auth()->user()->canAdministerTenant())Nie ma jeszcze żadnego badania. <a class="font-semibold text-clinic-700 underline" href="{{ route('studies.index') }}">Utwórz pierwsze badanie</a>, a strona badania poprowadzi przez kolejne kroki.@else Nie masz jeszcze dostępu do żadnego badania. Rolę w badaniu nadaje administrator organizacji.@endif</td></tr> @endforelse
        </tbody></table></div>
    </section>
    <aside class="card card-body">
        <div class="eyebrow">Ochrona jakości</div><h2 class="section-title mt-2">Kontrole wbudowane w proces</h2>
        <ul class="mt-5 space-y-4 text-sm">
            <li class="flex gap-3"><span class="mt-0.5 text-emerald-600" aria-hidden="true">●</span><span><strong class="block text-slate-700">Niezmienne wersje CRF</strong><span class="text-slate-500">Publikacja zamyka definicję; zmiana tworzy nową wersję.</span></span></li>
            <li class="flex gap-3"><span class="mt-0.5 text-emerald-600" aria-hidden="true">●</span><span><strong class="block text-slate-700">Powód każdej korekty</strong><span class="text-slate-500">Historia zawiera poprzednią i nową wartość, użytkownika, czas, źródło oraz sumę kontrolną.</span></span></li>
            <li class="flex gap-3"><span class="mt-0.5 text-emerald-600" aria-hidden="true">●</span><span><strong class="block text-slate-700">Bezpieczne integracje</strong><span class="text-slate-500">Dane z FHIR trafiają najpierw do kontroli i nie zmieniają automatycznie podpisanego formularza.</span></span></li>
            <li class="flex gap-3"><span class="mt-0.5 text-amber-500" aria-hidden="true">●</span><span><strong class="block text-slate-700">Walidacja przed użyciem</strong><span class="text-slate-500">Uruchomienie badania wymaga testów, procedur organizacji, analizy ryzyka i udokumentowanej walidacji.</span></span></li>
        </ul>
    </aside>
</div>
@endsection
