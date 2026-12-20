<?php

use App\Modules\Bookings\BookingsServiceProvider;
use App\Modules\Customers\CustomersServiceProvider;
use App\Modules\Events\EventsServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Partners\PartnersServiceProvider;
use App\Modules\Proposals\ProposalsServiceProvider;
use App\Modules\Quotations\QuotationsServiceProvider;
use App\Modules\Sourcing\SourcingServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    CustomersServiceProvider::class,
    IdentityServiceProvider::class,
    PartnersServiceProvider::class,
    EventsServiceProvider::class,
    SourcingServiceProvider::class,
    QuotationsServiceProvider::class,
    ProposalsServiceProvider::class,
    BookingsServiceProvider::class,
];
