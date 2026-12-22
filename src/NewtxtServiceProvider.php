<?php

namespace Newtxt\Laravel;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Newtxt\Laravel\Console\ClearCacheCommand;
use Newtxt\Laravel\Console\HealthCommand;
use Newtxt\Laravel\Console\InstallCommand;
use Newtxt\Laravel\Console\PrewarmCommand;
use Newtxt\Laravel\Console\PruneStorageCommand;
use Newtxt\Laravel\Console\RefreshSitemapCommand;
use Newtxt\Laravel\Console\SyncTranslationsCommand;
use Newtxt\Laravel\Html\PageHasher;
use Newtxt\Laravel\Html\SeoMetadataExtractor;
use Newtxt\Laravel\Html\SeoMetadataInjector;
use Newtxt\Laravel\Html\VolatileHtmlValues;
use Newtxt\Laravel\Http\Controllers\NewtxtCallbackController;
use Newtxt\Laravel\Http\Controllers\NewtxtSitemapController;
use Newtxt\Laravel\Http\Middleware\ServeNewtxtTranslatedPages;
use Newtxt\Laravel\Http\Middleware\ResolveNewtxtLanguageRoute;
use Newtxt\Laravel\Security\CallbackSignatureVerifier;
use Newtxt\Laravel\Storage\HashedTranslationStore;
use Newtxt\Laravel\Storage\RenderedPageSnapshotStore;
use Newtxt\Laravel\Storage\TranslatedSitemapStore;

class NewtxtServiceProvider extends ServiceProvider
{
    /**
     * Register package services in the Laravel container.
     *
     * Bindings stay lazy so Laravel can build configuration cache and discover
     * packages without opening network connections or resolving credentials.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/newtxt.php', 'newtxt');
        $settings = array_replace((array) config('newtxt', []), (array) config('translateseo', []));
        config(['newtxt' => $settings, 'translateseo' => $settings]);

        $this->app->singleton(NewtxtClient::class, function ($app) {
            return new NewtxtClient(
                $app->make(HttpFactory::class),
                (string) config('newtxt.api_key'),
                (string) config('newtxt.public_key'),
                (string) config('newtxt.private_key'),
            );
        });

        $this->app->singleton(PageHasher::class);
        $this->app->singleton(VolatileHtmlValues::class);
        $this->app->singleton(SeoMetadataExtractor::class);
        $this->app->singleton(SeoMetadataInjector::class);
        $this->app->singleton(CallbackSignatureVerifier::class, function ($app) {
            $store = config('newtxt.callback_cache_store');

            return new CallbackSignatureVerifier(
                $app->make('config'),
                $store ? $app['cache']->store($store) : $app['cache']->store(),
            );
        });
        $this->app->singleton(HashedTranslationStore::class, function ($app) {
            return new HashedTranslationStore(
                $app->make(Filesystem::class),
                $app->make('config'),
                $app->make(PageHasher::class),
            );
        });
        $this->app->singleton(RenderedPageSnapshotStore::class, function ($app) {
            return new RenderedPageSnapshotStore(
                $app->make(Filesystem::class),
                $app->make('config'),
            );
        });
        $this->app->singleton(TranslatedSitemapStore::class, function ($app) {
            return new TranslatedSitemapStore(
                $app->make(Filesystem::class),
                $app->make('config'),
            );
        });

        $this->app->singleton(NewtxtManager::class, function ($app) {
            return new NewtxtManager(
                $app->make(NewtxtClient::class),
                $app['cache'],
                $app->make('config'),
                $app->make(HashedTranslationStore::class),
                $app->make(RenderedPageSnapshotStore::class),
                $app->make(PageHasher::class),
                $app->make(SeoMetadataExtractor::class),
                $app->make(SeoMetadataInjector::class),
                $app->make(TranslatedSitemapStore::class),
            );
        });
    }

    /**
     * Publish configuration and register runtime integrations.
     *
     * The package exposes a route middleware alias instead of forcing global
     * middleware registration. Applications should attach it only to public
     * cacheable HTML routes.
     */
    public function boot(Router $router): void
    {
        $this->publishes([
            __DIR__ . '/../config/newtxt.php' => config_path('newtxt.php'),
        ], 'newtxt-config');

        $this->publishes([
            __DIR__ . '/../config/newtxt.php' => config_path('translateseo.php'),
        ], 'translateseo-config');

        $router->aliasMiddleware('translateseo.render', ServeNewtxtTranslatedPages::class);
        $router->aliasMiddleware('translateseo.resolve', ResolveNewtxtLanguageRoute::class);
        $router->aliasMiddleware('newtxt.render', ServeNewtxtTranslatedPages::class);
        $router->aliasMiddleware('newtxt.resolve', ResolveNewtxtLanguageRoute::class);
        $this->registerCallbackRoute($router);
        $this->registerSitemapRoute($router);

        $widget = static function (string $expression) {
            $attributes = trim($expression) !== '' ? $expression : '[]';

            return "<?php echo app('" . NewtxtManager::class . "')->widgetSnippet({$attributes}); ?>";
        };
        Blade::directive('translateseoWidget', $widget);
        Blade::directive('newtxtWidget', $widget);

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                PrewarmCommand::class,
                PruneStorageCommand::class,
                RefreshSitemapCommand::class,
                SyncTranslationsCommand::class,
                ClearCacheCommand::class,
                HealthCommand::class,
            ]);
        }
    }

    /**
     * Register the optional signed service callback endpoint.
     */
    private function registerCallbackRoute(Router $router): void
    {
        if (!(bool) config('newtxt.callback_enabled', false)) {
            return;
        }

        $path = trim((string) config('newtxt.callback_path', '/translateseo/callback'));
        $path = $path === '' ? 'translateseo/callback' : ltrim($path, '/');
        $middleware = array_values(array_filter((array) config('newtxt.callback_middleware', [])));

        $paths = in_array($path, ['newtxt/callback', 'translateseo/callback'], true)
            ? ['translateseo.callback' => 'translateseo/callback', 'newtxt.callback' => 'newtxt/callback']
            : ['newtxt.callback' => $path];
        foreach ($paths as $name => $uri) {
            $route = $router->post($uri, NewtxtCallbackController::class)->name($name);
            if ($middleware !== []) {
                $route->middleware($middleware);
            }
        }
    }

    /**
     * Register the public translated-page sitemap endpoint.
     */
    private function registerSitemapRoute(Router $router): void
    {
        if (!(bool) config('newtxt.sitemap_enabled', true)) {
            return;
        }

        $path = trim((string) config('newtxt.sitemap_path', '/translate-sitemap.xml'));
        $path = $path === '' ? 'translate-sitemap.xml' : ltrim($path, '/');

        if (
            !str_ends_with(strtolower($path), '.xml')
            || str_contains($path, '..')
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $path) !== 1
        ) {
            $path = 'translate-sitemap.xml';
        }

        $middleware = array_values(array_filter((array) config('newtxt.sitemap_middleware', [])));
        $route = $router->get($path, NewtxtSitemapController::class)->name('newtxt.sitemap');
        $domain = $this->publicRouteDomain();

        if ($domain !== null) {
            $route->domain($domain);
        }

        if ($middleware !== []) {
            $route->middleware($middleware);
        }
    }

    /**
     * Restrict package-owned public routes when the host application has multiple domains.
     */
    private function publicRouteDomain(): ?string
    {
        $domain = strtolower(rtrim(trim((string) config('newtxt.route_public_domain', '')), '.'));
        if ($domain === '') {
            foreach (['newtxt.sitemap_site_url', 'app.url'] as $configKey) {
                $host = parse_url(trim((string) config($configKey, '')), PHP_URL_HOST);
                if (is_string($host) && trim($host) !== '') {
                    $domain = strtolower(trim($host, '.'));

                    break;
                }
            }
        }

        if ($domain === ''
            || filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }

        return $domain;
    }
}
