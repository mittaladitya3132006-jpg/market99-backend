<?php

namespace App\Providers;

use App\Services\Pcm\Fusion\FusionClient;
use App\Services\Pcm\Fusion\HttpFusionClient;
use App\Services\Pcm\Fusion\MockFusionClient;
use Illuminate\Support\ServiceProvider;

class PcmServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FusionClient::class, function () {
            return config('pcm.fusion.driver') === 'http'
                ? new HttpFusionClient(config('pcm.fusion'))
                : new MockFusionClient(config('pcm.fusion.mock_file'));
        });
    }

    public function boot(): void
    {
        $router = $this->app['router'];
        $router->aliasMiddleware('pcm.auth', \App\Http\Middleware\PcmAuthenticate::class);
        $router->aliasMiddleware('pcm.role', \App\Http\Middleware\PcmRole::class);
        $this->loadRoutesFrom(base_path('routes/pcm.php'));
    }
}
