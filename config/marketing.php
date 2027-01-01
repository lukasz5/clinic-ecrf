<?php

return [
    'google_analytics' => [
        'measurement_id' => env('GOOGLE_ANALYTICS_MEASUREMENT_ID', 'G-ERMBKJ1CH8'),
        'host' => env('GOOGLE_ANALYTICS_HOST', 'clinic.strefaankiet.pl'),
    ],

    /*
     * Publiczne wydanie open source. Przy pustym `repository_url` strona mówi
     * wprost, że wydanie jest w przygotowaniu, i nie pokazuje pobierania.
     */
    'open_source' => [
        'repository_url' => env('CLINIC_REPOSITORY_URL', 'https://github.com/lukasz5/clinic-ecrf'),
        'license_name' => 'AGPL-3.0',
        'license_url' => 'https://www.gnu.org/licenses/agpl-3.0.html',
        'version' => '0.7.0',
    ],

    /*
     * Producent opisany w danych strukturalnych. Te same identyfikatory mają
     * strefabadan.pl, strefalabu.pl i portfolio, więc to wszędzie ta sama firma.
     */
    'publisher' => [
        'organization_id' => 'https://strefabadan.pl/#organization',
        'founder_id' => 'https://lukasz.szemiako.pl/#person',
    ],

    /*
     * Dzień ostatniej zmiany treści każdej strony: stopka, dane strukturalne
     * i mapa strony. Zmieniaj go tylko razem z treścią.
     */
    'updated_at' => [
        'landing' => '2027-01-01',
        'white-label' => '2026-12-29',
        'ecrf-guide' => '2026-12-29',
        'ecrf-pricing' => '2026-12-29',
        'ecrf-comparison' => '2026-12-29',
        'tutorials' => '2027-01-01',
        'contact' => '2026-12-24',
    ],
];
