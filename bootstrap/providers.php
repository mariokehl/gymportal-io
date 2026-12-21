<?php

use App\Providers\ApiDocsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\BroadcastServiceProvider;

return [
    AppServiceProvider::class,
    ApiDocsServiceProvider::class,
    BroadcastServiceProvider::class,
];
