<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\ProfilingServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    ProfilingServiceProvider::class,
];
