<?php
// app/Providers/SlipResolutionServiceProvider.php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\SlipResolution\{
    SlipResolutionService,
    MatchResultUpdater,
    GeneratedSlipLoader,
    SlipResolver,
    LegEvaluator,
    PerformanceCalculator,
    HistoricalSlipWriter,
    LegPerformanceBatchWriter,
    ResolutionStatsBuilder
};

class SlipResolutionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Leaf services – no dependencies
        $this->app->singleton(LegEvaluator::class);
        $this->app->singleton(PerformanceCalculator::class);
        $this->app->singleton(MatchResultUpdater::class);
        $this->app->singleton(GeneratedSlipLoader::class);
        $this->app->singleton(HistoricalSlipWriter::class);
        $this->app->singleton(LegPerformanceBatchWriter::class);
        $this->app->singleton(ResolutionStatsBuilder::class);

        // SlipResolver depends on the two "engine" services
        $this->app->singleton(SlipResolver::class, function ($app) {
            return new SlipResolver(
                $app->make(LegEvaluator::class),
                $app->make(PerformanceCalculator::class)
            );
        });

        // Orchestrator – inject everything
        $this->app->singleton(SlipResolutionService::class, function ($app) {
            return new SlipResolutionService(
                $app->make(MatchResultUpdater::class),
                $app->make(GeneratedSlipLoader::class),
                $app->make(SlipResolver::class),
                $app->make(HistoricalSlipWriter::class),
                $app->make(LegPerformanceBatchWriter::class),
                $app->make(ResolutionStatsBuilder::class)
            );
        });
    }
}