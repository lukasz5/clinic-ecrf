@extends('layouts.app')
@section('title', 'AI · '.$study->code)
@section('content')
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div>
        <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
        <div class="eyebrow mt-5">Kontrolowane wsparcie AI</div>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">AI tworzy draft, człowiek podejmuje decyzję</h1>
        <p class="mt-2 max-w-3xl text-sm text-slate-500">Każdy przypadek użycia ma zatwierdzony model, prompt, zbiór walidacyjny i klasy danych. Bezpośrednie identyfikatory oraz surowe rekordy uczestników są blokowane przed wysłaniem.</p>
    </div>
    <div class="text-right">
        <span class="{{ $globallyEnabled ? 'badge-green' : 'badge-amber' }}">{{ $globallyEnabled ? 'Broker AI aktywny' : 'Globalny kill switch aktywny' }}</span>
        <div class="mt-2 text-xs text-slate-500">Brak autonomicznej zmiany danych klinicznych.</div>
    </div>
</div>

<section class="card mt-7 overflow-hidden">
    <div class="card-body flex flex-col justify-between gap-3 sm:flex-row sm:items-start">
        <div><div class="section-title">Wersjonowane release przypadków użycia</div><p class="mt-1 text-sm text-slate-500">Draft przygotowuje jedna osoba, zatwierdza niezależna druga osoba. Zawieszenie działa natychmiast.</p></div>
        @if($canManage)<span class="badge-slate">Konfiguracja przez API /clinical-ai</span>@endif
    </div>
    <div class="overflow-x-auto"><table><thead><tr><th>Use case</th><th>Wersja</th><th>Model</th><th>Prompt / dataset</th><th>Status</th></tr></thead><tbody>
        @forelse($releases as $release)
            <tr><td class="font-mono text-xs">{{ $release->use_case }}</td><td>{{ $release->version }}</td><td>{{ $release->model }}<div class="text-xs text-slate-500">{{ $release->model_version }}</div></td><td class="font-mono text-[10px]">{{ substr($release->prompt_template_sha256, 0, 12) }}… / {{ substr($release->validation_dataset_sha256, 0, 12) }}…</td><td><span class="{{ $release->status === 'approved' ? 'badge-green' : ($release->status === 'suspended' ? 'badge-amber' : 'badge-slate') }}">{{ $release->status }}</span></td></tr>
        @empty<tr><td colspan="5" class="py-8 text-center text-slate-500">Brak skonfigurowanych przypadków użycia AI.</td></tr>@endforelse
    </tbody></table></div>
</section>

<section class="card mt-7 overflow-hidden">
    <div class="card-body"><div class="section-title">Worklista draftów i decyzji</div><p class="mt-1 text-sm text-slate-500">Wynik pozostaje propozycją nawet po zaakceptowaniu. Zastosowanie wymaga zwykłego, kontrolowanego workflow właściwego modułu.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Use case / źródło</th><th>Release</th><th>Integralność</th><th>Wynik</th><th>Status i decyzja</th></tr></thead><tbody>
        @forelse($cases as $case)
            <tr>
                <td><span class="font-mono text-xs">{{ $case->use_case }}</span><div class="text-xs text-slate-500">{{ $case->source_type }} · {{ $case->source_id }}</div></td>
                <td>v{{ $case->release?->version }}<div class="text-xs text-slate-500">{{ $case->model }}</div></td>
                <td class="font-mono text-[10px]">in {{ substr($case->input_sha256, 0, 12) }}…@if($case->output_sha256)<br>out {{ substr($case->output_sha256, 0, 12) }}…@endif</td>
                <td><span class="text-xs">{{ $case->abstained ? 'Model odmówił odpowiedzi' : ($case->confidence !== null ? 'Confidence '.number_format((float) $case->confidence, 2) : 'Oczekuje') }}</span></td>
                <td><span class="{{ $case->status === 'approved' ? 'badge-green' : (in_array($case->status, ['failed','rejected'], true) ? 'badge-amber' : 'badge-slate') }}">{{ $case->status }}</span>@if($case->decision)<div class="mt-1 text-xs text-slate-500">Decyzja: {{ $case->decision }}</div>@endif</td>
            </tr>
        @empty<tr><td colspan="5" class="py-8 text-center text-slate-500">Brak spraw AI.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endsection
