<?php

declare(strict_types=1);

namespace Laraplate\Core\Providers;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laraplate\Core\Contracts\Geocoding\IGeocodingService;
use Laraplate\Core\Services\Geocoding\GoogleMapsService;
use Laraplate\Core\Services\Geocoding\NominatimService;
use Override;

final class GeocodingServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->singleton(IGeocodingService::class, static fn (Application $app): GoogleMapsService|NominatimService => match (config('services.geocoding.provider', 'nominatim')) {
            'google' => GoogleMapsService::getInstance(),
            default => NominatimService::getInstance(),
        });
    }
}
