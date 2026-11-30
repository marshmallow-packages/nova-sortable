<?php

namespace Marshmallow\NovaSortable;

use Laravel\Nova\Nova;
use Laravel\Nova\Events\ServingNova;
use Laravel\Nova\Http\Middleware\Authenticate;
use Laravel\Nova\Http\Middleware\Authorize;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Outl1ne\NovaTranslationsLoader\LoadsNovaTranslations;

class ToolServiceProvider extends ServiceProvider
{
    use LoadsNovaTranslations;

    public function boot()
    {
        $this->app->booted(function () {
            $this->routes();
        });

        Nova::serving(function (ServingNova $event) {
            Nova::script('nova-sortable', __DIR__ . '/../dist/js/tool.js');
  	        Nova::style('nova-sortable', __DIR__ . '/../dist/css/tool.css');
        });

        $this->loadTranslations(__DIR__ . '/../resources/lang', 'nova-sortable', true);
    }

    /**
     * Register the tool's routes.
     *
     * @return void
     */
    protected function routes()
    {
        if ($this->app->routesAreCached()) return;

        // The `nova` group holds no authentication since Nova 4. Authenticate
        // and Authorize (the `viewNova` gate) are added explicitly, so the
        // routes do not depend on the `nova.api_middleware` config of a project.
        Route::middleware(['nova', Authenticate::class, Authorize::class])
            ->prefix('nova-vendor/nova-sortable')
            ->domain(config('nova.domain', null))
            ->namespace('\Marshmallow\NovaSortable\Http\Controllers')
            ->group(__DIR__ . '/../routes/api.php');
    }
}
