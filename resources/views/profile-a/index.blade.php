@extends('layouts.app')
@section('title', 'Profil A · '.$study->code)
@section('content')
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div>
        <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
        <div class="eyebrow mt-5">Profil funkcjonalny A</div>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Zmiany protokołu i nadzór operacyjny</h1>
        <p class="mt-2 max-w-4xl text-sm text-slate-500">Kontrolowane poprawki protokołu, ponowne zgody uczestników, odchylenia, blokady danych i okresowy przegląd uprawnień.</p>
    </div>
    <span class="badge-slate">protokół v{{ $study->protocol_version }}</span>
</div>

<div class="mt-7 grid gap-4 sm:grid-cols-2 xl:grid-cols-5" aria-label="Podsumowanie profilu A">
    <div class="metric"><div class="text-xs text-slate-500">Poprawki w toku</div><div class="metric-value">{{ $amendments->whereIn('status', ['draft','test','uat'])->count() }}</div></div>
    <div class="metric"><div class="text-xs text-slate-500">Otwarte ponowne zgody</div><div class="metric-value">{{ $reconsentTasks->whereIn('status', ['pending','overdue','declined'])->count() }}</div></div>
    <div class="metric"><div class="text-xs text-slate-500">Otwarte odchylenia</div><div class="metric-value">{{ $deviations->whereNotIn('status', ['resolved','closed'])->count() }}</div></div>
    <div class="metric"><div class="text-xs text-slate-500">Aktywne blokady</div><div class="metric-value">{{ $freezes->where('status', 'active')->count() }}</div></div>
    <div class="metric"><div class="text-xs text-slate-500">Recertyfikacje otwarte</div><div class="metric-value">{{ $campaigns->where('status', 'open')->count() }}</div></div>
</div>

<section class="card mt-7 overflow-hidden" aria-labelledby="amendments-title">
    <div class="card-body">
        <div class="eyebrow">Zarządzanie zmianą</div>
        <h2 id="amendments-title" class="section-title mt-2">Poprawki protokołu</h2>
        <p class="mt-1 text-sm text-slate-500">Każda poprawka ma automatyczne porównanie zmian i udokumentowany przebieg: wersja robocza, testy, testy akceptacyjne i publikacja.</p>
    </div>
    <div class="overflow-x-auto"><table><thead><tr><th>Nr / wersja</th><th>Tytuł</th><th>Ryzyko</th><th>Status</th><th>Ponowna zgoda</th><th></th></tr></thead><tbody>
    @forelse($amendments as $amendment)
        <tr>
            <td class="font-mono text-xs">A{{ $amendment->sequence }} · {{ $amendment->from_version }}→{{ $amendment->to_version }}</td>
            <td><span class="font-medium">{{ $amendment->title }}</span><div class="text-xs text-slate-500">{{ $amendment->creator?->name }}</div></td>
            <td><span class="{{ in_array($amendment->risk_level, ['high','critical']) ? 'badge-amber' : 'badge-slate' }}">{{ ['low' => 'Niskie', 'medium' => 'Średnie', 'high' => 'Wysokie', 'critical' => 'Krytyczne'][$amendment->risk_level] ?? $amendment->risk_level }}</span></td>
            <td><span class="{{ $amendment->status === 'production' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($amendment->status) }}</span></td>
            <td>{{ $amendment->requires_reconsent ? $amendment->pending_reconsent_count.' otwarte' : 'nie' }}</td>
            <td><a class="btn-secondary" href="{{ route('profile-a.amendments.show', $amendment) }}">Szczegóły</a></td>
        </tr>
    @empty
        <tr><td colspan="6" class="py-10 text-center text-slate-500">Brak poprawek protokołu.</td></tr>
    @endforelse
    </tbody></table></div>
    @if($canManage && $study->status->locksConfiguration())
    <p class="card-body border-t border-slate-200 text-sm text-slate-600">Baza badania jest zablokowana albo badanie zakończono, dlatego dokumentów zgody i protokołu nie można już zmienić.</p>
    @elseif($canManage)
    <div class="card-body border-t border-slate-200">
        <div class="mb-6 rounded-xl border border-slate-200 p-4">
            <h3 class="font-semibold text-ink">Nowa wersja dokumentu ponownej zgody</h3>
            <p class="mt-1 text-xs text-slate-500">Dokument rejestruje jedna osoba, a zatwierdza niezależna druga osoba przed powiązaniem z poprawką.</p>
            <form class="mt-4 grid gap-3 lg:grid-cols-5" method="post" action="{{ route('studies.consent-documents.store', $study) }}">@csrf
                <div><label for="new-icf-type">Typ</label><input id="new-icf-type" name="consent_type" value="main_icf" required></div>
                <div><label for="new-icf-version">Wersja</label><input id="new-icf-version" name="version" required></div>
                <div><label for="new-icf-title">Tytuł</label><input id="new-icf-title" name="title" required></div>
                <div><label for="new-icf-sha">SHA-256 pliku</label><input id="new-icf-sha" class="font-mono text-xs" name="document_sha256" minlength="64" maxlength="64" required></div>
                <div><label for="new-icf-effective">Obowiązuje od</label><input id="new-icf-effective" type="datetime-local" name="effective_from"></div>
                <input type="hidden" name="requires_reconsent" value="1"><button class="btn-secondary lg:col-span-5" type="submit">Zarejestruj wersję roboczą</button>
            </form>
            @if($study->consentDocuments->where('status', 'draft')->isNotEmpty())
            <div class="mt-4 space-y-2">@foreach($study->consentDocuments->where('status', 'draft') as $document)<div class="flex items-center justify-between rounded-lg bg-slate-50 p-3 text-sm"><span>{{ $document->consent_type }} v{{ $document->version }} · {{ $document->title }}</span><form method="post" action="{{ route('consent-documents.approve', $document) }}">@csrf<button class="btn-secondary" type="submit">Zatwierdź niezależnie</button></form></div>@endforeach</div>
            @endif
        </div>
        <h3 class="font-semibold text-ink">Nowa poprawka</h3>
        <form class="mt-4 grid gap-4 xl:grid-cols-2" method="post" action="{{ route('profile-a.amendments.store', $study) }}">@csrf
            <div><label for="amendment-title">Tytuł</label><input id="amendment-title" name="title" required></div>
            <div><label for="amendment-version">Nowa wersja</label><input id="amendment-version" type="number" name="to_version" min="{{ $study->protocol_version + 1 }}" value="{{ $study->protocol_version + 1 }}" required></div>
            <div class="xl:col-span-2"><label for="amendment-summary">Podsumowanie i uzasadnienie</label><textarea id="amendment-summary" name="summary" rows="3" minlength="10" required></textarea></div>
            <div class="xl:col-span-2"><label for="amendment-snapshot">Docelowy zapis protokołu (JSON)</label><textarea id="amendment-snapshot" class="font-mono text-xs" name="proposed_snapshot" rows="9" required>{{ json_encode(['protocol_number' => $study->protocol_number, 'protocol_version' => $study->protocol_version + 1, 'title' => $study->title, 'phase' => $study->phase, 'therapeutic_area' => $study->therapeutic_area, 'settings' => $study->settings ?? []], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</textarea></div>
            @foreach(['consent' => 'Wpływ na zgodę', 'data_collection' => 'Wpływ na zbieranie danych', 'safety' => 'Wpływ na bezpieczeństwo', 'operations' => 'Wpływ operacyjny', 'integrations' => 'Wpływ na integracje'] as $key => $label)
                <div><label for="impact-{{ $key }}">{{ $label }}</label><textarea id="impact-{{ $key }}" name="impact_analysis[{{ $key }}]" rows="2" required></textarea></div>
            @endforeach
            <div><label for="amendment-risk">Poziom ryzyka</label><select id="amendment-risk" name="risk_level" required><option value="low">Niskie</option><option value="medium" selected>Średnie</option><option value="high">Wysokie</option><option value="critical">Krytyczne</option></select></div>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="!mb-0 flex items-center gap-2 self-end !text-xs !font-medium !normal-case !tracking-normal"><input class="size-4 !w-4" type="checkbox" name="requires_reconsent" value="1"> Wymaga ponownej zgody</label>
                <div><label for="reconsent-document">Dokument</label><select id="reconsent-document" name="consent_document_id"><option value="">Nie dotyczy</option>@foreach($study->consentDocuments->where('status', 'approved') as $document)<option value="{{ $document->id }}">{{ $document->consent_type }} v{{ $document->version }}</option>@endforeach</select></div>
                <div><label for="reconsent-days">Termin (dni)</label><input id="reconsent-days" type="number" name="reconsent_due_days" value="30" min="1" max="365"></div>
            </div>
            <button class="btn-primary xl:col-span-2" type="submit">Utwórz poprawkę i porównanie zmian</button>
        </form>
    </div>
    @endif
</section>

<section class="card mt-7 overflow-hidden" aria-labelledby="reconsent-title">
    <div class="card-body"><h2 id="reconsent-title" class="section-title">Ponowne zgody uczestników</h2><p class="mt-1 text-sm text-slate-500">Otwarte lub odrzucone wymaganie blokuje dalsze zbieranie danych uczestnika. Decyzję rejestruje się w karcie uczestnika, wskazując właściwy dokument.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Uczestnik</th><th>Poprawka</th><th>Dokument</th><th>Termin</th><th>Status</th><th>Przypisano</th></tr></thead><tbody>
    @forelse($reconsentTasks as $task)
        <tr><td><a class="font-semibold text-clinic-700 hover:underline" href="{{ route('subjects.show', $task->subject) }}">{{ $task->subject->subject_key }}</a><div class="text-xs text-slate-500">{{ $task->subject->site->code }}</div></td><td>A{{ $task->amendment->sequence }} · v{{ $task->amendment->to_version }}</td><td>{{ $task->consentDocument->consent_type }} v{{ $task->consentDocument->version }}</td><td>{{ \App\Support\ClinicTime::show($task->due_at) }}</td><td><span class="{{ in_array($task->effective_status, ['overdue','declined']) ? 'badge-amber' : ($task->effective_status === 'completed' ? 'badge-green' : 'badge-slate') }}">{{ \App\Support\ClinicalLabels::status($task->effective_status) }}</span></td><td>{{ $task->assignee?->name ?? 'Nieprzypisane' }}</td></tr>
    @empty<tr><td colspan="6" class="py-10 text-center text-slate-500">Brak zadań ponownej zgody.</td></tr>@endforelse
    </tbody></table></div>
</section>

<section class="card mt-7 overflow-hidden" aria-labelledby="deviations-title">
    <div class="card-body"><div class="eyebrow">Nadzór jakości</div><h2 id="deviations-title" class="section-title mt-2">Odchylenia od protokołu</h2><p class="mt-1 text-sm text-slate-500">Priorytet, osoba odpowiedzialna, termin, czas od zgłoszenia i kontrolowane zmiany statusu.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Numer</th><th>Zakres</th><th>Opis</th><th>Priorytet / czas od zgłoszenia</th><th>Osoba odpowiedzialna</th><th>Status / działanie</th></tr></thead><tbody>
    @forelse($deviations as $deviation)
        <tr>
            <td class="font-mono text-xs">{{ $deviation->deviation_number }}</td>
            <td>{{ $deviation->site?->code ?? 'badanie' }}<div class="text-xs text-slate-500">{{ $deviation->subject?->subject_key }}</div></td>
            <td class="max-w-sm"><span class="font-medium">{{ $deviation->title }}</span><div class="text-xs text-slate-500">{{ ['eligibility' => 'Kwalifikacja', 'consent' => 'Zgoda', 'visit_window' => 'Okno wizyty', 'treatment' => 'Leczenie', 'data_collection' => 'Zbieranie danych', 'safety' => 'Bezpieczeństwo', 'other' => 'Inna'][$deviation->category] ?? $deviation->category }}</div></td>
            <td><span class="{{ in_array($deviation->priority, ['high','critical']) ? 'badge-amber' : 'badge-slate' }}">{{ ['low' => 'Niski', 'medium' => 'Średni', 'high' => 'Wysoki', 'critical' => 'Krytyczny'][$deviation->priority] ?? $deviation->priority }}</span><div class="mt-1 text-xs {{ $deviation->is_overdue ? 'font-semibold text-red-700' : 'text-slate-500' }}">{{ $deviation->aging_days }} dni @if($deviation->is_overdue) · po terminie @endif</div></td>
            <td>{{ $deviation->assignee?->name ?? 'Nieprzypisane' }}</td>
            <td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($deviation->status) }}</span>@if($canManage && $deviation->status !== 'closed')<form class="mt-2 grid gap-2" method="post" action="{{ route('profile-a.deviations.update', $deviation) }}">@csrf @method('PATCH')<label class="sr-only" for="deviation-status-{{ $deviation->id }}">Nowy status</label><select id="deviation-status-{{ $deviation->id }}" name="status"><option value="triaged">Wstępnie ocenione</option><option value="in_progress">W toku</option><option value="awaiting_verification">Oczekuje na weryfikację</option><option value="resolved">Rozwiązane</option><option value="closed">Zamknięte</option></select><label class="sr-only" for="deviation-note-{{ $deviation->id }}">Działanie lub rezultat</label><input id="deviation-note-{{ $deviation->id }}" name="resolution_notes" placeholder="Działanie lub rezultat"><button class="btn-secondary" type="submit">Aktualizuj</button></form>@endif</td>
        </tr>
    @empty<tr><td colspan="6" class="py-10 text-center text-slate-500">Brak odchyleń.</td></tr>@endforelse
    </tbody></table></div>
    <div class="card-body border-t border-slate-200">
        <h3 class="font-semibold text-ink">Zgłoś odchylenie</h3>
        <form class="mt-4 grid gap-4 lg:grid-cols-3" method="post" action="{{ route('profile-a.deviations.store', $study) }}">@csrf
            <div><label for="deviation-subject">Uczestnik</label><select id="deviation-subject" name="subject_id"><option value="">Zakres badania/ośrodka</option>@foreach($study->subjects as $subject)<option value="{{ $subject->id }}">{{ $subject->site->code }} · {{ $subject->subject_key }}</option>@endforeach</select></div>
            <div><label for="deviation-site">Ośrodek</label><select id="deviation-site" name="study_site_id"><option value="">Całe badanie</option>@foreach($study->sites as $site)<option value="{{ $site->id }}">{{ $site->code }}</option>@endforeach</select></div>
            <div><label for="deviation-category">Kategoria</label><select id="deviation-category" name="category" required>@foreach(['eligibility' => 'Kwalifikacja', 'consent' => 'Zgoda', 'visit_window' => 'Okno wizyty', 'treatment' => 'Leczenie', 'data_collection' => 'Zbieranie danych', 'safety' => 'Bezpieczeństwo', 'other' => 'Inna'] as $category => $label)<option value="{{ $category }}">{{ $label }}</option>@endforeach</select></div>
            <div class="lg:col-span-2"><label for="deviation-new-title">Tytuł</label><input id="deviation-new-title" name="title" required></div>
            <div><label for="deviation-priority">Priorytet</label><select id="deviation-priority" name="priority" required><option value="low">Niski</option><option value="medium" selected>Średni</option><option value="high">Wysoki</option><option value="critical">Krytyczny</option></select></div>
            <div class="lg:col-span-3"><label for="deviation-description">Opis</label><textarea id="deviation-description" name="description" rows="3" minlength="10" required></textarea></div>
            <div><label for="deviation-detected">Wykryto</label><input id="deviation-detected" type="datetime-local" name="detected_at" value="{{ \App\Support\ClinicTime::input() }}" required></div>
            <div><label for="deviation-due">Termin</label><input id="deviation-due" type="datetime-local" name="due_at"></div>
            <div><label for="deviation-owner">Właściciel</label><select id="deviation-owner" name="assigned_to"><option value="">Nieprzypisane</option>@foreach($study->memberships->where('is_active', true)->unique('user_id') as $membership)<option value="{{ $membership->user_id }}">{{ $membership->user->name }}</option>@endforeach</select></div>
            <button class="btn-primary lg:col-span-3" type="submit">Zarejestruj odchylenie</button>
        </form>
    </div>
</section>

<section class="card mt-7 overflow-hidden" aria-labelledby="freeze-title">
    <div class="card-body"><div class="eyebrow">Kontrola danych</div><h2 id="freeze-title" class="section-title mt-2">Kontrolowane blokady danych</h2><p class="mt-1 text-sm text-slate-500">Blokada zatrzymuje modyfikacje w wybranym zakresie, pozostawiając dane dostępne do odczytu i przeglądu.</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th>Zakres</th><th>Obiekt</th><th>Aktywowano</th><th>Status</th><th></th></tr></thead><tbody>
    @forelse($freezes as $freeze)
        <tr><td>{{ ['study' => 'Badanie', 'subject' => 'Uczestnik', 'form' => 'Formularz eCRF'][$freeze->scope_type] ?? $freeze->scope_type }}</td><td>{{ $freeze->subject?->subject_key ?? ($freeze->formInstance ? $freeze->formInstance->visit->subject->subject_key.' / '.$freeze->formInstance->form->code : $study->code) }}</td><td>{{ \App\Support\ClinicTime::show($freeze->frozen_at) }}<div class="text-xs text-slate-500">{{ $freeze->creator?->name }}</div></td><td><span class="{{ $freeze->status === 'active' ? 'badge-amber' : 'badge-slate' }}">{{ \App\Support\ClinicalLabels::status($freeze->status) }}</span></td><td>@if($canFreeze && $freeze->status === 'active')<form class="flex gap-2" method="post" action="{{ route('profile-a.soft-freezes.release', $freeze) }}">@csrf<label class="sr-only" for="release-freeze-{{ $freeze->id }}">Powód zwolnienia</label><input id="release-freeze-{{ $freeze->id }}" name="reason" minlength="10" placeholder="Powód zwolnienia" required><button class="btn-secondary" type="submit">Zwolnij blokadę</button></form>@endif</td></tr>
    @empty<tr><td colspan="5" class="py-10 text-center text-slate-500">Brak aktywnych blokad danych.</td></tr>@endforelse
    </tbody></table></div>
    @if($canFreeze)
    <div class="card-body border-t border-slate-200"><form class="grid gap-4 lg:grid-cols-4" method="post" action="{{ route('profile-a.soft-freezes.store', $study) }}">@csrf
        <div><label for="freeze-scope">Zakres</label><select id="freeze-scope" name="scope_type" required><option value="study">Badanie</option><option value="subject">Uczestnik</option><option value="form">Formularz eCRF</option></select></div>
        <div><label for="freeze-subject">Uczestnik (jeśli dotyczy)</label><select id="freeze-subject" name="subject_id"><option value="">Nie dotyczy</option>@foreach($study->subjects as $subject)<option value="{{ $subject->id }}">{{ $subject->subject_key }}</option>@endforeach</select></div>
        <div><label for="freeze-form">Formularz eCRF (jeśli dotyczy)</label><select id="freeze-form" name="crf_form_instance_id"><option value="">Nie dotyczy</option>@foreach($study->subjects as $subject)@foreach($subject->visits as $visit)@foreach($visit->formInstances as $instance)<option value="{{ $instance->id }}">{{ $subject->subject_key }} · {{ $visit->code }} · {{ $instance->form->code }}</option>@endforeach @endforeach @endforeach</select></div>
        <div><label for="freeze-reason">Powód</label><input id="freeze-reason" name="reason" minlength="10" required></div>
        <button class="btn-primary lg:col-span-4" type="submit">Aktywuj blokadę danych</button>
    </form></div>
    @endif
</section>

@if($canManage)
<section class="card mt-7 overflow-hidden" aria-labelledby="access-review-title">
    <div class="card-body"><div class="eyebrow">Minimalny niezbędny dostęp</div><h2 id="access-review-title" class="section-title mt-2">Okresowy przegląd uprawnień</h2><p class="mt-1 text-sm text-slate-500">Po upływie terminu nierozstrzygnięta pozycja blokuje operacje kliniczne przypisanej roli. Własnego dostępu nie można zatwierdzić samodzielnie.</p></div>
    @foreach($campaigns as $campaign)
        <div class="border-t border-slate-200 p-5"><div class="flex flex-wrap items-center justify-between gap-3"><div><h3 class="font-semibold text-ink">{{ $campaign->name }}</h3><p class="text-xs text-slate-500">Termin {{ \App\Support\ClinicTime::show($campaign->due_at) }} · kolejny przegląd {{ $campaign->next_review_due_at->format('Y-m-d') }}</p></div><span class="{{ $campaign->status === 'completed' ? 'badge-green' : 'badge-amber' }}">{{ \App\Support\ClinicalLabels::status($campaign->status) }}</span></div>
        <div class="mt-4 overflow-x-auto"><table><thead><tr><th>Użytkownik</th><th>Zapisany zakres</th><th>Decyzja</th><th>Przegląd</th></tr></thead><tbody>@foreach($campaign->items as $item)<tr><td>{{ $item->membership->user->name }}<div class="text-xs text-slate-500">{{ $item->membership->user->email }}</div></td><td>{{ \App\Support\ClinicalLabels::role($item->snapshot_role) }} · {{ $item->membership->site?->code ?? 'całe badanie' }}</td><td><span class="badge-slate">{{ ['pending' => 'Oczekuje', 'retain' => 'Pozostaw dostęp', 'modify' => 'Zmień dostęp', 'revoke' => 'Odbierz dostęp'][$item->decision] ?? $item->decision }}</span></td><td>@if($item->decision === 'pending' && $item->membership->user_id !== auth()->id())<form class="grid min-w-[32rem] grid-cols-4 gap-2" method="post" action="{{ route('profile-a.access-review-items.decide', $item) }}">@csrf<label class="sr-only" for="decision-{{ $item->id }}">Decyzja</label><select id="decision-{{ $item->id }}" name="decision"><option value="retain">Pozostaw dostęp</option><option value="modify">Zmień dostęp</option><option value="revoke">Odbierz dostęp</option></select><label class="sr-only" for="role-{{ $item->id }}">Rola po zmianie</label><select id="role-{{ $item->id }}" name="approved_role"><option value="">Bez zmiany</option>@foreach($studyRoles as $role)<option value="{{ $role->value }}">{{ \App\Support\ClinicalLabels::role($role) }}</option>@endforeach</select><label class="sr-only" for="note-{{ $item->id }}">Uzasadnienie</label><input id="note-{{ $item->id }}" class="col-span-2" name="notes" minlength="10" placeholder="Uzasadnienie decyzji" required><button class="btn-secondary col-span-4" type="submit">Zapisz decyzję</button></form>@elseif($item->membership->user_id === auth()->id())<span class="text-xs text-slate-500">Wymagana decyzja innej osoby</span>@endif</td></tr>@endforeach</tbody></table></div></div>
    @endforeach
    @if(!$campaigns->contains('status', 'open'))
    <div class="card-body border-t border-slate-200"><form class="grid gap-4 lg:grid-cols-5" method="post" action="{{ route('profile-a.access-reviews.store', $study) }}">@csrf
        <div><label for="review-name">Nazwa kampanii</label><input id="review-name" name="name" value="Recertyfikacja {{ now()->format('Y-m') }}" required></div>
        <div><label for="review-start">Okres od</label><input id="review-start" type="date" name="period_start" value="{{ now()->startOfQuarter()->toDateString() }}" required></div>
        <div><label for="review-end">Okres do</label><input id="review-end" type="date" name="period_end" value="{{ now()->endOfQuarter()->toDateString() }}" required></div>
        <div><label for="review-due">Termin decyzji</label><input id="review-due" type="datetime-local" name="due_at" value="{{ \App\Support\ClinicTime::input(now()->addDays(14)) }}" required></div>
        <div><label for="review-next">Kolejny przegląd</label><input id="review-next" type="datetime-local" name="next_review_due_at" value="{{ \App\Support\ClinicTime::input(now()->addYear()) }}" required></div>
        <button class="btn-primary lg:col-span-5" type="submit">Rozpocznij przegląd i zapisz bieżący zakres</button>
    </form></div>
    @endif
</section>
@endif
@endsection
