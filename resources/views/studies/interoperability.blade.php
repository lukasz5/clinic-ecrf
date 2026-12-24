@extends('layouts.app')
@section('title', 'Interoperacyjność · '.$study->code)
@section('content')
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div>
        <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
        <div class="eyebrow mt-5">HL7 / FHIR / ODM</div>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Interoperacyjność i uzgadnianie danych</h1>
        <p class="mt-2 max-w-3xl text-sm text-slate-500">Każda wiadomość trafia najpierw do szyfrowanego obszaru pośredniego. Zapis do eCRF wymaga zatwierdzonej wersji mapowania, wskazania uczestnika i jawnej decyzji uprawnionej osoby.</p>
    </div>
    <span class="badge-amber">Brak automatycznego zapisu do eCRF</span>
</div>

<div class="mt-7 grid gap-7 xl:grid-cols-2">
    <section class="card" aria-labelledby="mapping-create-heading">
        <div class="card-body">
            <h2 id="mapping-create-heading" class="section-title">Nowa wersja mapowania</h2>
            <p class="mt-1 text-sm text-slate-500">Wyrażenia używają bezpiecznej ścieżki <code>payload.*</code> albo <code>normalized.*</code>. Zatwierdzenie wykonuje inna osoba.</p>
            <form class="mt-5 grid-form" method="post" action="{{ route('studies.clinical-mappings.store', $study) }}">
                @csrf
                <div><label for="mapping-integration">Integracja</label><select id="mapping-integration" name="clinical_integration_id" required>@foreach($study->integrations as $integration)<option value="{{ $integration->id }}">{{ $integration->name }} · {{ $integration->type }}</option>@endforeach</select></div>
                <div><label for="mapping-form">Wersja eCRF</label><select id="mapping-form" name="crf_form_id" required>@foreach($study->forms as $form)<option value="{{ $form->id }}">{{ $form->code }} v{{ $form->version }}</option>@endforeach</select></div>
                <div><label for="mapping-name">Nazwa mapowania</label><input id="mapping-name" name="name" required maxlength="255" placeholder="Hemoglobina z LIS"></div>
                <div><label for="mapping-standard">Standard źródłowy</label><select id="mapping-standard" name="source_standard" required><option value="fhir_r4">FHIR R4</option><option value="hl7_v2">HL7 v2</option><option value="cdisc_odm_1_3_2">CDISC ODM 1.3.2</option><option value="cdisc_odm_2_0">CDISC ODM 2.0</option></select></div>
                <div class="md:col-span-2"><label for="mapping-profile">Profil źródłowy, opcjonalnie</label><input id="mapping-profile" name="source_profile" type="url" maxlength="500" placeholder="https://example.org/fhir/StructureDefinition/lab-observation"></div>
                <div><label for="mapping-source">Ścieżka źródłowa</label><input id="mapping-source" name="source_expression" required maxlength="1000" placeholder="normalized.observations.0.value"></div>
                <div><label for="mapping-target">Pole docelowe eCRF</label><input id="mapping-target" name="target_field_path" required maxlength="500" placeholder="labs.hgb"></div>
                <div class="md:col-span-2"><label for="mapping-transform">Transformacja JSON</label><textarea id="mapping-transform" name="transform_definition" spellcheck="false" placeholder='{"type":"number","scale":1,"offset":0}'></textarea></div>
                <div class="md:col-span-2"><button class="btn-primary" type="submit" @disabled($study->integrations->isEmpty() || $study->forms->isEmpty())>Utwórz wersję roboczą</button></div>
            </form>
        </div>
    </section>

    <section class="card" aria-labelledby="reconciliation-create-heading">
        <div class="card-body">
            <h2 id="reconciliation-create-heading" class="section-title">Utwórz pozycję do uzgodnienia</h2>
            <p class="mt-1 text-sm text-slate-500">Nie można użyć wiadomości z kwarantanny ani roboczych wersji mapowania.</p>
            <form class="mt-5 space-y-4" method="post" action="{{ route('studies.reconciliations.store', $study) }}">
                @csrf
                <div><label for="reconciliation-message">Wiadomość źródłowa</label><select id="reconciliation-message" name="inbound_clinical_message_id" required>@foreach($messages->where('status', 'received') as $message)<option value="{{ $message->id }}">{{ $message->uuid }} · {{ $message->transport }} · {{ $message->message_type ?? $message->fhir_resource_type }}</option>@endforeach</select></div>
                <div><label for="reconciliation-mapping">Zatwierdzone mapowanie</label><select id="reconciliation-mapping" name="clinical_mapping_version_id" required>@foreach($mappings->where('status', 'approved') as $mapping)<option value="{{ $mapping->id }}">{{ $mapping->name }} v{{ $mapping->version }} → {{ $mapping->form->code }}.{{ $mapping->target_field_path }}</option>@endforeach</select></div>
                <div><label for="reconciliation-instance">Uczestnik, wizyta i eCRF</label><select id="reconciliation-instance" name="crf_form_instance_id" required>@foreach($instances as $instance)<option value="{{ $instance->id }}">{{ $instance->visit->subject->subject_key }} · {{ $instance->visit->code }} · {{ $instance->form->code }} v{{ $instance->form->version }} · rewizja {{ $instance->revision }}</option>@endforeach</select></div>
                <button class="btn-primary" type="submit">Dodaj do listy zadań</button>
            </form>
        </div>
    </section>
</div>

<section class="card mt-7 overflow-hidden" aria-labelledby="mapping-list-heading">
    <div class="card-body"><h2 id="mapping-list-heading" class="section-title">Rejestr wersji mapowań</h2></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Nazwa / wersja</th><th>Źródło</th><th>Cel</th><th>Status</th><th>SHA-256 / decyzja</th></tr></thead><tbody>
    @forelse($mappings as $mapping)
        <tr>
            <td>{{ $mapping->name }} v{{ $mapping->version }}</td>
            <td>{{ $mapping->source_standard }}<div class="font-mono text-[10px] text-slate-500">{{ $mapping->source_expression }}</div></td>
            <td>{{ $mapping->form->code }} v{{ $mapping->form->version }}<div class="font-mono text-[10px] text-slate-500">{{ $mapping->target_field_path }}</div></td>
            <td><span class="{{ $mapping->status === 'approved' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($mapping->status) }}</span></td>
            <td><div class="font-mono text-[10px]">{{ substr($mapping->definition_sha256, 0, 20) }}…</div>@if($mapping->status === 'draft')<form class="mt-2 flex gap-2" method="post" action="{{ route('clinical-mappings.approve', $mapping) }}">@csrf<label class="sr-only" for="mapping-password-{{ $mapping->id }}">Hasło do zatwierdzenia mapowania {{ $mapping->name }}</label><input id="mapping-password-{{ $mapping->id }}" name="password" type="password" required autocomplete="current-password" placeholder="Hasło niezależnego zatwierdzającego"><button class="btn-secondary" type="submit">Zatwierdź</button></form>@endif</td>
        </tr>
    @empty<tr><td colspan="5" class="py-10 text-center text-slate-500">Brak mapowań.</td></tr>@endforelse
    </tbody></table></div>
</section>

<section class="card mt-7 overflow-hidden" aria-labelledby="message-list-heading">
    <div class="card-body"><h2 id="message-list-heading" class="section-title">Wiadomości w obszarze pośrednim</h2><p class="mt-1 text-sm text-slate-500">Widok nie ujawnia treści klinicznej ani identyfikatorów. Pokazuje wyłącznie metadane i sumy kontrolne.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Czas / transport</th><th>Typ / profil</th><th>Status</th><th>Walidacja</th><th>SHA-256</th></tr></thead><tbody>
    @forelse($messages as $message)<tr><td>{{ \App\Support\ClinicTime::show($message->received_at, null, 'Y-m-d H:i:s') }}<div class="text-xs text-slate-500">{{ $message->transport }}</div></td><td>{{ $message->message_type ?? $message->fhir_resource_type }}<div class="max-w-md truncate text-xs text-slate-500">{{ $message->declared_profile }}</div></td><td><span class="{{ $message->status === 'received' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($message->status) }}</span></td><td>{{ \App\Support\ClinicalLabels::status($message->validation_status) }}@if(count($message->validation_errors ?? []))<div class="text-xs text-red-700">{{ count($message->validation_errors) }} problemów</div>@endif</td><td class="font-mono text-[10px]">{{ substr($message->payload_sha256, 0, 20) }}…</td></tr>
    @empty<tr><td colspan="5" class="py-10 text-center text-slate-500">Brak wiadomości.</td></tr>@endforelse
    </tbody></table></div>
</section>

<section class="card mt-7 overflow-hidden" aria-labelledby="reconciliation-list-heading">
    <div class="card-body"><h2 id="reconciliation-list-heading" class="section-title">Lista zadań uzgadniania danych</h2></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Uczestnik / cel</th><th>Źródło</th><th>Status</th><th>Decyzja człowieka</th></tr></thead><tbody>
    @forelse($reconciliations as $item)
        <tr><td>{{ $item->subject?->subject_key }}<div class="font-mono text-[10px] text-slate-500">{{ $item->target_field_path }} · rewizja {{ $item->expected_crf_revision }}</div></td><td class="font-mono text-[10px]">{{ substr($item->source_value_sha256, 0, 20) }}…</td><td><span class="{{ $item->status === 'applied' ? 'badge-green' : ($item->status === 'exception' ? 'badge-amber' : 'badge-slate') }}">{{ \App\Support\ClinicalLabels::status($item->status) }}</span>@if(count($item->discrepancies ?? []))<div class="text-xs text-red-700">Wymaga wyjaśnienia</div>@endif</td><td>@if(in_array($item->status, ['pending', 'exception'], true))<div class="grid gap-2 lg:grid-cols-2">@if($item->status === 'pending')<form method="post" action="{{ route('clinical-reconciliations.apply', $item) }}">@csrf<label for="apply-reason-{{ $item->id }}">Powód zastosowania</label><textarea id="apply-reason-{{ $item->id }}" name="reason" required minlength="10"></textarea><button class="btn-primary mt-2" type="submit">Zastosuj do eCRF</button></form>@endif<form method="post" action="{{ route('clinical-reconciliations.reject', $item) }}">@csrf<label for="reject-reason-{{ $item->id }}">Powód odrzucenia</label><textarea id="reject-reason-{{ $item->id }}" name="reason" required minlength="10"></textarea><button class="btn-secondary mt-2" type="submit">Odrzuć</button></form></div>@else<span class="text-xs text-slate-500">{{ \App\Support\ClinicTime::show($item->reviewed_at) }}</span>@endif</td></tr>
    @empty<tr><td colspan="4" class="py-10 text-center text-slate-500">Brak pozycji do uzgodnienia.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endsection
