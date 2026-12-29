@extends('layouts.app')
@section('title', 'Przechowywanie i archiwizacja · '.$study->code)
@section('content')
@php
    $moment = fn ($value) => \App\Support\ClinicTime::show($value);
    $labels = \App\Support\ClinicalLabels::class;
    $nextStep = collect($steps)->firstWhere('done', false);
    $userId = auth()->id();
    $mayDecide = $delegations->contains('user_id', $userId);
    $others = fn ($exceptId) => $delegations->where('user_id', '!=', $exceptId)->map(fn ($membership) => $membership->user->name)->join(', ', ' albo ');
    $openClasses = collect($labels::RECORD_CLASSES)->except($policies->where('status', 'approved')->pluck('record_class')->all());
    $otherExports = $readyExport ? $exports->whereNotIn('id', [$readyExport->id]) : $exports;
@endphp
<div>
    <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
    @if($closed)<div class="mt-5"><span class="{{ $archived ? 'badge-green' : 'badge-slate' }}">{{ $archived ? 'Badanie zarchiwizowane' : 'Badanie zamknięte' }}</span></div>@endif
    <h1 class="mt-3 text-3xl font-semibold tracking-tight text-ink">Przechowywanie i archiwizacja danych</h1>
    <p class="mt-2 max-w-3xl text-sm text-slate-600">Tu ustalisz, jak długo dane mają być przechowywane, zapiszesz kopię badania w archiwum i zablokujesz usunięcie danych, gdy wymaga tego prawo.</p>
</div>

<section class="card card-body mt-7" id="archiwizacja" aria-labelledby="archive-steps">
    @if($archived)
    <h2 class="section-title" id="archive-steps">Badanie jest zarchiwizowane</h2>
    <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2">
        <div><dt class="text-slate-500">Archiwizacja</dt><dd>{{ $moment($study->archived_at) }}</dd></div>
        <div><dt class="text-slate-500">Kopia zablokowana do</dt><dd>{{ $studyCheckpoint?->retention_until?->format('Y-m-d') }}</dd></div>
        <div><dt class="text-slate-500">Wniosek</dt><dd>{{ $archiveRequest?->requester?->name }}, {{ $moment($archiveRequest?->requested_at) }}</dd></div>
        <div><dt class="text-slate-500">Zatwierdzenie</dt><dd>{{ $archiveRequest?->approver?->name }}, {{ $moment($archiveRequest?->approved_at) }}</dd></div>
        <div class="sm:col-span-2"><dt class="text-slate-500">Oświadczenie osoby zatwierdzającej</dt><dd>{{ $archiveRequest?->attestation }}</dd></div>
        <div class="sm:col-span-2"><dt class="text-slate-500">Numer wniosku</dt><dd class="break-all font-mono text-xs">{{ $archiveRequest?->uuid }}</dd></div>
    </dl>
    @else
    <h2 class="section-title" id="archive-steps">Następny krok: {{ mb_strtolower(mb_substr($nextStep['title'], 0, 1)).mb_substr($nextStep['title'], 1) }}</h2>
    <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $nextStep['hint'] }}</p>
    <ol class="mt-5 grid gap-2 text-sm md:grid-cols-2 xl:grid-cols-3">
        @foreach($steps as $step)
        <li class="flex items-start gap-3 rounded-xl border border-slate-200 p-3" @if($step === $nextStep) aria-current="step" @endif><span class="{{ $step['done'] ? 'badge-green' : ($step === $nextStep ? 'badge-amber' : 'badge-slate') }} shrink-0">{{ $step['done'] ? 'Gotowe' : ($step === $nextStep ? 'Teraz' : 'Później') }}</span><span>{{ $loop->iteration }}. {{ $step['title'] }}</span></li>
        @endforeach
    </ol>

    @if($closedWithoutSummary)
    <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700" role="note"><strong>Tego badania nie zarchiwizujesz w programie.</strong> Zamknięto je bez zatwierdzonego podsumowania, bo w instalacji wyłączono wymóg wersji konfiguracji. Eksport nadal możesz zapisać w archiwum i potwierdzić.</div>
    @elseif(!$archiveConfigured)
    <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700" role="note"><strong>Archiwum nie jest jeszcze ustawione.</strong> Do potwierdzenia kopii potrzebne jest osobne repozytorium z blokadą zmian i klucz, którym podpisuje je osoba prowadząca archiwum. Administrator serwera ustawia je w zmiennych <code>ECRF_ARCHIVE_DISK</code>, <code>ECRF_ARCHIVE_PROVIDER_ID</code> i <code>ECRF_ARCHIVE_RECEIPT_PUBLIC_KEY</code>. Opis jest w podręczniku, na stronie „Retencja, legal hold i archiwizacja”.</div>
    @endif

    @if($rejectedRequests->isNotEmpty() && !$archiveRequest)
    @php($rejection = $rejectedRequests->first())
    <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700" role="note">
        <div class="font-semibold text-ink">Wniosek o archiwizację został odrzucony</div>
        <p class="mt-1">{{ $rejection->rejecter?->name }}, {{ $moment($rejection->rejected_at) }}. Powód: {{ $rejection->rejection_reason }}</p>
        @if($nextStep['key'] === 'request')
        <p class="mt-3 max-w-3xl">Jeśli eksport i kopia są prawidłowe, przygotuj nowy wniosek. Jeśli powód dotyczy eksportu albo kopii, najpierw utwórz nowy eksport. Jego kopię trzeba będzie zapisać w archiwum i potwierdzić od nowa.</p>
            @if($latestExport?->status === 'failed')<p class="mt-3 text-red-800" role="status">Ostatni eksport się nie udał. Spróbuj ponownie, a jeśli błąd się powtórzy, przekaż go administratorowi serwera.</p>@endif
            @if($canExport)<form class="mt-3" method="post" action="{{ route('studies.exports.store', $study) }}">@csrf<button class="btn-secondary" type="submit">Utwórz nowy eksport</button></form>@endif
        @endif
    </div>
    @endif

    @if($nextStep['key'] === 'close')
    <div class="mt-5"><a class="btn-secondary" href="{{ route('studies.closeout', $study) }}">Przejdź do zamknięcia badania</a></div>
    @elseif($nextStep['key'] === 'policy')
    <div class="mt-5"><a class="btn-secondary" href="#okres">{{ $archivePolicy ? 'Przejdź do zatwierdzenia' : 'Przejdź do okresu przechowywania' }}</a></div>
    @elseif($nextStep['key'] === 'export')
        @if(in_array($latestExport?->status, ['queued', 'running'], true))
        <p class="mt-5 text-sm text-slate-700" role="status">Program przygotowuje eksport. Odśwież stronę za chwilę.</p>
        @elseif($canExport && !$closedWithoutSummary)
            @if($latestExport?->status === 'failed')<p class="mt-5 text-sm text-red-800" role="status">Ostatni eksport się nie udał. Spróbuj ponownie, a jeśli błąd się powtórzy, przekaż go administratorowi serwera.</p>@endif
        <form class="mt-5" method="post" action="{{ route('studies.exports.store', $study) }}">@csrf<button class="btn-primary" type="submit">Utwórz eksport badania</button></form>
        @endif
    @elseif($nextStep['key'] === 'copy' && $canExport)
    <form class="mt-5" method="post" action="{{ route('studies.archive-checkpoints.store', $study) }}">@csrf<input type="hidden" name="clinical_export_id" value="{{ $readyExport->id }}">
        <p class="mb-3 text-sm text-slate-700">Eksport z {{ $moment($readyExport->completed_at) }}, suma kontrolna <span class="font-mono text-xs">{{ substr($readyExport->artifact_sha256, 0, 16) }}…</span></p>
        <button class="btn-primary" type="submit">Zapisz w archiwum</button>
    </form>
    @elseif($nextStep['key'] === 'confirm' && $archiveConfigured)
    <div class="mt-5"><a class="btn-secondary" href="#kopia-{{ $studyCheckpoint->id }}">Przejdź do potwierdzenia</a></div>
    @elseif($nextStep['key'] === 'request')
        @if($mayDecide && $canManage)
        <form class="mt-5 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('studies.archive-requests.store', $study) }}">@csrf<input type="hidden" name="archive_checkpoint_id" value="{{ $studyCheckpoint->id }}"><input type="hidden" name="screen_form" value="request">
            <div><label for="archive-reason">Powód archiwizacji</label><input id="archive-reason" name="reason" value="{{ old('screen_form') === 'request' ? old('reason') : '' }}" minlength="10" maxlength="4000" placeholder="Badanie zakończone, kopia potwierdzona" required></div>
            <div><label for="archive-password">Hasło</label><input id="archive-password" name="password" type="password" autocomplete="current-password" required></div>
            <button class="btn-primary self-end" type="submit">Przygotuj wniosek</button>
        </form>
        <p class="mt-2 text-xs text-slate-600">Wniosek obejmie kopię eksportu z {{ $moment($studyCheckpoint->clinicalExport->completed_at) }}, suma kontrolna <span class="font-mono">{{ substr($studyCheckpoint->artifact_sha256, 0, 16) }}…</span></p>
        @else
        <p class="mt-5 text-sm text-slate-700">Wniosek przygotowuje administrator sponsora albo menedżer danych z zakresem całego badania: {{ $others(null) ?: 'dodaj taką osobę w zespole badania' }}.</p>
        @endif
    @elseif($nextStep['key'] === 'approve')
    <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm">
        <div class="font-semibold text-ink">Wniosek czeka na zatwierdzenie</div>
        <p class="mt-1 text-slate-700">Wnioskodawca: {{ $archiveRequest->requester?->name }}, {{ $moment($archiveRequest->requested_at) }}. Powód: {{ $archiveRequest->reason }}</p>
        <p class="mt-1 text-xs text-slate-600">Numer wniosku: <span class="break-all font-mono">{{ $archiveRequest->uuid }}</span></p>
        @if($archiveRequest->requested_by === $userId || !$mayDecide || !$canManage)
        <p class="mt-3 text-slate-700">Wniosek zatwierdza albo odrzuca inna uprawniona osoba: {{ $others($archiveRequest->requested_by) ?: 'dodaj ją w zespole badania' }}.</p>
        @else
        <form class="mt-4 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('study-archive-requests.approve', $archiveRequest) }}">@csrf
            <div><label for="archive-attestation">Oświadczenie po sprawdzeniu eksportu i kopii</label><input id="archive-attestation" name="attestation" value="{{ old('attestation') }}" minlength="20" maxlength="4000" placeholder="Sprawdzono eksport i potwierdzenie archiwum" required></div>
            <div><label for="archive-approval-password">Hasło</label><input id="archive-approval-password" name="password" type="password" autocomplete="current-password" required></div>
            <button class="btn-primary self-end" type="submit">Zarchiwizuj badanie</button>
        </form>
        <p class="mt-2 text-xs text-slate-600">Archiwizacji nie można cofnąć.</p>
        @php($rejecting = old('screen_form') === 'reject')
        <details class="mt-4 border-t border-amber-200 pt-4" @if($rejecting) open @endif><summary class="cursor-pointer font-semibold text-ink">Wniosek jest błędny? Odrzuć go</summary>
            <p class="mt-2 max-w-3xl text-slate-700">Odrzucony wniosek zostaje w historii badania. Po odrzuceniu można przygotować nowy.</p>
            <form class="mt-4 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('study-archive-requests.reject', $archiveRequest) }}">@csrf<input type="hidden" name="screen_form" value="reject">
                <div><label for="archive-rejection-reason">Powód odrzucenia</label><input id="archive-rejection-reason" name="reason" value="{{ $rejecting ? old('reason') : '' }}" minlength="10" maxlength="4000" required></div>
                <div><label for="archive-rejection-password">Hasło</label><input id="archive-rejection-password" name="password" type="password" autocomplete="current-password" required></div>
                <button class="btn-secondary self-end" type="submit">Odrzuć wniosek</button>
            </form>
        </details>
        @endif
    </div>
    @endif
    @endif

    @if($rejectedRequests->count() > ($archiveRequest ? 0 : 1))
    <details class="mt-5 border-t border-slate-100 pt-5 text-sm"><summary class="cursor-pointer font-semibold text-ink">Odrzucone wnioski ({{ $rejectedRequests->count() }})</summary>
        <ul class="mt-3 divide-y divide-slate-100">
            @foreach($rejectedRequests as $rejection)
            <li class="py-3"><p>Wniosek: {{ $rejection->requester?->name }}, {{ $moment($rejection->requested_at) }}. {{ $rejection->reason }}</p><p class="mt-1">Odrzucenie: {{ $rejection->rejecter?->name }}, {{ $moment($rejection->rejected_at) }}. {{ $rejection->rejection_reason }}</p><p class="mt-1 text-xs text-slate-600">Numer wniosku: <span class="break-all font-mono">{{ $rejection->uuid }}</span></p></li>
            @endforeach
        </ul>
    </details>
    @endif
</section>

<section class="card mt-6" id="kopie" aria-labelledby="archive-copies">
    <div class="card-body"><h2 class="section-title" id="archive-copies">Kopie w archiwum</h2><p class="mt-1 max-w-3xl text-sm text-slate-600">Suma kontrolna dowodzi, że kopia jest taka sama jak eksport. To, że kopii nie da się zmienić ani usunąć, zapewnia archiwum, a potwierdza podpisem osoba, która je prowadzi.</p></div>
    @forelse($checkpoints as $checkpoint)
    <article class="border-t border-slate-100 px-5 py-5 text-sm sm:px-6" id="kopia-{{ $checkpoint->id }}">
        <div class="flex flex-wrap items-center gap-3"><h3 class="font-semibold text-ink">{{ $labels::exportType($checkpoint->clinicalExport->export_type) }} z {{ $moment($checkpoint->clinicalExport->completed_at) }}</h3><span class="{{ $checkpoint->status === 'worm_evidence_recorded' ? 'badge-green' : 'badge-amber' }}">{{ $labels::status($checkpoint->status) }}</span>@if($checkpoint->legal_hold)<span class="badge-amber">Blokada usunięcia</span>@endif</div>
        @if($closed && !$archived && !in_array($checkpoint->clinical_export_id, $fittingExportIds, true))<p class="mt-2 text-slate-600">Ta kopia nie wystarczy do archiwizacji badania, bo nie pochodzi z eksportu całego badania utworzonego po zamknięciu.</p>@endif
        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
            <div><dt class="text-slate-500">Zapis w archiwum</dt><dd>{{ $checkpoint->creator?->name }}, {{ $moment($checkpoint->created_at) }}</dd></div>
            <div><dt class="text-slate-500">{{ $checkpoint->verified_at ? 'Potwierdzenie' : 'Wymagana blokada co najmniej do' }}</dt><dd>{{ $checkpoint->verified_at ? $checkpoint->verifier?->name.', '.$moment($checkpoint->verified_at) : $checkpoint->retention_until?->format('Y-m-d') }}</dd></div>
            @if($checkpoint->verified_at)
            <div><dt class="text-slate-500">Archiwum i numer potwierdzenia</dt><dd class="break-all">{{ $checkpoint->worm_provider }}, {{ $checkpoint->provider_receipt_id }}</dd></div>
            <div><dt class="text-slate-500">Kopia zablokowana do</dt><dd>{{ $checkpoint->retention_until?->format('Y-m-d') }}</dd></div>
            @endif
            @if($canExport)<div class="sm:col-span-2"><dt class="text-slate-500">Plik w archiwum ({{ $checkpoint->storage_disk }})</dt><dd class="break-all font-mono text-xs">{{ $checkpoint->object_key }}</dd></div>@endif
            <div class="sm:col-span-2"><dt class="text-slate-500">Suma kontrolna SHA-256</dt><dd class="break-all font-mono text-xs">{{ $checkpoint->artifact_sha256 }}</dd></div>
        </dl>
        @if($checkpoint->status === 'pending_worm_evidence')
            @if($checkpoint->created_by === $userId)
            <p class="mt-4 text-slate-700">Kopię potwierdza inna osoba niż ta, która ją zapisała: {{ $others($checkpoint->created_by) ?: 'dodaj ją w zespole badania' }}.</p>
            @elseif(!$archiveConfigured)
            <p class="mt-4 text-slate-700">Kopię potwierdzisz, gdy administrator serwera ustawi archiwum.</p>
            @elseif($canExport)
            @php($old = fn (string $field, ?string $default = '') => (int) old('checkpoint') === $checkpoint->id ? old($field) : $default)
            <form class="mt-5 space-y-5 rounded-xl border border-slate-200 p-4" method="post" action="{{ route('archive-checkpoints.worm-evidence', $checkpoint) }}">@csrf
                <input type="hidden" name="checkpoint" value="{{ $checkpoint->id }}"><input type="hidden" name="worm_provider" value="{{ config('clinic.archive.provider_id') }}"><input type="hidden" name="object_lock_mode" value="COMPLIANCE">
                <fieldset class="space-y-4"><legend class="font-semibold text-ink">1. Sprawdź plik w archiwum</legend>
                    <p class="text-slate-600">Otwórz plik w archiwum „{{ config('clinic.archive.provider_id') }}”. Musi mieć włączoną blokadę zmian w trybie COMPLIANCE. Przepisz stamtąd wersję pliku i datę blokady. Numer potwierdzenia nadaje osoba, która prowadzi archiwum.</p>
                    <div class="grid gap-4 lg:grid-cols-3">
                        <div><label for="worm-version-{{ $checkpoint->id }}">Wersja pliku w archiwum</label><input id="worm-version-{{ $checkpoint->id }}" name="object_version_id" value="{{ $old('object_version_id') }}" required maxlength="500"></div>
                        <div><label for="worm-receipt-{{ $checkpoint->id }}">Numer potwierdzenia</label><input id="worm-receipt-{{ $checkpoint->id }}" name="provider_receipt_id" value="{{ $old('provider_receipt_id') }}" required maxlength="500"></div>
                        <div><label for="worm-retention-{{ $checkpoint->id }}">Ostatni dzień blokady</label><input id="worm-retention-{{ $checkpoint->id }}" name="retention_until" type="date" value="{{ $old('retention_until', $checkpoint->retention_until?->format('Y-m-d')) }}" min="{{ $checkpoint->retention_until?->format('Y-m-d') }}" required></div>
                    </div>
                    <button class="btn-secondary" type="submit" formaction="{{ route('archive-checkpoints.receipt-document', $checkpoint) }}" formnovalidate>Pobierz plik do podpisu</button>
                </fieldset>
                <fieldset class="space-y-4"><legend class="font-semibold text-ink">2. Wklej podpis</legend>
                    <p class="text-slate-600">Pobrany plik podpisuje kluczem archiwum osoba, która je prowadzi. Nie zmieniaj potem danych z kroku 1, bo podpis przestanie pasować.</p>
                    <div><label for="worm-signature-{{ $checkpoint->id }}">Podpis Ed25519 zapisany w base64</label><textarea class="font-mono text-xs" id="worm-signature-{{ $checkpoint->id }}" name="provider_signature" rows="3" required maxlength="1000">{{ $old('provider_signature') }}</textarea></div>
                    <div class="grid gap-4 lg:grid-cols-[1fr_auto]"><div><label for="worm-password-{{ $checkpoint->id }}">Hasło</label><input id="worm-password-{{ $checkpoint->id }}" name="password" type="password" required autocomplete="current-password"></div><button class="btn-primary self-end" type="submit">Potwierdź kopię</button></div>
                </fieldset>
            </form>
            @endif
        @endif
    </article>
    @empty
    <p class="border-t border-slate-100 px-5 py-5 text-sm text-slate-600 sm:px-6">Nie ma jeszcze żadnej kopii.</p>
    @endforelse
    @if($canExport && $archivePolicy?->status === 'approved' && $otherExports->isNotEmpty())
    <details class="border-t border-slate-100 px-5 py-5 sm:px-6"><summary class="cursor-pointer text-sm font-semibold text-ink">Zapisz w archiwum inny eksport</summary>
        <form class="mt-4 grid gap-4 lg:grid-cols-[1fr_auto]" method="post" action="{{ route('studies.archive-checkpoints.store', $study) }}">@csrf
            <div><label for="archive-export">Eksport</label><select id="archive-export" name="clinical_export_id" required>@foreach($otherExports as $export)<option value="{{ $export->id }}">{{ $labels::exportType($export->export_type) }}, {{ $moment($export->completed_at) }}{{ $closed && !in_array($export->id, $fittingExportIds, true) ? ' (nie wystarczy do archiwizacji badania)' : '' }}</option>@endforeach</select></div>
            <button class="btn-secondary self-end" type="submit">Zapisz w archiwum</button>
        </form>
    </details>
    @endif
</section>

<section class="card mt-6 overflow-hidden" id="okres" aria-labelledby="retention-policies">
    <div class="card-body"><h2 class="section-title" id="retention-policies">Okres przechowywania</h2><p class="mt-1 max-w-3xl text-sm text-slate-600">Okres wynika z protokołu, umowy i przepisów. Zapisuje go jedna osoba, a zatwierdza druga. Zatwierdzonego okresu nie można zmienić.</p></div>
    @if($policies->isNotEmpty())
    <ul class="divide-y divide-slate-100 border-t border-slate-100 text-sm">
        @foreach($policies as $policy)
        <li class="px-5 py-4 sm:px-6">
            <div class="flex flex-wrap items-center gap-3"><h3 class="font-semibold text-ink">{{ $labels::recordClass($policy->record_class) }}</h3><span class="{{ $policy->status === 'approved' ? 'badge-green' : 'badge-amber' }}">{{ $policy->status === 'approved' ? 'Zatwierdzony' : 'Czeka na zatwierdzenie' }}</span></div>
            <p class="mt-1 text-slate-600">Okres w latach: {{ $policy->retention_years }}. Po jego upływie: {{ $policy->disposition_action === 'permanent_archive' ? 'archiwum trwałe' : 'przegląd i kontrolowane zniszczenie' }}.</p>
            @if($policy->status === 'draft' && $canManage)
                @if($policy->created_by === $userId)<p class="mt-2 text-slate-700">Zatwierdza inna osoba niż ta, która zapisała okres.</p>
                @else<form class="mt-3 flex max-w-md items-end gap-3" method="post" action="{{ route('retention-policies.approve', $policy) }}">@csrf<div class="min-w-0 flex-1"><label for="policy-password-{{ $policy->id }}">Hasło</label><input id="policy-password-{{ $policy->id }}" name="password" type="password" required autocomplete="current-password"></div><button class="btn-primary shrink-0" type="submit" aria-label="Zatwierdź okres: {{ $labels::recordClass($policy->record_class) }}">Zatwierdź</button></form>@endif
            @endif
        </li>
        @endforeach
    </ul>
    @endif
    @if($canManage && $openClasses->isNotEmpty())
    <form class="card-body grid gap-4 border-t border-slate-100 lg:grid-cols-[1.4fr_1fr_1.4fr_auto]" method="post" action="{{ route('studies.retention-policies.store', $study) }}">@csrf<input type="hidden" name="worm_required" value="1">
        <div><label for="record-class">Rodzaj danych</label><select id="record-class" name="record_class" required>@foreach($openClasses as $class => $label)<option value="{{ $class }}" @selected(old('record_class') === $class)>{{ $label }}</option>@endforeach</select></div>
        <div><label for="retention-years">Okres w latach</label><input id="retention-years" name="retention_years" type="number" min="1" max="50" value="{{ old('retention_years', 25) }}" required></div>
        <div><label for="disposition-action">Po upływie okresu</label><select id="disposition-action" name="disposition_action" required><option value="review_then_destroy">Przegląd i kontrolowane zniszczenie</option><option value="permanent_archive" @selected(old('disposition_action') === 'permanent_archive')>Archiwum trwałe</option></select></div>
        <button class="btn-primary self-end" type="submit">Zapisz okres</button>
    </form>
    @endif
</section>

<section class="card mt-6 overflow-hidden" id="blokady" aria-labelledby="legal-holds">
    <div class="card-body"><h2 class="section-title" id="legal-holds">Blokada usunięcia danych</h2><p class="mt-1 max-w-3xl text-sm text-slate-600">Włącz ją, gdy dane są potrzebne w kontroli, postępowaniu albo wymaga tego prawo. Dopóki trwa, danych nie można usunąć nawet po upływie okresu przechowywania.</p></div>
    @if($holds->isNotEmpty())
    <ul class="divide-y divide-slate-100 border-t border-slate-100 text-sm">
        @foreach($holds as $hold)
        <li class="px-5 py-4 sm:px-6">
            <div class="flex flex-wrap items-center gap-3"><h3 class="break-all font-semibold text-ink">{{ ['study' => 'Całe badanie', 'subject' => 'Uczestnik', 'entity' => 'Wskazany rekord'][$hold->scope_type] ?? $hold->scope_type }}{{ $hold->scope_id ? ': '.($hold->subject?->subject_key ?? $hold->scope_id) : '' }}</h3><span class="{{ $hold->status === 'active' ? 'badge-amber' : 'badge-slate' }}">{{ $hold->status === 'active' ? 'Włączona' : 'Zwolniona' }}</span></div>
            <p class="mt-1 max-w-3xl text-slate-600">Od {{ $moment($hold->placed_at) }}. {{ $hold->reason }}</p>
            @if($hold->status !== 'active')<p class="mt-1 max-w-3xl text-slate-600">Zwolnienie {{ $moment($hold->released_at) }}. {{ $hold->release_reason }}</p>
            @elseif($canExport && $hold->placed_by === $userId)<p class="mt-2 text-slate-700">Zwalnia ją inna osoba niż ta, która ją włączyła.</p>
            @elseif($canExport)<form class="mt-3 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('legal-holds.release', $hold) }}">@csrf<div><label for="hold-release-reason-{{ $hold->id }}">Powód zwolnienia</label><input id="hold-release-reason-{{ $hold->id }}" name="reason" required minlength="10" maxlength="4000"></div><div><label for="hold-password-{{ $hold->id }}">Hasło</label><input id="hold-password-{{ $hold->id }}" name="password" type="password" required autocomplete="current-password"></div><button class="btn-secondary self-end" type="submit">Zwolnij blokadę</button></form>@endif
        </li>
        @endforeach
    </ul>
    @endif
    @if($canExport)
    <details class="border-t border-slate-100 px-5 py-5 sm:px-6" @if(old('screen_form') === 'hold') open @endif><summary class="cursor-pointer text-sm font-semibold text-ink">Włącz blokadę usunięcia</summary>
        <form class="mt-4 grid gap-4 lg:grid-cols-2" method="post" action="{{ route('studies.legal-holds.store', $study) }}">@csrf<input type="hidden" name="screen_form" value="hold">
            <div><label for="hold-scope">Zakres</label><select id="hold-scope" name="scope_type" required>@foreach(['study' => 'Całe badanie', 'subject' => 'Uczestnik', 'entity' => 'Wskazany rekord'] as $scope => $label)<option value="{{ $scope }}" @selected(old('scope_type') === $scope)>{{ $label }}</option>@endforeach</select></div>
            <div><label for="hold-scope-id">Numer uczestnika lub rekordu</label><input id="hold-scope-id" name="scope_id" value="{{ old('scope_id') }}" maxlength="255" aria-describedby="hold-scope-help"><p class="mt-1 text-xs text-slate-500" id="hold-scope-help">Dla całego badania zostaw puste.</p></div>
            <div class="lg:col-span-2"><label for="hold-reason">Uzasadnienie</label><textarea id="hold-reason" name="reason" minlength="10" required>{{ old('screen_form') === 'hold' ? old('reason') : '' }}</textarea></div>
            <div><button class="btn-danger" type="submit">Włącz blokadę</button></div>
        </form>
    </details>
    @endif
</section>
@endsection
