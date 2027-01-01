<?php

namespace LaveroAdmin\Admin\Marketplace;

use Illuminate\Support\ServiceProvider;
use LaveroAdmin\Admin\Marketplace\Services\LocalExtensionLoader;

class MarketplaceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        try {
            LocalExtensionLoader::registerAll($this->app);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Bootstrap the Marketplace extension services.
     *
     * @return void
     */
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'lavero-admin-marketplace');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'lavero-admin-marketplace');

        $this->registerPublishing();

        Marketplace::boot();
    }

    /**
     * Register publishable resources for safe customization.
     *
     * @return void
     */
    protected function registerPublishing(): void
    {
        $langPath = function_exists('lang_path')
            ? lang_path('vendor/lavero-admin-marketplace')
            : resource_path('lang/vendor/lavero-admin-marketplace');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/lavero-admin-marketplace'),
        ], 'lavero-admin-marketplace-views');

        $this->publishes([
            __DIR__.'/../resources/lang' => $langPath,
        ], 'lavero-admin-marketplace-lang');
    }
}
