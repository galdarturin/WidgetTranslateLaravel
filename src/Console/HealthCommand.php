<?php

namespace Newtxt\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use Newtxt\Laravel\Http\Middleware\ServeNewtxtTranslatedPages;
use Newtxt\Laravel\NewtxtClient;
use Newtxt\Laravel\Storage\TranslatedSitemapStore;
use Newtxt\Laravel\Support\ConfigCredential;
use Throwable;

class HealthCommand extends Command
{
    protected $aliases = ['newtxt:health'];

    protected $signature = 'translateseo:health
        {--json : Output a machine-readable health report.}';

    protected $description = 'Check TranslateSEO server-rendering readiness without displaying credential values.';

    /**
     * Verify the local integration contract and the signed account-settings request.
     */
    public function handle(
        NewtxtClient $client,
        Router $router,
        TranslatedSitemapStore $sitemap,
    ): int {
        $enabled = (bool) config('newtxt.enabled', true);
        $publicKeyConfigured = $this->credentialConfigured('newtxt.public_key');
        $apiKeyConfigured = $this->credentialConfigured('newtxt.api_key');
        $privateKeyConfigured = $this->credentialConfigured('newtxt.private_key');
        $credentialsConfigured = $publicKeyConfigured && $apiKeyConfigured && $privateKeyConfigured;
        $storagePath = rtrim((string) config('newtxt.storage_path', storage_path('app/newtxt')), '/');
        $storageWritable = $this->nearestExistingDirectoryIsWritable($storagePath);
        $middlewareRegistered = isset($router->getMiddleware()['newtxt.render']);
        $renderMiddlewareAttached = $this->renderMiddlewareAttached($router);
        $sitemapRouteRegistered = $router->getRoutes()->getByName('newtxt.sitemap') !== null;
        $sitemapArtifactPresent = is_file($sitemap->path());
        $apiReachable = null;
        $translationMode = null;
        $targetLanguageCount = 0;

        if ($credentialsConfigured) {
            try {
                $settings = $client->siteSettings();
                $settings = is_array($settings['data'] ?? null) ? $settings['data'] : $settings;
                $apiReachable = true;
                $translationMode = $this->translationMode($settings);
                $targetLanguageCount = $this->targetLanguageCount($settings);
            } catch (Throwable) {
                $apiReachable = false;
            }
        }

        $serverRenderingReady = $enabled
            && $credentialsConfigured
            && $apiReachable === true
            && $translationMode === 'seo'
            && $targetLanguageCount > 0
            && $storageWritable
            && $middlewareRegistered
            && $renderMiddlewareAttached
            && $sitemapRouteRegistered;

        $report = [
            'enabled' => $enabled,
            'publicKeyConfigured' => $publicKeyConfigured,
            'apiKeyConfigured' => $apiKeyConfigured,
            'privateKeyConfigured' => $privateKeyConfigured,
            'middlewareRegistered' => $middlewareRegistered,
            'renderMiddlewareAttached' => $renderMiddlewareAttached,
            'sitemapRouteRegistered' => $sitemapRouteRegistered,
            'storageWritable' => $storageWritable,
            'sitemapArtifactPresent' => $sitemapArtifactPresent,
            'apiReachable' => $apiReachable,
            'translationMode' => $translationMode,
            'targetLanguageCount' => $targetLanguageCount,
            'serverRenderingReady' => $serverRenderingReady,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Check', 'Status'], $this->tableRows($report));
            $serverRenderingReady
                ? $this->info('TranslateSEO server-side rendering is ready.')
                : $this->error('TranslateSEO server-side rendering is not ready.');
        }

        return $serverRenderingReady ? self::SUCCESS : self::FAILURE;
    }

    private function credentialConfigured(string $key): bool
    {
        return ConfigCredential::value(config($key)) !== '';
    }

    private function nearestExistingDirectoryIsWritable(string $path): bool
    {
        if ($path === '') {
            return false;
        }

        $candidate = $path;
        while (!is_dir($candidate)) {
            $parent = dirname($candidate);
            if ($parent === $candidate) {
                return false;
            }

            $candidate = $parent;
        }

        return is_writable($candidate);
    }

    private function translationMode(array $settings): ?string
    {
        foreach (['translationMode', 'widgetSettings.translationMode', 'settings.translationMode'] as $key) {
            $value = strtolower(trim((string) data_get($settings, $key, '')));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function targetLanguageCount(array $settings): int
    {
        $languages = data_get($settings, 'targetLanguages', []);
        if (!is_array($languages)) {
            return 0;
        }

        $count = 0;
        foreach ($languages as $language) {
            if (is_string($language) && trim($language) !== '') {
                $count++;

                continue;
            }

            if (!is_array($language) || filter_var($language['isDefault'] ?? false, FILTER_VALIDATE_BOOL)) {
                continue;
            }

            if (trim((string) ($language['languageCode'] ?? $language['code'] ?? '')) !== '') {
                $count++;
            }
        }

        return $count;
    }

    private function renderMiddlewareAttached(Router $router): bool
    {
        foreach ($router->getRoutes() as $route) {
            $middleware = $router->gatherRouteMiddleware($route);
            if (in_array('translateseo.render', $middleware, true)
                || in_array('newtxt.render', $middleware, true)
                || in_array(ServeNewtxtTranslatedPages::class, $middleware, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep the human report bounded and free of credential or storage values.
     */
    private function tableRows(array $report): array
    {
        return collect($report)
            ->map(function (mixed $value, string $key): array {
                if (is_bool($value)) {
                    $value = $value ? 'yes' : 'no';
                } elseif ($value === null) {
                    $value = 'not checked';
                }

                return [$key, (string) $value];
            })
            ->values()
            ->all();
    }
}
