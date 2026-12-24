const CONSENT_STORAGE_KEY = 'clinic.analytics-consent.v1';
const CONSENT_GRANTED = 'granted';
const CONSENT_DENIED = 'denied';
const MEASUREMENT_ID_PATTERN = /^G-[A-Z0-9]+$/;

function readStoredConsent(storage) {
    try {
        const value = storage?.getItem(CONSENT_STORAGE_KEY);

        return [CONSENT_GRANTED, CONSENT_DENIED].includes(value) ? value : null;
    } catch {
        return null;
    }
}

function storeConsent(storage, value) {
    try {
        storage?.setItem(CONSENT_STORAGE_KEY, value);
    } catch {
        // A blocked storage API must not weaken the consent gate.
    }
}

function setBannerVisibility(banner, visible) {
    if (!banner) return;

    banner.hidden = !visible;
    banner.classList?.toggle('hidden', !visible);
}

function deleteAnalyticsCookies(documentObject, hostname) {
    const cookieNames = documentObject.cookie
        .split(';')
        .map((cookie) => cookie.trim().split('=')[0])
        .filter((name) => /^_ga(?:_|$)/.test(name));
    const hostParts = hostname.split('.');
    const domains = new Set([hostname]);

    if (hostParts.length > 2) {
        domains.add(`.${hostParts.slice(-2).join('.')}`);
    }

    cookieNames.forEach((name) => {
        documentObject.cookie = `${name}=; Max-Age=0; path=/; SameSite=Lax`;
        domains.forEach((domain) => {
            documentObject.cookie = `${name}=; Max-Age=0; path=/; domain=${domain}; SameSite=Lax`;
        });
    });
}

export function initializeMarketingAnalytics(documentObject = document, windowObject = window) {
    const metadata = documentObject.querySelector('meta[name="marketing-analytics"]');
    const measurementId = metadata?.content?.trim() || '';
    const expectedHost = metadata?.dataset?.host?.trim().toLowerCase() || '';
    const currentHost = windowObject.location.hostname.toLowerCase();

    if (!MEASUREMENT_ID_PATTERN.test(measurementId) || currentHost !== expectedHost) {
        return { enabled: false };
    }

    windowObject.dataLayer = windowObject.dataLayer || [];
    windowObject.gtag = windowObject.gtag || function gtag() {
        windowObject.dataLayer.push(arguments);
    };

    windowObject.gtag('consent', 'default', {
        analytics_storage: CONSENT_DENIED,
        ad_storage: CONSENT_DENIED,
        ad_user_data: CONSENT_DENIED,
        ad_personalization: CONSENT_DENIED,
        wait_for_update: 500,
    });
    windowObject.gtag('set', 'ads_data_redaction', true);
    windowObject.gtag('set', 'url_passthrough', false);

    const banner = documentObject.querySelector('[data-analytics-consent]');
    const pageTitle = metadata.dataset.pageTitle || 'Clinic eCRF landing';
    const pageLocation = `${windowObject.location.origin}${windowObject.location.pathname}`;
    let analyticsLoaded = false;

    const loadAnalytics = () => {
        if (analyticsLoaded) return;

        analyticsLoaded = true;
        const script = documentObject.createElement('script');
        script.id = 'google-analytics-script';
        script.async = true;
        script.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(measurementId)}`;
        documentObject.head.appendChild(script);

        windowObject.gtag('js', new Date());
        windowObject.gtag('config', measurementId, {
            allow_ad_personalization_signals: false,
            allow_google_signals: false,
            cookie_domain: 'none',
            page_location: pageLocation,
            page_referrer: '',
            page_title: pageTitle,
            send_page_view: false,
        });
        windowObject.gtag('event', 'page_view', {
            page_location: pageLocation,
            page_path: windowObject.location.pathname,
            page_referrer: '',
            page_title: pageTitle,
        });
    };

    const applyConsent = (value, persist = true) => {
        const granted = value === CONSENT_GRANTED;

        windowObject.gtag('consent', 'update', {
            analytics_storage: granted ? CONSENT_GRANTED : CONSENT_DENIED,
            ad_storage: CONSENT_DENIED,
            ad_user_data: CONSENT_DENIED,
            ad_personalization: CONSENT_DENIED,
        });

        if (persist) storeConsent(windowObject.localStorage, value);
        setBannerVisibility(banner, false);

        if (granted) {
            loadAnalytics();
        } else {
            deleteAnalyticsCookies(documentObject, currentHost);
        }
    };

    documentObject.addEventListener('click', (event) => {
        if (event.target.closest('[data-analytics-consent-accept]')) {
            applyConsent(CONSENT_GRANTED);
        } else if (event.target.closest('[data-analytics-consent-reject]')) {
            applyConsent(CONSENT_DENIED);
        } else if (event.target.closest('[data-analytics-consent-settings]')) {
            setBannerVisibility(banner, true);
        }
    });

    const storedConsent = readStoredConsent(windowObject.localStorage);
    if (storedConsent) {
        applyConsent(storedConsent, false);
    } else {
        setBannerVisibility(banner, true);
    }

    return {
        enabled: true,
        measurementId,
        applyConsent,
    };
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initializeMarketingAnalytics();
}
