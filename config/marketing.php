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
        'version' => '0.5.1',
    ],
];
