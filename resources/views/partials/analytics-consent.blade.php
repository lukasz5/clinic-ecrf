<aside
    class="fixed inset-x-4 bottom-4 z-[100] mx-auto max-w-3xl rounded-2xl border border-slate-200 bg-white p-5 text-slate-800 shadow-2xl sm:p-6"
    data-analytics-consent
    role="dialog"
    aria-modal="false"
    aria-labelledby="analytics-consent-title"
    aria-describedby="analytics-consent-description"
    hidden
>
    <div class="grid gap-5 sm:grid-cols-[1fr_auto] sm:items-end">
        <div>
            <h2 id="analytics-consent-title" class="text-base font-extrabold">Analityka za Twoją zgodą</h2>
            <p id="analytics-consent-description" class="mt-2 text-sm leading-6 text-slate-600">
                Google Analytics pomoże nam zrozumieć ruch wyłącznie na tym publicznym landingu. Nie mierzymy panelu, formularzy eCRF, danych uczestników ani danych medycznych. Reklamy pozostają wyłączone.
                <a class="font-bold text-teal underline underline-offset-2" href="/legal/cookies">Więcej informacji</a>
            </p>
        </div>
        <div class="flex flex-col gap-2 sm:flex-row">
            <button class="min-h-11 rounded-xl border border-slate-300 px-4 py-2.5 text-sm font-bold text-slate-700 hover:bg-slate-50" type="button" data-analytics-consent-reject>Odrzuć</button>
            <button class="min-h-11 rounded-xl bg-teal px-4 py-2.5 text-sm font-bold text-white hover:bg-teal-deep" type="button" data-analytics-consent-accept>Zgadzam się</button>
        </div>
    </div>
</aside>
