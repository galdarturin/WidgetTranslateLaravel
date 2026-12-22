<?php

namespace Newtxt\Laravel\Tests\Feature;

use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Newtxt\Laravel\NewtxtManager;
use Newtxt\Laravel\Storage\RenderedPageSnapshotStore;
use Newtxt\Laravel\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

class SeoMiddlewareIntegrationTest extends TestCase
{
    public function test_seo_middleware_noindexes_translated_fallback_without_server_credentials(): void
    {
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'placeholder-private-key');
        config()->set('newtxt.api_key', 'replace-with-dashboard-api-key');
        config()->set('newtxt.target_languages', 'fr');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('app.url', 'https://example.test');

        Http::fake();

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source</title></head><body><main>Source only</main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $response = $this->get('/fr/about');

        $response->assertOk();
        $response->assertHeaderMissing('X-TranslateSEO-Cache');
        $response->assertHeader('X-TranslateSEO-Translation-Status', 'incomplete');
        $response->assertHeader('X-Robots-Tag', 'noindex, follow');
        $response->assertHeader('Content-Language', 'en');
        $response->assertSee('Source only', false);
        $response->assertSee('<link rel="canonical" href="https://example.test/fr/about">', false);
        $response->assertSee('<meta name="robots" content="noindex,follow">', false);
        $response->assertDontSee('hreflang=', false);

        Http::assertNothingSent();
    }

    public function test_trusted_rewritten_language_is_noindexed_when_account_settings_are_unavailable(): void
    {
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'placeholder-private-key');
        config()->set('newtxt.api_key', 'replace-with-dashboard-api-key');
        config()->set('newtxt.target_languages', []);
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('app.url', 'https://example.test');

        Http::fake();

        Route::middleware(['web', RewritesLanguagePrefixForNewtxtTest::class, 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source</title></head><body><main><h1>Source heading</h1><p>Source fallback content.</p></main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $response = $this->get('/fr/about');

        $response->assertOk();
        $response->assertHeader('X-TranslateSEO-Translation-Status', 'incomplete');
        $response->assertHeader('X-Robots-Tag', 'noindex, follow');
        $response->assertSee('<meta name="robots" content="noindex,follow">', false);

        Http::assertNothingSent();
    }

    public function test_sitemap_entries_do_not_publish_languages_without_ready_snapshots(): void
    {
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'placeholder-private-key');
        config()->set('newtxt.api_key', 'replace-with-dashboard-api-key');
        config()->set('newtxt.target_languages', 'fr,de');
        config()->set('newtxt.account_settings_cache_ttl', 0);

        Http::fake();

        $entries = app(NewtxtManager::class)->sitemapEntries([
            [
                'loc' => 'https://example.test/about',
                'lastmod' => '2026-07-15T00:00:00+00:00',
                'changefreq' => 'weekly',
                'priority' => '0.7',
            ],
        ], 'https://example.test', ['urlMode' => 'path']);

        $locations = array_column($entries, 'loc');

        $this->assertContains('https://example.test/about', $locations);
        $this->assertNotContains('https://example.test/fr/about', $locations);
        $this->assertNotContains('https://example.test/de/about', $locations);

        Http::assertNothingSent();
    }

    public function test_sitemap_entries_keep_ready_snapshots_when_account_disables_targets_by_default(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-disabled-sitemap-' . bin2hex(random_bytes(6));
        $siteId = '00000000-0000-0000-0000-000000000050';

        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.target_languages', 'fr');
        config()->set('newtxt.account_settings_cache_ttl', 0);

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                    'siteId' => $siteId,
                    'publicKey' => 'public-site-key',
                    'sourceLanguage' => 'en',
                    'defaultUrlMode' => 'path',
                    'navigationMode' => 'redirect',
                    'translationMode' => 'seo',
                    'cacheTranslatedPages' => true,
                    'widgetSettings' => [
                        'enabled' => true,
                        'translationMode' => 'seo',
                        'defaultUrlMode' => 'path',
                        'cacheTranslatedPages' => true,
                    ],
                    'targetLanguages' => [
                        ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false, 'isActive' => false],
                    ],
                ]),
            ]);

            app(RenderedPageSnapshotStore::class)->put([
                'siteId' => $siteId,
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'query' => '',
                'pageHash' => 'ready-fr-about',
                'pageHashVersion' => 'newtxt-laravel-v6-translateseo',
                'translationReady' => true,
                'htmlHash' => 'ready-html-hash',
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr" lang="fr"><head><title>Bonjour</title><meta name="description" content="Bonjour description"><link rel="canonical" href="https://example.test/fr/about"><link rel="alternate" href="https://example.test/fr/about" hreflang="fr"></head><body><main><h1>Bonjour</h1><p>Bonjour translated page.</p></main></body></html>',
            ], true);

            $entries = app(NewtxtManager::class)->sitemapEntries([
                [
                    'loc' => 'https://example.test/about',
                    'lastmod' => '2026-07-15T00:00:00+00:00',
                    'changefreq' => 'weekly',
                    'priority' => '0.7',
                ],
            ], 'https://example.test', ['urlMode' => 'path']);

            $locations = array_column($entries, 'loc');

            $this->assertContains('https://example.test/about', $locations);
            $this->assertContains('https://example.test/fr/about', $locations);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_sitemap_entries_auto_remove_unavailable_snapshots_when_enabled(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-auto-clean-sitemap-' . bin2hex(random_bytes(6));
        $siteId = '00000000-0000-0000-0000-000000000051';

        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.target_languages', 'fr');
        config()->set('newtxt.account_settings_cache_ttl', 0);

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                    'siteId' => $siteId,
                    'publicKey' => 'public-site-key',
                    'sourceLanguage' => 'en',
                    'defaultUrlMode' => 'path',
                    'navigationMode' => 'redirect',
                    'translationMode' => 'seo',
                    'cacheTranslatedPages' => true,
                    'widgetSettings' => [
                        'enabled' => true,
                        'translationMode' => 'seo',
                        'defaultUrlMode' => 'path',
                        'cacheTranslatedPages' => true,
                        'autoRemoveUnavailableSitemapPages' => true,
                    ],
                    'targetLanguages' => [
                        ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false, 'isActive' => false],
                    ],
                ]),
            ]);

            app(RenderedPageSnapshotStore::class)->put([
                'siteId' => $siteId,
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'query' => '',
                'pageHash' => 'ready-fr-about',
                'pageHashVersion' => 'newtxt-laravel-v6-translateseo',
                'translationReady' => true,
                'htmlHash' => 'ready-html-hash',
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr" lang="fr"><head><title>Bonjour</title><meta name="description" content="Bonjour description"><link rel="canonical" href="https://example.test/fr/about"><link rel="alternate" href="https://example.test/fr/about" hreflang="fr"></head><body><main><h1>Bonjour</h1><p>Bonjour translated page.</p></main></body></html>',
            ], true);

            $entries = app(NewtxtManager::class)->sitemapEntries([
                [
                    'loc' => 'https://example.test/about',
                    'lastmod' => '2026-07-15T00:00:00+00:00',
                    'changefreq' => 'weekly',
                    'priority' => '0.7',
                ],
            ], 'https://example.test', ['urlMode' => 'path']);

            $locations = array_column($entries, 'loc');

            $this->assertContains('https://example.test/about', $locations);
            $this->assertNotContains('https://example.test/fr/about', $locations);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_rendered_page_sitemap_entries_skip_snapshots_without_stored_html(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-missing-html-sitemap-' . bin2hex(random_bytes(6));
        $siteId = '00000000-0000-0000-0000-000000000060';

        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.site_id', $siteId);
        config()->set('newtxt.target_languages', 'fr');

        try {
            app(RenderedPageSnapshotStore::class)->put([
                'siteId' => $siteId,
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'query' => '',
                'pageHash' => 'ready-fr-without-html',
                'pageHashVersion' => 'newtxt-laravel-v6-translateseo',
                'translationReady' => true,
                'htmlHash' => 'ready-html-hash',
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour</h1><p>Bonjour translated page.</p></main></body></html>',
            ], false);

            $entries = app(NewtxtManager::class)->renderedPageSitemapEntries('https://example.test', ['urlMode' => 'path']);

            $this->assertSame([], $entries);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_env_config_widget_directive_and_seo_middleware_work_together(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-seo-' . bin2hex(random_bytes(6));

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 0);
        config()->set('newtxt.render_source_mode', 'response');
        config()->set('app.url', 'https://example.test');
        $this->beforeApplicationDestroyed(static function () use ($storagePath): void {
            (new Filesystem())->deleteDirectory($storagePath);
        });

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000000',
                'publicKey' => 'public-site-key',
                'sourceLanguage' => 'en',
                'defaultUrlMode' => 'path',
                'navigationMode' => 'redirect',
                'translationMode' => 'seo',
                'cacheTranslatedPages' => true,
                'injectSeoMetadata' => true,
                'seoRobots' => 'index,follow',
                'widgetSettings' => [
                    'enabled' => true,
                    'defaultUrlMode' => 'path',
                    'translationMode' => 'seo',
                    'cacheTranslatedPages' => true,
                ],
                'targetLanguages' => [
                    ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                    ['languageCode' => 'de', 'displayName' => 'German', 'isDefault' => false],
                ],
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000000',
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'originalUrl' => 'https://example.test/about',
                'translatedUrl' => 'https://example.test/fr/about',
                'fromCache' => false,
                'cacheEnabled' => true,
                'cachedAtUtc' => '2026-07-14T00:00:00Z',
                'seoTitle' => 'Bonjour title',
                'seoDescription' => 'Bonjour translated description',
                'tableOfContents' => [
                    ['title' => 'Bonjour overview'],
                    ['title' => 'Bonjour details'],
                ],
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour</h1><p>Localized translated page content.</p></main></body></html>',
            ]),
        ]);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source</title><meta name="description" content="Source description"></head><body><main><h1>Source overview</h1><h2>Source details</h2>Source</main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $widget = Blade::render('@newtxtWidget()');
        $this->assertStringContainsString('src="https://cdn.translateseo.com/widget/v1/loader.js"', $widget);
        $this->assertStringContainsString('data-site-key="public-site-key"', $widget);
        $this->assertStringNotContainsString('private-site-key', $widget);
        $this->assertStringNotContainsString('api-site-key', $widget);

        $sourceResponse = $this->get('/about');

        $sourceResponse->assertOk();
        $sourceResponse->assertHeader('Content-Language', 'en');
        $sourceResponse->assertSee('Source', false);
        $sourceResponse->assertSee('<link rel="canonical" href="https://example.test/about">', false);
        $sourceResponse->assertSee('<link rel="alternate" href="https://example.test/about" hreflang="en">', false);
        $sourceResponse->assertSee('<link rel="alternate" href="https://example.test/about" hreflang="x-default">', false);
        $sourceResponse->assertDontSee('hreflang="fr"', false);
        $sourceResponse->assertDontSee('hreflang="de"', false);
        $sourceResponse->assertSee('<meta property="og:title" content="Source">', false);
        $sourceResponse->assertSee('<meta property="og:description" content="Source description">', false);
        $sourceResponse->assertSee('<meta name="newtxt:table-of-contents" content="Source overview | Source details">', false);

        $response = $this->get('/fr/about');

        $response->assertOk();
        $response->assertHeader('X-TranslateSEO-Translation-Status', 'ready');
        $response->assertHeader('Content-Language', 'fr');
        $response->assertSee('Bonjour', false);
        $response->assertDontSee('Source', false);
        $response->assertSee('<link rel="canonical" href="https://example.test/fr/about">', false);
        $response->assertSee('<link rel="alternate" href="https://example.test/about" hreflang="en">', false);
        $response->assertSee('<link rel="alternate" href="https://example.test/about" hreflang="x-default">', false);
        $response->assertSee('<link rel="alternate" href="https://example.test/fr/about" hreflang="fr">', false);
        $response->assertSee('<link rel="alternate" href="https://example.test/de/about" hreflang="de">', false);
        $response->assertSee('<meta name="robots" content="index,follow">', false);
        $response->assertSee('<title>Bonjour title</title>', false);
        $response->assertSee('<meta property="og:title" content="Bonjour title">', false);
        $response->assertSee('<meta name="description" content="Bonjour translated description">', false);
        $response->assertSee('<meta name="newtxt:table-of-contents" content="Bonjour overview | Bonjour details">', false);

        $sourceAfterReadyRender = $this->get('/about');
        $sourceAfterReadyRender->assertSee('<link rel="alternate" href="https://example.test/fr/about" hreflang="fr">', false);
        $sourceAfterReadyRender->assertDontSee('hreflang="de"', false);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->method() === 'POST'
                && str_contains((string) $request->url(), '/integrations/laravel/pages/render')
                && is_array($payload)
                && $payload['languageCode'] === 'fr'
                && $payload['path'] === '/about'
                && $payload['urlMode'] === 'path'
                && str_contains((string) ($payload['sourceHtmlSnapshot'] ?? ''), 'Source overview')
                && ($payload['refreshSourceSnapshot'] ?? null) === false
                && $request->hasHeader('X-TranslateSEO-Api-Key', 'api-site-key')
                && $request->hasHeader('X-TranslateSEO-Public-Key', 'public-site-key')
                && $request->hasHeader('X-TranslateSEO-Signature')
                && !$request->hasHeader('X-TranslateSEO-Private-Key');
        });
    }

    public function test_php_rendered_source_html_is_replaced_and_cached_by_content_hash(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-rendered-source-' . bin2hex(random_bytes(6));
        $sourceVersion = 'First recipe source';
        $routeRenders = 0;
        $renderRequests = 0;

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);
        config()->set('newtxt.render_source_mode', 'response');
        config()->set('newtxt.refresh_rendered_pages_after_local_hit', false);
        config()->set('newtxt.sync_hashed_translations_on_render', false);
        config()->set('app.url', 'https://example.test');

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () use (&$sourceVersion, &$routeRenders) {
            $routeRenders++;

            return response(
                '<html><head><title>Recipes</title><meta name="description" content="Recipe catalog"></head>'
                . '<body><main><h1>Recipes</h1><p>' . $sourceVersion . '</p></main></body></html>',
                200,
            )
                ->header('Content-Type', 'text/html; charset=UTF-8')
                ->header('ETag', '"source-response"')
                ->header('X-Recipe-Response', 'rendered');
        })->where('path', '.*');

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                    'siteId' => '00000000-0000-0000-0000-000000000060',
                    'publicKey' => 'public-site-key',
                    'sourceLanguage' => 'en',
                    'defaultUrlMode' => 'path',
                    'translationMode' => 'seo',
                    'cacheTranslatedPages' => true,
                    'targetLanguages' => [
                        ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                    ],
                ]),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function ($request) use (&$renderRequests) {
                    $renderRequests++;
                    $payload = json_decode($request->body(), true);
                    $sourceHtml = (string) ($payload['sourceHtmlSnapshot'] ?? '');
                    $translatedCopy = match (true) {
                        $sourceHtml === '' => 'Catalogue rendu par navigateur',
                        str_contains($sourceHtml, 'Second recipe source') => 'Deuxieme catalogue traduit',
                        default => 'Premier catalogue traduit',
                    };

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000060',
                        'languageCode' => 'fr',
                        'path' => '/recipes',
                        'urlMode' => 'path',
                        'originalUrl' => 'https://example.test/recipes',
                        'translatedUrl' => 'https://example.test/fr/recipes',
                        'fromCache' => false,
                        'translationReady' => true,
                        'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr">'
                            . '<head><title>Recettes</title><meta name="description" content="Catalogue de recettes"></head>'
                            . '<body><main><h1>Recettes</h1><p>' . $translatedCopy . '</p></main></body></html>',
                    ]);
                },
            ]);

            $firstResponse = $this->get('/fr/recipes');
            $firstResponse->assertOk();
            $firstResponse->assertHeader('X-Recipe-Response', 'rendered');
            $firstResponse->assertHeaderMissing('ETag');
            $firstResponse->assertSee('Premier catalogue traduit', false);
            $this->assertSame(1, $routeRenders);
            $this->assertSame(1, $renderRequests);

            $secondResponse = $this->get('/fr/recipes');
            $secondResponse->assertOk();
            $secondResponse->assertHeader('X-TranslateSEO-Cache', 'local-hit');
            $secondResponse->assertSee('Premier catalogue traduit', false);
            $this->assertSame(2, $routeRenders);
            $this->assertSame(1, $renderRequests);

            $sourceVersion = 'Second recipe source';
            $updatedResponse = $this->get('/fr/recipes');
            $updatedResponse->assertOk();
            $updatedResponse->assertSee('Deuxieme catalogue traduit', false);
            $updatedResponse->assertDontSee('Premier catalogue traduit', false);
            $this->assertSame(3, $routeRenders);
            $this->assertSame(2, $renderRequests);

            config()->set('newtxt.render_source_mode', 'crawler');
            $crawlerResponse = $this->get('/fr/recipes');
            $crawlerResponse->assertOk();
            $crawlerResponse->assertSee('Catalogue rendu par navigateur', false);
            $crawlerResponse->assertDontSee('Deuxieme catalogue traduit', false);
            $this->assertSame(3, $routeRenders);
            $this->assertSame(3, $renderRequests);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_php_response_mode_preserves_content_already_in_the_target_language(): void
    {
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.target_languages', 'fr');
        config()->set('newtxt.render_source_mode', 'response');
        config()->set('app.url', 'https://example.test');

        Http::fake();

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response(
                '<html><head><title>Recette originale</title></head><body><main>Contenu francais original</main></body></html>',
                200,
            )
                ->header('Content-Type', 'text/html; charset=UTF-8')
                ->header('Content-Language', 'fr')
                ->header('ETag', '"application-owned"');
        })->where('path', '.*');

        $response = $this->get('/fr/recipes/original');

        $response->assertOk();
        $response->assertHeader('Content-Language', 'fr');
        $response->assertHeader('ETag', '"application-owned"');
        $response->assertHeaderMissing('X-TranslateSEO-Translation-Status');
        $response->assertSee('Contenu francais original', false);

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/pages/render'));
    }

    public function test_php_response_mode_accepts_a_trusted_application_content_language_attribute(): void
    {
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.target_languages', 'fr');
        config()->set('newtxt.render_source_mode', 'response');
        config()->set('newtxt.response_content_language_attributes', ['content_locale']);
        config()->set('app.url', 'https://example.test');

        Http::fake();

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function (Request $request) {
            $request->attributes->set('content_locale', 'fr');

            return response(
                '<html><head><title>Recette originale</title></head><body><main>Contenu francais original</main></body></html>',
                200,
            )->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $response = $this->get('/fr/recipes/original');

        $response->assertOk();
        $response->assertHeader('Content-Language', 'fr');
        $response->assertHeaderMissing('X-TranslateSEO-Translation-Status');
        $response->assertSee('Contenu francais original', false);

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), '/pages/render'));
    }

    public function test_php_response_cache_masks_and_rehydrates_volatile_security_values(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-volatile-response-' . bin2hex(random_bytes(6));
        $responseVersion = 'one';
        $renderRequests = 0;
        $renderedSnapshots = [];

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 3600);
        config()->set('newtxt.cache_ttl', 3600);
        config()->set('newtxt.render_source_mode', 'response');
        config()->set('newtxt.refresh_rendered_pages_after_local_hit', false);
        config()->set('newtxt.sync_hashed_translations_on_render', false);
        config()->set('app.url', 'https://example.test');

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () use (&$responseVersion) {
            return response(
                '<html><head><title>Recipes</title><meta name="description" content="Recipe catalog">'
                . '<meta name="csrf-token" content="meta-' . $responseVersion . '">'
                . '<script nonce="nonce-' . $responseVersion . '"></script></head>'
                . '<body><main><h1>Recipes</h1><p>Stable source content.</p>'
                . '<form><input type="hidden" name="_token" value="token-' . $responseVersion . '"></form>'
                . '</main></body></html>',
                200,
            )->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                    'siteId' => '00000000-0000-0000-0000-000000000062',
                    'publicKey' => 'public-site-key',
                    'sourceLanguage' => 'en',
                    'defaultUrlMode' => 'path',
                    'translationMode' => 'seo',
                    'cacheTranslatedPages' => true,
                    'targetLanguages' => [
                        ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                    ],
                ]),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function ($request) use (&$renderRequests, &$renderedSnapshots) {
                    $renderRequests++;
                    $payload = json_decode($request->body(), true);
                    $sourceHtml = (string) ($payload['sourceHtmlSnapshot'] ?? '');
                    $renderedSnapshots[] = $sourceHtml;

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000062',
                        'languageCode' => 'fr',
                        'path' => '/recipes',
                        'urlMode' => 'path',
                        'originalUrl' => 'https://example.test/recipes',
                        'translatedUrl' => 'https://example.test/fr/recipes',
                        'fromCache' => false,
                        'translationReady' => true,
                        'html' => str_replace(
                            ['<html>', '<title>Recipes</title>', '<h1>Recipes</h1>', 'Stable source content.'],
                            [
                                '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr">',
                                '<title>Recettes</title>',
                                '<h1>Recettes</h1>',
                                'Contenu source stable.',
                            ],
                            $sourceHtml,
                        ),
                    ]);
                },
            ]);

            $first = $this->get('/fr/recipes');
            $first->assertOk();
            $first->assertSee('nonce="nonce-one"', false);
            $first->assertSee('content="meta-one"', false);
            $first->assertSee('value="token-one"', false);

            $responseVersion = 'two';
            $second = $this->get('/fr/recipes');
            $second->assertOk();
            $second->assertHeader('X-TranslateSEO-Cache', 'local-hit');
            $second->assertSee('nonce="nonce-two"', false);
            $second->assertSee('content="meta-two"', false);
            $second->assertSee('value="token-two"', false);
            $second->assertDontSee('nonce="nonce-one"', false);
            $second->assertDontSee('value="token-one"', false);

            $this->assertSame(1, $renderRequests);
            $this->assertCount(1, $renderedSnapshots);
            $this->assertStringNotContainsString('nonce-one', $renderedSnapshots[0]);
            $this->assertStringNotContainsString('meta-one', $renderedSnapshots[0]);
            $this->assertStringNotContainsString('token-one', $renderedSnapshots[0]);
            $this->assertStringContainsString('newtxt-volatile-nonce', $renderedSnapshots[0]);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_translation_middleware_skips_non_public_application_hosts(): void
    {
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.target_languages', 'fr');
        config()->set('newtxt.route_public_domain', 'example.test');

        Http::fake();

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><body><main>Private panel page</main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $response = $this->get('https://panel.example.test/fr/dashboard');

        $response->assertOk();
        $response->assertHeaderMissing('Content-Language');
        $response->assertHeaderMissing('X-TranslateSEO-Translation-Status');
        $response->assertSee('Private panel page', false);

        Http::assertNothingSent();
    }

    public function test_crawler_source_mode_preserves_browser_rendered_snapshot_flow(): void
    {
        $routeRenders = 0;

        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 0);
        config()->set('newtxt.render_source_mode', 'crawler');
        config()->set('app.url', 'https://example.test');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000061',
                'publicKey' => 'public-site-key',
                'sourceLanguage' => 'en',
                'defaultUrlMode' => 'path',
                'translationMode' => 'seo',
                'cacheTranslatedPages' => true,
                'targetLanguages' => [
                    ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ],
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000061',
                'languageCode' => 'fr',
                'path' => '/application',
                'urlMode' => 'path',
                'originalUrl' => 'https://example.test/application',
                'translatedUrl' => 'https://example.test/fr/application',
                'fromCache' => true,
                'translationReady' => true,
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr">'
                    . '<head><title>Application dynamique</title></head>'
                    . '<body><main><h1>Contenu rendu par navigateur</h1></main></body></html>',
            ]),
        ]);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () use (&$routeRenders) {
            $routeRenders++;

            return response(
                '<html><head><title>Application shell</title></head><body><div id="app"></div></body></html>',
                200,
            )->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $response = $this->get('/fr/application');

        $response->assertOk();
        $response->assertHeader('X-TranslateSEO-Translation-Status', 'ready');
        $response->assertSee('Contenu rendu par navigateur', false);
        $response->assertDontSee('Application shell', false);
        $this->assertSame(0, $routeRenders);

        Http::assertSent(function ($request) {
            if (!str_contains((string) $request->url(), '/integrations/laravel/pages/render')) {
                return false;
            }

            $payload = json_decode($request->body(), true);

            return is_array($payload)
                && ($payload['path'] ?? null) === '/application'
                && !array_key_exists('sourceHtmlSnapshot', $payload);
        });
    }

    public function test_translated_render_replaces_source_head_metadata_from_captured_context(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-source-seo-' . bin2hex(random_bytes(6));

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 0);
        config()->set('app.url', 'https://example.test');
        $this->beforeApplicationDestroyed(static function () use ($storagePath): void {
            (new Filesystem())->deleteDirectory($storagePath);
        });

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000040',
                'publicKey' => 'public-site-key',
                'sourceLanguage' => 'en',
                'defaultUrlMode' => 'path',
                'translationMode' => 'seo',
                'targetLanguages' => [
                    ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ],
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000040',
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'translatedUrl' => 'https://example.test/fr/about',
                'fromCache' => false,
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Source title</title><meta name="description" content="Source description"><meta name="keywords" content="source, seo"><meta property="og:title" content="Source OG title"></head><body><main><h1>Bonjour</h1><p>Contenu localise avec assez de detail pour une meta description.</p></main></body></html>',
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/translations*' => Http::response([
                'nodes' => [],
            ]),
        ]);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source title</title><meta name="description" content="Source description"><meta name="keywords" content="source, seo"><meta property="og:title" content="Source OG title"></head><body><main><h1>Source heading</h1><p>Source page body.</p></main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $sourceResponse = $this->get('/about');
        $sourceResponse->assertOk();

        $manager = app(NewtxtManager::class);
        $manager->putHashedTranslation('fr', 'Source title', 'Titre source');
        $manager->putHashedTranslation('fr', 'Source description', 'Description source');
        $manager->putHashedTranslation('fr', 'source, seo', 'source, referencement');
        $manager->putHashedTranslation('fr', 'Source OG title', 'Titre reseaux source');

        $response = $this->get('/fr/about');

        $response->assertOk();
        $response->assertHeader('X-TranslateSEO-Translation-Status', 'ready');
        $response->assertSee('<title>Titre source</title>', false);
        $response->assertSee('name="description" content="Description source"', false);
        $response->assertSee('name="keywords" content="source, referencement"', false);
        $response->assertSee('property="og:title" content="Titre reseaux source"', false);
        $response->assertDontSee('<title>Source title</title>', false);
        $response->assertDontSee('content="Source description"', false);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->method() === 'POST'
                && str_contains((string) $request->url(), '/integrations/laravel/pages/render')
                && is_array($payload)
                && ($payload['sourceSeoMetadata']['title'] ?? null) === 'Source title'
                && ($payload['sourceSeoMetadata']['description'] ?? null) === 'Source description'
                && ($payload['sourceSeoMetadata']['keywords'] ?? null) === 'source, seo'
                && ($payload['sourceSeoMetadata']['openGraphTitle'] ?? null) === 'Source OG title';
        });
    }

    public function test_incomplete_remote_render_falls_back_to_noindex_source_html(): void
    {
        $renderRequests = 0;

        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);
        config()->set('app.url', 'https://example.test');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000040',
                'sourceLanguage' => 'en',
                'defaultUrlMode' => 'path',
                'translationMode' => 'seo',
                'targetLanguages' => [
                    ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ],
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function () use (&$renderRequests) {
                $renderRequests++;

                return Http::response([
                    'siteId' => '00000000-0000-0000-0000-000000000040',
                    'languageCode' => 'fr',
                    'path' => '/about',
                    'urlMode' => 'path',
                    'translatedUrl' => 'https://example.test/fr/about',
                    'translationComplete' => false,
                    'missingTargets' => 1,
                    'html' => '<html><head><title>Incomplete localized page</title></head><body><main><h1>Incomplete localized heading</h1><p>Incomplete localized content.</p></main></body></html>',
                ]);
            },
        ]);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source page</title><meta name="robots" content="index,follow"></head><body><main><h1>Source heading</h1><p>Source content remains visible.</p></main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        $response = $this->get('/fr/about');

        $response->assertOk();
        $response->assertHeader('X-TranslateSEO-Translation-Status', 'incomplete');
        $response->assertHeader('X-Robots-Tag', 'noindex, follow');
        $response->assertSee('Source content remains visible.', false);
        $response->assertDontSee('Incomplete localized content.', false);
        $response->assertSee('<meta name="robots" content="noindex,follow">', false);

        $secondResponse = $this->get('/fr/about');
        $secondResponse->assertHeader('X-TranslateSEO-Translation-Status', 'incomplete');
        $this->assertSame(2, $renderRequests);
    }

    public function test_rendered_page_snapshot_rehydrates_local_cache_without_remote_render(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-snapshots-' . bin2hex(random_bytes(6));
        $renderRequests = 0;
        $settings = [
            'siteId' => '00000000-0000-0000-0000-000000000010',
            'publicKey' => 'public-site-key',
            'sourceLanguage' => 'en',
            'defaultUrlMode' => 'path',
            'navigationMode' => 'redirect',
            'translationMode' => 'seo',
            'cacheTranslatedPages' => true,
            'injectSeoMetadata' => true,
            'seoRobots' => 'index,follow',
            'targetLanguages' => [
                ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
            ],
        ];

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);
        config()->set('newtxt.refresh_rendered_pages_after_local_hit', false);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source</title></head><body><main>Source</main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function () use (&$renderRequests) {
                    $renderRequests++;

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000010',
                        'languageCode' => 'fr',
                        'path' => '/about',
                        'urlMode' => 'path',
                        'translatedUrl' => 'https://example.test/fr/about',
                        'fromCache' => false,
                        'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour</h1><p>Bonjour from local snapshot</p></main></body></html>',
                    ]);
                },
            ]);

            $firstResponse = $this->get('/fr/about?utm=campaign');
            $firstResponse->assertOk();
            $firstResponse->assertSee('Bonjour from local snapshot', false);
            $this->assertSame(1, $renderRequests);

            Cache::flush();

            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function () use (&$renderRequests) {
                    $renderRequests++;

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000010',
                        'languageCode' => 'fr',
                        'path' => '/about',
                        'urlMode' => 'path',
                        'translatedUrl' => 'https://example.test/fr/about',
                        'fromCache' => false,
                        'html' => '<html><body>Unexpected remote render</body></html>',
                    ]);
                },
            ]);

            $secondResponse = $this->get('/fr/about?utm=campaign');
            $secondResponse->assertOk();
            $secondResponse->assertHeader('X-TranslateSEO-Cache', 'local-hit');
            $secondResponse->assertSee('Bonjour from local snapshot', false);
            $secondResponse->assertDontSee('Unexpected remote render', false);
            $this->assertSame(1, $renderRequests);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_local_rendered_page_hit_refreshes_remote_snapshot_after_response(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-refresh-' . bin2hex(random_bytes(6));
        $renderRequests = 0;
        $settings = [
            'siteId' => '00000000-0000-0000-0000-000000000011',
            'publicKey' => 'public-site-key',
            'sourceLanguage' => 'en',
            'defaultUrlMode' => 'path',
            'navigationMode' => 'redirect',
            'translationMode' => 'seo',
            'cacheTranslatedPages' => true,
            'targetLanguages' => [
                ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
            ],
        ];

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);
        config()->set('newtxt.rendered_page_refresh_ttl', 300);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source</title></head><body><main>Source</main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function () use (&$renderRequests) {
                    $renderRequests++;

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000011',
                        'languageCode' => 'fr',
                        'path' => '/about',
                        'urlMode' => 'path',
                        'translatedUrl' => 'https://example.test/fr/about',
                        'fromCache' => false,
                        'html' => $renderRequests === 1
                            ? '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour</h1><p>Local snapshot copy</p></main></body></html>'
                            : '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour updated</title></head><body><main><h1>Bonjour</h1><p>Refreshed snapshot copy</p></main></body></html>',
                    ]);
                },
            ]);

            $firstResponse = $this->get('/fr/about');
            $firstResponse->assertOk();
            $firstResponse->assertSee('Local snapshot copy', false);
            $this->assertSame(1, $renderRequests);

            Cache::flush();

            $lock = Cache::lock('translateseo:background-refresh:' . hash('sha256', $settings['siteId']), 120);
            $this->assertTrue($lock->get());
            try {
                $busy = $this->get('/fr/about');
                $busy->assertOk();
                $busy->assertHeader('X-TranslateSEO-Cache', 'local-hit');
                $busy->assertSee('Local snapshot copy', false);
                $this->assertSame(1, $renderRequests);
            } finally {
                $lock->release();
            }

            // A busy worker must not consume the per-page or source refresh window.
            $manager = app(NewtxtManager::class);
            $key = (new \ReflectionMethod($manager, 'cacheKey'))->invoke($manager, 'fr', '/about');
            Cache::forget($key);
            $secondResponse = $this->get('/fr/about');
            $secondResponse->assertOk();
            $secondResponse->assertHeader('X-TranslateSEO-Cache', 'local-hit');
            $secondResponse->assertSee('Local snapshot copy', false);
            $secondResponse->assertDontSee('Refreshed snapshot copy', false);
            $this->assertSame(2, $renderRequests);
            $this->assertTrue($lock->get());
            $lock->release();

            config()->set('newtxt.refresh_rendered_pages_after_local_hit', false);

            $thirdResponse = $this->get('/fr/about');
            $thirdResponse->assertOk();
            $thirdResponse->assertHeader('X-TranslateSEO-Cache', 'local-hit');
            $thirdResponse->assertSee('Refreshed snapshot copy', false);
            $thirdResponse->assertDontSee('Local snapshot copy', false);
            $this->assertSame(2, $renderRequests);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_frontend_asset_change_refreshes_translated_snapshot_before_serving_it(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-assets-' . bin2hex(random_bytes(6));
        $sourceAsset = 'app-a';
        $renderRequests = 0;
        $forceRefreshValues = [];
        $sourceRefreshValues = [];
        $settings = [
            'siteId' => '00000000-0000-0000-0000-000000000013',
            'publicKey' => 'public-site-key',
            'sourceLanguage' => 'en',
            'defaultUrlMode' => 'path',
            'navigationMode' => 'redirect',
            'translationMode' => 'seo',
            'cacheTranslatedPages' => true,
            'targetLanguages' => [
                ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
            ],
        ];

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);
        config()->set('newtxt.refresh_rendered_pages_after_local_hit', false);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () use (&$sourceAsset) {
            return response(<<<HTML
                <html><head><title>Source</title><link rel="stylesheet" href="/build/{$sourceAsset}.css"><script type="module" src="/build/{$sourceAsset}.js"></script></head><body><main>Source</main></body></html>
                HTML, 200)->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function ($request) use (&$forceRefreshValues, &$sourceRefreshValues, &$renderRequests) {
                    $renderRequests++;
                    $forceRefreshValues[] = (bool) ($request->data()['forceRefreshCache'] ?? false);
                    $sourceRefreshValues[] = (bool) ($request->data()['refreshSourceSnapshot'] ?? false);
                    $asset = $renderRequests === 1 ? 'app-a' : 'app-b';

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000013',
                        'languageCode' => 'fr',
                        'path' => '/about',
                        'urlMode' => 'path',
                        'translatedUrl' => 'https://example.test/fr/about',
                        'fromCache' => false,
                        'html' => <<<HTML
                            <html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title><link rel="stylesheet" href="/build/{$asset}.css"><script type="module" src="/build/{$asset}.js"></script></head><body><main><h1>Bonjour</h1><p>Translated asset {$asset}</p></main></body></html>
                            HTML,
                    ]);
                },
            ]);

            $this->get('/about')->assertOk();

            $firstTranslatedResponse = $this->get('/fr/about');
            $firstTranslatedResponse->assertOk();
            $firstTranslatedResponse->assertHeader('Cache-Control', 'no-store, private');
            $firstTranslatedResponse->assertSee('Translated asset app-a', false);

            $sourceAsset = 'app-b';
            $this->get('/about')->assertOk();

            $secondTranslatedResponse = $this->get('/fr/about');
            $secondTranslatedResponse->assertOk();
            $secondTranslatedResponse->assertHeader('X-TranslateSEO-Cache', 'remote-miss');
            $secondTranslatedResponse->assertHeader('Cache-Control', 'no-store, private');
            $secondTranslatedResponse->assertSee('Translated asset app-b', false);
            $secondTranslatedResponse->assertDontSee('Translated asset app-a', false);

            $sourceAsset = 'app-c';
            $this->get('/about')->assertOk();

            $fallbackResponse = $this->get('/fr/about');
            $fallbackResponse->assertOk();
            $fallbackResponse->assertHeaderMissing('X-TranslateSEO-Cache');
            $fallbackResponse->assertHeader('X-TranslateSEO-Translation-Status', 'incomplete');
            $fallbackResponse->assertSee('/build/app-c.css', false);
            $fallbackResponse->assertDontSee('Translated asset app-b', false);

            $this->assertSame(3, $renderRequests);
            $this->assertSame([false, true, true], $forceRefreshValues);
            $this->assertSame([false, true, true], $sourceRefreshValues);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_unsupported_query_parameters_skip_translated_ssr_without_remote_render(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-query-skip-' . bin2hex(random_bytes(6));
        $renderRequests = 0;

        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000040',
                'publicKey' => 'public-site-key',
                'sourceLanguage' => 'en',
                'defaultUrlMode' => 'path',
                'translationMode' => 'seo',
                'targetLanguages' => [
                    ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ],
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function () use (&$renderRequests) {
                $renderRequests++;

                return Http::response([
                    'html' => '<html><body>Unexpected translated query page</body></html>',
                ]);
            },
        ]);

        try {
            Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
                return response('<html><head><title>Source</title></head><body><main>Source query fallback</main></body></html>', 200)
                    ->header('Content-Type', 'text/html; charset=UTF-8');
            })->where('path', '.*');

            $response = $this->get('/fr/vehicles?city=tbilisi');

            $response->assertOk();
            $response->assertHeaderMissing('X-TranslateSEO-Cache');
            $response->assertHeader('X-TranslateSEO-Translation-Status', 'incomplete');
            $response->assertSee('Source query fallback', false);
            $response->assertDontSee('Unexpected translated query page', false);
            $this->assertSame(0, $renderRequests);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_page_rule_can_disable_local_hit_refresh(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-refresh-disabled-' . bin2hex(random_bytes(6));
        $renderRequests = 0;
        $settings = [
            'siteId' => '00000000-0000-0000-0000-000000000012',
            'publicKey' => 'public-site-key',
            'sourceLanguage' => 'en',
            'defaultUrlMode' => 'path',
            'navigationMode' => 'redirect',
            'translationMode' => 'seo',
            'cacheTranslatedPages' => true,
            'targetLanguages' => [
                ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
            ],
            'pageRules' => [
                [
                    'path' => '/about',
                    'isExcludedFromSitemap' => false,
                    'redirectTargetUrl' => null,
                    'disableContentRefresh' => true,
                ],
            ],
        ];

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);

        Route::middleware(['web', 'newtxt.render'])->get('/{path?}', function () {
            return response('<html><head><title>Source</title></head><body><main>Source</main></body></html>', 200)
                ->header('Content-Type', 'text/html; charset=UTF-8');
        })->where('path', '.*');

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => function () use (&$renderRequests) {
                    $renderRequests++;

                    return Http::response([
                        'siteId' => '00000000-0000-0000-0000-000000000012',
                        'languageCode' => 'fr',
                        'path' => '/about',
                        'urlMode' => 'path',
                        'translatedUrl' => 'https://example.test/fr/about',
                        'fromCache' => false,
                        'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour</h1><p>Frozen snapshot copy</p></main></body></html>',
                    ]);
                },
            ]);

            $firstResponse = $this->get('/fr/about');
            $firstResponse->assertOk();
            $this->assertSame(1, $renderRequests);

            Cache::flush();

            $secondResponse = $this->get('/fr/about');
            $secondResponse->assertOk();
            $secondResponse->assertHeader('X-TranslateSEO-Cache', 'local-hit');
            $secondResponse->assertSee('Frozen snapshot copy', false);
            $this->assertSame(1, $renderRequests);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_rewritten_language_attributes_serve_translated_html_from_source_path(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-rewritten-' . bin2hex(random_bytes(6));

        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 0);
        config()->set('app.url', 'https://example.test');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000030',
                'publicKey' => 'public-site-key',
                'sourceLanguage' => 'en',
                'defaultUrlMode' => 'path',
                'translationMode' => 'seo',
                'targetLanguages' => [
                    ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ],
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000030',
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'translatedUrl' => 'https://example.test/fr/about',
                'fromCache' => false,
                'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour rewritten</title></head><body><main><h1>Bonjour rewritten page</h1></main></body></html>',
            ]),
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/translations*' => Http::response([
                'path' => '/about',
                'urlMode' => 'path',
                'translatedUrl' => 'https://example.test/fr/about',
                'nodes' => [
                    [
                        'nodeKey' => 'main-title',
                        'nodeType' => 'text',
                        'sourceText' => 'Source rewritten page',
                        'translatedText' => 'Bonjour rewritten page',
                    ],
                ],
            ]),
        ]);

        try {
            Route::middleware(['web', RewritesLanguagePrefixForNewtxtTest::class, 'newtxt.render'])->get('/{path?}', function () {
                return response('<html><head><title>Source rewritten</title></head><body><main>Source rewritten page</main></body></html>', 200)
                    ->header('Content-Type', 'text/html; charset=UTF-8');
            })->where('path', '.*');

            $response = $this->get('/fr/about');

            $response->assertOk();
            $response->assertHeader('X-TranslateSEO-Cache', 'remote-miss');
            $response->assertSee('Bonjour rewritten page', false);
            $response->assertDontSee('Source rewritten page', false);

            Http::assertSent(function ($request) {
                $payload = json_decode($request->body(), true);

                return $request->method() === 'POST'
                    && str_contains((string) $request->url(), '/integrations/laravel/pages/render')
                    && is_array($payload)
                    && $payload['languageCode'] === 'fr'
                    && $payload['path'] === '/about';
            });

            $files = (new Filesystem())->glob($storagePath . '/translations/00000000-0000-0000-0000-000000000030/fr/*.json');
            $this->assertCount(1, $files);

            $stored = json_decode((new Filesystem())->get($files[0]), true);
            $this->assertSame('Source rewritten page', $stored['sourceText'] ?? null);
            $this->assertSame('Bonjour rewritten page', $stored['translatedText'] ?? null);
            $this->assertNotEmpty($stored['sourceHash'] ?? null);
            $this->assertNotEmpty($stored['translationHash'] ?? null);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_legacy_loader_is_upgraded_on_api_disk_and_cache_reads(): void
    {
        $storagePath = sys_get_temp_dir() . '/translateseo-loader-' . bin2hex(random_bytes(6));
        $settings = [
            'siteId' => '00000000-0000-0000-0000-000000000020',
            'publicKey' => 'public-site-key',
            'sourceLanguage' => 'en',
            'defaultUrlMode' => 'path',
            'navigationMode' => 'redirect',
            'translationMode' => 'seo',
            'cacheTranslatedPages' => true,
            'injectSeoMetadata' => true,
            'seoRobots' => 'index,follow',
            'targetLanguages' => [
                ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ['languageCode' => 'de', 'displayName' => 'German', 'isDefault' => false, 'isActive' => false],
            ],
        ];

        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);

        try {
            $old = 'https://cdn.newtxt.io/widget/v1/loader.js';
            $new = 'https://cdn.translateseo.com/widget/v1/loader.js';
            $scripts = '<script defer data-src="'.$old.'" src="'.$old.'?v=1"></script>'
                .'<script src="https://cdn.newtxt.io.example.test/widget/v1/loader.js"></script>'
                .'<script src="'.$old.'.custom"></script>';
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                    'siteId' => '00000000-0000-0000-0000-000000000020',
                    'languageCode' => 'fr',
                    'path' => '/about',
                    'urlMode' => 'path',
                    'translatedUrl' => 'https://example.test/fr/about',
                    'fromCache' => false,
                    'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour translated page</h1></main>'.$scripts.'</body></html>',
                ]),
            ]);

            $rendered = app(NewtxtManager::class)->rememberRenderedPage('fr', '/about');
            $this->assertIsArray($rendered);

            $this->assertStringContainsString('src="'.$new.'?v=1"', $rendered['html']);
            $this->assertStringContainsString('data-src="'.$old.'"', $rendered['html']);
            $this->assertStringContainsString('src="https://cdn.newtxt.io.example.test/', $rendered['html']);
            $this->assertStringContainsString('src="'.$old.'.custom"', $rendered['html']);

            $legacy = array_merge($rendered, [
                'siteId' => $settings['siteId'],
                'html' => str_replace($new, $old, $rendered['html']),
                'htmlHash' => 'stale',
                'pageHash' => 'stale',
                'assetHash' => 'stale',
            ]);
            app(RenderedPageSnapshotStore::class)->put($legacy, true);
            $manager = app(NewtxtManager::class);
            $key = (new \ReflectionMethod($manager, 'cacheKey'))->invoke($manager, 'fr', '/about');
            foreach (['laravel-cache', 'local-snapshot'] as $source) {
                Cache::put($key, $legacy, 60);
                if ($source === 'local-snapshot') {
                    Cache::forget($key);
                }
                $page = $manager->rememberRenderedPage('fr', '/about');
                $this->assertSame($source, $page['cacheSource']);
                foreach (['html', 'htmlHash', 'pageHash', 'assetHash'] as $field) {
                    $this->assertSame($rendered[$field], $page[$field]);
                }
            }
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }

    public function test_rendered_page_sitemap_entries_include_stored_translated_snapshots(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-sitemap-' . bin2hex(random_bytes(6));
        $settings = [
            'siteId' => '00000000-0000-0000-0000-000000000020',
            'publicKey' => 'public-site-key',
            'sourceLanguage' => 'en',
            'defaultUrlMode' => 'path',
            'navigationMode' => 'redirect',
            'translationMode' => 'seo',
            'cacheTranslatedPages' => true,
            'injectSeoMetadata' => true,
            'seoRobots' => 'index,follow',
            'targetLanguages' => [
                ['languageCode' => 'fr', 'displayName' => 'French', 'isDefault' => false],
                ['languageCode' => 'de', 'displayName' => 'German', 'isDefault' => false, 'isActive' => false],
            ],
        ];

        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $storagePath);
        config()->set('newtxt.public_key', 'public-site-key');
        config()->set('newtxt.private_key', 'private-site-key');
        config()->set('newtxt.api_key', 'api-site-key');
        config()->set('newtxt.account_settings_cache_ttl', 0);
        config()->set('newtxt.cache_ttl', 86400);

        try {
            Http::fake([
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response($settings),
                'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                    'siteId' => '00000000-0000-0000-0000-000000000020',
                    'languageCode' => 'fr',
                    'path' => '/about',
                    'urlMode' => 'path',
                    'translatedUrl' => 'https://example.test/fr/about',
                    'fromCache' => false,
                    'html' => '<html data-cservice-rendered="translated-html" data-cservice-rendered-language="fr"><head><title>Bonjour</title></head><body><main><h1>Bonjour translated page</h1></main></body></html>',
                ]),
            ]);

            $rendered = app(NewtxtManager::class)->rememberRenderedPage('fr', '/about');
            $this->assertIsArray($rendered);

            $entries = app(NewtxtManager::class)->renderedPageSitemapEntries('https://example.test');

            $this->assertCount(1, $entries);
            $this->assertSame('https://example.test/fr/about', $entries[0]['loc']);
            $this->assertSame('fr', $entries[0]['languageCode']);
            $this->assertSame('/about', $entries[0]['path']);
            $this->assertSame('path', $entries[0]['urlMode']);
            $this->assertNotSame('', $entries[0]['pageHash']);
            $this->assertNotNull($entries[0]['htmlHash']);

            $sitemapEntries = app(NewtxtManager::class)->sitemapEntries([
                [
                    'loc' => 'https://example.test/blog/travel-georgia-7-days',
                    'lastmod' => '2026-07-14T00:00:00+00:00',
                    'changefreq' => 'weekly',
                    'priority' => '0.7',
                ],
            ], 'https://example.test', ['urlMode' => 'path']);
            $locations = array_column($sitemapEntries, 'loc');

            $this->assertContains('https://example.test/blog/travel-georgia-7-days', $locations);
            $this->assertNotContains('https://example.test/fr/blog/travel-georgia-7-days', $locations);
            $this->assertContains('https://example.test/fr/about', $locations);
            $this->assertNotContains('https://fr.example.test/blog/travel-georgia-7-days', $locations);
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }
}

class RewritesLanguagePrefixForNewtxtTest
{
    public function handle(Request $request, Closure $next): Response
    {
        $segments = array_values(array_filter(explode('/', trim($request->getPathInfo(), '/'))));
        $languageCode = strtolower((string) ($segments[0] ?? ''));
        if ($languageCode !== 'fr') {
            return $next($request);
        }

        $sourcePath = '/' . implode('/', array_slice($segments, 1));
        $server = $request->server->all();
        $server['REQUEST_URI'] = $sourcePath;
        $server['PATH_INFO'] = $sourcePath;

        $localizedRequest = $request->duplicate(server: $server);
        $localizedRequest->attributes->set('newtxt_language_code', $languageCode);
        $localizedRequest->attributes->set('newtxt_url_mode', 'path');

        return $next($localizedRequest);
    }
}
