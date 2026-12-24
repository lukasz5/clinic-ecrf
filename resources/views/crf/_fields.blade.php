@foreach(($instance->form->schema_definition['fields'] ?? []) as $fieldIndex => $field)
    @php
        $currentValue = data_get($instance->data ?? [], $field['path']);
        $fieldErrors = $instance->validation_errors[$field['path']] ?? [];
        $inputId = 'crf-'.$instance->id.'-'.$fieldIndex;
        $labelId = $inputId.'-label';
        $errorId = $inputId.'-errors';
        $type = $field['type'];
        $required = (bool) ($field['required'] ?? false);
        $missingState = is_array($currentValue) && isset($currentValue['__missing']) && is_array($currentValue['__missing'])
            ? $currentValue['__missing'] : null;
        $missingCode = $missingState['code'] ?? '';
        $missingReason = $missingState['reason'] ?? '';
        $partialDate = $type === 'partial_date' && is_array($currentValue) ? $currentValue : [];
        if ($missingState !== null) $currentValue = null;
    @endphp
    <div class="rounded-xl border {{ $fieldErrors ? 'border-red-300 bg-red-50/40' : 'border-slate-200 bg-white' }} p-4"
        data-crf-field data-crf-path="{{ $field['path'] }}" data-crf-type="{{ $type }}" data-crf-base-required="{{ $required ? 'true' : 'false' }}"
        @if(isset($field['visible_when'])) data-crf-visible-when="{{ base64_encode(json_encode($field['visible_when'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) }}" @endif
        @if(isset($field['required_when'])) data-crf-required-when="{{ base64_encode(json_encode($field['required_when'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) }}" @endif>
        <input type="hidden" name="fields[{{ $fieldIndex }}][path]" value="{{ $field['path'] }}">
        <label id="{{ $labelId }}" @if($type !== 'multichoice') for="{{ $inputId }}" @endif class="flex items-start justify-between gap-4">
            <span>
                <span class="font-medium text-slate-800">{{ $field['label'] }}</span>
                <span class="mt-1 block font-mono text-[10px] text-slate-600">{{ $field['path'] }}</span>
            </span>
            <span class="flex shrink-0 gap-2 text-[11px] text-slate-500">
                <span class="badge-amber {{ $required ? '' : 'hidden' }}" data-crf-required-badge>wymagane</span>
                @if($field['unit'] ?? null)<span class="badge-slate">{{ $field['unit'] }}</span>@endif
            </span>
        </label>

        <div class="mt-3" data-crf-value>
            @if($type === 'boolean')
                <select id="{{ $inputId }}" name="fields[{{ $fieldIndex }}][value]" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
                    <option value="">Nie podano</option>
                    <option value="1" @selected($currentValue === true)>Tak</option>
                    <option value="0" @selected($currentValue === false)>Nie</option>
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
                            <input id="{{ $inputId }}-{{ $loop->index }}" class="size-4" type="checkbox" name="fields[{{ $fieldIndex }}][values][]" value="{{ $option }}" @checked(in_array($option, (array) $currentValue, true))>
                            <span>{{ $option }}</span>
                        </label>
                    @endforeach
                </div>
            @elseif($type === 'text')
                <textarea id="{{ $inputId }}" name="fields[{{ $fieldIndex }}][value]" rows="4" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif @if(isset($field['max_length'])) maxlength="{{ $field['max_length'] }}" @endif>{{ $currentValue }}</textarea>
            @elseif($type === 'integer' || $type === 'number')
                <input id="{{ $inputId }}" type="number" name="fields[{{ $fieldIndex }}][value]" value="{{ $currentValue }}"
                    @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                    @if($type === 'integer') step="1" @else step="{{ isset($field['precision']) ? 1 / (10 ** $field['precision']) : 'any' }}" @endif
                    @if(isset($field['min'])) min="{{ $field['min'] }}" @endif @if(isset($field['max'])) max="{{ $field['max'] }}" @endif>
            @elseif($type === 'partial_date')
                <div class="grid grid-cols-3 gap-2" role="group" aria-labelledby="{{ $labelId }}">
                    <div><label for="{{ $inputId }}-year" class="text-xs">Rok</label><input id="{{ $inputId }}-year" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" name="fields[{{ $fieldIndex }}][partial_year]" value="{{ $partialDate['year'] ?? '' }}"></div>
                    <div><label for="{{ $inputId }}-month" class="text-xs">Miesiąc</label><input id="{{ $inputId }}-month" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" name="fields[{{ $fieldIndex }}][partial_month]" value="{{ $partialDate['month'] ?? '' }}"></div>
                    <div><label for="{{ $inputId }}-day" class="text-xs">Dzień</label><input id="{{ $inputId }}-day" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" name="fields[{{ $fieldIndex }}][partial_day]" value="{{ $partialDate['day'] ?? '' }}"></div>
                </div>
            @elseif($type === 'date')
                <input id="{{ $inputId }}" type="date" name="fields[{{ $fieldIndex }}][value]" value="{{ $currentValue }}" @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif>
            @elseif($type === 'datetime')
                <input id="{{ $inputId }}" type="datetime-local" name="fields[{{ $fieldIndex }}][value]"
                    @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                    value="{{ $currentValue ? \Illuminate\Support\Carbon::parse($currentValue)->setTimezone($siteTimezone)->format('Y-m-d\TH:i') : '' }}">
            @else
                <input id="{{ $inputId }}" type="text" name="fields[{{ $fieldIndex }}][value]" value="{{ $currentValue }}"
                    @if($required) required aria-required="true" @endif @if($fieldErrors) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                    @if(isset($field['min_length'])) minlength="{{ $field['min_length'] }}" @endif @if(isset($field['max_length'])) maxlength="{{ $field['max_length'] }}" @endif>
            @endif
        </div>

        @if(($field['missing_codes'] ?? []) !== [])
            <div class="mt-3 grid gap-2 sm:grid-cols-2">
                <div><label for="{{ $inputId }}-missing" class="text-xs">Jawny kod braku danych</label><select id="{{ $inputId }}-missing" name="fields[{{ $fieldIndex }}][missing_code]">
                    <option value="">Wartość została podana</option>
                    @foreach($field['missing_codes'] as $code)<option value="{{ $code }}" @selected($missingCode === $code)>{{ ['unknown' => 'Nieznane', 'not_done' => 'Nie wykonano', 'not_applicable' => 'Nie dotyczy', 'withheld' => 'Nie ujawniono', 'other' => 'Inny powód'][$code] ?? $code }}</option>@endforeach
                </select></div>
                <div><label for="{{ $inputId }}-missing-reason" class="text-xs">Powód braku danych</label><input id="{{ $inputId }}-missing-reason" name="fields[{{ $fieldIndex }}][missing_reason]" maxlength="1000" value="{{ $missingReason }}" @if($field['missing_reason_required'] ?? false) data-required-for-missing="true" @endif></div>
            </div>
        @endif

        @if($fieldErrors)
            <ul id="{{ $errorId }}" class="mt-2 list-disc space-y-1 pl-5 text-xs text-red-700" role="alert">
                @foreach($fieldErrors as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        @endif
    </div>
@endforeach
