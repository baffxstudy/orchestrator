<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\TeamFormService;
use App\Services\MarketDataService;
use App\Services\HeadToHeadService;
use App\Models\MasterSlip;
use App\Policies\MasterSlipPolicy;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
        $this->app->singleton(TeamFormService::class);
        $this->app->singleton(MarketDataService::class);
        $this->app->singleton(HeadToHeadService::class);
        
    }

    // app/Providers/AuthServiceProvider.php (add to existing file)
    protected $policies = [
    MasterSlip::class => MasterSlipPolicy::class,
        // ... other policies
    ];

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
