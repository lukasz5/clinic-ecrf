import assert from 'node:assert/strict';
import test from 'node:test';
import { initializeMarketingAnalytics } from '../../resources/js/marketing-analytics.js';

function harness({ host = 'clinic.strefaankiet.pl', storedConsent = null } = {}) {
    const appendedScripts = [];
    const storage = new Map(storedConsent ? [['clinic.analytics-consent.v1', storedConsent]] : []);
    const banner = { hidden: true, classList: { toggle() {} } };
    const metadata = {
        content: 'G-ERMBKJ1CH8',
        dataset: { host: 'clinic.strefaankiet.pl', pageTitle: 'Clinic eCRF landing' },
    };
    const documentObject = {
        cookie: '',
        head: { appendChild: (script) => appendedScripts.push(script) },
        querySelector: (selector) => selector.includes('meta[') ? metadata : banner,
        createElement: () => ({}),
        addEventListener() {},
    };
    const windowObject = {
        location: { hostname: host, origin: `https://${host}`, pathname: '/' },
        localStorage: {
            getItem: (key) => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
        },
    };

    return { appendedScripts, banner, documentObject, storage, windowObject };
}

test('defaults every Consent Mode v2 storage to denied without loading Google', () => {
    const context = harness();
    const result = initializeMarketingAnalytics(context.documentObject, context.windowObject);

    assert.equal(result.enabled, true);
    assert.equal(context.banner.hidden, false);
    assert.equal(context.appendedScripts.length, 0);
    assert.deepEqual([...context.windowObject.dataLayer[0]], [
        'consent',
        'default',
        {
            analytics_storage: 'denied',
            ad_storage: 'denied',
            ad_user_data: 'denied',
            ad_personalization: 'denied',
            wait_for_update: 500,
        },
    ]);
});

test('grants analytics only and loads only the Clinic stream', () => {
    const context = harness();
    context.windowObject.location.search = '?patient=medical-secret';
    const result = initializeMarketingAnalytics(context.documentObject, context.windowObject);

    result.applyConsent('granted');

    assert.equal(context.storage.get('clinic.analytics-consent.v1'), 'granted');
    assert.equal(context.appendedScripts[0].src, 'https://www.googletagmanager.com/gtag/js?id=G-ERMBKJ1CH8');
    assert.equal(context.windowObject.dataLayer.some((entry) => [...entry].includes('G-F04WHT3KS0')), false);

    const update = context.windowObject.dataLayer
        .map((entry) => [...entry])
        .find(([command, action]) => command === 'consent' && action === 'update');
    assert.deepEqual(update[2], {
        analytics_storage: 'granted',
        ad_storage: 'denied',
        ad_user_data: 'denied',
        ad_personalization: 'denied',
    });

    const config = context.windowObject.dataLayer
        .map((entry) => [...entry])
        .find(([command]) => command === 'config');
    assert.deepEqual(config[2], {
        allow_ad_personalization_signals: false,
        allow_google_signals: false,
        cookie_domain: 'none',
        page_location: 'https://clinic.strefaankiet.pl/',
        page_referrer: '',
        page_title: 'Clinic eCRF landing',
        send_page_view: false,
    });
});

test('fails closed when the static landing is served from another host', () => {
    const context = harness({ host: 'strefaankiet.pl', storedConsent: 'granted' });
    const result = initializeMarketingAnalytics(context.documentObject, context.windowObject);

    assert.equal(result.enabled, false);
    assert.equal(context.appendedScripts.length, 0);
    assert.equal(context.windowObject.dataLayer, undefined);
});
