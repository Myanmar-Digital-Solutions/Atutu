<?php

use App\Providers\AppServiceProvider;
use App\Providers\CallRecordingServiceProvider;
use App\Providers\CloudServiceProvider;
use App\Providers\RewardsServiceProvider;

return [
    AppServiceProvider::class,
    CallRecordingServiceProvider::class,
    CloudServiceProvider::class,
    RewardsServiceProvider::class,
];
