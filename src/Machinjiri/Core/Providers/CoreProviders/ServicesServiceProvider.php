<?php

namespace Mlangeni\Machinjiri\Core\Providers\CoreProviders;

use Mlangeni\Machinjiri\Core\Artisans\Caching\CacheManager;
use Mlangeni\Machinjiri\Core\Providers\ServiceProvider;
use Mlangeni\Machinjiri\Services\Airtel\AirtelService;
use Mlangeni\Machinjiri\Services\Airtel\Config as AirtelServiceConfig;

class ServicesServiceProvider extends ServiceProvider
{
    
    /**
     * register
     *
     * @return void
     */
    public function register(): void
    {
        $this->registerAirtelService();
        
        $this->aliasMany([
            'services.airtel'       =>  AirtelService::class,
        ]);
    }

    /**
     * registerAirtelService
     *
     * @return void
     */
    private function registerAirtelService(): void
    {
        $this->singleton(AirtelService::class, function ($app) {
            return new AirtelService(container: $app, cache: $app->resolve(CacheManager::class));
        });

        $this->singleton(AirtelServiceConfig::class, function ($app) {
            return new AirtelServiceConfig(container: $app);
        });
    }
    
    public function boot(): void
    {
      
    }
    
    /**
     * Get the services provided by the provider
     */
    public function provides(): array
    {
        return array_merge(
            array_keys($this->bindings),
            array_keys($this->singletons),
            array_keys($this->aliases)
        );
    }

}