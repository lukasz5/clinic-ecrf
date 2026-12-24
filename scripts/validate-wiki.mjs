import { readFile, readdir } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';

const root = path.resolve(process.cwd(), 'docs/wiki');
const requiredPages = [
    'Home.md',
    '_Sidebar.md',
    '_Footer.md',
    'Mapa-dokumentacji.md',
    'Zarzadzanie-dokumentacja-i-wersjami.md',
    'Podrecznik-uzytkownika.md',
    'Profile-badan-A-B-C-D.md',
    'Pierwsze-kroki.md',
    'Nawigacja-panelu.md',
    'Role-i-uprawnienia.md',
    'Uzytkownicy-MFA-i-dostep.md',
    'Badania-i-protokol.md',
    'Osrodki-i-uruchomienie.md',
    'Formularze-eCRF-i-wersje.md',
    'Uczestnicy-i-zgody.md',
    'Wizyty-i-wprowadzanie-danych.md',
    'Zapytania-do-danych.md',
    'SDV-SDR-podpisy-i-blokady.md',
    'Zmiany-protokolu-i-odchylenia.md',
    'Zdarzenia-bezpieczenstwa.md',
    'Zarzadzanie-danymi-i-eksporty.md',
    'Audit-trail-i-historia-zmian.md',
    'Integracje-HL7-i-FHIR.md',
    'Retencja-legal-hold-i-archiwizacja.md',
    'Procesy-regulowane.md',
    'Bezpieczenstwo-i-prywatnosc.md',
    'FAQ-i-rozwiazywanie-problemow.md',
    'Slownik.md',
    'Architektura-techniczna.md',
    'Instalacja-i-konfiguracja.md',
    'Wdrozenie-i-utrzymanie.md',
    'Model-danych-i-audit-trail.md',
    'API-i-integracje.md',
    'Bezpieczenstwo-techniczne.md',
    'Kopie-zapasowe-DR-i-WORM.md',
    'Monitoring-readiness-i-obserwowalnosc.md',
    'Testy-i-walidacja-techniczna.md',
    'AI-architektura-i-governance.md',
    'Runbook-operacyjny.md',
    'Normy-i-regulacje.md',
    'GCP-CTR-i-Annex-11.md',
    'GDPR-i-ochrona-danych.md',
    'MDR-IVDR.md',
    'Pharmacovigilance-E2B-i-EudraVigilance.md',
    'ISO-27001-27701-22301.md',
    'ISO-14155-i-20916.md',
    'WCAG-i-dostepnosc.md',
    'Macierz-wymagan-i-dowodow.md',
    'CSV-GAMP5-IQ-OQ-PQ.md',
    'Dokumenty-prawne-i-zgodnosc.md',
    'Regulamin-uslugi-Clinic-eCRF.md',
    'DPA-umowa-powierzenia.md',
    'Polityka-prywatnosci.md',
    'Polityka-cookies.md',
    'SLA-i-wsparcie.md',
    'Podprocesorzy-i-transfery.md',
    'Srodki-techniczne-i-organizacyjne.md',
];

const entries = await readdir(root, { withFileTypes: true });
const files = entries
    .filter((entry) => entry.isFile() && entry.name.endsWith('.md'))
    .map((entry) => entry.name)
    .sort();
const fileSet = new Set(files);
const errors = [];
const contentByFile = new Map();
let checkedLocalLinks = 0;

const localTargetFile = (rawTarget, sourceFile) => {
    const targetWithoutFragment = rawTarget.split('#', 1)[0].split('?', 1)[0];
    let decodedTarget;

    try {
        decodedTarget = decodeURIComponent(targetWithoutFragment);
    } catch {
        errors.push(`${sourceFile}: odnośnik zawiera niepoprawne kodowanie: ${rawTarget}`);

        return null;
    }

    const targetFile = decodedTarget.endsWith('.md') ? decodedTarget : `${decodedTarget}.md`;
    const resolved = path.resolve(root, targetFile);

    if (!resolved.startsWith(`${root}${path.sep}`)) {
        errors.push(`${sourceFile}: odnośnik wychodzi poza katalog wiki: ${rawTarget}`);

        return null;
    }

    return path.relative(root, resolved);
};

for (const required of requiredPages) {
    if (!fileSet.has(required)) {
        errors.push(`Brak wymaganej strony: ${required}`);
    }
}

for (const file of files) {
    const content = await readFile(path.join(root, file), 'utf8');
    contentByFile.set(file, content);

    if (content.includes('\u2014')) {
        errors.push(`${file}: użyto znaku em dash`);
    }

    if (!['_Sidebar.md', '_Footer.md'].includes(file)) {
        const h1Headings = content.match(/^# .+$/gm) ?? [];

        if (!content.startsWith('# ')) {
            errors.push(`${file}: strona powinna zaczynać się nagłówkiem H1`);
        }

        if (h1Headings.length !== 1) {
            errors.push(`${file}: strona powinna zawierać dokładnie jeden nagłówek H1`);
        }

        if (content.trim().length < 300) {
            errors.push(`${file}: strona jest zbyt krótka, aby stanowić samodzielny rozdział`);
        }
    }

    const links = content.matchAll(/\[[^\]]+\]\(([^)]+)\)/g);
    for (const match of links) {
        const rawTarget = match[1].trim();
        if (
            rawTarget.startsWith('https://')
            || rawTarget.startsWith('http://')
            || rawTarget.startsWith('mailto:')
            || rawTarget.startsWith('#')
        ) {
            continue;
        }

        const relative = localTargetFile(rawTarget, file);

        if (relative === null) {
            continue;
        }

        checkedLocalLinks += 1;

        if (!fileSet.has(relative)) {
            errors.push(`${file}: odnośnik prowadzi do brakującej strony: ${rawTarget}`);
        }
    }
}

const sidebar = contentByFile.get('_Sidebar.md') ?? '';
const sidebarTargets = new Set();

for (const match of sidebar.matchAll(/\[[^\]]+\]\(([^)]+)\)/g)) {
    const rawTarget = match[1].trim();

    if (rawTarget.startsWith('http://') || rawTarget.startsWith('https://') || rawTarget.startsWith('mailto:')) {
        continue;
    }

    const relative = localTargetFile(rawTarget, '_Sidebar.md');

    if (relative !== null) {
        sidebarTargets.add(relative);
    }
}

for (const file of files) {
    if (['_Sidebar.md', '_Footer.md'].includes(file)) {
        continue;
    }

    if (!sidebarTargets.has(file)) {
        errors.push(`${file}: strona nie jest dostępna z _Sidebar.md`);
    }
}

if (errors.length > 0) {
    console.error('Walidacja wiki nie powiodła się:');
    for (const error of errors) {
        console.error(`- ${error}`);
    }
    process.exit(1);
}

console.log(`Wiki jest poprawna: ${files.length} stron, ${checkedLocalLinks} sprawdzonych odnośników lokalnych, pełne menu boczne.`);
