@extends('layouts.app')
@section('title', 'Użytkownicy')
@section('content')
<div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end"><div><div class="eyebrow">Administracja</div><h1 class="mt-2 text-3xl font-semibold text-ink">Użytkownicy organizacji</h1><p class="mt-2 text-sm text-slate-500">Zarządzaj kontami, rolami administracyjnymi i dostępem do systemu.</p></div></div>

<section class="card mt-7 overflow-hidden"><div class="overflow-x-auto"><table><thead><tr><th scope="col">Użytkownik</th><th scope="col">Ostatnie logowanie</th><th scope="col">Role w badaniach</th><th scope="col">Rola i status konta</th><th scope="col"><span class="sr-only">Działania</span></th></tr></thead><tbody>
@foreach($tenant->users as $user)
<tr>
    <td><span class="font-medium">{{ $user->name }}</span><div class="text-xs text-slate-500">{{ $user->email }}</div></td>
    <td>{{ \App\Support\ClinicTime::show($user->last_login_at) ?: 'Brak logowania' }}</td><td>{{ $user->active_delegations_count }}</td>
    <td>@if($user->tenant_role->value === 'platform_admin' && auth()->user()->tenant_role->value !== 'platform_admin')<span class="badge-slate">{{ \App\Support\ClinicalLabels::role('platform_admin') }}</span>@else<form id="user-{{ $user->id }}" method="post" action="{{ route('tenant.users.update', $user) }}">@csrf @method('PUT')</form><label class="sr-only" for="user-{{ $user->id }}-role">Rola w organizacji: {{ $user->name }}</label><select id="user-{{ $user->id }}-role" name="tenant_role" form="user-{{ $user->id }}"><option value="member" @selected($user->tenant_role->value === 'member')>{{ \App\Support\ClinicalLabels::role('member') }}</option><option value="tenant_admin" @selected(in_array($user->tenant_role->value, ['tenant_admin', 'platform_admin']))>{{ \App\Support\ClinicalLabels::role('tenant_admin') }}</option></select><label class="sr-only" for="user-{{ $user->id }}-status">Status konta: {{ $user->name }}</label><select id="user-{{ $user->id }}-status" class="mt-2" name="status" form="user-{{ $user->id }}"><option value="active" @selected($user->status === 'active')>{{ \App\Support\ClinicalLabels::status('active') }}</option><option value="inactive" @selected($user->status === 'inactive')>{{ \App\Support\ClinicalLabels::status('inactive') }}</option></select>@endif</td>
    <td>@if($user->tenant_role->value !== 'platform_admin' || auth()->user()->tenant_role->value === 'platform_admin')<label class="sr-only" for="user-{{ $user->id }}-reason">Powód zmiany konta: {{ $user->name }}</label><input id="user-{{ $user->id }}-reason" name="reason" form="user-{{ $user->id }}" placeholder="Powód zmiany" minlength="10" required><button class="btn-secondary mt-2" form="user-{{ $user->id }}" type="submit">Zapisz</button>@endif</td>
</tr>
@endforeach
</tbody></table></div></section>

<section class="card card-body mt-6"><h2 class="section-title">Zaproś osobę</h2><p class="mt-1 text-sm text-slate-500">Osoba ustawi własne hasło. Rolę w badaniu nadasz później na stronie badania.</p>
    <form class="mt-4 grid gap-4 sm:grid-cols-[1fr_1fr_auto]" method="post" action="{{ route('tenant.invitations.store') }}">@csrf
        <div><label for="invitation-name">Imię i nazwisko</label><input id="invitation-name" name="name" value="{{ old('name') }}" autocomplete="off" required></div>
        <div><label for="invitation-email">Adres e-mail</label><input id="invitation-email" type="email" name="email" value="{{ old('email') }}" autocomplete="off" required></div>
        <button class="btn-primary self-end" type="submit">Wyślij zaproszenie</button>
    </form>
</section>

<section class="card card-body mt-6"><h2 class="section-title">Ostatnie zaproszenia</h2><div class="mt-4 overflow-x-auto"><table><thead><tr><th scope="col">E-mail</th><th scope="col">Wygasa</th><th scope="col">Status</th></tr></thead><tbody>@forelse($tenant->userInvitations as $invitation)<tr><td>{{ $invitation->email }}</td><td>{{ \App\Support\ClinicTime::show($invitation->expires_at) }}</td><td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($invitation->accepted_at ? 'accepted' : ($invitation->expires_at->isPast() ? 'expired' : 'pending')) }}</span></td></tr>@empty<tr><td colspan="3" class="py-8 text-center text-slate-500">Brak zaproszeń.</td></tr>@endforelse</tbody></table></div></section>
@endsection
