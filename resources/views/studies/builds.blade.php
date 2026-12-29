@extends('layouts.app')
@section('title', 'Konfiguracja · '.$study->code)
@section('content')
<a class="underline" href="{{ route('studies.show', $study) }}">← {{ $study->code }}</a>
<h1 class="mt-4 text-3xl font-semibold">Wersje konfiguracji badania</h1>
<p class="mt-3">Pakiet utrwala wersje CRF, harmonogram, zgody, mapowania i retencję. Zatwierdza go druga uprawniona osoba po przeglądzie. Bez zatwierdzonego pakietu badania nie można uruchomić.</p>
<section class="card mt-6" aria-labelledby="preparation-preview-title"><div class="card-body">
    <h2 class="section-title" id="preparation-preview-title">Co obejmie nowy pakiet</h2>
    <p class="mt-1 text-sm text-slate-600">Podgląd bieżącej konfiguracji. Przy tworzeniu pakietu serwer ponownie sprawdzi jej aktualny stan.</p>
    @if($preparationPreview['errors'])
    <div role="alert" class="alert-error mt-4">
        <p>Konfiguracja wymaga poprawienia przed utworzeniem pakietu.</p>
        <ul class="list-disc pl-5">@foreach($preparationPreview['errors'] as $messages)@foreach($messages as $message)<li>{{ $message }}</li>@endforeach @endforeach</ul>
    </div>
    @else
    <dl class="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
        @foreach(['forms' => 'Opublikowane formularze CRF', 'visits' => 'Aktywne wizyty', 'consent_documents' => 'Zatwierdzone dokumenty zgody', 'clinical_mappings' => 'Zatwierdzone mapowania', 'retention_policies' => 'Zatwierdzone zasady retencji'] as $key => $label)
        <div><dt class="text-slate-600">{{ $label }}</dt><dd class="font-semibold">{{ $preparationPreview['counts'][$key] }}</dd></div>
        @endforeach
        <div><dt class="text-slate-600">Aktywny profil</dt><dd class="font-semibold">{{ $preparationPreview['profile'] ? $preparationPreview['profile']['code'].' · wersja '.$preparationPreview['profile']['version'] : 'Brak aktywnego profilu' }}</dd></div>
    </dl>
    @endif
    @if(array_sum($preparationPreview['drafts']) > 0)
    <div role="note" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm">
        <p>Wersje robocze nie wejdą do pakietu. Sprawdź, czy potrzebują niezależnego zatwierdzenia.</p>
        <ul class="list-disc pl-5">
            @foreach(['forms' => 'Formularze CRF', 'consent_documents' => 'Dokumenty zgody'] as $key => $label)
            @if($preparationPreview['drafts'][$key] > 0)<li>{{ $label }}: {{ $preparationPreview['drafts'][$key] }}</li>@endif
            @endforeach
        </ul>
    </div>
    @endif
</div></section>
<section class="card mt-6" aria-labelledby="build-create-title"><div class="card-body">
    <h2 class="section-title" id="build-create-title">Przygotuj pakiet do przeglądu</h2>
    @if($study->status->locksConfiguration())
    <p class="mt-2 text-sm">Baza badania jest zablokowana albo badanie zakończono, dlatego konfiguracji nie można już zmienić.</p>
    @elseif($hasPending)
    <p class="mt-2 text-sm" role="status">Istnieje pakiet oczekujący na niezależny przegląd. Nie można równolegle wygenerować kolejnego pakietu.</p>
    @elseif($study->active_study_build_release_id && $amendments->isEmpty())
    <p class="mt-2 text-sm">Kolejna konfiguracja wymaga kontrolowanej poprawki protokołu. Najpierw <a class="underline" href="{{ route('profile-a.index', $study) }}">przygotuj poprawkę</a> względem aktywnej wersji.</p>
    @elseif(! $canGenerate)
    <p class="mt-2 text-sm">Pakiet może utworzyć administrator sponsora lub menedżer danych z zakresem całego badania i aktualnym szkoleniem. Szkolenie potwierdza inna osoba w sekcji <a class="underline" href="{{ route('studies.show', $study) }}#zespol">Użytkownicy, role i szkolenia</a>.</p>
    @else
    <p class="mt-2 text-sm"><a class="underline" href="{{ route('studies.show', $study) }}">Uzupełnij formularze, zgody i harmonogram w karcie badania.</a> Przed wygenerowaniem pakietu sprawdź wersje wszystkich elementów. Kolejne zmiany po uruchomieniu wymagają poprawki protokołu.</p>
    <form class="mt-4 grid gap-4" method="post" action="{{ route('clinical-extensions.study-builds.store', $study) }}">
        @csrf
        @if($study->active_study_build_release_id)
        <div><label for="build-amendment">Poprawka protokołu</label>
        <select name="protocol_amendment_id" id="build-amendment" required>
            <option value="">Wybierz poprawkę</option>
            @foreach($amendments as $amendment)<option value="{{ $amendment->id }}" @selected((string) old('protocol_amendment_id') === (string) $amendment->id)>Wersja {{ $amendment->to_version }} · {{ $amendment->title }}</option>@endforeach
        </select></div>
        @endif
        <button class="btn-primary justify-self-start" type="submit" @disabled($preparationPreview['errors'])>Utwórz pakiet konfiguracji</button>
    </form>
    @endif
</div></section>
<h2 class="mt-8 text-xl font-semibold">Historia pakietów</h2>
@forelse($releases as $release)
<section class="card mt-4"><div class="card-body">
    <h3 class="section-title">Konfiguracja {{ $release->version }} · protokół {{ $release->protocol_version }}</h3>
    <p class="mt-1 text-sm">{{ ['draft' => 'Oczekuje na przegląd', 'approved' => 'Zatwierdzona', 'superseded' => 'Zastąpiona'][$release->status] ?? $release->status }}@if($study->active_study_build_release_id === $release->id) · Aktywna konfiguracja
    @endif
    </p>
    @if($release->protocolAmendment)<p class="text-sm">Poprawka: {{ $release->protocolAmendment->title }}</p>@endif
    <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
        @foreach(['forms' => 'Formularze CRF', 'visits' => 'Wizyty', 'consent_documents' => 'Dokumenty zgody', 'clinical_mappings' => 'Mapowania', 'retention_policies' => 'Zasady retencji'] as $key => $label)
        <div><dt class="text-slate-600">{{ $label }}</dt><dd class="font-semibold">{{ data_get($release->manifest, 'counts.'.$key, 0) }}</dd></div>
        @endforeach
    </dl>
    <p class="mt-3 text-xs text-slate-600">SHA-256 pakietu <span class="break-all font-mono">{{ $release->manifest_sha256 }}</span></p>
    <details class="mt-3"><summary class="cursor-pointer underline">Przejrzyj utrwaloną konfigurację</summary><pre class="mt-3 max-h-96 overflow-auto whitespace-pre-wrap break-words text-xs" tabindex="0" role="region" aria-label="Zawartość pakietu {{ $release->version }}">{{ json_encode($release->manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre></details>
    @if($release->status === 'draft' && $release->generated_by === auth()->id())
    <p class="mt-4 text-sm">Ten pakiet musi zatwierdzić druga uprawniona osoba.</p>
    @elseif($release->status === 'draft' && $canApprove && ! $study->status->locksConfiguration())
    <form class="mt-4 grid gap-3" method="post" action="{{ route('clinical-extensions.study-builds.approve', $release) }}">
        @csrf
        <div><label for="build-password-{{ $release->id }}">Potwierdź hasłem po przeglądzie konfiguracji</label>
        <input type="password" name="password" id="build-password-{{ $release->id }}" autocomplete="current-password" maxlength="1000" required></div>
        <button class="btn-primary justify-self-start" type="submit">Zatwierdź niezależnie</button>
    </form>
    @elseif($release->status === 'draft')
    <p class="mt-4 text-sm">Pakiet zatwierdza administrator sponsora lub menedżer danych z zakresem całego badania i aktualnym szkoleniem, inny niż autor pakietu.</p>
    @endif
    @if($release->status === 'approved' && $study->active_study_build_release_id !== $release->id)<p class="mt-3 text-sm">Zatwierdzenie nie przełącza aktywnej konfiguracji poprawki. Promocja poprawki jest osobnym krokiem.</p>@endif
</div></section>
@empty
<p class="mt-4 text-sm">Nie utworzono jeszcze pakietu konfiguracji.</p>
@endforelse
<div class="mt-6">{{ $releases->links() }}</div>
@endsection
