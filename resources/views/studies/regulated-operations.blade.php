@extends('layouts.app')
@section('title', 'Operacje regulowane · '.$study->code)
@section('content')
<div class="flex flex-col justify-between gap-5 lg:flex-row lg:items-end">
    <div>
        <div class="flex flex-wrap items-center gap-3 text-sm font-medium">
            <a class="text-clinic-700 hover:underline" href="{{ route('regulated.workbench', $study) }}">← Konfiguracja profilu</a>
            <span aria-hidden="true" class="text-slate-300">/</span>
            <a class="text-clinic-700 hover:underline" href="{{ route('studies.show', $study) }}">{{ $study->code }}</a>
        </div>
        <div class="eyebrow mt-5">Profile B / C / D / MIXED</div>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight text-ink">Operacyjny worklist procesów regulowanych</h1>
        <p class="mt-2 max-w-4xl text-sm text-slate-500">Stronicowany odczyt bieżących rekordów 0.5. Widok pokazuje wyłącznie jawne metadane operacyjne; zaszyfrowane payloady, ramiona leczenia, kody alokacji i podpisy źródłowe nie są pobierane.</p>
    </div>
    <div class="text-right">
        @if($profile)
            <span class="badge-green">Profil {{ $profile['code'] }} v{{ $profile['version'] }}</span>
            <div class="mt-2 max-w-md text-xs text-slate-500">{{ implode(' · ', $profile['enabled_features']) }}</div>
        @else
            <span class="badge-amber">Brak aktywnego profilu</span>
        @endif
    </div>
</div>

@if($resourceGroups->isEmpty())
    <div class="alert-error mt-7">Nie masz aktywnego, przeszkolonego zakresu regulowanego do żadnego worklistu w tym badaniu. Menedżer może skonfigurować profil i granty w panelu konfiguracji.</div>
@else
    <nav class="mt-7 grid gap-4 xl:grid-cols-3" aria-label="Zasoby worklistu">
        @foreach($resourceGroups as $group => $items)
            <section class="card card-body">
                <h2 class="section-title">{{ $group }}</h2>
                <div class="mt-3 flex flex-wrap gap-2">
                    @foreach($items as $item)
                        <a
                            class="{{ $selectedResource === $item['key'] ? 'btn-primary' : 'btn-secondary' }}"
                            href="{{ $item['ui_href'] }}"
                            aria-current="{{ $selectedResource === $item['key'] ? 'page' : 'false' }}"
                        >{{ $item['label'] }}</a>
                    @endforeach
                </div>
            </section>
        @endforeach
    </nav>

    @if($resource && $records)
        <section class="card mt-7 overflow-hidden" aria-labelledby="regulated-resource-title">
            <div class="card-body flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
                <div>
                    <div class="eyebrow">Profil {{ $resource['profile'] }}</div>
                    <h2 id="regulated-resource-title" class="section-title mt-2">{{ $resource['label'] }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ $records->total() }} rekordów. UUID, status, termin, właściciel i skrót są prezentowane bez odszyfrowywania danych klinicznych.</p>
                </div>
                <a class="btn-secondary self-start" href="{{ $resource['api_href'] }}">Otwórz JSON API</a>
            </div>
            <div class="overflow-x-auto">
                <table>
                    <thead><tr><th>UUID / referencja</th><th>Status</th><th>Termin</th><th>Zakres / właściciel</th><th>Integralność</th><th>Metadane</th><th>Dostępne endpointy</th></tr></thead>
                    <tbody>
                    @forelse($records as $record)
                        <tr>
                            <td class="min-w-64">
                                <div class="font-mono text-xs">{{ $record['uuid'] }}</div>
                                <div class="mt-1 font-medium text-ink">{{ $record['reference'] ?? 'rekord #'.$record['id'] }}</div>
                                <a class="mt-1 inline-block text-xs font-medium text-clinic-700 hover:underline" href="{{ $record['links']['self'] }}">Rekord JSON</a>
                            </td>
                            <td><span class="badge-slate">{{ \App\Support\ClinicalLabels::status($record['status']) }}</span></td>
                            <td class="whitespace-nowrap">{{ $record['due_at'] ? \App\Support\ClinicTime::show(\Carbon\CarbonImmutable::parse($record['due_at']), null, 'Y-m-d H:i') : '—' }}</td>
                            <td>
                                <div>{{ $record['site']['code'] ?? 'całe badanie' }}</div>
                                <div class="mt-1 text-xs text-slate-500">{{ $record['owner']['name'] ?? ($record['owner'] ? 'użytkownik #'.$record['owner']['id'] : 'bez właściciela') }}</div>
                            </td>
                            <td class="max-w-56 break-all font-mono text-[10px]">{{ $record['hash'] ?? '—' }}</td>
                            <td class="min-w-56">
                                @forelse($record['metadata'] as $key => $value)
                                    <div class="mb-1 text-xs"><span class="font-medium text-slate-700">{{ str_replace('_', ' ', $key) }}:</span> {{ is_bool($value) ? ($value ? 'tak' : 'nie') : $value }}</div>
                                @empty
                                    <span class="text-xs text-slate-400">Brak dodatkowych metadanych</span>
                                @endforelse
                            </td>
                            <td class="min-w-64">
                                @forelse($record['actions'] as $action)
                                    @if($action['method'] === 'GET')
                                        <a class="btn-secondary mb-2 mr-2" href="{{ $action['href'] }}">{{ $action['label'] }}</a>
                                    @else
                                        <details class="mb-2 rounded-lg border border-slate-200 p-2 text-xs">
                                            <summary class="cursor-pointer font-medium text-clinic-700">{{ $action['label'] }}</summary>
                                            <div class="mt-2"><span class="badge-slate">{{ $action['method'] }}</span> <code class="break-all">{{ $action['href'] }}</code></div>
                                            <p class="mt-1 text-slate-500">Endpoint wymaga właściwego payloadu oraz wszystkich kontroli maker-checker.</p>
                                        </details>
                                    @endif
                                @empty
                                    <span class="text-xs text-slate-400">Tylko odczyt w bieżącym stanie</span>
                                @endforelse
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-12 text-center text-slate-500">Brak rekordów w tym workliście.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if($records->hasPages())
                <div class="card-body border-t border-slate-200">{{ $records->appends(['resource' => $selectedResource])->links() }}</div>
            @endif
        </section>
    @endif
@endif
@endsection
