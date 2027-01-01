{{--
    One control per field definition. Expects: $fields, $idPrefix, $stored (answers), $problems (messages by path),
    $siteTimezone and, when the server rejected the input, $submitted (rows as they were sent).
    $calculated lists the paths that the published form calculates on the server.
--}}
@foreach($fields as $fieldIndex => $field)
    @php
        $submitted ??= null;
        $input = \App\Support\CrfFieldCatalog::controls($field, $stored, $siteTimezone, $submitted === null ? null : (array) ($submitted[$fieldIndex] ?? []));
        $currentValue = $input['value'];
        $fieldErrors = $submitted === null
            ? ($problems[$field['path']] ?? [])
            : \Illuminate\Support\Arr::flatten($errors->get("fields.$fieldIndex.*"));
        $inputId = $idPrefix.'-'.$fieldIndex;
        $labelId = $inputId.'-label';
        $errorId = $inputId.'-errors';
        $type = $field['type'];
        $grouped = in_array($type, ['multichoice', 'partial_date'], true);
        // Only a v3 form calculates. In v1 and v2 `derived` is a label and a person still types the value.
        $derived = in_array($field['path'], $calculated ?? [], true);
        $required = ! $derived && (bool) ($field['required'] ?? false);
    @endphp
    <div class="rounded-xl border {{ $fieldErrors ? 'border-red-300 bg-red-50/40' : 'border-slate-200 bg-white' }} p-4"
        data-crf-field data-crf-path="{{ $field['path'] }}" data-crf-type="{{ $type }}" data-crf-base-required="{{ $required ? 'true' : 'false' }}"
        @if(isset($field['visible_when'])) data-crf-visible-when="{{ base64_encode(json_encode($field['visible_when'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) }}" @endif
        @if(!$derived && isset($field['required_when'])) data-crf-required-when="{{ base64_encode(json_encode($field['required_when'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) }}" @endif>
        <input type="hidden" name="fields[{{ $fieldIndex }}][path]" value="{{ $field['path'] }}">
        {{-- Several controls share one name here, so the name belongs to the group and not to a single label. --}}
        <{{ $grouped ? 'div' : 'label' }} id="{{ $labelId }}" @unless($grouped) for="{{ $inputId }}" @endunless class="mb-1.5 flex items-start justify-between gap-4 text-xs font-semibold uppercase tracking-wide">
            <span>
                <span class="font-medium text-slate-800">{{ $field['label'] }}</span>
                <span class="mt-1 block font-mono text-[10px] text-slate-600">{{ $field['path'] }}</span>
            </span>
            <span class="flex shrink-0 gap-2 text-[11px] text-slate-500">
                <span class="badge-amber {{ $required ? '' : 'hidden' }}" data-crf-required-badge>wymagane</span>
                @if($field['unit'] ?? null)<span class="badge-slate">{{ $field['unit'] }}</span>@endif
            </span>
        </{{ $grouped ? 'div' : 'label' }}>

        <div class="mt-3" data-crf-value>
            @if($type === 'boolean')
                <select id="{{ $inputId }}" name="fields[{{ $fieldIndex }}][value]" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
                    <option value="">Nie podano</option>
                    <option value="1" @selected($currentValue === '1')>Tak</option>
                    <option value="0" @selected($currentValue === '0')>Nie</option>
                </select>
            @elseif($type === 'choice')
                <select id="{{ $inputId }}" name="fields[{{ $fieldIndex }}][value]" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
                    <option value="">Wybierz</option>
                    @foreach(($field['options'] ?? []) as $option)
                        <option value="{{ $option }}" @selected($currentValue === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            @elseif($type === 'multichoice')
                <div id="{{ $inputId }}" class="grid gap-2 sm:grid-cols-2" role="group" aria-labelledby="{{ $labelId }}" @if($required) aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
                    @foreach(($field['options'] ?? []) as $option)
                        <label class="flex items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm">
                            <input id="{{ $inputId }}-{{ $loop->index }}" class="size-4" type="checkbox" name="fields[{{ $fieldIndex }}][values][]" value="{{ $option }}" @checked(in_array($option, $input['values'], true))>
                            <span>{{ $option }}</span>
                        </label>
                    @endforeach
                </div>
            @elseif($type === 'text')
                <textarea id="{{ $inputId }}" name="fields[{{ $fieldIndex }}][value]" rows="4" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif @if(isset($field['max_length'])) maxlength="{{ $field['max_length'] }}" @endif>{{ $currentValue }}</textarea>
            @elseif($type === 'integer' || $type === 'number')
                <input id="{{ $inputId }}" type="number" @readonly($derived) name="fields[{{ $fieldIndex }}][value]" value="{{ $currentValue }}"
                    @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                    @if($type === 'integer') step="1" @else step="{{ isset($field['precision']) ? 1 / (10 ** $field['precision']) : 'any' }}" @endif
                    @if(isset($field['min'])) min="{{ $field['min'] }}" @endif @if(isset($field['max'])) max="{{ $field['max'] }}" @endif>
            @elseif($type === 'partial_date')
                <div class="grid grid-cols-3 gap-2" role="group" aria-labelledby="{{ $labelId }}">
                    <div><label for="{{ $inputId }}-year" class="text-xs">Rok</label><input id="{{ $inputId }}-year" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" name="fields[{{ $fieldIndex }}][partial_year]" value="{{ $input['partial_year'] }}"></div>
                    <div><label for="{{ $inputId }}-month" class="text-xs">Miesiąc</label><input id="{{ $inputId }}-month" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" name="fields[{{ $fieldIndex }}][partial_month]" value="{{ $input['partial_month'] }}"></div>
                    <div><label for="{{ $inputId }}-day" class="text-xs">Dzień</label><input id="{{ $inputId }}-day" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" name="fields[{{ $fieldIndex }}][partial_day]" value="{{ $input['partial_day'] }}"></div>
                </div>
            @elseif($type === 'date')
                <input id="{{ $inputId }}" type="date" name="fields[{{ $fieldIndex }}][value]" value="{{ $currentValue }}" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
            @elseif($type === 'datetime')
                <input id="{{ $inputId }}" type="datetime-local" name="fields[{{ $fieldIndex }}][value]"
                    @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                    value="{{ $currentValue }}">
            @else
                <input id="{{ $inputId }}" type="text" @readonly($derived) name="fields[{{ $fieldIndex }}][value]" value="{{ $currentValue }}"
                    @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                    @if(isset($field['min_length'])) minlength="{{ $field['min_length'] }}" @endif @if(isset($field['max_length'])) maxlength="{{ $field['max_length'] }}" @endif>
            @endif
        </div>

        @if($derived)<p class="mt-2 text-xs text-slate-500">Program oblicza tę wartość przy każdym zapisie. Gdy składowa ma kod braku danych, wynik pozostaje pusty.</p>@endif

        @if(($field['missing_codes'] ?? []) !== [])
            <div class="mt-3 grid gap-2 sm:grid-cols-2">
                <div><label for="{{ $inputId }}-missing" class="text-xs">Jawny kod braku danych</label><select id="{{ $inputId }}-missing" name="fields[{{ $fieldIndex }}][missing_code]">
                    <option value="">Wartość została podana</option>
                    @foreach($field['missing_codes'] as $code)<option value="{{ $code }}" @selected($input['missing_code'] === $code)>{{ \App\Support\CrfFieldCatalog::missingLabel($code) }}</option>@endforeach
                </select></div>
                <div><label for="{{ $inputId }}-missing-reason" class="text-xs">Powód braku danych</label><input id="{{ $inputId }}-missing-reason" name="fields[{{ $fieldIndex }}][missing_reason]" maxlength="1000" value="{{ $input['missing_reason'] }}" @if($field['missing_reason_required'] ?? false) data-required-for-missing="true" @endif></div>
            </div>
        @endif

        @if($fieldErrors)
            <ul id="{{ $errorId }}" class="mt-2 list-disc space-y-1 pl-5 text-xs text-red-700" role="alert">
                @foreach($fieldErrors as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        @endif
    </div>
@endforeach
