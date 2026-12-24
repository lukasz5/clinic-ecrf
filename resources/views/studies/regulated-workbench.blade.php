@extends('layouts.app')
@section('title', 'Profile regulowane · '.$study->code)
@section('content')
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div>
        <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
        <div class="eyebrow mt-5">CTR / MDR / IVDR</div>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Panel procesów regulowanych</h1>
        <p class="mt-2 max-w-3xl text-sm text-slate-500">Oddzielne procesy PV, E2B(R3), RTSM, urządzeń i próbek. Każda sekcja wymaga włączenia właściwej funkcji w badaniu, przypisanej roli oraz dodatkowego uprawnienia z ważnym szkoleniem.</p>
    </div>
    <div class="flex flex-col items-end gap-3 text-right">
        <span class="{{ $profile?->status === 'active' ? 'badge-green' : 'badge-amber' }}">Profil {{ $profile?->profile_code ?? 'nie skonfigurowany' }}@if($profile) v{{ $profile->version }}@endif · {{ $profile ? \App\Support\ClinicalLabels::status($profile->status) : 'Zamknięty' }}</span>
        <a class="btn-primary" href="{{ route('regulated-operations.index', $study) }}">Operacyjny worklist B/C/D</a>
        <div class="mt-2 text-xs text-slate-500">Brak automatycznej wysyłki do CTIS, organów nadzoru lub systemu PV.</div>
    </div>
</div>

@if($permissions['manage'])
<div class="mt-7 grid gap-6 xl:grid-cols-2">
    <section class="card card-body">
        <div class="section-title">Konfiguracja profilu</div>
        <p class="mt-1 text-sm text-slate-500">Każda zmiana tworzy nową, niezmienną wersję roboczą. Poprzednia wersja pozostaje aktywna do niezależnej aktywacji następnej.</p>
        <form class="mt-5 space-y-4" method="post" action="{{ route('regulated.profile.configure', $study) }}">
            @csrf
            <div><label for="profile_code">Profil</label><select id="profile_code" name="profile_code" required>@foreach(['A','B','C','D','MIXED'] as $code)<option value="{{ $code }}" @selected($profile?->profile_code === $code)>{{ $code }}</option>@endforeach</select></div>
            <fieldset><legend class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Funkcje</legend><div class="grid gap-2 sm:grid-cols-2">
                @foreach(['ctr_pv' => 'CTR i nadzór nad bezpieczeństwem', 'e2b_r3' => 'Lokalny draft i ledger E2B(R3)', 'rtms' => 'Alokacja FEFO i zaślepienie', 'imp_accountability' => 'Rozliczanie badanego produktu leczniczego', 'mdr' => 'Proces wyrobów medycznych MDR', 'ivdr' => 'Badania działania według IVDR'] as $feature => $label)
                    <label class="flex items-center gap-2 rounded-xl border border-slate-200 p-3 normal-case"><input type="hidden" name="features[{{ $feature }}]" value="0"><input class="size-4 w-auto" type="checkbox" name="features[{{ $feature }}]" value="1" @checked(($profile?->features[$feature] ?? false) === true)><span>{{ $label }}</span></label>
                @endforeach
            </div></fieldset>
            <button class="btn-primary" type="submit">Zapisz wersję roboczą</button>
        </form>
        @if($profile && $profile->status === 'draft')
            <form class="mt-3" method="post" action="{{ route('regulated.profile.activate', $profile) }}">@csrf<button class="btn-secondary" type="submit">Aktywuj niezależnie</button></form>
        @endif
    </section>
    <section class="card card-body">
        <div class="section-title">Dodatkowe uprawnienie do funkcji regulowanej</div>
        <p class="mt-1 text-sm text-slate-500">Wniosek nie zastępuje roli w badaniu. Inna osoba zatwierdza zgodność roli, ośrodka i dowodu szkolenia; zatwierdzający nie może być wnioskodawcą ani użytkownikiem docelowym.</p>
        <form class="mt-5 grid-form" method="post" action="{{ route('regulated.access-grants.store', $study) }}">
            @csrf
            <div><label for="regulated_user_id">Użytkownik</label><select id="regulated_user_id" name="user_id" required>@foreach($memberships->unique('user_id') as $membership)<option value="{{ $membership->user_id }}">{{ $membership->user->name }} · {{ $membership->role->value }}</option>@endforeach</select></div>
            <div><label for="regulated_scope">Zakres</label><select id="regulated_scope" name="scope" required>@foreach(['pv.case','pv.transmit','rtms.blinded','rtms.unblinded','imp.supply','mdr.vigilance','ivdr.laboratory'] as $scope)<option>{{ $scope }}</option>@endforeach</select></div>
            <div><label for="regulated_site_id">Ośrodek</label><select id="regulated_site_id" name="study_site_id"><option value="">Globalny</option>@foreach($memberships->pluck('site')->filter()->unique('id') as $site)<option value="{{ $site->id }}">{{ $site->code }} · {{ $site->name }}</option>@endforeach</select></div>
            <div><label for="regulated_training_evidence">Referencja dowodu szkolenia</label><input id="regulated_training_evidence" name="training_evidence_reference" type="text" minlength="8" maxlength="1000" placeholder="LMS:COURSE-2026:certificate-id" required></div>
            <div><label for="regulated_expires">Wygasa</label><input id="regulated_expires" name="expires_at" type="datetime-local"></div>
            <div class="md:col-span-2"><button class="btn-primary" type="submit">Złóż wniosek o uprawnienie</button></div>
        </form>
    </section>
</div>
@endif

@if($permissions['manage'])
<section class="card mt-7 overflow-hidden">
    <div class="card-body"><div class="section-title">Rejestr dodatkowych uprawnień</div></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Użytkownik</th><th>Zakres</th><th>Ośrodek</th><th>Szkolenie</th><th>Wygasa</th><th>Stan i działanie</th></tr></thead><tbody>
        @forelse($grants as $grant)<tr><td>{{ $grant->user->name }}</td><td class="font-mono text-xs">{{ $grant->scope }}</td><td>{{ $grant->study_site_id ?? 'całe badanie' }}</td><td>{{ \App\Support\ClinicTime::show($grant->training_confirmed_at) ?: 'oczekuje na weryfikację dowodu' }}</td><td>{{ \App\Support\ClinicTime::show($grant->expires_at) ?: 'bez terminu' }}</td><td><span class="{{ $grant->status === 'active' ? 'badge-green' : ($grant->status === 'pending' ? 'badge-amber' : 'badge-slate') }}">{{ $grant->status }}</span>
            @if($grant->status === 'pending')<form class="mt-2 space-y-2" method="post" action="{{ route('regulated.access-grants.approve', $grant) }}">@csrf<input name="password" type="password" autocomplete="current-password" placeholder="Hasło podpisu" required><button class="btn-secondary" type="submit">Zweryfikuj dowód i zatwierdź</button></form>@endif
            @if($grant->status === 'active')<form class="mt-2 space-y-2" method="post" action="{{ route('regulated.access-grants.revoke', $grant) }}">@csrf<input name="password" type="password" autocomplete="current-password" placeholder="Hasło podpisu" required><input name="reason" type="text" minlength="8" maxlength="2000" placeholder="Powód cofnięcia" required><input name="evidence_reference" type="text" minlength="8" maxlength="1000" placeholder="Referencja dowodu" required><button class="btn-secondary" type="submit">Cofnij dostęp</button></form>@endif
            @if(in_array($grant->status, ['active','expired'], true))<form class="mt-2 space-y-2" method="post" action="{{ route('regulated.access-grants.renew', $grant) }}">@csrf<input name="password" type="password" autocomplete="current-password" placeholder="Hasło podpisu" required><input name="reason" type="text" minlength="8" maxlength="2000" placeholder="Powód odnowienia" required><input name="training_evidence_reference" type="text" minlength="8" maxlength="1000" placeholder="Nowy dowód szkolenia" required><input name="expires_at" type="datetime-local"><button class="btn-secondary" type="submit">Utwórz odnowienie</button></form>@endif
        </td></tr>@empty<tr><td colspan="6" class="py-8 text-center text-slate-500">Brak dodatkowych uprawnień.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endif

@if($permissions['pv'])
<section class="card mt-7 overflow-hidden">
    <div class="card-body"><div class="section-title">CTR i PV: AE, SAE oraz AESI</div><p class="mt-1 text-sm text-slate-500">Terminy są wyliczane automatycznie przez wersjonowaną, konserwatywną politykę operacyjną. Sponsor musi ją zwalidować względem protokołu, safety management plan i reguł właściwego organu.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Sprawa</th><th>Klasyfikacja</th><th>Związek i oczekiwalność</th><th>Termin pierwszego zgłoszenia</th><th>Termin uzupełnienia</th><th>Status</th></tr></thead><tbody>
        @forelse($safetyCases as $case)<tr><td>{{ $case->case_number }}</td><td>{{ strtoupper($case->classification) }}</td><td>{{ $case->causality }} / {{ $case->expectedness }}</td><td class="{{ !$case->initial_finalized_at && $case->initial_due_at->isPast() ? 'font-semibold text-red-700' : '' }}">{{ \App\Support\ClinicTime::show($case->initial_due_at) }}</td><td>{{ \App\Support\ClinicTime::show($case->next_follow_up_due_at) ?: 'Nie zaplanowano' }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($case->status) }}</span></td></tr>@empty<tr><td colspan="6" class="py-8 text-center text-slate-500">Brak spraw PV.</td></tr>@endforelse
    </tbody></table></div>
</section>
<section class="card mt-7 overflow-hidden">
    <div class="card-body"><div class="section-title">Uzgadnianie danych PV</div></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Okres</th><th>Źródło</th><th>EDC / źródło</th><th>Rozbieżności</th><th>Status</th><th>SHA-256</th></tr></thead><tbody>
        @forelse($reconciliations as $item)<tr><td>od {{ $item->period_from->format('Y-m-d') }} do {{ $item->period_to->format('Y-m-d') }}</td><td>{{ $item->external_source }}</td><td>{{ $item->edc_case_count }} / {{ $item->external_case_count }}</td><td>{{ count($item->discrepancies['missing_in_external'] ?? []) + count($item->discrepancies['missing_in_edc'] ?? []) }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($item->status) }}</span></td><td class="font-mono text-[10px]">{{ substr($item->evidence_sha256, 0, 16) }}…</td></tr>@empty<tr><td colspan="6" class="py-8 text-center text-slate-500">Brak uzgodnień.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endif

@if($permissions['e2b'])
<section class="card mt-7 overflow-hidden">
    <div class="card-body"><div class="section-title">Lokalny draft i kolejka E2B(R3)</div><p class="mt-1 text-sm text-slate-500">Kolejka przechowuje zaszyfrowaną treść i niezależną akceptację. Wynik transportu oraz ACK/NACK przyjmuje wyłącznie dedykowany adapter z HMAC; każdy callback tworzy niezmienny receipt. Oficjalny validator i gateway nadal są wymagane.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Identyfikator wiadomości</th><th>Typ</th><th>Odbiorca</th><th>Status</th><th>Próby</th><th>Potwierdzenie</th></tr></thead><tbody>
        @forelse($transmissions as $tx)<tr><td class="font-mono text-xs">{{ $tx->message_identifier }}</td><td>{{ $tx->report_type }}</td><td>{{ $tx->receiver_identifier }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($tx->status) }}</span></td><td>{{ $tx->attempts }}</td><td>{{ $tx->ack_code ?? 'Brak' }}</td></tr>@empty<tr><td colspan="6" class="py-8 text-center text-slate-500">Brak transmisji.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endif

@if($permissions['rtms'] || $permissions['rtms_unblinded'])
<section class="card mt-7 overflow-hidden"><div class="card-body"><div class="section-title">Kontrolowana alokacja FEFO i rozliczanie produktu leczniczego</div><p class="mt-1 text-sm text-slate-500">To moduł wydawania wcześniej przygotowanych zestawów według FEFO, a nie zwalidowany silnik randomizacji lub minimizacji. Widok nie ujawnia ramienia leczenia; odślepienie wymaga niezależnej decyzji.</p></div><div class="overflow-x-auto"><table><thead><tr><th>Zestaw</th><th>Etykieta zaślepiona</th><th>Ośrodek</th><th>Ważność</th><th>Status</th></tr></thead><tbody>@forelse($kits as $kit)<tr><td>{{ $kit->kit_code }}</td><td>{{ $kit->blinded_label }}</td><td>{{ $kit->study_site_id ?? 'magazyn centralny — nie można wydać uczestnikowi' }}</td><td>{{ $kit->expires_at?->format('Y-m-d') ?? 'Bez terminu' }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($kit->status) }}</span></td></tr>@empty<tr><td colspan="5" class="py-8 text-center text-slate-500">Brak zestawów.</td></tr>@endforelse</tbody></table></div></section>
@endif

@if($permissions['mdr'])
<div class="mt-7 grid gap-6 xl:grid-cols-2">
<section class="card overflow-hidden"><div class="card-body"><div class="section-title">MDR: rejestr urządzeń</div></div><div class="overflow-x-auto"><table><thead><tr><th>ID / UDI-DI</th><th>Urządzenie</th><th>Klasa</th></tr></thead><tbody>@forelse($devices as $device)<tr><td>{{ $device->device_identifier }}<div class="text-xs text-slate-500">{{ $device->udi_di }}</div></td><td>{{ $device->name }}<div class="text-xs text-slate-500">{{ $device->manufacturer }}</div></td><td>{{ $device->risk_class ?? 'Nie określono' }}</td></tr>@empty<tr><td colspan="3" class="py-8 text-center text-slate-500">Brak urządzeń.</td></tr>@endforelse</tbody></table></div></section>
<section class="card overflow-hidden"><div class="card-body"><div class="section-title">Problemy, incydenty i nadzór</div></div><div class="overflow-x-auto"><table><thead><tr><th>Incydent</th><th>Typ</th><th>Termin zgłoszenia</th><th>Status</th></tr></thead><tbody>@forelse($deviceIncidents as $incident)<tr><td>{{ $incident->incident_number }}</td><td>{{ $incident->type }}</td><td>{{ \App\Support\ClinicTime::show($incident->vigilance_due_at) ?: 'Nie wyznaczono' }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($incident->status) }}</span></td></tr>@empty<tr><td colspan="4" class="py-8 text-center text-slate-500">Brak incydentów.</td></tr>@endforelse</tbody></table></div></section>
</div>
@endif

@if($permissions['ivdr'])
<div class="mt-7 grid gap-6 xl:grid-cols-3">
<section class="card overflow-hidden"><div class="card-body"><div class="section-title">Analizatory</div></div><div class="overflow-x-auto"><table><thead><tr><th>ID</th><th>Model / wersja</th><th>Status</th></tr></thead><tbody>@forelse($analyzers as $analyzer)<tr><td>{{ $analyzer->analyzer_identifier }}</td><td>{{ $analyzer->model }}<div class="text-xs text-slate-500">{{ $analyzer->software_version }}</div></td><td>{{ $analyzer->status }}</td></tr>@empty<tr><td colspan="3" class="py-8 text-center text-slate-500">Brak analizatorów.</td></tr>@endforelse</tbody></table></div></section>
<section class="card overflow-hidden"><div class="card-body"><div class="section-title">Łańcuch przekazania próbek</div></div><div class="overflow-x-auto"><table><thead><tr><th>Próbka</th><th>Typ</th><th>Status</th><th>Suma kontrolna</th></tr></thead><tbody>@forelse($specimens as $specimen)<tr><td>{{ $specimen->accession_number }}</td><td>{{ $specimen->specimen_type }}</td><td>{{ \App\Support\ClinicalLabels::status($specimen->status) }}</td><td class="font-mono text-[10px]">{{ substr($specimen->custody_hash, 0, 12) }}…</td></tr>@empty<tr><td colspan="4" class="py-8 text-center text-slate-500">Brak próbek.</td></tr>@endforelse</tbody></table></div></section>
<section class="card overflow-hidden"><div class="card-body"><div class="section-title">Punkty końcowe badania działania</div></div><div class="overflow-x-auto"><table><thead><tr><th>Punkt końcowy</th><th>Test</th><th>Ważność</th></tr></thead><tbody>@forelse($results as $result)<tr><td>{{ $result->endpoint_code }} #{{ $result->replicate }}</td><td>{{ $result->assay_name }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($result->validity) }}</span></td></tr>@empty<tr><td colspan="3" class="py-8 text-center text-slate-500">Brak wyników.</td></tr>@endforelse</tbody></table></div></section>
</div>
@endif

@unless(collect($permissions)->except('manage')->contains(true))
    <div class="alert-error mt-7">Nie masz dodatkowego uprawnienia do żadnej funkcji regulowanej. Dostęp do tych funkcji jest domyślnie zablokowany.</div>
@endunless
@endsection
