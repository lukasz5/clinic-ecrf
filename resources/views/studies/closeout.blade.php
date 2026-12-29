@extends('layouts.app')
@section('title', 'Zamknięcie badania · '.$study->code)
@section('content')
@php
    $moment = fn ($value) => \App\Support\ClinicTime::show($value);
    $nextStep = collect($steps)->firstWhere('done', false);
    $statusLabel = ['active' => 'Badanie w toku', 'suspended' => 'Badanie wstrzymane', 'closed' => 'Badanie zamknięte', 'archived' => 'Badanie zarchiwizowane'][$study->status->value]
        ?? \App\Support\ClinicalLabels::status($study->status);
@endphp
<div>
    <a class="text-sm font-medium text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
    <div class="mt-5"><span class="{{ $locked ? 'badge-green' : 'badge-slate' }}">{{ $statusLabel }}</span></div>
    <h1 class="mt-3 text-3xl font-semibold tracking-tight text-ink">Zamknięcie badania</h1>
    <p class="mt-2 max-w-3xl text-sm text-slate-600">Tu zablokujesz bazę danych i zamkniesz badanie. Program najpierw sprawdza, czy wszystkie sprawy są rozwiązane, a stan badania potwierdzają dwie osoby.</p>
</div>

<section class="card card-body mt-7" aria-labelledby="closeout-steps">
    <h2 class="section-title" id="closeout-steps">{{ $nextStep ? 'Następny krok: '.mb_strtolower(mb_substr($nextStep['title'], 0, 1)).mb_substr($nextStep['title'], 1) : 'Badanie jest zamknięte i zarchiwizowane' }}</h2>
    @if($nextStep)<p class="mt-1 text-sm text-slate-600">{{ $nextStep['hint'] }}</p>@endif
    <ol class="mt-5 grid gap-2 text-sm md:grid-cols-2 xl:grid-cols-3">
        @foreach($steps as $step)
        <li class="flex items-start gap-3 rounded-xl border border-slate-200 p-3" @if($step === $nextStep) aria-current="step" @endif><span class="{{ $step['done'] ? 'badge-green' : ($step === $nextStep ? 'badge-amber' : 'badge-slate') }} shrink-0">{{ $step['done'] ? 'Gotowe' : ($step === $nextStep ? 'Teraz' : 'Później') }}</span><span>{{ $loop->iteration }}. {{ $step['title'] }}</span></li>
        @endforeach
    </ol>
</section>

@if($blockers !== [])
<section class="card mt-6 overflow-hidden" aria-labelledby="closeout-blockers">
    <div class="card-body"><h2 class="section-title" id="closeout-blockers">Co wstrzymuje zamknięcie</h2><p class="mt-1 text-sm text-slate-600">Lista znika, gdy wszystkie pozycje są rozwiązane. Dopiero wtedy można {{ $needsSummary ? 'przygotować podsumowanie' : 'zablokować bazę' }}.</p></div>
    <ul class="divide-y divide-slate-100 border-t border-slate-100">
        @foreach($blockers as $blocker)
        <li class="flex flex-col gap-2 px-5 py-4 sm:flex-row sm:items-start sm:justify-between sm:px-6"><div><div class="font-semibold text-ink">{{ $blocker['label'] }}@if($blocker['count'] !== null): {{ $blocker['count'] }}@endif</div><p class="mt-1 max-w-3xl text-sm text-slate-600">{{ $blocker['hint'] }}</p></div>@if($blocker['url'])<a class="btn-secondary shrink-0 self-start" href="{{ $blocker['url'] }}" aria-label="Przejdź: {{ $blocker['label'] }}">Przejdź</a>@endif</li>
        @endforeach
    </ul>
</section>
@endif

@if($unfinishedSubjects->isNotEmpty())
<section class="card mt-6 overflow-hidden" id="uczestnicy" aria-labelledby="closeout-subjects">
    <div class="card-body"><h2 class="section-title" id="closeout-subjects">Uczestnicy, których udział jeszcze trwa</h2><p class="mt-1 text-sm text-slate-600">Udział kończy się na stronie uczestnika.@if($unfinishedSubjects->count() === $listLimit) Lista pokazuje pierwszych {{ $listLimit }} uczestników.@endif</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th scope="col">Uczestnik</th><th scope="col">Ośrodek</th><th scope="col">Status</th></tr></thead><tbody>
        @foreach($unfinishedSubjects as $subject)
        <tr><td><a class="font-semibold text-clinic-700 hover:underline" href="{{ route('subjects.show', $subject) }}">{{ $subject->subject_key }}</a></td><td>{{ $subject->site->code }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($subject->status) }}</span></td></tr>
        @endforeach
    </tbody></table></div>
</section>
@endif

@if($pendingForms->isNotEmpty())
<section class="card mt-6 overflow-hidden" id="formularze" aria-labelledby="closeout-forms">
    <div class="card-body"><h2 class="section-title" id="closeout-forms">Formularze do dokończenia</h2><p class="mt-1 text-sm text-slate-600">Każdy formularz musi być zablokowany albo mieć podany powód, dla którego pozostanie pusty.@if($pendingForms->count() === $listLimit) Lista pokazuje pierwszych {{ $listLimit }} formularzy.@endif</p></div>
    <div class="overflow-x-auto"><table><thead><tr><th scope="col">Uczestnik</th><th scope="col">Wizyta i formularz</th><th scope="col">Status</th><th scope="col">Co dalej</th></tr></thead><tbody>
        @foreach($pendingForms as $row)
        <tr><td><a class="font-semibold text-clinic-700 hover:underline" href="{{ route('subjects.show', $row['instance']->visit->subject) }}">{{ $row['instance']->visit->subject->subject_key }}</a></td><td>{{ $row['instance']->visit->code }} / {{ $row['instance']->form->code }}</td><td><span class="badge-amber">{{ \App\Support\ClinicalLabels::status($row['instance']->status) }}</span></td><td class="min-w-64 max-w-md text-sm text-slate-600">{{ mb_strtoupper(mb_substr($row['hint'], 0, 1)).mb_substr($row['hint'], 1) }}</td></tr>
        @endforeach
    </tbody></table></div>
</section>
@endif

@if(!$locked && $needsSummary && !$enoughPeople)
<div class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-slate-700" role="note"><strong>Potrzebne są dwie uprawnione osoby.</strong> Podsumowanie przygotowuje jedna, a zatwierdza druga. Obie muszą być administratorem sponsora lub menedżerem danych z zakresem całego badania, z aktualnym szkoleniem i przeglądem dostępu. {{ $delegations->isEmpty() ? 'Teraz nie ma żadnej takiej osoby.' : 'Teraz jest jedna: '.$delegations->first()->user->name.'.' }} <a class="font-medium text-clinic-700 underline" href="{{ route('studies.show', $study) }}#zespol">Przejdź do zespołu badania</a></div>
@endif

@if($needsSummary)
<section class="card card-body mt-6" id="podsumowanie" aria-labelledby="closeout-summary">
    <h2 class="section-title" id="closeout-summary">Podsumowanie zamknięcia</h2>
    <p class="mt-1 max-w-3xl text-sm text-slate-600">Podsumowanie utrwala stan formularzy, podpisów i zgód wraz z sumami kontrolnymi. Jeżeli potem coś się zmieni, straci ważność i trzeba będzie przygotować nowe.</p>
    @if($snapshot)
    <div class="mt-5 rounded-xl border border-slate-200 p-4 text-sm">
        <div class="flex flex-wrap items-center gap-3"><span class="{{ $snapshotApproved ? 'badge-green' : 'badge-amber' }}">{{ !$snapshotCurrent ? 'Nieaktualne' : ($snapshotApproved ? 'Zatwierdzone' : 'Czeka na zatwierdzenie') }}</span><span class="font-semibold text-ink">Podsumowanie {{ $snapshot->lock_generation }}.{{ $snapshot->attempt }}</span></div>
        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
            <div><dt class="text-slate-500">Przygotowanie</dt><dd>{{ $snapshot->maker?->name }}, {{ $moment($snapshot->made_at) }}</dd></div>
            <div><dt class="text-slate-500">Zatwierdzenie</dt><dd>{{ $snapshot->approval ? $snapshot->approval->approver?->name.', '.$moment($snapshot->approval->approved_at) : 'Jeszcze nie ma' }}</dd></div>
            <div class="sm:col-span-2"><dt class="text-slate-500">Uzasadnienie</dt><dd>{{ $snapshot->reason }}</dd></div>
            @if($snapshot->approval)<div class="sm:col-span-2"><dt class="text-slate-500">Oświadczenie osoby zatwierdzającej</dt><dd>{{ $snapshot->approval->attestation }}</dd></div>@endif
        </dl>
        <p class="mt-3 text-xs text-slate-500">Suma kontrolna SHA-256: <span class="break-all font-mono">{{ $snapshot->manifest_sha256 }}</span></p>
        @if(!$snapshotCurrent)<p class="mt-3 text-slate-700">{{ $locked ? 'Podsumowanie nie zgadza się z obecnym stanem badania albo uprawnieniami osób, które je podpisały. Przed zamknięciem badania odblokuj bazę, przygotuj nowe podsumowanie i zablokuj ją ponownie.' : 'Po przygotowaniu podsumowania zmieniły się dane, konfiguracja albo uprawnienia osób, które je podpisały. Przygotuj nowe. Poprzednie zostanie w historii.' }}</p>@endif
    </div>
    @endif

    @if($readyToPrepare && $canLock)
    <form class="mt-5 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('profile-a.closeout.prepare', $study) }}">@csrf
        <div><label for="closeout-reason">Uzasadnienie podsumowania</label><input id="closeout-reason" name="reason" value="{{ old('closeout_form') === 'prepare' ? old('reason') : '' }}" minlength="10" maxlength="2000" placeholder="Zakończono zbieranie i kontrolę danych" required><input type="hidden" name="closeout_form" value="prepare"></div>
        <div><label for="closeout-password">Hasło</label><input id="closeout-password" type="password" name="password" autocomplete="current-password" required></div>
        <button class="btn-primary self-end" type="submit">Przygotuj podsumowanie</button>
    </form>
    @elseif($snapshot && $snapshotCurrent && !$snapshotApproved && !$locked)
        @if($snapshot->made_by === auth()->id())
        <p class="mt-5 text-sm text-slate-700">To podsumowanie zatwierdza inna uprawniona osoba: {{ $delegations->where('user_id', '!=', auth()->id())->map(fn ($membership) => $membership->user->name)->join(', ', ' albo ') ?: 'dodaj ją w zespole badania' }}.</p>
        @elseif($canLock)
        <form class="mt-5 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('profile-a.closeout.approve', $snapshot) }}">@csrf
            <div><label for="closeout-attestation">Oświadczenie po sprawdzeniu podsumowania i braków w danych</label><input id="closeout-attestation" name="attestation" value="{{ old('attestation') }}" minlength="10" maxlength="2000" placeholder="Sprawdzono stan badania i wyjaśnienia braków" required></div>
            <div><label for="closeout-approval-password">Hasło</label><input id="closeout-approval-password" type="password" name="password" autocomplete="current-password" required></div>
            <button class="btn-primary self-end" type="submit">Zatwierdź podsumowanie</button>
        </form>
        @endif
    @elseif(!$snapshot && $blockers !== [])
    <p class="mt-5 text-sm text-slate-700">Podsumowanie przygotujesz po rozwiązaniu spraw z listy powyżej.</p>
    @endif
    @if($earlierSnapshots->isNotEmpty())
    <details class="mt-5"><summary class="cursor-pointer text-sm font-semibold text-ink">Wcześniejsze podsumowania: {{ $earlierSnapshots->count() }}</summary><ul class="mt-3 space-y-2 text-sm text-slate-600">@foreach($earlierSnapshots as $earlier)<li>Podsumowanie {{ $earlier->lock_generation }}.{{ $earlier->attempt }}: {{ $earlier->maker?->name }}, {{ $moment($earlier->made_at) }}. {{ $earlier->approval ? 'Zatwierdzenie: '.$earlier->approval->approver?->name.'.' : 'Bez zatwierdzenia.' }}</li>@endforeach</ul></details>
    @endif
</section>
@endif

@if(array_sum($gaps) > 0)
<section class="card mt-6 overflow-hidden" id="braki" aria-labelledby="closeout-gaps">
    <div class="card-body"><h2 class="section-title" id="closeout-gaps">Wyjaśnione braki w danych</h2><p class="mt-1 max-w-3xl text-sm text-slate-600">Te braki mają zapisany powód i nie wstrzymują zamknięcia. Osoba zatwierdzająca podsumowanie sprawdza, czy wyjaśnienia są wystarczające.</p>
        <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">@foreach(['subjects_withdrawn' => 'Wycofani uczestnicy', 'visits_missed' => 'Wizyty pominięte', 'visits_not_done' => 'Wizyty niewykonane', 'forms_missed' => 'Formularze pominięte', 'forms_not_applicable' => 'Formularze niedotyczące', 'forms_incomplete_after_withdrawal' => 'Formularze niepełne po wycofaniu zgody'] as $key => $label)<div><dt class="text-slate-500">{{ $label }}</dt><dd class="font-semibold text-ink">{{ $gaps[$key] }}</dd></div>@endforeach</dl></div>
    @if($gapForms->isNotEmpty())
    <div class="overflow-x-auto"><table><thead><tr><th scope="col">Uczestnik</th><th scope="col">Wizyta i formularz</th><th scope="col">Rodzaj braku</th><th scope="col">Powód</th></tr></thead><tbody>
        @foreach($gapForms as $gap)
        <tr><td><a class="font-semibold text-clinic-700 hover:underline" href="{{ route('subjects.show', $gap['subject']) }}">{{ $gap['subject']->subject_key }}</a></td><td>{{ $gap['form'] }}</td><td>{{ $gap['kind'] }}</td><td class="min-w-64 max-w-md text-sm text-slate-600">{{ $gap['reason'] }}</td></tr>
        @endforeach
    </tbody></table></div>
    @if($gapForms->count() >= $listLimit)<p class="card-body text-sm text-slate-600">Lista jest skrócona. Wszystkie powody są przy formularzach uczestników i w historii działań.</p>@endif
    @endif
</section>
@endif

<section class="card card-body mt-6" id="blokada" aria-labelledby="closeout-lock">
    <h2 class="section-title" id="closeout-lock">Blokada bazy</h2>
    @if($locked)
    <p class="mt-1 text-sm text-slate-600">Baza jest zablokowana @if($study->database_locked_at) od {{ $moment($study->database_locked_at) }}@endif. Numer blokady: {{ $study->lock_generation }}.</p>
        @if($pendingUnlock)
        <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 p-4"><div class="font-semibold text-ink">Wniosek o odblokowanie bazy czeka na decyzję</div><p class="mt-1 text-sm text-slate-700">Wnioskodawca: {{ $pendingUnlock->requester?->name }}. Powód: {{ $pendingUnlock->request_reason }}</p>
            @if($canLock && $pendingUnlock->requested_by !== auth()->id())
            <div class="mt-4 grid gap-4 sm:grid-cols-2">@foreach(['approve' => 'Zatwierdź odblokowanie', 'reject' => 'Odrzuć wniosek'] as $decision => $label)<form class="space-y-3" method="post" action="{{ route('study-unlock-requests.'.$decision, $pendingUnlock) }}">@csrf<div><label for="unlock-reason-{{ $decision }}">Uzasadnienie decyzji</label><input id="unlock-reason-{{ $decision }}" name="reason" minlength="10" required></div><div><label for="unlock-password-{{ $decision }}">Hasło</label><input id="unlock-password-{{ $decision }}" type="password" name="password" autocomplete="current-password" required></div><button class="{{ $decision === 'approve' ? 'btn-primary' : 'btn-secondary' }} w-full" type="submit">{{ $label }}</button></form>@endforeach</div>
            @elseif($canLock)<p class="mt-3 text-sm text-slate-700">Decyzję podejmuje inna osoba niż wnioskodawca.</p>@endif
        </div>
        @elseif($canLock && $study->status->value === 'database_locked')
        <details class="mt-4"><summary class="cursor-pointer text-sm font-semibold text-ink">Dane wymagają zmiany? Złóż wniosek o odblokowanie</summary>
            <form class="mt-4 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('studies.database-unlock-requests.store', $study) }}">@csrf
                <div><label for="unlock-request-reason">Powód odblokowania bazy</label><input id="unlock-request-reason" name="reason" minlength="10" required></div>
                <div><label for="unlock-request-password">Hasło</label><input id="unlock-request-password" type="password" name="password" autocomplete="current-password" required></div>
                <button class="btn-secondary self-end" type="submit">Złóż wniosek</button>
            </form><p class="mt-2 text-xs text-slate-500">Wniosek rozpatruje druga osoba. Po odblokowaniu badanie jest wstrzymane, a ponowna blokada wymaga nowego podsumowania.</p>
        </details>
        @endif
    @elseif($readyToLock && $canLock)
    <p class="mt-1 max-w-3xl text-sm text-slate-600">Po zablokowaniu nikt nie zmieni danych. Odblokowanie jest możliwe tylko na wniosek zatwierdzony przez drugą osobę.</p>
    <form class="mt-5 grid gap-4 rounded-xl border border-amber-200 bg-amber-50 p-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('studies.database-lock', $study) }}">@csrf
        <div><label for="lock-reason">Uzasadnienie blokady bazy</label><input id="lock-reason" name="reason" minlength="10" maxlength="2000" required></div>
        <div><label for="lock-password">Hasło</label><input id="lock-password" type="password" name="password" autocomplete="current-password" required></div>
        <button class="btn-primary self-end" type="submit">Zablokuj bazę</button>
    </form>
    @elseif($readyToLock)
    <p class="mt-1 text-sm text-slate-600">Bazę można zablokować. Robi to administrator sponsora albo menedżer danych z zakresem całego badania.</p>
    @else
    <p class="mt-1 text-sm text-slate-600">Bazę zablokujesz {{ $needsSummary ? 'po zatwierdzeniu podsumowania' : 'po rozwiązaniu spraw z listy powyżej' }}.</p>
    @endif
</section>

<section class="card card-body mt-6" id="zamkniecie" aria-labelledby="closeout-close">
    <h2 class="section-title" id="closeout-close">Zamknięcie i archiwizacja</h2>
    @if($study->status->value === 'database_locked' && $pendingUnlock)
    <p class="mt-1 text-sm text-slate-600">Badanie zamkniesz po decyzji w sprawie odblokowania bazy.</p>
    @elseif($study->status->value === 'database_locked' && $canManage)
    <p class="mt-1 max-w-3xl text-sm text-slate-600">Zamknięcia nie można cofnąć. Badanie pozostanie dostępne tylko do odczytu, a zdarzenia bezpieczeństwa nadal będzie można zgłaszać.</p>
    <form class="mt-5 grid gap-4 lg:grid-cols-[1.4fr_1fr_auto]" method="post" action="{{ route('studies.close', $study) }}">@csrf
        <div><label for="close-reason">Powód zamknięcia</label><input id="close-reason" name="reason" minlength="10" maxlength="2000" required></div>
        <div><label for="close-password">Hasło</label><input id="close-password" type="password" name="password" autocomplete="current-password" required></div>
        <button class="btn-primary self-end" type="submit">Zamknij badanie</button>
    </form>
    @elseif($study->status->value === 'closed')
    <p class="mt-1 max-w-3xl text-sm text-slate-600">Badanie jest zamknięte. Został ostatni etap: eksport całego badania zapisany w archiwum. Program poprowadzi Cię krok po kroku.</p>
    <div class="mt-4 flex flex-wrap gap-3"><a class="btn-primary" href="{{ route('studies.retention', $study) }}">Przejdź do archiwizacji</a></div>
    @elseif($study->status->value === 'archived')
    <p class="mt-1 text-sm text-slate-600">Badanie jest zamknięte i zarchiwizowane od {{ $moment($study->archived_at) }}. <a class="font-medium text-clinic-700 underline" href="{{ route('studies.retention', $study) }}">Zobacz kopię w archiwum</a></p>
    @else
    <p class="mt-1 text-sm text-slate-600">Badanie zamkniesz po zablokowaniu bazy.</p>
    @endif
</section>
@endsection
