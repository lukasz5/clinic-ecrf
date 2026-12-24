<?php

/*
| Brand of this installation. Every value comes from the environment; a value
| that fails validation in App\Support\Branding is replaced with the default.
| Run "php artisan clinic:branding" to see what is in effect.
*/

$defaults = [
    'name' => 'Clinic eCRF',
    'organization' => 'StrefaBadań',
    'logo' => 'images/brand/strefabadan-mark.svg',
    'favicon' => 'favicon-512.png',
    'primary_color' => '#087c61',
    'support_email' => '',
    'powered_by' => '',
];

return [
    'defaults' => $defaults,

    'name' => env('CLINIC_BRAND_NAME', $defaults['name']),
    // An empty value hides the line under the product name.
    'organization' => env('CLINIC_BRAND_ORGANIZATION', $defaults['organization']),
    // Paths inside public/, or storage/... for files kept in storage/app/public.
    'logo' => env('CLINIC_BRAND_LOGO', $defaults['logo']),
    'favicon' => env('CLINIC_BRAND_FAVICON', $defaults['favicon']),
    'primary_color' => env('CLINIC_BRAND_PRIMARY_COLOR', $defaults['primary_color']),
    'support_email' => env('CLINIC_BRAND_SUPPORT_EMAIL', $defaults['support_email']),
    'powered_by' => env('CLINIC_BRAND_POWERED_BY', $defaults['powered_by']),
];
