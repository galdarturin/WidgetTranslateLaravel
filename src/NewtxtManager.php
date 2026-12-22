<?php

namespace Newtxt\Laravel;

use DOMDocument;
use DOMElement;
use Illuminate\Cache\CacheManager;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Newtxt\Laravel\Html\FormControlProtectionScript;
use Newtxt\Laravel\Html\PageHasher;
use Newtxt\Laravel\Html\SeoMetadataExtractor;
use Newtxt\Laravel\Html\SeoMetadataInjector;
use Newtxt\Laravel\Storage\HashedTranslationStore;
use Newtxt\Laravel\Storage\RenderedPageSnapshotStore;
use Newtxt\Laravel\Storage\TranslatedSitemapStore;
use Newtxt\Laravel\Support\ConfigCredential;
use Throwable;

class NewtxtManager
{
    private const RENDER_POLICY_VERSION = 'newtxt-laravel-v6-translateseo';

    public function __construct(
        private readonly NewtxtClient $client,
        private readonly CacheManager $cache,
        private readonly ConfigRepository $config,
        private readonly HashedTranslationStore $translations,
        private readonly RenderedPageSnapshotStore $snapshots,
        private readonly PageHasher $hasher,
        private readonly SeoMetadataExtractor $seoExtractor,
        private readonly SeoMetadataInjector $seo,
        private readonly ?TranslatedSitemapStore $sitemap = null,
    ) {
    }

    /**
     * Render the language switcher widget controlled by the Laravel package.
     *
     * This keeps the "one installation per site" rule intact: Laravel
     * customers call @newtxtWidget() instead of pasting the standalone script.
     */
    public function widgetSnippet(array $attributes = []): string
    {
        if (!$this->enabled()) {
            return '';
        }

        $siteKey = ConfigCredential::value($attributes['data-site-key'] ?? $this->config->get('newtxt.public_key', ''));
        $loaderUrl = (string) $this->config->get('newtxt.widget_loader_url', '');
        // Published application configs survive Composer updates. Upgrade only
        // the exact managed origin; custom deployments keep their own URL.
        $loaderUrl = preg_replace(
            '~^https://cdn\.newtxt\.io(?=/|$)~i',
            'https://cdn.translateseo.com',
            $loaderUrl,
        ) ?? $loaderUrl;
        if ($siteKey === '' || $loaderUrl === '') {
            return '';
        }

        $attributes = array_merge([
            'src' => $loaderUrl,
            'data-site-key' => $siteKey,
            'data-navigation-mode' => array_key_exists('data-navigation-mode', $attributes)
                ? (string) $attributes['data-navigation-mode']
                : $this->navigationMode(),
        ], $attributes);

        $widget = '<script ' . $this->htmlAttributes($attributes) . '></script>';

        return (bool) $this->config->get('newtxt.protect_form_controls', true)
            ? FormControlProtectionScript::html($this->widgetExecutionPolicyAttributes($attributes)) . $widget
            : $widget;
    }

    /**
     * Apply consent and CSP execution controls consistently to both widget scripts.
     */
    private function widgetExecutionPolicyAttributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip([
            'type',
            'nonce',
            'data-consent-script',
            'data-functional-provider',
        ]));
    }

    /**
     * Render translated HTML without touching local cache.
     *
     * Application code can use this when it needs fresh translated HTML, while
     * middleware should normally use rememberRenderedPage().
     */
    public function renderPage(string $languageCode, string $path, array $options = []): ?array
    {
        if (!$this->canRenderTranslatedPages()) {
            return null;
        }

        $options = $this->normalizeRenderedPageOptions($options);
        if ($options === null) {
            return null;
        }
        $languageCode = $this->normalizeLanguageCode($languageCode);
        $path = $this->normalizePath($path);
        $options = $this->withSourceSeoMetadata($languageCode, $path, $options);
        $options['requestTimeout'] ??= max(1, (int) $this->config->get('newtxt.request_timeout', 20));

        try {
            $rendered = $this->client->renderPage(
                $languageCode,
                $path,
                array_merge(['urlMode' => $this->urlMode()], $options),
            );
        } catch (Throwable) {
            return null;
        }

        return $this->prepareRenderedPage($rendered, $languageCode, $path, $options);
    }

    /**
     * Render translated HTML and store it in Laravel cache.
     *
     * The cache key includes language, source path, query string, URL mode,
     * site identity, and page hash version so different public pages never
     * share translated HTML.
     */
    public function rememberRenderedPage(string $languageCode, string $path, array $options = []): ?array
    {
        if (!$this->enabled()) {
            return null;
        }

        $languageCode = $this->normalizeLanguageCode($languageCode);
        $path = $this->normalizePath($path);
        $options = $this->normalizeRenderedPageOptions($options);
        if ($options === null) {
            return null;
        }

        $cacheKey = $this->cacheKey($languageCode, $path, $options);
        $ttl = max(0, (int) $this->config->get('newtxt.cache_ttl', 86400));

        if (!$this->cacheTranslatedPages() || $ttl === 0) {
            return $this->renderPage($languageCode, $path, $options);
        }

        if ((bool) ($options['forceRefreshCache'] ?? false)) {
            return $this->renderAndStoreRenderedPage($languageCode, $path, $options, $cacheKey, $ttl);
        }

        $store = $this->cacheStore();
        $cached = $store->get($cacheKey);
        if (is_array($cached) && $this->isRenderedPageReady($cached, $languageCode)) {
            $cached = $this->upgradeCachedLoader($cached, $languageCode, $path, $options);
            if (
                $this->renderedAssetsMatchRecordedSource($cached, $path, $options)
                && $this->renderedSourceMatches($cached, $options)
            ) {
                $cached['fromLocalCache'] = true;
                $cached['cacheSource'] = 'laravel-cache';

                return $cached;
            }

            $options['forceRefreshCache'] = true;
            $options['refreshSourceSnapshot'] = true;
        }
        if ($cached !== null) {
            $store->forget($cacheKey);
        }

        $rendered = $this->localRenderedPageSnapshot($languageCode, $path, $options);
        if (is_array($rendered) && (
            !$this->renderedAssetsMatchRecordedSource($rendered, $path, $options)
            || !$this->renderedSourceMatches($rendered, $options)
        )) {
            $rendered = null;
            $options['forceRefreshCache'] = true;
            $options['refreshSourceSnapshot'] = true;
        }

        $rendered ??= $this->renderPage($languageCode, $path, $options);

        if (is_array($rendered) && $this->isRenderedPageReady($rendered, $languageCode)) {
            $store->put($cacheKey, $rendered, $ttl);
        }

        return $rendered;
    }

    /**
     * Refresh a locally served translated page after the response is sent.
     */
    public function queueRenderedPageRefresh(string $languageCode, string $path, array $options = [], array $rendered = []): void
    {
        if (
            !(bool) $this->config->get('newtxt.refresh_rendered_pages_after_local_hit', true)
            || !$this->canRenderTranslatedPages()
            || !$this->isLocalRenderedPage($rendered)
            || $this->contentRefreshDisabledForPath($path)
        ) {
            return;
        }

        $languageCode = $this->normalizeLanguageCode($languageCode);
        $path = $this->normalizePath($path);
        $options = $this->normalizeRenderedPageOptions($options);
        if ($options === null) {
            return;
        }

        $urlMode = (string) ($options['urlMode'] ?? $rendered['urlMode'] ?? $this->urlMode());
        $query = (string) ($options['query'] ?? $rendered['query'] ?? '');
        $ttl = max(0, (int) $this->config->get('newtxt.rendered_page_refresh_ttl', 300));

        if ($ttl > 0 && $this->renderedPageRefreshedWithin($rendered, $ttl)) {
            return;
        }

        if ($ttl > 0 && ($rendered['fromLocalCache'] ?? false) === true && $this->renderedPageStoredWithin($rendered, $ttl)) {
            return;
        }

        $refresh = function () use ($languageCode, $path, $options, $urlMode, $query, $ttl): void {
            if ($ttl > 0) {
                $key = implode(':', [
                    trim((string) $this->config->get('newtxt.cache_prefix', 'newtxt:rendered-pages'), ':'),
                    'refresh',
                    sha1(implode('|', [
                        $this->siteId() ?: $this->publicKey(),
                        $languageCode,
                        $urlMode,
                        $path,
                        $query,
                        $this->pageHashVersion(),
                    ])),
                ]);

                if (!$this->cacheStore()->add($key, gmdate('c'), $ttl)) {
                    return;
                }
            }

            $refreshSourceSnapshot = $this->claimSourceSnapshotRefresh($path, $options, $ttl);
            $this->rememberRenderedPage($languageCode, $path, array_merge($options, [
                'urlMode' => $urlMode,
                'forceRefreshCache' => true,
                'autoTranslateIfMissing' => true,
                'refreshSourceSnapshot' => $refreshSourceSnapshot,
            ]));
        };

        $ran = false;
        app()->terminating(function () use (&$ran, $refresh): void {
            if ($ran) {
                return;
            }
            $ran = true;

            // Terminating callbacks still occupy PHP workers. Coalesce background
            // refreshes per site without blocking requests or consuming a skipped
            // page's refresh window. Cache misses and explicit prewarms stay independent.
            $store = $this->cacheStore()->getStore();
            if (!$store instanceof LockProvider) {
                $refresh();
                return;
            }

            $scope = hash('sha256', $this->siteId() ?: $this->publicKey());
            $seconds = max(120, (int) $this->config->get('newtxt.request_timeout', 20) * 3);
            $store->lock('translateseo:background-refresh:' . $scope, $seconds)->get($refresh);
        });
    }

    /**
     * Refresh one shared source snapshot per page inside the refresh window.
     */
    private function claimSourceSnapshotRefresh(string $path, array $options, int $ttl): bool
    {
        if ($ttl <= 0) {
            return true;
        }

        $key = implode(':', [
            trim((string) $this->config->get('newtxt.cache_prefix', 'newtxt:rendered-pages'), ':'),
            'source-refresh',
            sha1(implode('|', [
                $this->siteId() ?: $this->publicKey(),
                $path,
                (string) ($options['query'] ?? ''),
                $this->pageHashVersion(),
            ])),
        ]);

        return $this->cacheStore()->add($key, gmdate('c'), $ttl);
    }

    /**
     * Return true when a cached rendered page was stored inside the refresh window.
     */
    private function renderedPageStoredWithin(array $rendered, int $seconds): bool
    {
        $storedAt = strtotime((string) ($rendered['storedAt'] ?? ''));
        if ($storedAt === false) {
            return false;
        }

        return $storedAt >= time() - $seconds;
    }

    /**
     * Return true when a rendered page already completed a recent refresh.
     */
    private function renderedPageRefreshedWithin(array $rendered, int $seconds): bool
    {
        $refreshedAt = strtotime((string) ($rendered['refreshedAt'] ?? ''));
        if ($refreshedAt === false) {
            return false;
        }

        return $refreshedAt >= time() - $seconds;
    }

    /**
     * Clear local translated HTML cache.
     *
     * Laravel cache stores do not support safe prefix deletes consistently. The
     * package refuses broad flushes to avoid deleting unrelated application
     * cache entries from a shared store.
     */
    public function clearRenderedPageCache(?string $languageCode = null, ?string $path = null): void
    {
        if ($languageCode !== null && $path !== null) {
            $languageCode = $this->normalizeLanguageCode($languageCode);
            $path = $this->normalizePath($path);
            $this->cacheStore()->forget($this->cacheKey($languageCode, $path));
            $this->snapshots->forget(
                $this->siteId() ?: 'unknown-site',
                $languageCode,
                $this->urlMode(),
                $path,
                '',
                $this->pageHashVersion(),
            );
            $this->refreshSitemapSafely();

            return;
        }

        throw new InvalidArgumentException('languageCode and path are required for safe local cache clearing.');
    }

    /**
     * Store API-provided page translations as local hash-addressed artifacts.
     *
     * Developers can run this from deploy jobs or queues to keep reusable
     * fragment translations close to the Laravel application.
     */
    public function syncHashedTranslations(string $languageCode, string $path, array $options = []): int
    {
        if (!$this->canRenderTranslatedPages()) {
            return 0;
        }

        $languageCode = $this->normalizeLanguageCode($languageCode);
        $path = $this->normalizePath($path);
        $payload = $this->client->pageTranslations($languageCode, $path, array_merge([
            'urlMode' => $this->urlMode(),
            'includeHtml' => false,
            'autoTranslateIfMissing' => false,
        ], $options));

        $nodes = is_array($payload['nodes'] ?? null) ? $payload['nodes'] : [];

        return $this->translations->putNodes($languageCode, $nodes, [
            'siteId' => $this->siteId(),
            'path' => (string) ($payload['path'] ?? $path),
            'urlMode' => (string) ($payload['urlMode'] ?? ($options['urlMode'] ?? $this->urlMode())),
            'translatedUrl' => $payload['translatedUrl'] ?? null,
            'linkTags' => $payload['linkTags'] ?? [],
            'syncedAt' => gmdate('c'),
        ]);
    }

    /**
     * Store one local translation memory entry by source text hash.
     */
    public function putHashedTranslation(string $languageCode, string $sourceText, string $translatedText, array $metadata = []): array
    {
        $siteId = $this->siteId();
        if ($siteId !== '' && !array_key_exists('siteId', $metadata)) {
            $metadata['siteId'] = $siteId;
        }

        return $this->translations->put($languageCode, $sourceText, $translatedText, $metadata);
    }

    /**
     * Resolve one local translation memory entry by source text.
     */
    public function hashedTranslation(string $languageCode, string $sourceText): ?array
    {
        return $this->translations->get($languageCode, $sourceText, $this->siteId());
    }

    /**
     * Record a source page snapshot hash after Laravel renders public HTML.
     *
     * The full source HTML is optional because many applications only need a
     * deterministic source hash for invalidation and debugging.
     */
    public function recordSourcePage(string $path, string $html, array $options = []): ?array
    {
        if (!$this->enabled() || !(bool) $this->config->get('newtxt.store_source_page_hashes', true)) {
            return null;
        }

        $siteId = $this->siteId();
        if ($siteId === '' || trim($html) === '') {
            return null;
        }

        $options = $this->normalizeRenderedPageOptions($options);
        if ($options === null) {
            return null;
        }

        $sourceLanguage = $this->sourceLanguage();
        $path = $this->normalizePath($path);
        $urlMode = (string) ($options['urlMode'] ?? $this->urlMode());
        $version = $this->pageHashVersion();
        $snapshot = [
            'siteId' => $siteId,
            'languageCode' => $sourceLanguage,
            'path' => $path,
            'urlMode' => $urlMode,
            'htmlHash' => $this->hasher->htmlHash($html),
            'assetHash' => $this->hasher->assetHash($html),
            'pageHash' => $this->hasher->pageHash($siteId, $sourceLanguage, $urlMode, $path, $html, $version),
            'pageHashVersion' => $version,
            'source' => 'laravel-response',
            'query' => (string) ($options['query'] ?? ''),
            'html' => $html,
        ];
        $sourceSeoMetadata = $this->seoExtractor->extract($html);
        if ($sourceSeoMetadata !== []) {
            $snapshot['sourceSeoMetadata'] = $sourceSeoMetadata;
        }

        $this->snapshots->put($snapshot, (bool) $this->config->get('newtxt.store_source_html', false));

        unset($snapshot['html']);

        return $snapshot;
    }

    /**
     * Apply canonical and hreflang metadata to a public source-language page.
     */
    public function applySourcePageSeo(string $path, string $html, array $options = []): string
    {
        if (!$this->canServeTranslatedPages() || !$this->injectSeoMetadata() || trim($html) === '') {
            return $html;
        }

        return $this->seo->apply($html, $this->sourcePageSeoMetadata($path, $options));
    }

    /**
     * Mark a translated URL as unavailable for indexing when SSR is incomplete.
     */
    public function applyIncompleteTranslatedPageSeo(
        string $languageCode,
        string $path,
        string $html,
        array $options = [],
    ): string {
        if (!$this->enabled() || trim($html) === '') {
            return $html;
        }

        $urlMode = $this->normalizeUrlMode($options['urlMode'] ?? $this->urlMode()) ?? 'path';

        return $this->seo->apply($html, [
            'canonicalUrl' => $this->localizedPageUrl($path, $languageCode, $urlMode, $options),
            'robots' => (string) $this->config->get('newtxt.incomplete_seo_robots', 'noindex,follow'),
            'alternates' => [],
            'replaceCanonical' => true,
            'replaceAlternates' => true,
            'replaceRobots' => true,
        ]);
    }

    /**
     * Build a complete sitemap list with TranslateSEO translated entries.
     *
     * The host application owns source URL discovery because it knows its
     * routes and database records. TranslateSEO owns language selection, translated
     * URL construction, and stored translated page snapshot inclusion.
     *
     * @param  list<array{loc:string,lastmod:string,changefreq:string,priority:string}>  $sourceEntries
     * @param  array{siteId?:string,languages?:mixed,urlMode?:string,includeQueryStrings?:bool}  $options
     * @return list<array{loc:string,lastmod:string,changefreq:string,priority:string}>
     */
    public function sitemapEntries(array $sourceEntries, ?string $siteUrl = null, array $options = []): array
    {
        $entries = array_values(array_filter(
            $sourceEntries,
            fn ($entry) => is_array($entry) && $this->isSitemapEntryAllowed($entry),
        ));

        $baseSiteUrl = $this->normalizeSitemapSiteUrl($siteUrl ?? $this->config->get('app.url'));
        if ($baseSiteUrl === null) {
            return $entries;
        }

        $urlMode = $this->normalizeUrlMode($options['urlMode'] ?? $this->urlMode()) ?? 'path';
        $seen = [];

        foreach ($entries as $entry) {
            if (isset($entry['loc']) && is_string($entry['loc'])) {
                $seen[$entry['loc']] = true;
            }
        }

        foreach ($this->renderedPageSitemapEntries($baseSiteUrl, array_merge($options, [
            'urlMode' => $urlMode,
        ])) as $entry) {
            $loc = (string) ($entry['loc'] ?? '');
            if ($loc === '' || isset($seen[$loc])) {
                continue;
            }

            $seen[$loc] = true;
            $entries[] = [
                'loc' => $loc,
                'lastmod' => (string) ($entry['lastmod'] ?? $this->sitemapLastModified(null)),
                'changefreq' => (string) ($entry['changefreq'] ?? 'weekly'),
                'priority' => (string) ($entry['priority'] ?? '0.6'),
            ];
        }

        return $entries;
    }

    /**
     * Return sitemap entries for locally stored translated page snapshots.
     *
     * @param  array{siteId?:string,languages?:mixed,urlMode?:string,includeQueryStrings?:bool}  $options
     * @return list<array{loc:string,lastmod:string,languageCode:string,path:string,urlMode:string,pageHash:string,htmlHash:?string}>
     */
    public function renderedPageSitemapEntries(?string $siteUrl = null, array $options = []): array
    {
        if (!$this->enabled()) {
            return [];
        }

        $autoRemoveUnavailable = $this->autoRemoveUnavailableSitemapPages();
        if ($autoRemoveUnavailable && !$this->canServeTranslatedPages()) {
            return [];
        }

        $languages = $this->sitemapLanguages($options['languages'] ?? null);
        if ($languages === [] && ($autoRemoveUnavailable || array_key_exists('languages', $options))) {
            return [];
        }
        $languageFilter = $languages === [] ? null : $languages;

        $siteId = trim((string) ($options['siteId'] ?? $this->siteId()));
        if ($siteId === '') {
            return [];
        }

        $outputUrlMode = $this->normalizeUrlMode($options['urlMode'] ?? null);
        $includeQueryStrings = filter_var($options['includeQueryStrings'] ?? false, FILTER_VALIDATE_BOOL);
        $baseSiteUrl = $this->normalizeSitemapSiteUrl($siteUrl ?? $this->config->get('app.url'));
        if ($baseSiteUrl === null) {
            return [];
        }

        $entries = [];
        foreach ($this->snapshots->allForSitemap($siteId, $languageFilter, $this->pageHashVersion()) as $snapshot) {
            if (
                ($snapshot['translationReady'] ?? false) !== true
                || (string) ($snapshot['pageHashVersion'] ?? '') !== $this->pageHashVersion()
            ) {
                continue;
            }

            $languageCode = $this->normalizeLanguageCode((string) ($snapshot['languageCode'] ?? ''));
            if ($languageFilter !== null && !in_array($languageCode, $languageFilter, true)) {
                continue;
            }

            $urlMode = $outputUrlMode ?? $this->normalizeUrlMode($snapshot['urlMode'] ?? null);
            if ($urlMode === null) {
                continue;
            }

            $query = ltrim(trim((string) ($snapshot['query'] ?? '')), '?');
            if ($query !== '' && (!$includeQueryStrings || $this->hasUnsafeUrlPart($query))) {
                continue;
            }

            $path = $this->normalizePath((string) ($snapshot['path'] ?? '/'));
            if ($this->isExplicitlyExcludedFromSitemap($path)) {
                continue;
            }

            if ($autoRemoveUnavailable && !$this->isSitemapRuntimePathAllowed($path)) {
                continue;
            }

            $loc = $this->localizedSitemapUrl($baseSiteUrl, $path, $languageCode, $urlMode, $query);

            $entries[] = [
                'loc' => $loc,
                'lastmod' => $this->sitemapLastModified($snapshot['updatedAt'] ?? $snapshot['storedAt'] ?? null),
                'languageCode' => $languageCode,
                'path' => $path,
                'urlMode' => $urlMode,
                'pageHash' => (string) ($snapshot['pageHash'] ?? ''),
                'htmlHash' => isset($snapshot['htmlHash']) ? (string) $snapshot['htmlHash'] : null,
            ];
        }

        return $entries;
    }

    /**
     * Rebuild the local public sitemap from ready translated page snapshots.
     *
     * @param  array{siteId?:string,languages?:mixed,urlMode?:string,includeQueryStrings?:bool,preserveExisting?:bool}  $options
     * @return array{xml:string,path:string,count:int,generatedCount:int,preservedCount:int,etag:string,lastModified:int}
     */
    public function refreshSitemap(?string $siteUrl = null, array $options = []): array
    {
        $configuredSiteUrl = trim((string) $this->config->get('newtxt.sitemap_site_url', ''));
        $siteUrl ??= $configuredSiteUrl !== ''
            ? $configuredSiteUrl
            : (string) $this->config->get('app.url');
        $options['includeQueryStrings'] ??= (bool) $this->config->get(
            'newtxt.sitemap_include_query_strings',
            false,
        );

        $sitemap = $this->sitemap ?? app(TranslatedSitemapStore::class);
        $entries = $this->renderedPageSitemapEntries($siteUrl, $options);
        $entries = array_merge($entries, $this->servicePublishedSitemapEntries($options));

        return $sitemap->put($entries, $options);
    }

    /**
     * Read service-ready translated URLs for automatic local sitemap output.
     *
     * The service lists only pages backed by complete rendered HTML cache. The
     * package validates every URL against the configured site origin before it
     * is persisted to the public sitemap.
     *
     * @return list<array{loc:string,lastmod:string,languageCode:string,path:string,urlMode:string}>
     */
    public function servicePublishedSitemapEntries(array $options = []): array
    {
        if (
            !(bool) $this->config->get('newtxt.sitemap_service_sync_enabled', true)
            || !$this->canRenderTranslatedPages()
        ) {
            return [];
        }

        $urlMode = $this->normalizeUrlMode($options['urlMode'] ?? $this->urlMode()) ?? 'path';
        $maximumUrls = max(1, min(5000, (int) $this->config->get('newtxt.sitemap_service_sync_max_urls', 5000)));
        $load = function () use ($urlMode, $maximumUrls): array {
            try {
                $payload = $this->client->publishedPages($urlMode, $maximumUrls);
            } catch (Throwable) {
                return [];
            }

            $pages = $payload['pages'] ?? null;
            if (!is_array($pages)) {
                return [];
            }

            $sitemap = $this->sitemap ?? app(TranslatedSitemapStore::class);
            $languages = $this->sitemapLanguages();
            $entries = [];

            foreach ($pages as $page) {
                if (!is_array($page)) {
                    continue;
                }

                $languageCode = $this->normalizeLanguageCode((string) ($page['languageCode'] ?? ''));
                $pageUrlMode = $this->normalizeUrlMode($page['urlMode'] ?? null);
                $path = $this->normalizePath((string) ($page['path'] ?? '/'));
                $location = $this->safeHttpUrl($page['translatedUrl'] ?? null);
                if (
                    !in_array($languageCode, $languages, true)
                    || $pageUrlMode !== $urlMode
                    || $location === null
                    || !$sitemap->acceptsLocation($location)
                    || $this->isExplicitlyExcludedFromSitemap($path)
                ) {
                    continue;
                }

                $publishedAt = trim((string) ($page['publishedUtc'] ?? ''));
                $timestamp = $publishedAt !== '' ? strtotime($publishedAt) : false;
                $entries[$location] = [
                    'loc' => $location,
                    'lastmod' => $timestamp !== false ? gmdate('c', $timestamp) : gmdate('c'),
                    'languageCode' => $languageCode,
                    'path' => $path,
                    'urlMode' => $urlMode,
                ];
            }

            ksort($entries, SORT_STRING);

            return array_values($entries);
        };

        $ttl = max(0, (int) $this->config->get('newtxt.sitemap_service_sync_ttl', 300));
        if (filter_var($options['forceServiceRefresh'] ?? false, FILTER_VALIDATE_BOOL) || $ttl === 0) {
            return $load();
        }

        $prefix = trim((string) $this->config->get(
            'newtxt.sitemap_service_sync_cache_prefix',
            'newtxt:sitemap-publications',
        ), ':');
        $cacheKey = $prefix . ':' . sha1(json_encode([
            $this->publicKey(),
            $urlMode,
            $maximumUrls,
        ], JSON_THROW_ON_ERROR));

        return $this->cacheStore()->remember($cacheKey, $ttl, $load);
    }

    /**
     * Return true when the integration can perform server-side work.
     */
    public function enabled(): bool
    {
        return (bool) $this->config->get('newtxt.enabled', true);
    }

    /**
     * Return true when account settings allow server-side translated pages.
     */
    public function canServeTranslatedPages(): bool
    {
        return $this->enabled()
            && $this->widgetEnabled()
            && $this->translationMode() === 'seo'
            && $this->targetLanguages() !== [];
    }

    /**
     * Return true when translated HTML can be fetched from the TranslateSEO API.
     */
    public function canRenderTranslatedPages(): bool
    {
        return $this->canServeTranslatedPages() && $this->hasServerCredentials();
    }

    /**
     * Return true when the account allows widget image inventory capture.
     */
    public function capturesImagesForTranslation(): bool
    {
        return $this->boolAccountValue([
            'captureImagesForTranslation',
            'widgetSettings.captureImagesForTranslation',
            'settings.captureImagesForTranslation',
        ], true);
    }

    /**
     * Return true when uploaded language image replacements may be applied by the widget runtime.
     */
    public function imageReplacementEnabled(): bool
    {
        return $this->capturesImagesForTranslation()
            && $this->boolAccountValue([
                'imageReplacement',
                'features.imageReplacement',
                'widgetFeatures.imageReplacement',
            ], true);
    }

    /**
     * Return true when account settings freeze content discovery for a path.
     */
    public function contentRefreshDisabledForPath(string $path): bool
    {
        if ($this->boolAccountValue([
            'disableContentRefresh',
            'widgetSettings.disableContentRefresh',
            'settings.disableContentRefresh',
        ], false)) {
            return true;
        }

        $path = $this->normalizePath($path);
        $rule = $this->pageRules()[$path] ?? null;

        return is_array($rule) && filter_var($rule['disableContentRefresh'] ?? false, FILTER_VALIDATE_BOOL) === true;
    }

    /**
     * Return an account-managed redirect target for a source path.
     */
    public function redirectTargetForPath(string $path): ?string
    {
        $path = $this->normalizePath($path);
        $rule = $this->pageRules()[$path] ?? null;
        if (!is_array($rule)) {
            return null;
        }

        $target = trim((string) ($rule['redirectTargetUrl'] ?? ''));
        if ($target === '') {
            return null;
        }

        if (str_starts_with($target, '/')) {
            $target = $this->normalizePath($target);
            return $target === $path ? null : $target;
        }

        $parts = parse_url($target);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return $target;
    }

    /**
     * Return true only for complete translated HTML that is safe to index.
     */
    public function isRenderedPageReady(array $rendered, ?string $languageCode = null): bool
    {
        foreach (['translationReady', 'readyForIndexing', 'isComplete', 'translationComplete', 'isReady'] as $key) {
            if (!Arr::has($rendered, $key)) {
                continue;
            }

            $value = filter_var(Arr::get($rendered, $key), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($value === false) {
                return false;
            }
        }

        foreach (['missingTranslations', 'missingNodes', 'missingTargets', 'untranslatedNodes'] as $key) {
            $value = Arr::get($rendered, $key);
            if (is_numeric($value) && (float) $value > 0) {
                return false;
            }
        }

        foreach (['completionPercent', 'translationProgress'] as $key) {
            $value = Arr::get($rendered, $key);
            if (!is_numeric($value)) {
                continue;
            }

            $progress = (float) $value;
            if (($progress <= 1 && $progress < 1) || ($progress > 1 && $progress < 100)) {
                return false;
            }
        }

        $status = strtolower(trim((string) $this->firstMetadataValue($rendered, [
            'translationStatus',
            'readinessStatus',
            'translation.status',
        ])));
        if (in_array($status, ['partial', 'incomplete', 'pending', 'processing', 'failed', 'error'], true)) {
            return false;
        }

        $html = $rendered['html'] ?? null;
        if (!is_string($html) || trim($html) === '') {
            return false;
        }

        return $this->hasIndexableTranslatedHtml($html, $languageCode);
    }

    /**
     * Read and cache account-controlled site settings from the TranslateSEO API.
     */
    public function accountSettings(bool $forceRefresh = false): array
    {
        $siteKey = $this->publicKey();
        if ($siteKey === '' || $this->apiKey() === '' || $this->privateKey() === '') {
            return [];
        }

        $load = function (): array {
            try {
                $settings = $this->client->siteSettings();

                return is_array($settings) ? $settings : [];
            } catch (Throwable) {
                return [];
            }
        };

        $ttl = max(0, (int) $this->config->get('newtxt.account_settings_cache_ttl', 300));
        if ($forceRefresh || $ttl === 0) {
            return $load();
        }

        $prefix = trim((string) $this->config->get('newtxt.account_settings_cache_prefix', 'newtxt:account-settings'), ':');

        return $this->cacheStore()->remember($prefix . ':' . sha1($siteKey), $ttl, $load);
    }

    /**
     * Determine whether the first path segment is a configured target language.
     */
    public function extractLanguageFromPath(string $path): ?string
    {
        $segments = explode('/', trim($path, '/'));
        $candidate = strtolower($segments[0] ?? '');
        if ($candidate === '') {
            return null;
        }

        return $this->canServeTranslatedPages() && in_array($candidate, $this->targetLanguages(), true) ? $candidate : null;
    }

    /**
     * Remove the language prefix before asking TranslateSEO to render source content.
     */
    public function sourcePathForTranslatedPath(string $path, string $languageCode): string
    {
        $languageCode = preg_quote($this->normalizeLanguageCode($languageCode), '#');
        $sourcePath = preg_replace("#^/{$languageCode}(/|$)#", '/', $this->normalizePath($path), 1);

        return $this->normalizePath($sourcePath ?: '/');
    }

    /**
     * Build the cache store selected by configuration.
     */
    private function cacheStore()
    {
        $store = $this->config->get('newtxt.cache_store');

        return $store ? $this->cache->store($store) : $this->cache->store();
    }

    /**
     * Upgrade only the managed script source in previously rendered documents.
     * Keep custom hosts, unrelated attributes and the original query string.
     */
    private function upgradeLoaderHtml(string $html): string
    {
        if (stripos($html, 'cdn.newtxt.io') === false) {
            return $html;
        }

        return preg_replace(
            '~(<script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*?\s+src\s*=\s*["\'])https://cdn\.newtxt\.io(?=/widget/v1/loader\.js[?#"\'])~i',
            '$1https://cdn.translateseo.com',
            $html,
        ) ?? $html;
    }

    private function upgradeCachedLoader(array $page, string $languageCode, string $path, array $options): array
    {
        $html = $this->upgradeLoaderHtml($page['html']);
        if ($html === $page['html']) {
            return $page;
        }

        $page['html'] = $html;
        $page['assetHash'] = $this->hasher->assetHash($html);
        $page['htmlHash'] = $this->hasher->htmlHash($html);
        $page['pageHash'] = $this->hasher->pageHash(
            (string) ($page['siteId'] ?? $this->siteId()),
            $languageCode,
            (string) ($options['urlMode'] ?? $page['urlMode'] ?? $this->urlMode()),
            $path,
            $html,
            $this->pageHashVersion(),
        );

        return $page;
    }

    /**
     * Add local SEO metadata, page hashes, and optional project artifacts.
     */
    private function prepareRenderedPage(array $rendered, string $languageCode, string $path, array $options): array
    {
        if (!isset($rendered['html']) || !is_string($rendered['html']) || trim($rendered['html']) === '') {
            return $rendered;
        }

        $rendered['html'] = $this->upgradeLoaderHtml($rendered['html']);
        $siteId = trim((string) ($rendered['siteId'] ?? $this->siteId()));
        if ($siteId === '') {
            return $rendered;
        }

        $languageCode = $this->normalizeLanguageCode($languageCode);
        $path = $this->normalizePath($path);
        $urlMode = (string) ($options['urlMode'] ?? $rendered['urlMode'] ?? $this->urlMode());
        $html = $rendered['html'];

        if ($this->injectSeoMetadata()) {
            $html = $this->seo->apply($html, $this->seoMetadataForRenderedPage($rendered, $languageCode, $path, $options));
            $rendered['html'] = $html;
        }

        $rendered['assetHash'] = $this->hasher->assetHash($html);
        if (isset($options['sourceHtmlSnapshot']) && is_string($options['sourceHtmlSnapshot'])) {
            $rendered['renderSourceMode'] = 'response';
            $rendered['sourceHtmlHash'] = $this->hasher->htmlHash($options['sourceHtmlSnapshot']);
        } else {
            $rendered['renderSourceMode'] = 'crawler';
        }

        $allowsPartialTranslations = filter_var(
            $options['allowPartialTranslations'] ?? false,
            FILTER_VALIDATE_BOOL,
            FILTER_NULL_ON_FAILURE,
        ) === true;
        $rendered['translationReady'] = !$allowsPartialTranslations
            && $this->isRenderedPageReady($rendered, $languageCode)
            && $this->renderedAssetsMatchRecordedSource($rendered, $path, $options);
        if (!$rendered['translationReady']) {
            return $rendered;
        }

        $version = $this->pageHashVersion();
        $rendered['htmlHash'] = $this->hasher->htmlHash($html);
        $rendered['pageHash'] = $this->hasher->pageHash($siteId, $languageCode, $urlMode, $path, $html, $version);
        $rendered['pageHashVersion'] = $version;
        $rendered['storedAt'] = gmdate('c');
        if (filter_var($options['forceRefreshCache'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true) {
            $rendered['refreshedAt'] = gmdate('c');
        }

        if ($this->cacheTranslatedPages() && (bool) $this->config->get('newtxt.store_rendered_pages', true)) {
            $this->snapshots->put(array_merge($rendered, [
                'siteId' => $siteId,
                'languageCode' => $languageCode,
                'path' => $path,
                'urlMode' => $urlMode,
                'query' => (string) ($options['query'] ?? ''),
            ]), (bool) $this->config->get('newtxt.store_rendered_html', true));
            $this->refreshSitemapSafely();
        }

        $this->queueRenderedPageTranslationsSync($languageCode, $path, $urlMode, $options);

        return $rendered;
    }

    /**
     * Keep sitemap generation failures isolated from translated page serving.
     */
    private function refreshSitemapSafely(): void
    {
        if (!(bool) $this->config->get('newtxt.sitemap_enabled', true)) {
            return;
        }

        try {
            $this->refreshSitemap();
        } catch (Throwable) {
            // Sitemap requests retry generation and return a temporary failure if storage is unavailable.
        }
    }

    /**
     * Schedule hash-addressed translation sync outside the response path.
     */
    private function queueRenderedPageTranslationsSync(string $languageCode, string $path, string $urlMode, array $options): void
    {
        if (
            filter_var($options['syncHashedTranslationsOnRender'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false
            || !(bool) $this->config->get('newtxt.store_hashed_translations', true)
            || !(bool) $this->config->get('newtxt.sync_hashed_translations_on_render', true)
        ) {
            return;
        }

        if ((bool) $this->config->get('newtxt.sync_hashed_translations_after_response', true)) {
            $ran = false;
            app()->terminating(function () use (&$ran, $languageCode, $path, $urlMode, $options): void {
                if ($ran) {
                    return;
                }

                $ran = true;
                $this->syncRenderedPageTranslations($languageCode, $path, $urlMode, $options);
            });

            return;
        }

        $this->syncRenderedPageTranslations($languageCode, $path, $urlMode, $options);
    }

    /**
     * Store node translations after a successful remote render.
     *
     * Local artifact sync is best-effort because translated page rendering must
     * remain available when the translation-memory endpoint is temporarily
     * unavailable.
     */
    private function syncRenderedPageTranslations(string $languageCode, string $path, string $urlMode, array $options): void
    {
        if (
            !(bool) $this->config->get('newtxt.store_hashed_translations', true)
            || !(bool) $this->config->get('newtxt.sync_hashed_translations_on_render', true)
        ) {
            return;
        }

        try {
            $this->syncHashedTranslations($languageCode, $path, array_merge($options, [
                'urlMode' => $urlMode,
                'includeHtml' => false,
                'autoTranslateIfMissing' => false,
            ]));
        } catch (Throwable) {
            // Translation-memory sync must not break public page rendering.
        }
    }

    /**
     * Build SEO metadata for a translated HTML document.
     */
    private function seoMetadataForRenderedPage(array $rendered, string $languageCode, string $path, array $options): array
    {
        $urlMode = $this->normalizeUrlMode($options['urlMode'] ?? $rendered['urlMode'] ?? $this->urlMode()) ?? 'path';
        $canonicalUrl = $this->safeHttpUrl($rendered['translatedUrl'] ?? null)
            ?? $this->localizedPageUrl($path, $languageCode, $urlMode, $options);

        $metadata = [
            'canonicalUrl' => $canonicalUrl,
            'robots' => $this->seoRobots(),
            'alternates' => $this->pageAlternates($path, $languageCode, $urlMode, $options, $rendered),
            'languageCode' => $languageCode,
            'replaceCanonical' => true,
            'replaceAlternates' => true,
            'replaceRobots' => true,
            'replaceTitle' => true,
            'replaceDescription' => true,
            'replaceKeywords' => true,
            'replaceSocialMetadata' => true,
        ];
        $sourceSeoMetadata = $this->normalizedSourceSeoMetadata($options['sourceSeoMetadata'] ?? []);

        $title = $this->firstMetadataValue($rendered, [
            'title',
            'pageTitle',
            'seoTitle',
            'metaTitle',
            'metadata.title',
            'metadata.seoTitle',
            'seo.title',
            'seo.metaTitle',
        ]);
        if ($title === null) {
            $title = $this->translatedSourceSeoMetadataValue($languageCode, $sourceSeoMetadata, ['title']);
        }
        if ($title !== null) {
            $metadata['title'] = $title;
        }

        $description = $this->firstMetadataValue($rendered, [
            'description',
            'pageDescription',
            'seoDescription',
            'metaDescription',
            'summary',
            'metadata.description',
            'metadata.seoDescription',
            'seo.description',
            'seo.metaDescription',
        ]);
        if ($description === null) {
            $description = $this->translatedSourceSeoMetadataValue($languageCode, $sourceSeoMetadata, ['description']);
        }
        if ($description !== null) {
            $metadata['description'] = $description;
        }

        $keywords = $this->firstMetadataValue($rendered, [
            'keywords',
            'metaKeywords',
            'seoKeywords',
            'metadata.keywords',
            'metadata.metaKeywords',
            'seo.keywords',
            'seo.metaKeywords',
        ]);
        if ($keywords === null) {
            $keywords = $this->translatedSourceSeoMetadataValue($languageCode, $sourceSeoMetadata, ['keywords']);
        }
        if ($keywords !== null) {
            $metadata['keywords'] = $keywords;
        }

        foreach ([
            'openGraphTitle' => [
                'openGraphTitle',
                'ogTitle',
                'metadata.openGraphTitle',
                'metadata.ogTitle',
                'seo.openGraphTitle',
                'seo.ogTitle',
            ],
            'openGraphDescription' => [
                'openGraphDescription',
                'ogDescription',
                'metadata.openGraphDescription',
                'metadata.ogDescription',
                'seo.openGraphDescription',
                'seo.ogDescription',
            ],
            'twitterTitle' => [
                'twitterTitle',
                'metadata.twitterTitle',
                'seo.twitterTitle',
            ],
            'twitterDescription' => [
                'twitterDescription',
                'metadata.twitterDescription',
                'seo.twitterDescription',
            ],
        ] as $metadataKey => $payloadKeys) {
            $value = $this->firstMetadataValue($rendered, $payloadKeys);
            if ($value === null) {
                $value = $this->translatedSourceSeoMetadataValue($languageCode, $sourceSeoMetadata, [$metadataKey]);
            }
            if ($value !== null) {
                $metadata[$metadataKey] = $value;
            }
        }

        $tableOfContents = $this->firstMetadataValue($rendered, [
            'tableOfContents',
            'toc',
            'contents',
            'pageContents',
            'metadata.tableOfContents',
            'metadata.toc',
            'seo.tableOfContents',
            'seo.toc',
        ]);
        if ($tableOfContents !== null) {
            $metadata['tableOfContents'] = $tableOfContents;
        }

        $customMetadata = is_array($options['seo'] ?? null) ? $options['seo'] : [];

        return array_merge($metadata, $customMetadata);
    }

    /**
     * Attach cached source SEO text so the API can translate page head tags.
     */
    private function withSourceSeoMetadata(string $languageCode, string $path, array $options): array
    {
        if ($languageCode === $this->sourceLanguage()) {
            return $options;
        }

        $metadata = $this->normalizedSourceSeoMetadata($options['sourceSeoMetadata'] ?? []);
        if ($metadata === []) {
            $metadata = $this->sourceSeoMetadataForRender($path, $options);
        }

        if ($metadata !== []) {
            $options['sourceSeoMetadata'] = $metadata;
        }

        return $options;
    }

    /**
     * Read source SEO metadata captured from the latest source response.
     */
    private function sourceSeoMetadataForRender(string $path, array $options): array
    {
        $siteId = $this->siteId();
        if ($siteId === '') {
            return [];
        }

        try {
            $snapshot = $this->snapshots->metadata(
                $siteId,
                $this->sourceLanguage(),
                (string) ($options['urlMode'] ?? $this->urlMode()),
                $path,
                (string) ($options['query'] ?? ''),
                $this->pageHashVersion(),
            );
        } catch (Throwable) {
            return [];
        }

        return is_array($snapshot)
            ? $this->normalizedSourceSeoMetadata($snapshot['sourceSeoMetadata'] ?? [])
            : [];
    }

    /**
     * Normalize source SEO metadata before storage, API payload, or lookup use.
     */
    private function normalizedSourceSeoMetadata(mixed $metadata): array
    {
        if (!is_array($metadata)) {
            return [];
        }

        $normalized = [];
        foreach ([
            'title' => 512,
            'description' => 1024,
            'keywords' => 1024,
            'openGraphTitle' => 512,
            'openGraphDescription' => 1024,
            'twitterTitle' => 512,
            'twitterDescription' => 1024,
        ] as $key => $limit) {
            $value = $this->textMetadataValue($metadata[$key] ?? null, $limit);
            if ($value !== '') {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Resolve translated source SEO text from local hash-addressed artifacts.
     */
    private function translatedSourceSeoMetadataValue(string $languageCode, array $sourceSeoMetadata, array $keys): mixed
    {
        foreach ($keys as $key) {
            $sourceText = $this->textMetadataValue($sourceSeoMetadata[$key] ?? null, 1024);
            if ($sourceText === '') {
                continue;
            }

            try {
                $entry = $this->translations->get($languageCode, $sourceText, $this->siteId());
            } catch (Throwable) {
                continue;
            }

            $translatedText = $this->textMetadataValue($entry['translatedText'] ?? null, 1024);
            if ($translatedText !== '') {
                return $translatedText;
            }
        }

        return null;
    }

    /**
     * Build SEO metadata for the source-language page returned by Laravel.
     */
    private function sourcePageSeoMetadata(string $path, array $options): array
    {
        $urlMode = $this->normalizeUrlMode($options['urlMode'] ?? $this->urlMode()) ?? 'path';
        $metadata = [
            'canonicalUrl' => $this->sourcePageUrl($path, $options),
            'robots' => $this->seoRobots(),
            'alternates' => $this->pageAlternates($path, null, $urlMode, $options),
            'languageCode' => $this->sourceLanguage(),
        ];
        $customMetadata = is_array($options['seo'] ?? null) ? $options['seo'] : [];

        return array_merge($metadata, $customMetadata);
    }

    /**
     * Return true when server-to-server requests can be authenticated.
     */
    private function hasServerCredentials(): bool
    {
        return $this->publicKey() !== '' && $this->apiKey() !== '' && $this->privateKey() !== '';
    }

    /**
     * Build the complete hreflang set for source and translated page variants.
     */
    private function pageAlternates(string $path, ?string $languageCode, string $urlMode, array $options = [], array $rendered = []): array
    {
        $sourceUrl = $this->safeHttpUrl($rendered['originalUrl'] ?? $rendered['sourceUrl'] ?? null)
            ?? $this->sourcePageUrl($path, $options);
        $sourceLanguage = $this->sourceLanguage();
        $generated = [];

        if ($sourceUrl !== null) {
            $generated[] = [
                'href' => $sourceUrl,
                'hreflang' => $sourceLanguage,
            ];
            $generated[] = [
                'href' => $sourceUrl,
                'hreflang' => 'x-default',
            ];
        }

        $languages = $languageCode === null
            ? $this->readyLanguagesForPath($path, $urlMode)
            : $this->targetLanguages();
        if ($languageCode !== null) {
            $languages[] = $this->normalizeLanguageCode($languageCode);
            $languages = array_values(array_unique($languages));
        }

        foreach ($languages as $targetLanguage) {
            if ($targetLanguage === $sourceLanguage) {
                continue;
            }

            $href = $languageCode !== null && $targetLanguage === $languageCode
                ? $this->safeHttpUrl($rendered['translatedUrl'] ?? null)
                : null;

            $href ??= $this->localizedPageUrl($path, $targetLanguage, $urlMode, $options);
            if ($href === null) {
                continue;
            }

            $generated[] = [
                'href' => $href,
                'hreflang' => $targetLanguage,
            ];
        }

        return $this->mergeAlternates($generated);
    }

    /**
     * Return target languages with a complete canonical snapshot for this path.
     *
     * Only snapshot-backed variants are advertised from source pages. The
     * translated pages advertise all configured target languages independently
     * of which variants have already been requested into the local cache.
     *
     * @return list<string>
     */
    private function readyLanguagesForPath(string $path, string $urlMode): array
    {
        $siteId = $this->siteId();
        if ($siteId === '') {
            return [];
        }

        $ready = [];
        foreach ($this->targetLanguages() as $languageCode) {
            try {
                $snapshot = $this->snapshots->get(
                    $siteId,
                    $languageCode,
                    $urlMode,
                    $path,
                    '',
                    $this->pageHashVersion(),
                );
            } catch (Throwable) {
                continue;
            }

            if (is_array($snapshot) && $this->isRenderedPageReady($snapshot, $languageCode)) {
                $ready[] = $languageCode;
            }
        }

        return array_values(array_unique($ready));
    }

    /**
     * Read alternate links from common render API payload shapes.
     */
    private function renderedAlternates(array $rendered): array
    {
        $alternates = [];
        foreach (['linkTags', 'alternates', 'alternateLinks', 'hreflangs', 'hreflang'] as $key) {
            $items = Arr::get($rendered, $key);
            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $language => $item) {
                if (is_array($item)) {
                    $alternates[] = [
                        'href' => $item['href'] ?? $item['url'] ?? null,
                        'hreflang' => $item['hreflang'] ?? $item['hrefLang'] ?? (is_string($language) ? $language : null),
                    ];
                    continue;
                }

                $alternates[] = [
                    'href' => $item,
                    'hreflang' => is_string($language) ? $language : null,
                ];
            }
        }

        return $alternates;
    }

    /**
     * Merge alternates by hreflang while keeping later API values authoritative.
     */
    private function mergeAlternates(array ...$groups): array
    {
        $merged = [];
        foreach ($groups as $group) {
            foreach ($group as $alternate) {
                if (!is_array($alternate)) {
                    continue;
                }

                $href = $this->safeHttpUrl($alternate['href'] ?? null);
                $hreflang = strtolower(trim((string) ($alternate['hreflang'] ?? $alternate['hrefLang'] ?? '')));
                if ($href === null || $hreflang === '') {
                    continue;
                }

                $merged[$hreflang] = [
                    'href' => $href,
                    'hreflang' => $hreflang,
                ];
            }
        }

        return array_values($merged);
    }

    /**
     * Return the first non-empty SEO value from the render payload.
     */
    private function firstMetadataValue(array $rendered, array $keys): mixed
    {
        foreach ($keys as $key) {
            $value = Arr::get($rendered, $key);
            if ($value === null || $value === '') {
                continue;
            }

            if (is_array($value) && $value === []) {
                continue;
            }

            return $value;
        }

        return null;
    }

    /**
     * Normalize safe plain-text metadata values.
     */
    private function textMetadataValue(mixed $value, int $limit): string
    {
        if (!is_scalar($value) && !$value instanceof \Stringable) {
            return '';
        }

        $text = trim(strip_tags((string) $value));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $limit);
        }

        return substr($text, 0, $limit);
    }

    /**
     * Create a deterministic translated HTML cache key.
     */
    private function cacheKey(string $languageCode, string $path, array $options = []): string
    {
        $siteId = $this->siteId() ?: 'unknown-site';
        $urlMode = (string) ($options['urlMode'] ?? $this->urlMode());
        $query = (string) ($options['query'] ?? '');
        $hash = sha1(json_encode([$siteId, $languageCode, $urlMode, $path, $query, $this->pageHashVersion()], JSON_THROW_ON_ERROR));

        return trim((string) $this->config->get('newtxt.cache_prefix', 'newtxt:rendered-pages'), ':') . ':' . $hash;
    }

    /**
     * Render a fresh translated page and replace the exact local cache entry.
     */
    private function renderAndStoreRenderedPage(string $languageCode, string $path, array $options, string $cacheKey, int $ttl): ?array
    {
        $rendered = $this->renderPage($languageCode, $path, $options);
        $store = $this->cacheStore();

        if (is_array($rendered) && $this->isRenderedPageReady($rendered, $languageCode)) {
            $store->put($cacheKey, $rendered, $ttl);

            return $rendered;
        }

        $store->forget($cacheKey);

        return $rendered;
    }

    /**
     * Normalize render options before cache, artifact, and API use.
     */
    private function normalizeRenderedPageOptions(array $options): ?array
    {
        $query = $this->normalizedRenderedPageQuery((string) ($options['query'] ?? ''));
        if ($query === null) {
            return null;
        }

        $options['query'] = $query;

        return $options;
    }

    /**
     * Return the bounded cache identity query, or null when SSR must be skipped.
     */
    private function normalizedRenderedPageQuery(string $query): ?string
    {
        $query = ltrim(trim($query), '?');
        if ($query === '') {
            return '';
        }

        $maxLength = max(0, (int) $this->config->get('newtxt.max_rendered_page_query_length', 1024));
        if ($maxLength > 0 && strlen($query) > $maxLength) {
            return null;
        }

        parse_str($query, $parsed);
        if (!is_array($parsed) || $parsed === []) {
            return '';
        }

        $maxParameters = max(1, (int) $this->config->get('newtxt.max_rendered_page_query_parameters', 20));
        if (count($parsed) > $maxParameters) {
            return null;
        }

        $ignoredPatterns = $this->queryParameterPatterns('newtxt.ignored_rendered_page_query_parameters');
        $allowedPatterns = $this->queryParameterPatterns('newtxt.rendered_page_query_parameters');
        $allowed = [];

        foreach ($parsed as $key => $value) {
            $key = trim((string) $key);
            if ($key === '') {
                continue;
            }

            if ($this->queryParameterMatches($key, $ignoredPatterns)) {
                continue;
            }

            if (!$this->queryParameterMatches($key, $allowedPatterns)) {
                if (filter_var(
                    $this->config->get('newtxt.reject_unsupported_rendered_page_queries', true),
                    FILTER_VALIDATE_BOOL,
                    FILTER_NULL_ON_FAILURE,
                ) === true) {
                    return null;
                }

                continue;
            }

            $allowed[$key] = $this->normalizeQueryValue($value);
        }

        if ($allowed === []) {
            return '';
        }

        ksort($allowed);

        return http_build_query($allowed, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Read query parameter patterns from config as lowercase values.
     *
     * @return list<string>
     */
    private function queryParameterPatterns(string $configKey): array
    {
        return collect(Arr::wrap($this->config->get($configKey, [])))
            ->map(fn ($value) => strtolower(trim((string) $value)))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Match query parameters with exact or wildcard config patterns.
     */
    private function queryParameterMatches(string $key, array $patterns): bool
    {
        $key = strtolower($key);
        foreach ($patterns as $pattern) {
            if (Str::is($pattern, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize query values before building canonical cache keys.
     */
    private function normalizeQueryValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $nestedValue) {
                $normalized[(string) $key] = $this->normalizeQueryValue($nestedValue);
            }

            ksort($normalized);

            return $normalized;
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return substr(trim((string) $value), 0, 512);
    }

    /**
     * Read a rendered HTML snapshot from project-local storage.
     */
    private function localRenderedPageSnapshot(string $languageCode, string $path, array $options = []): ?array
    {
        if (!(bool) $this->config->get('newtxt.store_rendered_pages', true) || !(bool) $this->config->get('newtxt.store_rendered_html', true)) {
            return null;
        }

        $siteId = $this->siteId();
        if ($siteId === '') {
            return null;
        }

        try {
            $snapshot = $this->snapshots->get(
                $siteId,
                $languageCode,
                (string) ($options['urlMode'] ?? $this->urlMode()),
                $path,
                (string) ($options['query'] ?? ''),
                $this->pageHashVersion(),
            );

            return is_array($snapshot) && $this->isRenderedPageReady($snapshot, $languageCode)
                ? $this->upgradeCachedLoader($snapshot, $languageCode, $path, $options)
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Reject translated snapshots whose frontend assets no longer match the
     * latest source response recorded by the host application.
     */
    private function renderedAssetsMatchRecordedSource(array $rendered, string $path, array $options): bool
    {
        $sourceAssetHash = $this->recordedSourceAssetHash($path, $options);
        if ($sourceAssetHash === null) {
            return true;
        }

        $renderedAssetHash = trim((string) ($rendered['assetHash'] ?? ''));
        if ($renderedAssetHash === '' && isset($rendered['html']) && is_string($rendered['html'])) {
            $renderedAssetHash = (string) ($this->hasher->assetHash($rendered['html']) ?? '');
        }

        return $renderedAssetHash !== '' && hash_equals($sourceAssetHash, $renderedAssetHash);
    }

    /**
     * Reject cached translations created from a different PHP-rendered response.
     */
    private function renderedSourceMatches(array $rendered, array $options): bool
    {
        $sourceHtml = $options['sourceHtmlSnapshot'] ?? null;
        $requestedMode = is_string($sourceHtml) && trim($sourceHtml) !== '' ? 'response' : 'crawler';
        $storedMode = trim((string) ($rendered['renderSourceMode'] ?? 'crawler'));
        if (!hash_equals($requestedMode, $storedMode)) {
            return false;
        }

        if ($requestedMode === 'crawler') {
            return true;
        }

        if (!is_string($sourceHtml) || trim($sourceHtml) === '') {
            return false;
        }

        $storedHash = trim((string) ($rendered['sourceHtmlHash'] ?? ''));
        if ($storedHash === '') {
            return false;
        }

        return hash_equals($this->hasher->htmlHash($sourceHtml), $storedHash);
    }

    /**
     * Read the current source-page asset fingerprint without loading source
     * HTML or exposing project-local storage paths.
     */
    private function recordedSourceAssetHash(string $path, array $options): ?string
    {
        $siteId = $this->siteId();
        if ($siteId === '') {
            return null;
        }

        try {
            $metadata = $this->snapshots->metadata(
                $siteId,
                $this->sourceLanguage(),
                (string) ($options['urlMode'] ?? $this->urlMode()),
                $path,
                (string) ($options['query'] ?? ''),
                $this->pageHashVersion(),
            );
        } catch (Throwable) {
            return null;
        }

        $assetHash = trim((string) ($metadata['assetHash'] ?? ''));

        return $assetHash !== '' ? $assetHash : null;
    }

    /**
     * Validate the minimum SSR contract for an indexable translated page.
     */
    private function hasIndexableTranslatedHtml(string $html, ?string $languageCode): bool
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return false;
        }

        $title = $document->getElementsByTagName('title')->item(0);
        if (!$title instanceof DOMElement || trim($title->textContent) === '') {
            return false;
        }

        $description = '';
        $canonicalUrl = null;
        $selfAlternate = false;
        foreach ($document->getElementsByTagName('meta') as $meta) {
            if ($meta instanceof DOMElement && strcasecmp($meta->getAttribute('name'), 'description') === 0) {
                $description = trim($meta->getAttribute('content'));
                break;
            }
        }
        if ($description === '') {
            return false;
        }

        $normalizedLanguage = $languageCode !== null ? $this->normalizeLanguageCode($languageCode) : null;
        foreach ($document->getElementsByTagName('link') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }

            $rel = strtolower(trim($link->getAttribute('rel')));
            if ($rel === 'canonical') {
                $canonicalUrl = $this->safeHttpUrl($link->getAttribute('href'));
            }

            if (
                $rel === 'alternate'
                && $normalizedLanguage !== null
                && strcasecmp($link->getAttribute('hreflang'), $normalizedLanguage) === 0
                && $this->safeHttpUrl($link->getAttribute('href')) !== null
            ) {
                $selfAlternate = true;
            }
        }
        if ($canonicalUrl === null || ($normalizedLanguage !== null && !$selfAlternate)) {
            return false;
        }

        if ($normalizedLanguage !== null) {
            $documentLanguage = $document->documentElement instanceof DOMElement
                ? $this->normalizeLanguageCode($document->documentElement->getAttribute('lang'))
                : '';
            if ($documentLanguage !== $normalizedLanguage) {
                return false;
            }

            if ((bool) $this->config->get('newtxt.require_translated_render_marker', true)) {
                if (!$document->documentElement instanceof DOMElement) {
                    return false;
                }

                $marker = strtolower(trim($document->documentElement->getAttribute('data-cservice-rendered')));
                $markerLanguage = $this->normalizeLanguageCode(
                    $document->documentElement->getAttribute('data-cservice-rendered-language'),
                );
                if ($marker !== 'translated-html' || $markerLanguage !== $normalizedLanguage) {
                    return false;
                }
            }
        }

        $heading = $document->getElementsByTagName('h1')->item(0);
        if (!$heading instanceof DOMElement || trim($heading->textContent) === '') {
            return false;
        }

        $main = $document->getElementsByTagName('main')->item(0);
        $content = $main instanceof DOMElement
            ? $main->textContent
            : ($document->getElementsByTagName('body')->item(0)?->textContent ?? '');

        $content = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        $length = function_exists('mb_strlen') ? mb_strlen($content) : strlen($content);

        return $length >= 10;
    }

    /**
     * Normalize paths before cache and API use.
     */
    private function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');

        return $path === '//' ? '/' : $path;
    }

    /**
     * Keep language codes lowercase and URL-safe.
     */
    private function normalizeLanguageCode(string $languageCode): string
    {
        return strtolower(trim($languageCode));
    }

    /**
     * Return the current page hash/cache version.
     */
    private function pageHashVersion(): string
    {
        $configured = trim((string) $this->config->get('newtxt.page_hash_version', self::RENDER_POLICY_VERSION));
        if ($configured === '' || $configured === self::RENDER_POLICY_VERSION) {
            return self::RENDER_POLICY_VERSION;
        }

        return self::RENDER_POLICY_VERSION . ':' . $configured;
    }

    /**
     * Return the configured site ID for API, cache, and artifact scope.
     */
    private function siteId(): string
    {
        $configured = trim((string) $this->config->get('newtxt.site_id', ''));
        if ($configured !== '') {
            return $configured;
        }

        return trim((string) Arr::get($this->accountSettings(), 'siteId', ''));
    }

    /**
     * Return the public dashboard key used for widget and public SEO endpoints.
     */
    private function publicKey(): string
    {
        return ConfigCredential::value($this->config->get('newtxt.public_key', ''));
    }

    private function apiKey(): string
    {
        return ConfigCredential::value($this->config->get('newtxt.api_key', ''));
    }

    private function privateKey(): string
    {
        return ConfigCredential::value($this->config->get('newtxt.private_key', ''));
    }

    /**
     * Return account source language with a local fallback.
     */
    public function sourceLanguage(): string
    {
        return $this->normalizeLanguageCode((string) $this->firstAccountValue([
            'sourceLanguageCode',
            'sourceLanguage',
            'site.sourceLanguage',
            'settings.sourceLanguage',
        ], $this->config->get('newtxt.source_language', 'en')));
    }

    /**
     * Return account URL mode with a local fallback.
     */
    private function urlMode(): string
    {
        $value = strtolower(trim((string) $this->firstAccountValue([
            'defaultUrlMode',
            'urlMode',
            'widgetSettings.defaultUrlMode',
            'settings.defaultUrlMode',
            'rendering.urlMode',
        ], $this->config->get('newtxt.url_mode', 'path'))));

        return in_array($value, ['path', 'subdomain'], true) ? $value : 'path';
    }

    private function normalizeUrlMode(mixed $value): ?string
    {
        $mode = strtolower(trim((string) $value));

        return in_array($mode, ['path', 'subdomain'], true) ? $mode : null;
    }

    /**
     * Return account widget navigation mode with a local fallback.
     */
    private function navigationMode(): string
    {
        $value = strtolower(trim((string) $this->firstAccountValue([
            'navigationMode',
            'widgetSettings.navigationMode',
            'settings.navigationMode',
            'widget.navigationMode',
        ], $this->config->get('newtxt.navigation_mode', 'redirect'))));

        return in_array($value, ['redirect', 'replace'], true) ? $value : 'redirect';
    }

    /**
     * Return account rendering mode with a local fallback.
     */
    private function translationMode(): string
    {
        $value = strtolower(trim((string) $this->firstAccountValue([
            'translationMode',
            'widgetSettings.translationMode',
            'settings.translationMode',
        ], 'seo')));

        return in_array($value, ['seo', 'client'], true) ? $value : 'seo';
    }

    /**
     * Return whether rendered translated pages should use local cache/artifacts.
     */
    private function cacheTranslatedPages(): bool
    {
        return $this->boolAccountValue(['cacheTranslatedPages', 'widgetSettings.cacheTranslatedPages', 'settings.cacheTranslatedPages'], true);
    }

    /**
     * Return whether unavailable translated pages may be removed from sitemap output automatically.
     */
    private function autoRemoveUnavailableSitemapPages(): bool
    {
        return $this->boolAccountValue([
            'autoRemoveUnavailableSitemapPages',
            'widgetSettings.autoRemoveUnavailableSitemapPages',
            'settings.autoRemoveUnavailableSitemapPages',
        ], false);
    }

    /**
     * Return true when rendered HTML came from local project storage.
     */
    private function isLocalRenderedPage(array $rendered): bool
    {
        return in_array($rendered['cacheSource'] ?? null, ['local-snapshot', 'laravel-cache'], true)
            || ($rendered['fromLocalSnapshot'] ?? false) === true
            || ($rendered['fromLocalCache'] ?? false) === true;
    }

    /**
     * Return whether account settings allow public translation surfaces.
     */
    private function widgetEnabled(): bool
    {
        return $this->boolAccountValue(['widgetEnabled', 'widgetSettings.enabled', 'settings.enabled'], true);
    }

    /**
     * Return whether local SEO metadata injection is enabled.
     */
    private function injectSeoMetadata(): bool
    {
        return $this->boolAccountValue(['injectSeoMetadata', 'settings.injectSeoMetadata'], (bool) $this->config->get('newtxt.inject_seo_metadata', true));
    }

    /**
     * Return account robots metadata with a local fallback.
     */
    private function seoRobots(): string
    {
        $value = trim((string) $this->firstAccountValue([
            'seoRobots',
            'settings.seoRobots',
            'rendering.seoRobots',
        ], $this->config->get('newtxt.seo_robots', 'index,follow')));

        return $value !== '' ? $value : 'index,follow';
    }

    /**
     * Return configured target languages as normalized codes.
     */
    public function targetLanguages(): array
    {
        $accountKeys = [
            'targetLanguages',
            'site.targetLanguages',
            'languages',
            'settings.targetLanguages',
        ];

        $settings = $this->accountSettings();
        foreach ($accountKeys as $key) {
            if (Arr::has($settings, $key)) {
                return $this->normalizeLanguageList(Arr::get($settings, $key), true);
            }
        }

        return $this->normalizeLanguageList($this->config->get('newtxt.target_languages', []));
    }

    /**
     * Normalize language candidates for sitemap output.
     *
     * @return list<string>
     */
    private function sitemapLanguages(mixed $languages = null): array
    {
        $sourceLanguage = $this->sourceLanguage();

        return collect($this->normalizeLanguageList($languages ?? $this->targetLanguages(), true))
            ->filter(fn (string $language): bool => $language !== $sourceLanguage)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Return the first non-empty value from account settings.
     */
    private function firstAccountValue(array $keys, mixed $default = null): mixed
    {
        $settings = $this->accountSettings();
        foreach ($keys as $key) {
            $value = Arr::get($settings, $key);
            if ($value !== null && $value !== '') {
                return $value;
            }
        }

        return $default;
    }

    /**
     * Return a boolean account setting with strict fallback behavior.
     */
    private function boolAccountValue(array $keys, bool $default): bool
    {
        $value = $this->firstAccountValue($keys, null);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /**
     * Normalize string, CSV, or API object language lists.
     */
    private function normalizeLanguageList(mixed $languages, bool $excludeDefault = false): array
    {
        if (is_string($languages)) {
            $languages = explode(',', $languages);
        }

        return collect(Arr::wrap($languages))
            ->map(function ($language) use ($excludeDefault) {
                if (is_array($language)) {
                    if ($excludeDefault && filter_var($language['isDefault'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true) {
                        return null;
                    }

                    foreach ([
                        'active',
                        'available',
                        'configured',
                        'enabled',
                        'isActive',
                        'isAvailable',
                        'isConfigured',
                        'isEnabled',
                        'isPublished',
                        'isRoutable',
                        'published',
                        'routable',
                    ] as $flag) {
                        if (array_key_exists($flag, $language) && filter_var($language[$flag], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === false) {
                            return null;
                        }
                    }

                    foreach (['deleted', 'disabled', 'isDeleted', 'isDisabled', 'isPaused', 'paused'] as $flag) {
                        if (filter_var($language[$flag] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true) {
                            return null;
                        }
                    }

                    $status = strtolower(trim((string) ($language['status'] ?? $language['translationStatus'] ?? $language['state'] ?? '')));
                    if (in_array($status, ['archived', 'blocked', 'deleted', 'disabled', 'error', 'failed', 'inactive', 'paused', 'unavailable'], true)) {
                        return null;
                    }

                    return $language['languageCode'] ?? $language['code'] ?? null;
                }

                return $language;
            })
            ->map(fn ($language) => strtolower(trim((string) $language)))
            ->filter(fn ($language) => preg_match('/^[a-z0-9_-]{2,20}$/', $language) === 1)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function normalizeSitemapSiteUrl(mixed $siteUrl): ?string
    {
        $siteUrl = trim((string) $siteUrl);
        if ($siteUrl === '') {
            return null;
        }

        $parts = parse_url($siteUrl);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';

        return "{$scheme}://{$host}{$port}";
    }

    private function localizedSitemapUrl(string $siteUrl, string $path, string $languageCode, string $urlMode, string $query = ''): string
    {
        $baseUrl = $urlMode === 'subdomain'
            ? $this->languageSubdomainSiteUrl($siteUrl, $languageCode)
            : $siteUrl;
        $localizedPath = $urlMode === 'subdomain'
            ? $this->normalizePath($path)
            : $this->localizedPath($path, $languageCode);
        $url = rtrim($baseUrl, '/') . $localizedPath;

        return $query !== '' ? "{$url}?{$query}" : $url;
    }

    private function sourcePageUrl(string $path, array $options = []): ?string
    {
        $siteUrl = $this->normalizeSitemapSiteUrl($options['siteUrl'] ?? $this->config->get('app.url'));
        if ($siteUrl === null) {
            return null;
        }

        $query = ltrim(trim((string) ($options['query'] ?? '')), '?');
        $url = rtrim($siteUrl, '/') . $this->normalizePath($path);

        return $query !== '' ? "{$url}?{$query}" : $url;
    }

    private function localizedPageUrl(string $path, string $languageCode, string $urlMode, array $options = []): ?string
    {
        $siteUrl = $this->normalizeSitemapSiteUrl($options['siteUrl'] ?? $this->config->get('app.url'));
        if ($siteUrl === null) {
            return null;
        }

        return $this->localizedSitemapUrl($siteUrl, $path, $languageCode, $urlMode, (string) ($options['query'] ?? ''));
    }

    private function localizedPath(string $path, string $languageCode): string
    {
        $path = $this->normalizePath($path);

        return '/' . trim($languageCode, '/') . ($path === '/' ? '' : $path);
    }

    /**
     * Build a normalized path for an application redirect in the selected URL mode.
     */
    public function localizedRedirectPath(string $path, string $languageCode, string $urlMode = 'path'): string
    {
        $path = $this->normalizePath($path);
        $languageCode = $this->normalizeLanguageCode($languageCode);

        if (preg_match('/^[a-z]{2}(?:-[a-z0-9]{2,8})?$/', $languageCode) !== 1) {
            return $path;
        }

        return $this->normalizeUrlMode($urlMode) === 'subdomain'
            ? $path
            : $this->localizedPath($path, $languageCode);
    }

    /**
     * Build an absolute localized URL without duplicating URL-mode logic in host applications.
     */
    public function localizedUrl(
        string $path,
        string $languageCode,
        ?string $siteUrl = null,
        ?string $urlMode = null,
    ): ?string {
        $languageCode = $this->normalizeLanguageCode($languageCode);
        if (preg_match('/^[a-z]{2}(?:-[a-z0-9]{2,8})?$/', $languageCode) !== 1) {
            return null;
        }

        return $this->localizedPageUrl($path, $languageCode, $urlMode ?? $this->urlMode(), [
            'siteUrl' => $siteUrl ?? $this->config->get('app.url'),
        ]);
    }

    private function languageSubdomainSiteUrl(string $siteUrl, string $languageCode): string
    {
        $parts = parse_url($siteUrl);
        if (!is_array($parts)) {
            return $siteUrl;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return $siteUrl;
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';

        return "{$scheme}://{$languageCode}.{$host}{$port}";
    }

    private function sitemapEntryPath(array $entry): ?string
    {
        $loc = trim((string) ($entry['loc'] ?? ''));
        if ($loc === '') {
            return null;
        }

        $query = parse_url($loc, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            return null;
        }

        $path = parse_url($loc, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        if ($this->hasUnsafeUrlPart($path)) {
            return null;
        }

        return $this->normalizePath($path);
    }

    private function isSitemapEntryAllowed(array $entry): bool
    {
        $path = $this->sitemapEntryPath($entry);
        return $path === null || !$this->isExplicitlyExcludedFromSitemap($path);
    }

    private function isSitemapRuntimePathAllowed(string $path): bool
    {
        $path = $this->normalizePath($path);
        $normalized = strtolower(ltrim($path, '/'));
        $patterns = (array) $this->config->get('newtxt.excluded_paths', [
            'admin*',
            'api*',
            'auth*',
            'login',
            'logout',
            'register',
            'account*',
            'dashboard*',
            'checkout*',
            'billing*',
            'webhooks*',
        ]);

        foreach ($patterns as $pattern) {
            if (Str::is(strtolower(ltrim((string) $pattern, '/')), $normalized)) {
                return false;
            }
        }

        return true;
    }

    private function isExplicitlyExcludedFromSitemap(string $path): bool
    {
        $path = $this->normalizePath($path);
        $rule = $this->pageRules()[$path] ?? null;

        return is_array($rule) && filter_var($rule['isExcludedFromSitemap'] ?? false, FILTER_VALIDATE_BOOL) === true;
    }

    /**
     * Return account-managed page rules keyed by normalized source path.
     *
     * @return array<string,array{isExcludedFromSitemap:bool,redirectTargetUrl:?string,disableContentRefresh:bool}>
     */
    private function pageRules(): array
    {
        $settings = $this->accountSettings();
        $rules = Arr::get($settings, 'pageRules', []);
        if (!is_array($rules)) {
            return [];
        }

        $normalizedRules = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $path = $this->normalizePath((string) ($rule['path'] ?? ''));
            $normalizedRules[$path] = [
                'isExcludedFromSitemap' => filter_var($rule['isExcludedFromSitemap'] ?? false, FILTER_VALIDATE_BOOL),
                'redirectTargetUrl' => isset($rule['redirectTargetUrl']) ? trim((string) $rule['redirectTargetUrl']) : null,
                'disableContentRefresh' => filter_var($rule['disableContentRefresh'] ?? false, FILTER_VALIDATE_BOOL),
            ];
        }

        return $normalizedRules;
    }

    private function sitemapLastModified(mixed $value): string
    {
        $timestamp = is_string($value) && trim($value) !== '' ? strtotime($value) : false;

        return gmdate('c', $timestamp !== false ? $timestamp : time());
    }

    private function hasUnsafeUrlPart(string $value): bool
    {
        return preg_match('/[\r\n#]/', $value) === 1;
    }

    /**
     * Accept only absolute HTTP(S) URLs for generated SEO metadata.
     */
    private function safeHttpUrl(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $scheme = parse_url($value, PHP_URL_SCHEME);
        if (!in_array(strtolower((string) $scheme), ['http', 'https'], true)) {
            return null;
        }

        $host = parse_url($value, PHP_URL_HOST);
        if (!is_string($host) || trim($host) === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
    }

    /**
     * Render safe HTML attributes for the script tag.
     */
    private function htmlAttributes(array $attributes): string
    {
        return collect($attributes)
            ->filter(fn ($value) => $value !== null && $value !== false && $value !== '')
            ->map(function ($value, string $key) {
                if ($value === true) {
                    return e($key);
                }

                return e(Str::kebab($key)) . '="' . e((string) $value) . '"';
            })
            ->implode(' ');
    }
}
