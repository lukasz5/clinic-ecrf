@extends('layouts.app')
@section('title', 'Kontrola danych · '.$study->code)
@section('content')
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div>
        <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
        <div class="eyebrow mt-5">Zarządzanie danymi</div>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Zadania i kontrola danych</h1>
        <p class="mt-2 text-sm text-slate-500">Zapytania do danych, weryfikacja SDV i SDR, podpisy, odblokowania oraz kontrolowane eksporty.</p>
    </div>
    @if($site_scope === null)
        <form method="post" action="{{ route('studies.exports.store', $study) }}">@csrf
            <button class="btn-primary" type="submit">Utwórz eksport badania</button>
        </form>
    @endif
</div>

<div class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-6">
    @foreach([
        'Zadania' => $metrics['tasks'],
        'Otwarte zapytania' => $metrics['open_queries'],
        'SDV/SDR do ponowienia' => $metrics['invalidated_reviews'],
        'Odblokowania do decyzji' => $metrics['pending_unlocks'],
        'CRF w toku' => $metrics['forms_in_progress'],
        'CRF do podpisu' => $metrics['forms_awaiting_signature'],
    ] as $label => $value)
        <div class="metric"><div class="text-xs text-slate-500">{{ $label }}</div><div class="metric-value">{{ $value }}</div></div>
    @endforeach
</div>

<section class="card mt-7 overflow-hidden">
    <div class="card-body"><h2 class="section-title">Zadania operacyjne</h2><p class="mt-1 text-sm text-slate-500">Lista jest ograniczona do ośrodków wynikających z delegacji użytkownika.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th scope="col">Zadanie</th><th scope="col">Ośrodek i uczestnik</th><th scope="col">Wizyta i formularz</th><th scope="col">Status formularza</th><th scope="col">Szczegóły</th></tr></thead><tbody>
    @forelse($tasks as $task)
        <tr>
            <td><span class="badge-amber">{{ \App\Support\ClinicalLabels::task($task['type']) }}</span></td>
            <td>{{ $task['site_code'] }}<div class="text-xs"><a class="font-semibold text-clinic-700 hover:underline" href="{{ $task['subject_url'] }}">{{ $task['subject_key'] }}</a></div></td>
            <td>{{ $task['visit_code'] }} / {{ $task['form_code'] }} v{{ $task['form_version'] }}</td>
            <td>{{ \App\Support\ClinicalLabels::status($task['form_status']) }}</td>
            <td class="max-w-md text-xs text-slate-500">
                @php($details = array_filter([
                    'Rewizja' => $task['revision'] ?? null,
                    'Błędy walidacji' => $task['validation_error_count'] ?? null,
                    'Pole' => $task['field_path'] ?? null,
                    'Wiek zapytania w dniach' => $task['age_days'] ?? null,
                    'Typ weryfikacji' => isset($task['review_type']) ? strtoupper($task['review_type']) : null,
                    'Numer blokady' => $task['generation'] ?? null,
                ], fn($value) => $value !== null && $value !== ''))
                @forelse($details as $label => $value)<div><span class="font-medium text-slate-600">{{ $label }}:</span> {{ $value }}</div>@empty<span>Otwórz formularz uczestnika, aby wykonać zadanie.</span>@endforelse
            </td>
        </tr>
    @empty
        <tr><td colspan="5" class="py-10 text-center text-slate-500">Brak zadań wymagających działania.</td></tr>
    @endforelse
    </tbody></table></div>
</section>

<section class="card mt-7 overflow-hidden">
    <div class="card-body"><h2 class="section-title">Kontrolowane eksporty</h2><p class="mt-1 text-sm text-slate-500">Archiwum ZIP zawiera manifest i sumy SHA-256 plików z danymi, zapytaniami, podpisami oraz historią działań.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th scope="col">Typ</th><th scope="col">Status</th><th scope="col">Utworzono ({{ \App\Support\ClinicTime::zone() }})</th><th scope="col">SHA-256</th><th scope="col"><span class="sr-only">Działania</span></th></tr></thead><tbody>
    @forelse($exports as $export)
        <tr><td>{{ $export->export_type === 'study_snapshot' ? 'Eksport badania' : ($export->export_type === 'subject_certified_copy' ? 'Poświadczona kopia uczestnika' : $export->export_type) }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($export->status) }}</span></td><td>{{ \App\Support\ClinicTime::show($export->requested_at) }}</td><td class="font-mono text-[10px]">{{ $export->artifact_sha256 ? substr($export->artifact_sha256, 0, 16).'…' : 'Jeszcze niedostępna' }}</td><td>@if($export->status === 'completed' && (!$export->expires_at || $export->expires_at->isFuture()))<a class="btn-secondary" href="{{ route('clinical-exports.download', $export) }}">Pobierz</a>@endif</td></tr>
    @empty
        <tr><td colspan="5" class="py-10 text-center text-slate-500">Brak eksportów.</td></tr>
    @endforelse
    </tbody></table></div>
</section>
@endsection
