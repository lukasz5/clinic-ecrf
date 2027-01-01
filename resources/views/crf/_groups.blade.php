{{-- Tables with repeated rows. Expects: $instance, $siteTimezone, $canEdit. --}}
@foreach(\App\Support\CrfFieldCatalog::groups($instance) as $group)
    @php
        $problems = $instance->validation_errors ?? [];
        $anchor = 'tabela-'.$instance->id.'-'.$group['path'];
        $rows = \App\Support\CrfFieldCatalog::rows($instance, $group['path']);
        $deletedRows = \App\Support\CrfFieldCatalog::rows($instance, $group['path'], 'tombstoned');
        $minimum = (int) ($group['min_rows'] ?? 0);
        $maximum = isset($group['max_rows']) ? (int) $group['max_rows'] : null;
        $full = $maximum !== null && $rows->count() >= $maximum;
        $limits = implode(', ', array_filter([$minimum > 0 ? "co najmniej {$minimum}" : null, $maximum !== null ? "najwyżej {$maximum}" : null]));
        // A recorded zero is an answer, so only an empty text becomes a dash.
        $shown = function (array $field, $row) use ($siteTimezone): string {
            $text = \App\Support\CrfFieldCatalog::display($field, data_get($row->data, $field['path']), $siteTimezone);

            return $text === '' ? '–' : $text;
        };
        // Messages of single controls stand next to them; the rest would otherwise stay at the top of the page.
        $refusals = str_starts_with((string) old('crf_row_form'), $anchor.'-')
            ? collect($errors->getMessages())->reject(fn (array $messages, string $key): bool => str_starts_with($key, 'fields.'))->flatten()->unique()->all()
            : [];
        $justAdded = session('crf_group') === $anchor && session('crf_row_added');
        $newKey = $anchor.'-nowy';
        $newSubmitted = old('crf_row_form') === $newKey ? (array) old('fields', []) : null;
    @endphp
    <section id="{{ $anchor }}" class="mt-5 scroll-mt-24 rounded-xl border border-slate-200" aria-labelledby="{{ $anchor }}-tytul">
        <div class="flex flex-wrap items-baseline justify-between gap-2 p-4">
            <h3 id="{{ $anchor }}-tytul" class="text-sm font-semibold text-ink">{{ $group['label'] }}</h3>
            <p class="text-xs text-slate-500">Wiersze: {{ $rows->count() }}@if($limits !== '') ({{ $limits }})@endif</p>
        </div>
        @if(session('crf_group') === $anchor)<p class="alert-success mx-4 mb-4">{{ session('status') }}</p>@endif
        @if($refusals)<ul class="alert-error mx-4 mb-4">@foreach($refusals as $message)<li>{{ $message }}</li>@endforeach</ul>@endif
        @if($problems[$group['path']] ?? [])<ul class="alert-error mx-4 mb-4">@foreach($problems[$group['path']] as $message)<li>{{ $message }}</li>@endforeach</ul>@endif

        @if($rows->isEmpty())
            <p class="border-t border-slate-100 p-4 text-sm text-slate-500">Tabela nie ma jeszcze wierszy.</p>
        @else
        {{-- The correction form keeps the width of the screen while a wide table scrolls. --}}
        <div class="@container overflow-x-auto border-t border-slate-100"><table>
            <thead><tr><th scope="col">Nr</th>@foreach($group['fields'] as $field)<th scope="col">{{ $field['label'] }}@if($field['unit'] ?? null) <span class="normal-case">({{ $field['unit'] }})</span>@endif</th>@endforeach</tr></thead>
            <tbody>
            @foreach($rows as $row)
                @php
                    $rowProblems = [];
                    foreach ($group['fields'] as $field) {
                        $messages = $problems["{$group['path']}.{$row->uuid}.{$field['path']}"] ?? [];
                        if ($messages) $rowProblems[$field['path']] = $messages;
                    }
                    $rowKey = $anchor.'-'.$row->id;
                    // Typed values come back only while the row is still the version the person was editing.
                    $sameVersion = (int) old('expected_row_revision') === $row->revision;
                    $rowSubmitted = old('crf_row_form') === $rowKey && $sameVersion ? (array) old('fields', []) : null;
                    $deleteSubmitted = old('crf_row_form') === $rowKey.'-usun' && $sameVersion;
                @endphp
                <tr>
                    <th scope="row">{{ $row->position }}</th>
                    @foreach($group['fields'] as $field)
                        <td>{{ $shown($field, $row) }}@foreach($rowProblems[$field['path']] ?? [] as $message)<div class="mt-1 text-xs text-red-700">{{ $message }}</div>@endforeach</td>
                    @endforeach
                </tr>
                @if($canEdit)
                <tr><td colspan="{{ count($group['fields']) + 1 }}">
                    <details class="sticky left-4 w-[calc(100cqw-2rem)]" @if($rowSubmitted !== null || $deleteSubmitted) open @endif>
                        <summary class="cursor-pointer text-sm font-semibold text-clinic-700">Popraw lub usuń wiersz {{ $row->position }}</summary>
                        <form class="mt-3 space-y-3" method="post" action="{{ route('repeating-group-rows.update', $row) }}" @if($rowSubmitted !== null) data-crf-restored @endif>@csrf @method('PUT')
                            <input type="hidden" name="crf_row_form" value="{{ $rowKey }}">
                            <input type="hidden" name="expected_row_revision" value="{{ $row->revision }}">
                            <input type="hidden" name="expected_instance_revision" value="{{ $instance->revision }}">
                            <div class="grid gap-3 md:grid-cols-2">@include('crf._fields', ['fields' => $group['fields'], 'idPrefix' => $rowKey, 'stored' => $row->data, 'problems' => $rowProblems, 'submitted' => $rowSubmitted])</div>
                            <div><label for="{{ $rowKey }}-powod">Powód zmiany wiersza</label><input id="{{ $rowKey }}-powod" name="reason" value="{{ $rowSubmitted === null ? '' : old('reason') }}" minlength="3" maxlength="2000" required></div>
                            <button class="btn-primary" type="submit">Zapisz wiersz {{ $row->position }}</button>
                        </form>
                        <form class="mt-4 space-y-3 border-t border-slate-200 pt-4" method="post" action="{{ route('repeating-group-rows.tombstone', $row) }}">@csrf
                            <input type="hidden" name="crf_row_form" value="{{ $rowKey }}-usun">
                            <input type="hidden" name="expected_row_revision" value="{{ $row->revision }}">
                            <input type="hidden" name="expected_instance_revision" value="{{ $instance->revision }}">
                            <div><label for="{{ $rowKey }}-usun">Powód usunięcia wiersza</label><input id="{{ $rowKey }}-usun" name="reason" value="{{ $deleteSubmitted ? old('reason') : '' }}" minlength="3" maxlength="2000" required><p class="mt-1 text-xs text-slate-500">Usuniętego wiersza nie można przywrócić. Jego treść i powód usunięcia pozostają w historii.</p></div>
                            <button class="btn-danger" type="submit">Usuń wiersz {{ $row->position }}</button>
                        </form>
                    </details>
                </td></tr>
                @endif
            @endforeach
            </tbody>
        </table></div>
        @endif

        @if($canEdit)
        <div class="border-t border-slate-100 p-4">
            @if($full)<p class="text-sm text-slate-500">Tabela ma już największą dozwoloną liczbę wierszy.</p>@else
            <details @if($newSubmitted !== null || $rows->isEmpty() || $justAdded) open @endif>
                <summary class="cursor-pointer text-sm font-semibold text-clinic-700">Dodaj wiersz</summary>
                <p class="mt-2 text-xs text-slate-500">Każdy wiersz zapisujesz osobno. Jeżeli w polach formularza nad tabelą są niezapisane zmiany, najpierw wybierz „Zapisz dane”.</p>
                <form class="mt-3 space-y-3" method="post" action="{{ route('form-instances.repeating-groups.rows.store', ['instance' => $instance, 'groupPath' => $group['path']]) }}" @if($newSubmitted !== null) data-crf-restored @endif>@csrf
                    <input type="hidden" name="crf_row_form" value="{{ $newKey }}">
                    <input type="hidden" name="expected_instance_revision" value="{{ $instance->revision }}">
                    <div class="grid gap-3 md:grid-cols-2">@include('crf._fields', ['fields' => $group['fields'], 'idPrefix' => $newKey, 'stored' => [], 'problems' => [], 'submitted' => $newSubmitted])</div>
                    @if($instance->revision > 0)<div><label for="{{ $newKey }}-powod">Powód dopisania wiersza</label><input id="{{ $newKey }}-powod" name="reason" value="{{ $newSubmitted === null ? '' : old('reason') }}" list="{{ $newKey }}-powody" maxlength="2000" required><datalist id="{{ $newKey }}-powody"><option value="Kolejny wpis z dokumentacji źródłowej"></option><option value="Uzupełnienie po weryfikacji dokumentacji źródłowej"></option></datalist></div>@endif
                    <button class="btn-secondary" type="submit">Dodaj wiersz</button>
                </form>
            </details>@endif
        </div>
        @endif

        @if($deletedRows->isNotEmpty())
        <details class="border-t border-slate-100 p-4">
            <summary class="cursor-pointer text-sm text-slate-600">Usunięte wiersze ({{ $deletedRows->count() }})</summary>
            <ul class="mt-3 space-y-3 text-xs text-slate-600">@foreach($deletedRows as $row)
                <li><span class="font-semibold">Wiersz {{ $row->position }}</span>, usunięty {{ \App\Support\ClinicTime::show($row->tombstoned_at, $siteTimezone) }}@if($row->tombstonedBy) przez: {{ $row->tombstonedBy->name }}@endif. Powód: {{ $row->tombstone_reason }}
                    <div class="mt-1 text-slate-500">@foreach($group['fields'] as $field){{ $field['label'] }}: {{ $shown($field, $row) }}@unless($loop->last); @endunless @endforeach</div></li>
            @endforeach</ul>
        </details>
        @endif
    </section>
@endforeach
