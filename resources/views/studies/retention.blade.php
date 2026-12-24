@extends('layouts.app')
@section('title', 'Retencja i archiwum · '.$study->code)
@section('content')
<div>
    <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
    <div class="eyebrow mt-5">Gotowość do kontroli</div>
    <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Przechowywanie i archiwizacja danych</h1>
    <p class="mt-2 max-w-3xl text-sm text-slate-500">Ustal okres przechowywania danych, zabezpiecz wskazane rekordy przed usunięciem i potwierdź niezmienność kopii archiwalnej.</p>
</div>

<div class="mt-7 grid gap-7 xl:grid-cols-3">
    <section class="card"><div class="card-body"><h2 class="section-title">Polityka retencji</h2><form class="mt-5 space-y-4" method="post" action="{{ route('studies.retention-policies.store', $study) }}">@csrf
        <div><label for="record-class">Rodzaj danych</label><select id="record-class" name="record_class" required><option value="clinical_data_archive">Dane kliniczne i archiwum</option><option value="audit_evidence">Historia zmian i operacji</option><option value="essential_documents">Dokumenty istotne</option><option value="integration_evidence">Dowody działania integracji</option><option value="safety_records">Dane dotyczące bezpieczeństwa</option></select></div>
        <div><label for="retention-years">Okres w latach</label><input id="retention-years" name="retention_years" type="number" min="1" max="50" value="25" required></div>
        <div><label for="disposition-action">Dyspozycja po okresie</label><select id="disposition-action" name="disposition_action" required><option value="review_then_destroy">Przegląd i kontrolowane zniszczenie</option><option value="permanent_archive">Archiwum trwałe</option></select></div>
        <input type="hidden" name="worm_required" value="1"><button class="btn-primary" type="submit">Zapisz wersję roboczą</button>
    </form></div></section>

    <section class="card"><div class="card-body"><h2 class="section-title">Blokada usunięcia danych</h2><p class="mt-1 text-sm text-slate-500">Zabezpiecz dane objęte postępowaniem, kontrolą lub innym obowiązkiem prawnym.</p><form class="mt-5 space-y-4" method="post" action="{{ route('studies.legal-holds.store', $study) }}">@csrf
        <div><label for="hold-scope">Zakres</label><select id="hold-scope" name="scope_type" required><option value="study">Całe badanie</option><option value="subject">Uczestnik</option><option value="entity">Wskazany rekord</option></select></div>
        <div><label for="hold-scope-id">Identyfikator zakresu, opcjonalnie</label><input id="hold-scope-id" name="scope_id" maxlength="255"></div>
        <div><label for="hold-reason">Uzasadnienie</label><textarea id="hold-reason" name="reason" minlength="10" required></textarea></div>
        <button class="btn-danger" type="submit">Włącz blokadę</button>
    </form></div></section>

    <section class="card"><div class="card-body"><h2 class="section-title">Nowa kopia archiwalna</h2><form class="mt-5 space-y-4" method="post" action="{{ route('studies.archive-checkpoints.store', $study) }}">@csrf
        <div><label for="archive-export">Zakończony eksport</label><select id="archive-export" name="clinical_export_id" required>@foreach($exports as $export)<option value="{{ $export->id }}">{{ $export->uuid }} · {{ $export->export_type }} · {{ \App\Support\ClinicTime::show($export->completed_at) }}</option>@endforeach</select></div>
        <button class="btn-primary" type="submit" @disabled($exports->isEmpty())>Skopiuj i zweryfikuj</button>
    </form><p class="mt-3 text-xs text-slate-500">W środowisku produkcyjnym archiwum musi znajdować się w repozytorium niezależnym od aplikacji. Suma kontrolna potwierdza spójność pliku, ale nie zastępuje blokady zmian po stronie dostawcy.</p></div></section>
</div>

<section class="card mt-7 overflow-hidden"><div class="card-body"><h2 class="section-title">Zatwierdzone i robocze polityki</h2></div><div class="overflow-x-auto"><table><thead><tr><th>Klasa</th><th>Okres</th><th>WORM</th><th>Status / decyzja</th></tr></thead><tbody>
@forelse($policies as $policy)<tr><td>{{ ['clinical_data_archive' => 'Dane kliniczne i archiwum', 'audit_evidence' => 'Historia zmian i operacji', 'essential_documents' => 'Dokumenty istotne', 'integration_evidence' => 'Dowody działania integracji', 'safety_records' => 'Dane dotyczące bezpieczeństwa'][$policy->record_class] ?? $policy->record_class }}</td><td>{{ $policy->retention_years }} lat</td><td>{{ $policy->worm_required ? 'wymagany' : 'nie' }}</td><td><span class="{{ $policy->status === 'approved' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($policy->status) }}</span>@if($policy->status === 'draft')<form class="mt-2 flex gap-2" method="post" action="{{ route('retention-policies.approve', $policy) }}">@csrf<label class="sr-only" for="policy-password-{{ $policy->id }}">Hasło zatwierdzającego politykę {{ $policy->record_class }}</label><input id="policy-password-{{ $policy->id }}" name="password" type="password" required autocomplete="current-password" placeholder="Hasło niezależnego użytkownika"><button class="btn-secondary" type="submit">Zatwierdź</button></form>@endif</td></tr>
@empty<tr><td colspan="4" class="py-10 text-center text-slate-500">Brak polityk.</td></tr>@endforelse
</tbody></table></div></section>

<section class="card mt-7 overflow-hidden"><div class="card-body"><h2 class="section-title">Blokady usunięcia danych</h2></div><div class="overflow-x-auto"><table><thead><tr><th>Zakres</th><th>Włączono</th><th>Status</th><th>Zwolnienie</th></tr></thead><tbody>
@forelse($holds as $hold)<tr><td>{{ ['study' => 'Całe badanie', 'subject' => 'Uczestnik', 'entity' => 'Wskazany rekord'][$hold->scope_type] ?? $hold->scope_type }} · {{ $hold->scope_id ?: 'cały zakres' }}</td><td>{{ \App\Support\ClinicTime::show($hold->placed_at) }}</td><td><span class="{{ $hold->status === 'active' ? 'badge-amber' : 'badge-slate' }}">{{ \App\Support\ClinicalLabels::status($hold->status) }}</span></td><td>@if($hold->status === 'active')<form class="grid gap-2 md:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('legal-holds.release', $hold) }}">@csrf<label class="sr-only" for="hold-password-{{ $hold->id }}">Hasło niezależnego użytkownika</label><input id="hold-password-{{ $hold->id }}" name="password" type="password" required autocomplete="current-password" placeholder="Hasło"><label class="sr-only" for="hold-release-reason-{{ $hold->id }}">Powód zwolnienia</label><input id="hold-release-reason-{{ $hold->id }}" name="reason" required minlength="10" placeholder="Powód zwolnienia"><button class="btn-secondary" type="submit">Zwolnij</button></form>@else{{ \App\Support\ClinicTime::show($hold->released_at) }}@endif</td></tr>
@empty<tr><td colspan="4" class="py-10 text-center text-slate-500">Brak blokad.</td></tr>@endforelse
</tbody></table></div></section>

<section class="card mt-7 overflow-hidden"><div class="card-body"><h2 class="section-title">Kopie archiwalne</h2><p class="mt-1 text-sm text-slate-500">Potwierdzenie niezmienności zapisuje niezależna osoba na podstawie danych od dostawcy repozytorium.</p></div><div class="overflow-x-auto"><table><thead><tr><th>Eksport i suma kontrolna</th><th>Repozytorium</th><th>Status</th><th>Potwierdzenie niezmienności</th></tr></thead><tbody>
@forelse($checkpoints as $checkpoint)<tr><td>{{ $checkpoint->clinicalExport?->uuid }}<div class="font-mono text-[10px]">{{ substr($checkpoint->artifact_sha256, 0, 20) }}…</div></td><td>{{ $checkpoint->storage_disk }}<div class="font-mono text-[10px] text-slate-500">{{ hash('sha256', $checkpoint->object_key) }}</div></td><td><span class="{{ $checkpoint->status === 'worm_evidence_recorded' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($checkpoint->status) }}</span>@if($checkpoint->legal_hold)<div class="text-xs font-semibold text-red-700">BLOKADA USUNIĘCIA</div>@endif</td><td>@if($checkpoint->status === 'pending_worm_evidence')<form class="grid gap-2" method="post" action="{{ route('archive-checkpoints.worm-evidence', $checkpoint) }}">@csrf<label for="worm-provider-{{ $checkpoint->id }}">Dostawca</label><input id="worm-provider-{{ $checkpoint->id }}" name="worm_provider" required maxlength="120"><label for="worm-version-{{ $checkpoint->id }}">Identyfikator wersji obiektu</label><input id="worm-version-{{ $checkpoint->id }}" name="object_version_id" required maxlength="500"><label for="worm-receipt-{{ $checkpoint->id }}">Identyfikator receipt</label><input id="worm-receipt-{{ $checkpoint->id }}" name="provider_receipt_id" required maxlength="500"><label for="worm-signature-{{ $checkpoint->id }}">Podpis Ed25519 receipt (base64)</label><textarea id="worm-signature-{{ $checkpoint->id }}" name="provider_signature" required maxlength="1000"></textarea><label for="worm-mode-{{ $checkpoint->id }}">Tryb blokady zmian</label><select id="worm-mode-{{ $checkpoint->id }}" name="object_lock_mode" required><option>COMPLIANCE</option></select><label for="worm-retention-{{ $checkpoint->id }}">Przechowuj do</label><input id="worm-retention-{{ $checkpoint->id }}" name="retention_until" type="date" required min="{{ now()->addDay()->format('Y-m-d') }}"><label for="worm-password-{{ $checkpoint->id }}">Hasło niezależnego weryfikatora</label><input id="worm-password-{{ $checkpoint->id }}" name="password" type="password" required autocomplete="current-password"><button class="btn-secondary" type="submit">Zweryfikuj podpis i zapisz</button></form>@else<div>{{ $checkpoint->worm_provider }} · {{ $checkpoint->object_lock_mode }}</div><div class="text-xs text-slate-500">do {{ $checkpoint->retention_until?->format('Y-m-d') }}</div><div class="font-mono text-[10px]">receipt {{ $checkpoint->provider_receipt_id }}</div>@endif</td></tr>
@empty<tr><td colspan="4" class="py-10 text-center text-slate-500">Brak kopii archiwalnych.</td></tr>@endforelse
</tbody></table></div></section>

<section class="card mt-7">
    <div class="card-body">
        <h2 class="section-title">Finalizacja lifecycle: Closed → Archived</h2>
        <p class="mt-1 max-w-4xl text-sm text-slate-500">Przejście wymaga eksportu całego badania utworzonego po closeout, bieżącej generacji database lock, zatwierdzonej polityki <code>clinical_data_archive</code> oraz zweryfikowanego podpisu receipt WORM. Maker przygotowuje żądanie, a inna uprawniona osoba zatwierdza je po ponownym uwierzytelnieniu.</p>

        @if($study->status->value === 'archived')
            <div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900">
                Badanie zarchiwizowano {{ \App\Support\ClinicTime::show($study->archived_at) }}. Identyfikator immutable request: {{ $archiveRequests->firstWhere('id', $study->study_archive_request_id)?->uuid }}.
            </div>
        @elseif($pendingArchive = $archiveRequests->firstWhere('status', 'pending'))
            <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4">
                <div class="font-semibold text-ink">Żądanie {{ $pendingArchive->uuid }} oczekuje na niezależnego checkera</div>
                <p class="mt-1 text-xs text-slate-600">Maker: {{ $pendingArchive->requester?->name }} · lock generation {{ $pendingArchive->lock_generation }} · eksport {{ $pendingArchive->clinicalExport?->uuid }}</p>
                @if($pendingArchive->requested_by !== auth()->id())
                    <form class="mt-4 grid gap-3 lg:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('study-archive-requests.approve', $pendingArchive) }}">
                        @csrf
                        <div><label for="archive-attestation-{{ $pendingArchive->id }}">Oświadczenie niezależnego checkera</label><input id="archive-attestation-{{ $pendingArchive->id }}" name="attestation" minlength="20" maxlength="4000" required></div>
                        <div><label for="archive-approval-password-{{ $pendingArchive->id }}">Hasło</label><input id="archive-approval-password-{{ $pendingArchive->id }}" name="password" type="password" autocomplete="current-password" required></div>
                        <button class="btn-primary self-end" type="submit">Zweryfikuj i archiwizuj</button>
                    </form>
                @else
                    <p class="mt-3 text-sm text-amber-900">Własnego żądania nie można zatwierdzić. Wymagana jest druga uprawniona osoba.</p>
                @endif
            </div>
        @elseif($study->status->value === 'closed')
            @php($verifiedCheckpoints = $checkpoints->where('status', 'worm_evidence_recorded'))
            <form class="mt-5 grid gap-4 lg:grid-cols-2" method="post" action="{{ route('studies.archive-requests.store', $study) }}">
                @csrf
                <div><label for="archive-transition-checkpoint">Zweryfikowany checkpoint WORM</label><select id="archive-transition-checkpoint" name="archive_checkpoint_id" required>@foreach($verifiedCheckpoints as $checkpoint)<option value="{{ $checkpoint->id }}">{{ $checkpoint->uuid }} · eksport {{ $checkpoint->clinicalExport?->uuid }}</option>@endforeach</select></div>
                <div><label for="archive-transition-password">Hasło makera</label><input id="archive-transition-password" name="password" type="password" autocomplete="current-password" required></div>
                <div class="lg:col-span-2"><label for="archive-transition-reason">Uzasadnienie archiwizacji</label><textarea id="archive-transition-reason" name="reason" minlength="10" maxlength="4000" required></textarea></div>
                <button class="btn-primary lg:col-span-2" type="submit" @disabled($verifiedCheckpoints->isEmpty())>Przygotuj immutable archive request</button>
            </form>
            @if($verifiedCheckpoints->isEmpty())<p class="mt-3 text-sm text-amber-800">Najpierw utwórz eksport po zamknięciu badania i zweryfikuj provider receipt WORM.</p>@endif
        @else
            <p class="mt-5 text-sm text-slate-500">Finalne archive request można przygotować dopiero po formalnym zamknięciu badania.</p>
        @endif
    </div>
</section>
@endsection
