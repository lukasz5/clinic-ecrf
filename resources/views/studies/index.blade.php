@extends('layouts.app')
@section('title', 'Badania')
@section('content')
<div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
    <div><div class="eyebrow">Twoje badania</div><h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Badania kliniczne</h1><p class="mt-2 text-sm text-slate-500">Każde badanie ma własny protokół, ośrodki, zespół i zakres danych.</p></div>
</div>

<div class="mt-7 grid gap-6 xl:grid-cols-[1.45fr_0.75fr]">
    <section class="card overflow-hidden" aria-labelledby="studies-list-heading">
        <h2 id="studies-list-heading" class="sr-only">Lista badań klinicznych</h2>
        <div class="overflow-x-auto" role="region" aria-labelledby="studies-list-heading" tabindex="0"><table><caption class="sr-only">Badania dostępne w zakresie bieżącego użytkownika</caption><thead><tr><th scope="col">Badanie</th><th scope="col">Sponsor</th><th scope="col">Status</th><th scope="col">Skala</th></tr></thead><tbody>
        @forelse ($studies as $study)
            <tr>
                <td><a href="{{ route('studies.show', $study) }}" class="font-semibold text-clinic-700 hover:underline">{{ $study->code }} · {{ $study->short_title ?: $study->title }}</a><div class="mt-1 text-xs text-slate-500">{{ $study->protocol_number }} · v{{ $study->protocol_version }}</div></td>
                <td>{{ $study->sponsor_name }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($study->status) }}</span></td>
                <td><span class="text-slate-700">Ośrodki: {{ $study->sites_count }}</span><div class="text-xs text-slate-500">Uczestnicy: {{ $study->subjects_count }} · Formularze: {{ $study->forms_count }}</div></td>
            </tr>
        @empty <tr><td colspan="4" class="py-12 text-center text-slate-500">Brak badań w Twoim zakresie.</td></tr> @endforelse
        </tbody></table></div>
    </section>

    @if(auth()->user()->canAdministerTenant())
    <aside class="card card-body" aria-labelledby="new-study-heading">
        <h2 id="new-study-heading" class="section-title">Nowe badanie</h2><p class="mt-1 text-sm text-slate-500">Dodaj podstawowe informacje o protokole. Uruchomienie zbierania danych będzie osobnym, kontrolowanym krokiem.</p>
        <form class="mt-5 space-y-4" method="post" action="{{ route('studies.store') }}">@csrf
            <div class="grid-form"><div><label for="study-code">Kod badania</label><input id="study-code" name="code" value="{{ old('code') }}" placeholder="ONCO-001" required @error('code') aria-invalid="true" aria-describedby="error-summary" @enderror></div><div><label for="study-protocol-number">Numer protokołu</label><input id="study-protocol-number" name="protocol_number" value="{{ old('protocol_number') }}" placeholder="SA-ONC-2026-01" required @error('protocol_number') aria-invalid="true" aria-describedby="error-summary" @enderror></div></div>
            <div><label for="study-title">Pełny tytuł</label><input id="study-title" name="title" value="{{ old('title') }}" required @error('title') aria-invalid="true" aria-describedby="error-summary" @enderror></div>
            <div><label for="study-short-title">Nazwa skrócona</label><input id="study-short-title" name="short_title" value="{{ old('short_title') }}" @error('short_title') aria-invalid="true" aria-describedby="error-summary" @enderror></div>
            <div class="grid-form"><div><label for="study-phase">Faza</label><input id="study-phase" name="phase" value="{{ old('phase') }}" placeholder="III" @error('phase') aria-invalid="true" aria-describedby="error-summary" @enderror></div><div><label for="study-therapeutic-area">Obszar terapeutyczny</label><input id="study-therapeutic-area" name="therapeutic_area" value="{{ old('therapeutic_area') }}" @error('therapeutic_area') aria-invalid="true" aria-describedby="error-summary" @enderror></div></div>
            <div><label for="study-sponsor-name">Sponsor</label><input id="study-sponsor-name" name="sponsor_name" value="{{ old('sponsor_name') }}" required @error('sponsor_name') aria-invalid="true" aria-describedby="error-summary" @enderror></div>
            <div><label for="study-ctis-number">Numer CTIS</label><input id="study-ctis-number" name="ctis_number" value="{{ old('ctis_number') }}" @error('ctis_number') aria-invalid="true" aria-describedby="error-summary" @enderror></div>
            <div class="grid-form"><div><label for="study-planned-start">Planowany start</label><input id="study-planned-start" type="date" name="planned_start_date" value="{{ old('planned_start_date') }}" @error('planned_start_date') aria-invalid="true" aria-describedby="error-summary" @enderror></div><div><label for="study-planned-end">Planowane zakończenie</label><input id="study-planned-end" type="date" name="planned_end_date" value="{{ old('planned_end_date') }}" @error('planned_end_date') aria-invalid="true" aria-describedby="error-summary" @enderror></div></div>
            <button class="btn-primary w-full" type="submit">Utwórz badanie</button>
        </form>
    </aside>
    @endif
</div>
@endsection
