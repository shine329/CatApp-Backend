<?php

use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Events\EventsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Partners\PartnersServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    CustomersServiceProvider::class,
    IdentityServiceProvider::class,
    PartnersServiceProvider::class,
    EventsServiceProvider::class,
];
