<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\DoctorPanelProvider;
use App\Providers\Filament\EngineerPanelProvider;
use App\Providers\Filament\OrgPanelProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\TenancyServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    OrgPanelProvider::class,
    DoctorPanelProvider::class,
    EngineerPanelProvider::class,
    HorizonServiceProvider::class,
    TenancyServiceProvider::class,
];
