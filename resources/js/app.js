const decodeCrfCondition = (encoded) => {
    if (!encoded) return null;
    try {
        const bytes = Uint8Array.from(window.atob(encoded), (character) => character.charCodeAt(0));
        return JSON.parse(new TextDecoder().decode(bytes));
    } catch {
        return null;
    }
};

const crfPathSegments = (path) => path.split('.').filter((segment) => /^[a-z][a-z0-9_]*$/.test(segment));

const crfSetAtPath = (data, path, value) => {
    const segments = crfPathSegments(path);
    if (segments.length === 0) return;
    let cursor = data;
    segments.forEach((segment, index) => {
        if (index === segments.length - 1) cursor[segment] = value;
        else {
            if (!cursor[segment] || typeof cursor[segment] !== 'object' || Array.isArray(cursor[segment])) cursor[segment] = {};
            cursor = cursor[segment];
        }
    });
};

const crfGetAtPath = (data, path) => {
    let cursor = data;
    for (const segment of crfPathSegments(path)) {
        if (!cursor || typeof cursor !== 'object' || !Object.prototype.hasOwnProperty.call(cursor, segment)) {
            return { present: false, value: null };
        }
        cursor = cursor[segment];
    }
    return { present: true, value: cursor };
};

const crfMissingValue = (value) => value && typeof value === 'object' && !Array.isArray(value)
    && Object.prototype.hasOwnProperty.call(value, '__missing');

const crfComparableValue = (value) => {
    if (value && typeof value === 'object' && !Array.isArray(value) && Number.isInteger(value.year)) {
        let date = String(value.year).padStart(4, '0');
        if (Number.isInteger(value.month)) date += `-${String(value.month).padStart(2, '0')}`;
        if (Number.isInteger(value.day)) date += `-${String(value.day).padStart(2, '0')}`;
        return date;
    }
    return value;
};

const evaluateCrfCondition = (condition, data) => {
    if (!condition || typeof condition !== 'object' || Array.isArray(condition)) return false;
    if (Array.isArray(condition.all)) return condition.all.every((child) => evaluateCrfCondition(child, data));
    if (Array.isArray(condition.any)) return condition.any.some((child) => evaluateCrfCondition(child, data));
    if (condition.not && typeof condition.not === 'object') return !evaluateCrfCondition(condition.not, data);

    const leftResult = crfGetAtPath(data, condition.field || '');
    const leftMissing = crfMissingValue(leftResult.value);
    if (condition.operator === 'present') {
        return leftResult.present && !leftMissing && leftResult.value !== null && leftResult.value !== ''
            && !(Array.isArray(leftResult.value) && leftResult.value.length === 0);
    }
    if (condition.operator === 'missing') return leftMissing;
    if (!leftResult.present || leftMissing) return false;

    const right = condition.compare_field
        ? crfGetAtPath(data, condition.compare_field).value
        : condition.value;
    if (crfMissingValue(right)) return false;
    const leftValue = crfComparableValue(leftResult.value);
    const rightValue = crfComparableValue(right);
    const ordered = (accept) => {
        if (typeof leftValue === 'number' && Number.isFinite(leftValue) && typeof rightValue === 'number' && Number.isFinite(rightValue)) {
            return accept(leftValue === rightValue ? 0 : leftValue < rightValue ? -1 : 1);
        }
        if (typeof leftValue === 'string' && typeof rightValue === 'string') {
            return accept(leftValue === rightValue ? 0 : leftValue < rightValue ? -1 : 1);
        }
        return false;
    };

    switch (condition.operator) {
        case 'eq': return leftValue === rightValue;
        case 'neq': return leftValue !== rightValue;
        case 'gt': return ordered((comparison) => comparison > 0);
        case 'gte': return ordered((comparison) => comparison >= 0);
        case 'lt': return ordered((comparison) => comparison < 0);
        case 'lte': return ordered((comparison) => comparison <= 0);
        case 'in': return Array.isArray(rightValue) && rightValue.includes(leftValue);
        case 'not_in': return Array.isArray(rightValue) && !rightValue.includes(leftValue);
        default: return false;
    }
};

const crfFieldValue = (field) => {
    const missingCode = field.querySelector('select[name$="[missing_code]"]');
    const missingReason = field.querySelector('input[name$="[missing_reason]"]');
    if (missingCode?.value) {
        return { __missing: { code: missingCode.value, ...(missingReason?.value ? { reason: missingReason.value } : {}) } };
    }
    const type = field.dataset.crfType;
    if (type === 'multichoice') {
        const values = [...field.querySelectorAll('[data-crf-value] input[type="checkbox"]:checked')].map((control) => control.value);
        return values.length ? values : undefined;
    }
    if (type === 'partial_date') {
        const year = field.querySelector('input[name$="[partial_year]"]')?.value;
        const month = field.querySelector('input[name$="[partial_month]"]')?.value;
        const day = field.querySelector('input[name$="[partial_day]"]')?.value;
        if (!year && !month && !day) return undefined;
        return {
            ...(year ? { year: Number(year) } : {}),
            ...(month ? { month: Number(month) } : {}),
            ...(day ? { day: Number(day) } : {}),
        };
    }
    const control = field.querySelector('[data-crf-value] input, [data-crf-value] select, [data-crf-value] textarea');
    if (!control || control.value === '') return undefined;
    if (type === 'boolean') return control.value === '1';
    if (type === 'integer') return Number.parseInt(control.value, 10);
    if (type === 'number') return Number(control.value);
    if (type === 'datetime') {
        const date = new Date(control.value);
        return Number.isNaN(date.getTime()) ? control.value : date.toISOString();
    }
    return control.value;
};

const crfForms = [...new Set(
    [...document.querySelectorAll('[data-crf-field]')]
        .map((field) => field.closest('form'))
        .filter(Boolean),
)];

// Every save reloads the page, so text typed in another form would disappear.
const unsavedCrfForms = new Set(crfForms.filter((form) => form.hasAttribute('data-crf-restored')));

crfForms.forEach((form) => {
    const fields = [...form.querySelectorAll('[data-crf-field]')];
    fields.forEach((field) => {
        field.crfVisibleWhen = decodeCrfCondition(field.dataset.crfVisibleWhen);
        field.crfRequiredWhen = decodeCrfCondition(field.dataset.crfRequiredWhen);
    });

    const readData = () => {
        const data = {};
        fields.forEach((field) => {
            if (field.hidden) return;
            const value = crfFieldValue(field);
            if (value !== undefined) crfSetAtPath(data, field.dataset.crfPath || '', value);
        });
        return data;
    };

    const applyState = (field, visible, required) => {
        field.hidden = !visible;
        field.setAttribute('aria-hidden', visible ? 'false' : 'true');
        const allControls = [...field.querySelectorAll('input, select, textarea')];
        const valueControls = [...field.querySelectorAll('[data-crf-value] input, [data-crf-value] select, [data-crf-value] textarea')];
        const missingCode = field.querySelector('select[name$="[missing_code]"]');
        const missingReason = field.querySelector('input[name$="[missing_reason]"]');
        const missing = Boolean(visible && missingCode && missingCode.value !== '');
        const group = field.querySelector('[role="group"]');
        group?.setAttribute('aria-required', required && visible ? 'true' : 'false');
        allControls.forEach((control) => {
            control.disabled = !visible;
            control.required = false;
            control.setAttribute('aria-required', 'false');
            if (typeof control.setCustomValidity === 'function') control.setCustomValidity('');
        });
        if (visible && missing) valueControls.forEach((control) => { control.disabled = true; });
        if (visible && missingReason?.dataset.requiredForMissing === 'true') {
            missingReason.required = Boolean(missing);
            missingReason.setAttribute('aria-required', missing ? 'true' : 'false');
        }
        field.querySelector('[data-crf-required-badge]')?.classList.toggle('hidden', !required);
        if (!visible || !required || missing) return;

        if (field.dataset.crfType === 'multichoice') {
            const checkboxes = valueControls.filter((control) => control.type === 'checkbox');
            if (checkboxes.length && !checkboxes.some((control) => control.checked)) {
                checkboxes[0].setCustomValidity('Wybierz co najmniej jedną odpowiedź.');
            }
            return;
        }
        const requiredControl = field.dataset.crfType === 'partial_date'
            ? field.querySelector('input[name$="[partial_year]"]')
            : valueControls[0];
        if (requiredControl) {
            requiredControl.required = true;
            requiredControl.setAttribute('aria-required', 'true');
        }
    };

    const synchronize = () => {
        for (let pass = 0; pass < fields.length + 1; pass += 1) {
            const data = readData();
            let changed = false;
            fields.forEach((field) => {
                const visible = !field.crfVisibleWhen || evaluateCrfCondition(field.crfVisibleWhen, data);
                const required = field.dataset.crfBaseRequired === 'true'
                    || Boolean(field.crfRequiredWhen && evaluateCrfCondition(field.crfRequiredWhen, data));
                if (field.hidden === visible) changed = true;
                applyState(field, visible, required);
            });
            if (!changed) break;
        }
    };

    form.addEventListener('input', synchronize);
    form.addEventListener('change', synchronize);
    form.addEventListener('submit', synchronize);
    synchronize();
    form.addEventListener('input', () => unsavedCrfForms.add(form));
});

if (crfForms.length) {
    let leaving = false;
    // Listens on the document, so a submit stopped by the form itself does not count.
    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented) return;
        // A second click would send the same row again.
        if (leaving) {
            event.preventDefault();
            return;
        }
        const others = [...unsavedCrfForms].filter((form) => form !== event.target);
        if (others.length && !window.confirm('Na tej stronie są niezapisane zmiany w innym formularzu albo wierszu. Po zapisaniu strona się odświeży i te zmiany znikną. Zapisać mimo to?')) {
            event.preventDefault();
            return;
        }
        leaving = true;
        // A lost connection or a file download leaves the page in place, so the forms have to work again.
        window.setTimeout(() => { leaving = false; }, 10000);
    });
    window.addEventListener('beforeunload', (event) => {
        if (!leaving && unsavedCrfForms.size) event.preventDefault();
    });
    window.addEventListener('pageshow', () => { leaving = false; });
}
