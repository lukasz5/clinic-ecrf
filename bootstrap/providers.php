<?php

use App\Providers\AppServiceProvider;
use App\Providers\ClinicalExtensionsServiceProvider;
use App\Providers\RegulatedWorkflowsServiceProvider;

return [
    AppServiceProvider::class,
    ClinicalExtensionsServiceProvider::class,
    RegulatedWorkflowsServiceProvider::class,
];
