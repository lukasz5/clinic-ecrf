@extends('layouts.app')
@section('title', $study->code)
@section('content')
{{-- Several forms on this page share field names, so rejected input returns only to the form that sent it. --}}
@php($oldFor = fn (string $marker, string $key, mixed $default = '') => old($marker) !== null && is_scalar(old($key, $default)) ? old($key, $default) : $default)
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div><a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.index') }}">← Wszystkie badania</a><div class="mt-5 flex items-center gap-3"><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($study->status) }}</span><span class="text-sm text-slate-500">Protokół {{ $study->protocol_number }} · wersja {{ $study->protocol_version }}</span></div><h1 class="mt-3 max-w-4xl text-3xl font-semibold tracking-tight text-ink">{{ $study->title }}</h1><p class="mt-2 text-sm text-slate-500">Sponsor: {{ $study->sponsor_name }} @if($study->ctis_number) · CTIS {{ $study->ctis_number }} @endif</p></div>
    <div class="grid grid-cols-2 gap-3 text-center"><div class="card px-6 py-3"><div class="text-2xl font-semibold text-ink">{{ $study->sites_count }}</div><div class="text-xs text-slate-500">ośrodki</div></div><div class="card px-6 py-3"><div class="text-2xl font-semibold text-ink">{{ $study->subjects_count }}</div><div class="text-xs text-slate-500">uczestnicy</div></div></div>
</div>

@if($canManageForms)<div class="mt-6"><a class="ds-btn" href="{{ route('clinical-extensions.study-builds.console', $study) }}">Wersje konfiguracji badania →</a></div>@endif
<nav class="mt-3 flex flex-wrap gap-3" aria-label="Przygotowanie i nadzór badania">
    <a class="ds-btn" href="{{ route('regulated.workbench', $study) }}">Konfiguracja funkcji regulowanych →</a>
    <a class="ds-btn" href="{{ route('profile-a.index', $study) }}">Zmiany protokołu i nadzór →</a>
    @if($canReadData)<a class="ds-btn" href="{{ route('studies.data-management', $study) }}">Kontrola i eksport danych →</a>@endif
    @if($canLockStudy)<a class="ds-btn" href="{{ route('studies.interoperability', $study) }}">Mapowania i uzgadnianie danych →</a>@endif
    @if($canReadAudit)<a class="ds-btn" href="{{ route('studies.retention', $study) }}">Przechowywanie i archiwizacja →</a>@endif
</nav>

@if($canManageStudy && collect($setup)->contains('done', false))
@php($nextStep = collect($setup)->firstWhere('done', false))
<section class="mt-8 card card-body" id="setup-guide" aria-labelledby="setup-guide-title">
    <div class="eyebrow">Przygotowanie badania</div>
    <h2 class="section-title mt-2" id="setup-guide-title">Następny krok: {{ $nextStep['title'] }}</h2>
    <p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $nextStep['hint'] }} <a class="font-medium text-clinic-700 underline" href="{{ $nextStep['url'] }}">Przejdź do tego kroku</a></p>
    <ol class="mt-5 grid gap-2 text-sm md:grid-cols-2">
        @foreach($setup as $step)
        <li class="flex items-start gap-3 rounded-xl border border-slate-200 p-3" @if($step === $nextStep) aria-current="step" @endif><span class="{{ $step['done'] ? 'badge-green' : ($step === $nextStep ? 'badge-amber' : 'badge-slate') }} shrink-0">{{ $step['done'] ? 'Gotowe' : ($step === $nextStep ? 'Teraz' : 'Później') }}</span><span>{{ $loop->iteration }}. {{ $step['title'] }}</span></li>
        @endforeach
    </ol>
</section>
@endif

@if($canManageStudy)
<section class="mt-8 card card-body" id="uruchomienie">
    <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-start">
        <div><div class="eyebrow">Gotowość badania</div><h2 class="section-title mt-2">Kontrolowane uruchomienie zbierania danych</h2><p class="mt-1 max-w-3xl text-sm text-slate-500">Zbieranie danych uczestników można rozpocząć po potwierdzeniu gotowości badania i aktywacji właściwego ośrodka. Lista potwierdzeń pozostaje w historii działań.</p></div>
        @if($study->released_at)<div class="text-right text-sm"><span class="badge-green">Uruchomione</span><div class="mt-2 text-xs text-slate-500">{{ \App\Support\ClinicTime::show($study->released_at) }}</div></div>@else<span class="badge-amber">Nieuruchomione</span>@endif
    </div>
    @if(in_array($study->status->value, ['draft', 'startup', 'recruiting']))
    <form class="mt-6 grid gap-4 lg:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('studies.release', $study) }}">@csrf
        <div><label for="study-control-1">Etap po uruchomieniu</label><select id="study-control-1" name="target_status" required>@if(!$study->released_at)<option value="recruiting">Rekrutacja</option>@endif<option value="active">Aktywne badanie</option></select></div>
        <div class="grid gap-2 sm:grid-cols-2">
            @foreach([
                'protocol_approved' => 'Protokół zatwierdzony',
                'ethics_regulatory_ready' => 'Zgody etyczne i regulacyjne gotowe',
                'metadata_approved' => 'Metadane i CRF zatwierdzone',
                'access_and_training_ready' => 'Dostępy i szkolenia gotowe',
                'privacy_and_security_ready' => 'Prywatność i bezpieczeństwo potwierdzone',
            ] as $key => $label)
                <label class="!mb-0 flex items-center gap-2 !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="checklist[{{ $key }}]" value="1" required> {{ $label }}</label>
            @endforeach
        </div>
        <button class="btn-primary self-end" type="submit">Uruchom badanie</button>
    </form>
    @endif
</section>
@endif

@if($canManageForms)
<section class="mt-6 card card-body" id="zgody-i-wizyty"><div class="eyebrow">Konfiguracja protokołu</div><h2 class="section-title mt-2">Zgody i harmonogram wizyt</h2><p class="mt-1 text-sm text-slate-500">Uruchomienie badania wymaga zatwierdzonego głównego dokumentu świadomej zgody oraz aktywnego harmonogramu z opublikowanymi formularzami eCRF.</p>
    <div class="mt-6 grid gap-6 xl:grid-cols-2">
        <div><div class="font-semibold text-ink">Dokumenty świadomej zgody</div><div class="mt-3 space-y-2">@forelse($study->consentDocuments as $document)<div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 p-3 text-sm"><div><span class="font-medium">{{ $document->consent_type === 'main_icf' ? 'Główny dokument zgody' : $document->consent_type }} · wersja {{ $document->version }}</span><div class="text-xs text-slate-500">{{ $document->title }} · {{ substr($document->document_sha256, 0, 12) }}…</div></div><div class="flex items-center gap-2"><span class="{{ $document->status === 'approved' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($document->status) }}</span>@if($document->status === 'draft')<form method="post" action="{{ route('consent-documents.approve', $document) }}">@csrf<button class="btn-secondary" type="submit">Zatwierdź niezależnie</button></form>@endif</div></div>@empty<div class="text-sm text-slate-500">Brak wersji dokumentów.</div>@endforelse</div>
            @if(in_array($study->status->value, ['draft','startup']))<form class="mt-4 grid gap-3 sm:grid-cols-2" method="post" action="{{ route('studies.consent-documents.store', $study) }}">@csrf<div><label for="study-control-2">Typ dokumentu zgody</label><input id="study-control-2" name="consent_type" value="{{ $oldFor('document_sha256', 'consent_type', 'main_icf') }}" required></div><div><label for="study-control-3">Wersja dokumentu zgody</label><input id="study-control-3" name="version" value="{{ $oldFor('document_sha256', 'version') }}" required></div><div class="sm:col-span-2"><label for="study-control-4">Tytuł dokumentu zgody</label><input id="study-control-4" name="title" value="{{ $oldFor('document_sha256', 'title') }}" required></div><div class="sm:col-span-2"><label for="study-control-5">Suma kontrolna SHA-256 zatwierdzonego pliku</label><input id="study-control-5" class="font-mono text-xs" name="document_sha256" value="{{ $oldFor('document_sha256', 'document_sha256') }}" minlength="64" maxlength="64" required></div><div><label for="consent-language-code">Język dokumentu zgody</label><input class="ds-input w-full" id="consent-language-code" name="language_code" value="{{ $oldFor('document_sha256', 'language_code', 'pl') }}" maxlength="12" placeholder="pl, en, de" required @error('language_code') aria-invalid="true" aria-describedby="error-summary" @enderror></div><div><label for="consent-country-code">Kraj dokumentu zgody (ISO, opcjonalnie)</label><input class="ds-input w-full" id="consent-country-code" name="country_code" value="{{ $oldFor('document_sha256', 'country_code') }}" maxlength="2" placeholder="PL" @error('country_code') aria-invalid="true" aria-describedby="error-summary" @enderror></div><div><label for="consent-site-scope">Zakres dokumentu zgody</label><select class="ds-select w-full" id="consent-site-scope" name="study_site_id"><option value="">Całe badanie</option>@foreach($study->sites as $site)<option value="{{ $site->id }}" @selected((string) $oldFor('document_sha256', 'study_site_id') === (string) $site->id)>{{ $site->code }} · {{ $site->country_code }}</option>@endforeach</select></div><div><label for="consent-supersedes">Zastępowana wersja dokumentu zgody</label><select class="ds-select w-full" id="consent-supersedes" name="supersedes_consent_document_id"><option value="">Pierwsza wersja — brak zastępowania</option>@foreach($study->consentDocuments->where('status', 'approved') as $currentDocument)<option value="{{ $currentDocument->id }}" @selected((string) $oldFor('document_sha256', 'supersedes_consent_document_id') === (string) $currentDocument->id)>{{ $currentDocument->consent_type }} · {{ $currentDocument->version }} · {{ $currentDocument->language_code }} · {{ $currentDocument->country_code ?? 'wszystkie kraje' }}</option>@endforeach</select></div><div><label for="study-control-6">Obowiązuje od</label><input id="study-control-6" type="datetime-local" name="effective_from" value="{{ $oldFor('document_sha256', 'effective_from') }}"></div><label class="!mb-0 flex items-center gap-2 self-end !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="requires_reconsent" value="1" @checked($oldFor('document_sha256', 'requires_reconsent'))> Wymaga ponownego uzyskania zgody</label><button class="btn-primary sm:col-span-2" type="submit">Zarejestruj wersję</button></form>@endif
        </div>
        <div><div class="font-semibold text-ink">Harmonogram protokołu</div><div class="mt-3 space-y-2">@forelse($study->visitTemplates as $template)<div class="rounded-xl border border-slate-200 p-3 text-sm"><div class="flex justify-between"><span class="font-medium">{{ $template->sequence }}. {{ $template->code }} · {{ $template->name }}</span><span class="badge-slate">dzień {{ $template->day_offset ?? 'nie określono' }}</span></div><div class="mt-1 text-xs text-slate-500">Okno od {{ $template->window_before_days }} dni przed do {{ $template->window_after_days }} dni po · {{ $template->forms->map(fn($form) => $form->code.' v'.$form->version)->join(', ') }}</div></div>@empty<div class="text-sm text-slate-500">Brak harmonogramu.</div>@endforelse</div>
            @if(in_array($study->status->value, ['draft','startup']))<form class="mt-4 grid gap-3 sm:grid-cols-2" method="post" action="{{ route('studies.visit-templates.store', $study) }}">@csrf<div><label for="study-control-7">Kod wizyty</label><input id="study-control-7" name="code" value="{{ $oldFor('window_before_days', 'code') }}" required></div><div><label for="study-control-8">Kolejność</label><input id="study-control-8" type="number" name="sequence" value="{{ $oldFor('window_before_days', 'sequence', $study->visitTemplates->count() + 1) }}" min="1" required></div><div class="sm:col-span-2"><label for="study-control-9">Nazwa wizyty</label><input id="study-control-9" name="name" value="{{ $oldFor('window_before_days', 'name') }}" required></div><div><label for="study-control-10">Dzień względem początku badania</label><input id="study-control-10" type="number" name="day_offset" value="{{ $oldFor('window_before_days', 'day_offset', '0') }}"></div><div class="grid grid-cols-2 gap-2"><div><label for="study-control-11">Dni przed</label><input id="study-control-11" type="number" name="window_before_days" value="{{ $oldFor('window_before_days', 'window_before_days', '0') }}" min="0" required></div><div><label for="study-control-12">Dni po</label><input id="study-control-12" type="number" name="window_after_days" value="{{ $oldFor('window_before_days', 'window_after_days', '0') }}" min="0" required></div></div><div class="sm:col-span-2"><label for="study-control-13">Opublikowane formularze eCRF</label><select id="study-control-13" name="form_ids[]" multiple required>@foreach($study->forms->where('status', 'published') as $form)<option value="{{ $form->id }}" @selected(in_array((string) $form->id, array_map(strval(...), array_filter((array) old('form_ids'), is_scalar(...))), true))>{{ $form->code }} v{{ $form->version }}</option>@endforeach</select></div><input type="hidden" name="required" value="1"><button class="btn-primary sm:col-span-2" type="submit">Dodaj pozycję harmonogramu</button></form>@endif
        </div>
    </div>
</section>
@endif

@if($study->released_at)
<section class="mt-6 card card-body"><div class="flex flex-col justify-between gap-4 lg:flex-row"><div><div class="eyebrow">Przebieg badania</div><h2 class="section-title mt-2">Wstrzymanie, blokada bazy i zamknięcie</h2><p class="mt-1 text-sm text-slate-500">Krytyczne operacje wymagają ponownego podania hasła. Odblokowanie bazy wymaga decyzji drugiej uprawnionej osoby.</p></div>@if($canReadData)<a class="btn-secondary self-start" href="{{ route('studies.data-management', $study) }}">Kontrola danych</a>@endif</div>
    <div class="mt-5 grid gap-4 xl:grid-cols-2">
        @if($canManageStudy && in_array($study->status->value, ['recruiting','active']))<form class="grid gap-3 rounded-xl border border-slate-200 p-4 sm:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('studies.suspend', $study) }}">@csrf<div><label for="study-control-14">Powód wstrzymania</label><input id="study-control-14" name="reason" minlength="10" required></div><div><label for="study-control-15">Hasło</label><input id="study-control-15" type="password" name="password" required></div><button class="btn-secondary self-end" type="submit">Wstrzymaj</button></form>@endif
        @if($canManageStudy && $study->status->value === 'suspended')<form class="grid gap-3 rounded-xl border border-slate-200 p-4 sm:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('studies.resume', $study) }}">@csrf<div><label for="study-control-16">Powód wznowienia</label><input id="study-control-16" name="reason" minlength="10" required></div><div><label for="study-control-17">Hasło</label><input id="study-control-17" type="password" name="password" required></div><button class="btn-primary self-end" type="submit">Wznów</button></form>@endif
        @if($canLockStudy && in_array($study->status->value, ['active','suspended']))<form class="grid gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 sm:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('studies.database-lock', $study) }}">@csrf<div><label for="study-control-18">Uzasadnienie blokady bazy</label><input id="study-control-18" name="reason" minlength="10" required></div><div><label for="study-control-19">Hasło</label><input id="study-control-19" type="password" name="password" required></div><button class="btn-primary self-end" type="submit">Zablokuj bazę</button></form>@endif
        @php($pendingStudyUnlock = $study->unlockRequests->firstWhere('status', 'pending'))
        @if($canLockStudy && $study->status->value === 'database_locked' && !$pendingStudyUnlock)<form class="grid gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 sm:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('studies.database-unlock-requests.store', $study) }}">@csrf<div><label for="study-control-20">Powód odblokowania bazy</label><input id="study-control-20" name="reason" minlength="10" required></div><div><label for="study-control-21">Hasło</label><input id="study-control-21" type="password" name="password" required></div><button class="btn-secondary self-end" type="submit">Złóż wniosek</button></form>@endif
        @if($pendingStudyUnlock)<div class="rounded-xl border border-amber-200 bg-amber-50 p-4"><div class="font-semibold text-ink">Wniosek o odblokowanie bazy oczekuje na decyzję</div><p class="mt-1 text-xs text-slate-600">Wnioskodawca: {{ $pendingStudyUnlock->requester?->name }} · numer blokady {{ $pendingStudyUnlock->lock_generation }}</p>@if($canLockStudy && $pendingStudyUnlock->requested_by !== auth()->id())<div class="mt-3 grid gap-3 sm:grid-cols-2">@foreach(['approve' => 'Zatwierdź', 'reject' => 'Odrzuć'] as $decision => $label)<form class="space-y-2" method="post" action="{{ route('study-unlock-requests.'.$decision, $pendingStudyUnlock) }}">@csrf<input type="password" name="password" placeholder="Hasło" required><input name="reason" minlength="10" placeholder="Uzasadnienie decyzji" required><button class="{{ $decision === 'approve' ? 'btn-primary' : 'btn-secondary' }} w-full" type="submit">{{ $label }}</button></form>@endforeach</div>@endif</div>@endif
        @if($canManageStudy && $study->status->value === 'database_locked')<form class="grid gap-3 rounded-xl border border-slate-200 p-4 sm:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('studies.close', $study) }}">@csrf<div><label for="study-control-22">Powód zamknięcia</label><input id="study-control-22" name="reason" minlength="10" required></div><div><label for="study-control-23">Hasło</label><input id="study-control-23" type="password" name="password" required></div><button class="btn-secondary self-end" type="submit">Zamknij badanie</button></form>@endif
    </div>
</section>
@endif

<div class="mt-8 grid gap-6 xl:grid-cols-2">
    <section class="card overflow-hidden"><div class="card-body flex items-center justify-between"><div><h2 class="section-title">Ośrodki</h2><p class="mt-1 text-sm text-slate-500">Zakres operacyjny i krajowy badania.</p></div></div><div class="overflow-x-auto"><table><thead><tr><th scope="col">Kod</th><th scope="col">Ośrodek</th><th scope="col">Kraj</th><th scope="col">Status</th></tr></thead><tbody>
        @forelse($study->sites as $site)<tr><td class="font-semibold">{{ $site->code }}</td><td>{{ $site->name }}<div class="text-xs text-slate-500">{{ $site->timezone }}</div></td><td>{{ $site->country_code }}</td><td><span class="{{ $site->status->value === 'active' ? 'badge-green' : 'badge-slate' }}">{{ \App\Support\ClinicalLabels::status($site->status) }}</span></td></tr>@empty<tr><td colspan="4" class="py-8 text-center text-slate-500">Brak ośrodków.</td></tr>@endforelse
    </tbody></table></div></section>
    @if($canManageStudy)
    <section class="card card-body" id="osrodki"><h2 class="section-title">Dodaj ośrodek</h2><form class="mt-5 grid-form" method="post" action="{{ route('studies.sites.store', $study) }}">@csrf
        <div><label for="study-control-24">Kod ośrodka</label><input id="study-control-24" name="code" value="{{ $oldFor('timezone', 'code') }}" required placeholder="PL01"></div><div><label for="study-control-25">Kraj ISO</label><input id="study-control-25" name="country_code" value="{{ $oldFor('timezone', 'country_code', 'PL') }}" maxlength="2" required></div><div class="md:col-span-2"><label for="study-control-26">Nazwa ośrodka</label><input id="study-control-26" name="name" value="{{ $oldFor('timezone', 'name') }}" required></div><div class="md:col-span-2"><label for="study-control-27">Strefa czasowa</label><input id="study-control-27" name="timezone" value="{{ $oldFor('timezone', 'timezone', 'Europe/Warsaw') }}" required></div><button class="btn-primary md:col-span-2" type="submit">Dodaj ośrodek</button>
    </form></section>
    @endif
</div>

@if($canManageStudy && $study->sites->contains(fn($site) => $site->status->value === 'startup'))
<section class="mt-6 card card-body" id="aktywacja">
    <h2 class="section-title">Aktywacja ośrodków</h2><p class="mt-1 text-sm text-slate-500">Główny badacz musi mieć aktywną rolę badacza w danym ośrodku oraz aktualne szkolenie.</p>
    <div class="mt-5 grid gap-5 xl:grid-cols-2">
        @foreach($study->sites->filter(fn($site) => $site->status->value === 'startup') as $site)
        <form class="rounded-xl border border-slate-200 p-4" method="post" action="{{ route('sites.activate', $site) }}">@csrf
            <div class="font-semibold text-ink">{{ $site->code }} · {{ $site->name }}</div>
            <div class="mt-4"><label for="study-control-28-{{ $site->id }}">Główny badacz</label><select id="study-control-28-{{ $site->id }}" name="principal_investigator_id" required><option value="">Wybierz przeszkolonego badacza</option>@foreach($study->tenant->users as $user)<option value="{{ $user->id }}">{{ $user->name }} · {{ $user->email }}</option>@endforeach</select></div>
            <div class="mt-4 grid gap-2 sm:grid-cols-2">
                @foreach([
                    'local_approval_ready' => 'Zgody lokalne gotowe',
                    'contract_and_budget_ready' => 'Umowa i budżet gotowe',
                    'delegation_log_ready' => 'Rejestr upoważnień gotowy',
                    'staff_training_ready' => 'Personel przeszkolony',
                    'facilities_ready' => 'Zaplecze ośrodka gotowe',
                ] as $key => $label)
                    <label class="!mb-0 flex items-center gap-2 !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="checklist[{{ $key }}]" value="1" required> {{ $label }}</label>
                @endforeach
            </div>
            <button class="btn-primary mt-5 w-full" type="submit" @disabled(!$study->released_at)>Aktywuj ośrodek</button>
        </form>
        @endforeach
    </div>
</section>
@endif

@if($canManageStudy)
<section class="mt-6 card card-body" id="zespol">
    <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-start"><div><div class="eyebrow">Kontrola dostępu</div><h2 class="section-title mt-2">Użytkownicy, role i szkolenia</h2><p class="mt-1 text-sm text-slate-500">Przypisanie określa rolę użytkownika oraz badanie lub ośrodek, w którym może pracować. Brak aktualnego szkolenia blokuje działania kliniczne.</p></div></div>
    @if($canInviteUsers)
    <form class="mt-6 grid gap-4 md:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('tenant.invitations.store') }}">@csrf
        <div><label for="study-control-29">Imię i nazwisko</label><input id="study-control-29" name="name" required></div><div><label for="study-control-30">E-mail nowego użytkownika</label><input id="study-control-30" type="email" name="email" required></div><button class="btn-secondary self-end" type="submit">Utwórz bezpieczne zaproszenie</button>
    </form>
    @endif
    <form class="mt-6 grid gap-4 lg:grid-cols-6" method="post" action="{{ route('studies.memberships.store', $study) }}">@csrf
        <div class="lg:col-span-2"><label for="study-control-31">Użytkownik do delegacji</label><select id="study-control-31" name="user_id" required><option value="">Wybierz</option>@foreach($study->tenant->users as $user)<option value="{{ $user->id }}">{{ $user->name }} · {{ $user->email }}</option>@endforeach</select></div>
        <div><label for="study-control-32">Rola delegacji</label><select id="study-control-32" name="role" required>@foreach($studyRoles as $role)<option value="{{ $role->value }}">{{ \App\Support\ClinicalLabels::role($role) }}</option>@endforeach</select></div>
        <div><label for="study-control-33">Zakres delegacji</label><select id="study-control-33" name="study_site_id"><option value="">Całe badanie</option>@foreach($study->sites as $site)<option value="{{ $site->id }}">{{ $site->code }}</option>@endforeach</select></div>
        <div><label for="study-control-34">Szkolenie delegacji ważne do</label><input id="study-control-34" type="date" name="training_expires_at"></div>
        <div class="flex flex-col justify-end gap-2"><label class="!mb-0 flex items-center gap-2 !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="training_confirmed" value="1"> Szkolenie potwierdzone</label><button class="btn-primary" type="submit">Przypisz rolę</button></div>
    </form>
    <div class="mt-6 overflow-x-auto"><table><thead><tr><th scope="col">Użytkownik</th><th scope="col">Rola / zakres</th><th scope="col">Szkolenie</th><th scope="col">Aktywna</th><th scope="col"><span class="sr-only">Działania</span></th></tr></thead><tbody>
        @forelse($study->memberships as $membership)
        <tr>
            <td><span class="font-medium">{{ $membership->user->name }}</span><div class="text-xs text-slate-500">{{ $membership->user->email }}</div></td>
            <td><select aria-label="Rola dla {{ $membership->user->name }}" name="role" form="membership-{{ $membership->id }}">@foreach($studyRoles as $role)<option value="{{ $role->value }}" @selected($membership->role === $role)>{{ \App\Support\ClinicalLabels::role($role) }}</option>@endforeach</select><select aria-label="Zakres dla {{ $membership->user->name }}" class="mt-2" name="study_site_id" form="membership-{{ $membership->id }}"><option value="">Całe badanie</option>@foreach($study->sites as $site)<option value="{{ $site->id }}" @selected($membership->study_site_id === $site->id)>{{ $site->code }}</option>@endforeach</select></td>
            <td><input type="hidden" name="training_confirmed" value="0" form="membership-{{ $membership->id }}"><label class="!mb-0 flex items-center gap-2 !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="training_confirmed" value="1" form="membership-{{ $membership->id }}" @checked($membership->hasCurrentTraining())> Potwierdzone</label><input aria-label="Szkolenie ważne do dla {{ $membership->user->name }}" class="mt-2" type="date" name="training_expires_at" form="membership-{{ $membership->id }}" value="{{ $membership->training_expires_at?->format('Y-m-d') }}"></td>
            <td><input type="hidden" name="is_active" value="0" form="membership-{{ $membership->id }}"><label class="!mb-0 flex items-center gap-2 !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="is_active" value="1" form="membership-{{ $membership->id }}" @checked($membership->is_active)> Aktywna</label></td>
            <td><form id="membership-{{ $membership->id }}" method="post" action="{{ route('memberships.update', $membership) }}">@csrf @method('PUT')<button class="btn-secondary" type="submit">Zapisz</button></form></td>
        </tr>
        @empty<tr><td colspan="5" class="py-8 text-center text-slate-500">Nie przypisano jeszcze ról w tym badaniu.</td></tr>@endforelse
    </tbody></table></div>
</section>
@endif

<div class="mt-6 grid gap-6 {{ $canManageSubjects ? 'xl:grid-cols-[1.35fr_0.85fr]' : '' }}">
    <section class="card overflow-hidden"><div class="card-body"><h2 class="section-title">Uczestnicy</h2><p class="mt-1 text-sm text-slate-500">Dane identyfikacyjne pozostają poza bazą eCRF. W tym miejscu widoczny jest wyłącznie identyfikator nadany w badaniu.</p></div><div class="overflow-x-auto"><table><thead><tr><th scope="col">Identyfikator uczestnika</th><th scope="col">Ośrodek</th><th scope="col">Status</th><th scope="col">Data screeningu (czas ośrodka)</th></tr></thead><tbody>
        @forelse($study->subjects as $subject)<tr><td><a class="font-semibold text-clinic-700 hover:underline" href="{{ route('subjects.show', $subject) }}">{{ $subject->subject_key }}</a></td><td>{{ $subject->site->code }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($subject->status) }}</span></td><td>{{ \App\Support\ClinicTime::show($subject->screened_at, \App\Support\ClinicTime::zone($subject->site)) }}</td></tr>@empty<tr><td colspan="4" class="py-8 text-center text-slate-500">Brak uczestników.</td></tr>@endforelse
    </tbody></table></div></section>
    @if($registrationSites->isNotEmpty())
    <section class="card card-body"><h2 class="section-title">Zarejestruj uczestnika do screeningu</h2><form class="mt-5 space-y-4" method="post" action="{{ route('studies.subjects.store', $study) }}">@csrf
        <div><label for="study-control-35">Ośrodek</label><select id="study-control-35" name="study_site_id" required><option value="">Wybierz</option>@foreach($registrationSites as $site)<option value="{{ $site->id }}">{{ $site->code }} · {{ $site->name }}</option>@endforeach</select></div>
        <div><label for="study-control-36">Identyfikator uczestnika (opcjonalnie)</label><input id="study-control-36" name="subject_key" placeholder="pozostaw puste, aby wygenerować automatycznie"></div><div><label for="study-control-37">Numer screeningu</label><input id="study-control-37" name="screening_number"></div>
        <div><label for="study-control-38">Identyfikator w lokalnym rejestrze</label><input id="study-control-38" name="identity_vault_reference" placeholder="nie wpisuj imienia, nazwiska ani numeru PESEL"></div>
        <div class="grid-form"><div><label for="study-control-39">Rok i miesiąc urodzenia</label><input id="study-control-39" type="month" name="year_month_of_birth"></div><div><label for="study-control-40">Płeć przy urodzeniu</label><select id="study-control-40" name="sex_at_birth"><option value="">Nie podano</option><option value="female">Kobieta</option><option value="male">Mężczyzna</option><option value="intersex">Osoba interpłciowa</option><option value="unknown">Nieznana</option><option value="not_reported">Nie zgłoszono</option></select></div></div>
        @if($consentLanguages->count() > 1)<div><label for="study-control-consent-language">Język dokumentu zgody</label><select id="study-control-consent-language" name="consent_language" required>@foreach($consentLanguages as $language)<option value="{{ $language }}" @selected($oldFor('screening_number', 'consent_language') === $language)>{{ $language }}</option>@endforeach</select></div>@endif
        <button class="btn-primary w-full" type="submit">Zarejestruj uczestnika</button>
    </form></section>
    @elseif($canManageSubjects)
    <section class="card card-body"><h2 class="section-title">Rejestracja uczestników</h2><p class="mt-3 text-sm text-slate-600">Rejestracja będzie dostępna, gdy badanie zostanie uruchomione, a ośrodek aktywowany.</p></section>
    @endif
</div>

<div class="mt-6 grid gap-6 {{ $canManageForms ? 'xl:grid-cols-[1.2fr_1fr]' : '' }}">
    <section class="card overflow-hidden"><div class="card-body"><h2 class="section-title">Wersje formularzy CRF</h2><p class="mt-1 text-sm text-slate-500">Opublikowana definicja jest niezmienna i identyfikowana skrótem SHA-256.</p></div><div class="overflow-x-auto"><table><thead><tr><th scope="col">Formularz</th><th scope="col">Wersja</th><th scope="col">Status</th><th scope="col">Integralność</th><th scope="col"><span class="sr-only">Działania</span></th></tr></thead><tbody>
        @forelse($study->forms as $form)<tr><td><span class="font-semibold">{{ $form->code }}</span><div class="text-xs text-slate-500">{{ $form->name }}</div></td><td>{{ $form->version }}</td><td><span class="{{ $form->status === 'published' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($form->status) }}</span></td><td class="font-mono text-[10px] text-slate-500">{{ substr($form->schema_sha256, 0, 12) }}…</td><td>@if($canManageForms && $form->status === 'draft')<form method="post" action="{{ route('forms.publish', $form) }}">@csrf<button class="btn-secondary" type="submit">Opublikuj</button></form>@endif</td></tr>
        <tr><td colspan="5">
            <details class="ds-collapse ds-collapse-arrow border border-base-300 bg-base-100">
                <summary class="ds-collapse-title text-sm font-semibold">Przejrzyj definicję {{ $form->code }} v{{ $form->version }}</summary>
                <div class="ds-collapse-content">
                    <p class="text-sm text-base-content/70">Pełna zapisana definicja formularza, wraz z polami i regułami walidacji. Przejrzyj ją przed publikacją.</p>
                    <p class="mt-3 text-xs text-base-content/70">SHA-256 definicji</p>
                    <p class="break-all font-mono text-xs">{{ $form->schema_sha256 }}</p>
                    <pre class="mt-3 max-h-96 overflow-auto rounded-box bg-base-200 p-4 text-xs text-base-content">{{ json_encode($form->schema_definition, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) }}</pre>
                </div>
            </details>
        </td></tr>@empty<tr><td colspan="5" class="py-8 text-center text-slate-500">Brak definicji eCRF.</td></tr>@endforelse
    </tbody></table></div></section>
    @if($canManageForms)
    @php($restoreCrfDraft = is_string(old('schema_definition')) && in_array(old('_crf_draft_study_id'), [$study->id, (string) $study->id], true))
    <section class="card card-body" id="formularze"><h2 class="section-title">Nowa wersja CRF</h2><p class="mt-1 text-sm text-slate-500">Wersję tworzy jedna osoba, publikuje niezależna druga osoba.</p><form class="mt-5 space-y-4" method="post" action="{{ route('studies.forms.store', $study) }}">@csrf
        <div class="grid-form"><div><label for="study-control-41">Kod formularza CRF</label><input id="study-control-41" name="code" value="{{ $restoreCrfDraft && is_string(old('code')) ? old('code') : '' }}" placeholder="BASELINE" required></div><div><label for="study-control-42">Wersja formularza CRF</label><input id="study-control-42" type="number" name="version" value="{{ $restoreCrfDraft && (is_string(old('version')) || is_int(old('version'))) ? old('version') : 1 }}" min="1" required></div></div><div><label for="study-control-43">Nazwa formularza CRF</label><input id="study-control-43" name="name" value="{{ $restoreCrfDraft && is_string(old('name')) ? old('name') : '' }}" placeholder="Wizyta bazowa" required></div>
        <div><label for="study-control-44">Definicja clinic-crf.v2 (tryb zaawansowany)</label><textarea class="ds-textarea w-full" id="study-control-44" name="schema_definition" rows="14" required>@if($restoreCrfDraft){{ old('schema_definition') }}@else{
  "version": "clinic-crf.v2",
  "fields": [
    {"path": "vitals.systolic", "label": "Ciśnienie skurczowe", "type": "integer", "required": true, "min": 40, "max": 300, "unit": "mm[Hg]", "source": "site"},
    {"path": "eligible", "label": "Kryteria spełnione", "type": "boolean", "required": true, "source": "site"}
  ],
  "rules": []
}@endif</textarea></div><button class="btn-primary w-full" type="submit">Utwórz wersję roboczą</button>
    </form></section>
    @endif
</div>

@if($canManageForms)
<section class="mt-6 card card-body">
    <div class="flex flex-col justify-between gap-4 lg:flex-row lg:items-start">
        <div class="max-w-3xl">
            <div class="flex flex-wrap items-center gap-2"><h2 class="section-title">Import z bezpłatnego eCRF Studio</h2><span class="badge-green">Maker + Reader</span></div>
            <p class="mt-2 text-sm text-slate-600">Zaprojektuj kwestionariusz bez pisania JSON, sprawdź jego ścieżki w Readerze na danych syntetycznych, a następnie zaimportuj pakiet <code>clinic-crf-package.v1</code>. Serwer nie ufa plikowi klienta: ponownie waliduje rdzeń, oblicza SHA-256 i zawsze tworzy wyłącznie wersję roboczą wymagającą niezależnej publikacji.</p>
        </div>
        <div class="rounded-xl border border-clinic-100 bg-clinic-50 px-4 py-3 text-xs text-clinic-700">Studio nie służy do wprowadzania rzeczywistych danych uczestników.</div>
    </div>
    <nav class="mt-5 flex flex-wrap gap-3" aria-label="Projektowanie i testowanie formularza">
        <a class="ds-btn h-auto min-h-11 max-w-full whitespace-normal py-3 text-center" href="{{ config('clinic.studio.maker_url') }}" target="_blank" rel="noopener noreferrer">Otwórz Maker — projektuj formularz ↗</a>
        <a class="ds-btn ds-btn-outline h-auto min-h-11 max-w-full whitespace-normal py-3 text-center" href="{{ config('clinic.studio.reader_url') }}" target="_blank" rel="noopener noreferrer">Otwórz Reader — testuj formularz ↗</a>
    </nav>
    <form class="mt-5 grid gap-4 lg:grid-cols-[1.4fr_0.7fr_1.2fr_0.55fr_auto] lg:items-end" method="post" action="{{ route('studies.forms.import', $study) }}" enctype="multipart/form-data">
        @csrf
        <div><label for="package-file-{{ $study->id }}">Plik Studio lub surowa definicja JSON</label><input id="package-file-{{ $study->id }}" type="file" name="package_file" accept=".json,application/json" required><p class="mt-1 text-[11px] text-slate-500">Maksymalnie 2 MB. Pakiet może sam uzupełnić kod, nazwę i wersję.</p></div>
        <div><label for="package-code-{{ $study->id }}">Kod (opcjonalny)</label><input id="package-code-{{ $study->id }}" name="code" placeholder="BASELINE"></div>
        <div><label for="package-name-{{ $study->id }}">Nazwa (opcjonalna)</label><input id="package-name-{{ $study->id }}" name="name" placeholder="Z pakietu Studio"></div>
        <div><label for="package-version-{{ $study->id }}">Wersja</label><input id="package-version-{{ $study->id }}" type="number" name="version" min="1" placeholder="z pliku"></div>
        <button class="btn-primary" type="submit">Importuj wersję roboczą</button>
    </form>
</section>
@endif

<div class="mt-6 card card-body flex flex-col justify-between gap-4 sm:flex-row sm:items-center"><div><h2 class="section-title">Historia działań w badaniu</h2><p class="mt-1 text-sm text-slate-500">Zdarzenia możliwe do wyeksportowania, szyfrowane szczegóły zmian i sprawdzenie integralności historii.</p></div><div class="flex gap-3"><a class="btn-secondary" href="{{ route('studies.audit.index', $study) }}">Pobierz dane JSON</a><a class="btn-primary" href="{{ route('studies.audit.verify', $study) }}">Sprawdź integralność</a></div></div>
@endsection
