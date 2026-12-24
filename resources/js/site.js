import './marketing-analytics';

const time = () => new Date().toLocaleTimeString('pl-PL', { hour: '2-digit', minute: '2-digit' });

// Model karty CRF: zmiana wartości wymaga powodu i zostawia wpis w historii.
document.querySelectorAll('[data-crf-demo]').forEach((demo) => {
    const input = demo.querySelector('[data-crf-value]');
    const field = input.closest('.sheet-field');
    const reason = demo.querySelector('[data-crf-reason]');
    const query = demo.querySelector('[data-crf-query]');
    const log = demo.querySelector('[data-crf-log]');
    const min = Number(input.min);
    const max = Number(input.max);
    let saved = input.value;

    const outside = () => {
        const value = Number(input.value);
        return input.value === '' || !Number.isFinite(value) || value < min || value > max;
    };

    input.addEventListener('input', () => {
        field.classList.toggle('is-flagged', outside());
        reason.hidden = input.value === saved || input.value === '';
    });

    demo.querySelectorAll('[data-crf-choice]').forEach((button) => {
        button.addEventListener('click', () => {
            const entry = document.createElement('li');
            const at = document.createElement('span');
            const what = document.createElement('span');
            at.textContent = time();
            what.textContent = `badacz: ${saved} → ${input.value}, ${button.dataset.crfChoice}`;
            entry.append(at, what);
            log.append(entry);
            saved = input.value;
            reason.hidden = true;
            query.hidden = !outside();
            query.querySelector('[data-crf-query-value]').textContent = saved;
            input.focus();
        });
    });
});

const luminance = (hex) => [1, 3, 5]
    .map((start) => parseInt(hex.slice(start, start + 2), 16) / 255)
    .map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4))
    .reduce((sum, value, index) => sum + value * [0.2126, 0.7152, 0.0722][index], 0);

document.querySelectorAll('[data-brand-preview]').forEach((box) => {
    const name = box.querySelector('[data-brand-name]');
    const colors = [...box.querySelectorAll('[data-brand-color]')];
    const custom = box.querySelector('[data-brand-custom]');
    const request = document.querySelector('[data-contact-form]');

    const paint = (color) => {
        box.style.setProperty('--brand', color);
        box.style.setProperty('--brand-ink', luminance(color) > 0.209 ? '#142033' : '#ffffff');
        const target = request?.elements.namedItem('brand_color');
        if (target) target.value = color;
    };
    const rename = () => {
        const value = name.value.trim();
        const label = value || 'Twoja organizacja';
        box.querySelectorAll('[data-brand-text]').forEach((node) => { node.textContent = label; });
        box.querySelectorAll('[data-brand-initial]').forEach((node) => { node.textContent = label.charAt(0).toUpperCase(); });
        const target = request?.elements.namedItem('brand_name');
        if (target) target.value = value;
    };

    name.addEventListener('input', rename);
    colors.forEach((radio) => radio.addEventListener('change', () => paint(radio.value)));
    custom.addEventListener('input', () => {
        colors.forEach((radio) => { radio.checked = false; });
        paint(custom.value);
    });
});

document.querySelectorAll('[data-copy]').forEach((button) => {
    button.addEventListener('click', async () => {
        const source = document.getElementById(button.dataset.copy);
        try {
            await navigator.clipboard.writeText(source.dataset.copyText || source.textContent.trim());
            button.textContent = 'Skopiowano';
        } catch {
            getSelection()?.selectAllChildren(source);
            button.textContent = 'Zaznaczono';
        }
        setTimeout(() => { button.textContent = 'Kopiuj'; }, 2200);
    });
});

document.querySelectorAll('[data-contact-form]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!form.reportValidity()) return;

        const channel = event.submitter?.value || 'email';
        const subject = `[Clinic eCRF] ${form.elements.namedItem('subject').value}`;
        const lines = [...form.querySelectorAll('[data-line]')]
            .map((field) => [field.dataset.line, field.value.trim()])
            .filter(([, value]) => value !== '')
            .map(([label, value]) => `${label}: ${value}`);
        const message = form.elements.namedItem('message').value.trim();
        const body = [...lines, '', 'Wiadomość:', message].join('\n');

        form.querySelector('[data-contact-status]').hidden = false;
        window.location.href = channel === 'whatsapp'
            ? `https://wa.me/${form.dataset.contactWhatsapp}?text=${encodeURIComponent(`${subject}\n\n${body}`)}`
            : `mailto:${form.dataset.contactEmail}?subject=${encodeURIComponent(subject)}&body=${encodeURIComponent(body)}`;
    });
});

const menu = document.querySelector('.menu');
menu?.querySelectorAll('a').forEach((link) => link.addEventListener('click', () => menu.removeAttribute('open')));
