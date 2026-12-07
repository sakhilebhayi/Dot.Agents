<?php

use App\Providers\AgentEventServiceProvider;
use App\Providers\AgentServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\BillingEventServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\GovernanceEventServiceProvider;
use App\Providers\GovernanceServiceProvider;
use App\Providers\HealthCheckServiceProvider;
use App\Providers\JetstreamServiceProvider;
use App\Providers\PolicyServiceProvider;
use App\Providers\ReadOnlyServiceProvider;
use App\Providers\SocialServiceProvider;
use Dot\Connect\DotConnectServiceProvider;
use Dot\SsoClient\DotSsoServiceProvider;

return [
    AppServiceProvider::class,
    HealthCheckServiceProvider::class,
    PolicyServiceProvider::class,
    AgentServiceProvider::class,
    GovernanceServiceProvider::class,
    SocialServiceProvider::class,
    // Root event provider (Socialite, social/SCCS, org lifecycle)
    EventServiceProvider::class,
    // Domain event providers
    AgentEventServiceProvider::class,
    GovernanceEventServiceProvider::class,
    BillingEventServiceProvider::class,
    FortifyServiceProvider::class,
    JetstreamServiceProvider::class,
    // Read-only (viewer) role: Gate, Livewire and Blade hooks
    ReadOnlyServiceProvider::class,
    DotSsoServiceProvider::class,
    DotConnectServiceProvider::class,
];
