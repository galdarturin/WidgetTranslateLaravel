<?php

$translateSeoEnv = static fn (string $key, mixed $default = null): mixed =>
    env('TRANSLATESEO_' . $key, env('NEWTXT_' . $key, $default));

return [
    /*
    |--------------------------------------------------------------------------
    | Integration Switch
    |--------------------------------------------------------------------------
    |
    | This flag lets operators disable the package without removing the
    | middleware, Blade directive, or scheduled commands from the application.
    |
    */
    'enabled' => $translateSeoEnv('ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | TranslateSEO Site Identity
    |--------------------------------------------------------------------------
    |
    | Values in this section are created in the customer dashboard. The public
    | key may be rendered into the widget script tag. The API key is sent only
    | on authenticated server-side requests, and the private key is used only to
    | sign those requests.
    |
    */
    'site_id' => null,
    'public_key' => $translateSeoEnv('PUBLIC_KEY', $translateSeoEnv('WIDGET_KEY')),
    'api_key' => $translateSeoEnv('API_KEY'),
    'private_key' => $translateSeoEnv('PRIVATE_KEY'),
    'request_timeout' => $translateSeoEnv('REQUEST_TIMEOUT', 20),
    'prewarm_render_timeout' => $translateSeoEnv('PREWARM_RENDER_TIMEOUT', 180),

    /*
    |--------------------------------------------------------------------------
    | Source HTML Strategy
    |--------------------------------------------------------------------------
    |
    | The crawler mode preserves TranslateSEO's HTTP/Playwright source snapshots and
    | is required for client-rendered JavaScript applications. The response
    | mode submits the completed public Laravel response and avoids a separate
    | browser-rendering process for server-rendered PHP pages.
    |
    */
    'render_source_mode' => $translateSeoEnv('RENDER_SOURCE_MODE', 'crawler'),

    /*
    |--------------------------------------------------------------------------
    | TranslateSEO API
    |--------------------------------------------------------------------------
    |
    | These URLs are owned by the package because every customer installation
    | talks to the same TranslateSEO API and CDN. Override them only in tests or
    | private deployments by publishing this config file.
    |
    */
    'widget_loader_url' => 'https://cdn.translateseo.com/widget/v1/loader.js',

    /*
    |--------------------------------------------------------------------------
    | Account Settings Cache
    |--------------------------------------------------------------------------
    |
    | Languages, URL mode, rendered-page cache policy, and related product
    | behavior are read from the customer's TranslateSEO account by site keys.
    |
    */
    'account_settings_cache_ttl' => 300,
    'account_settings_cache_prefix' => 'newtxt:account-settings',

    /*
    |--------------------------------------------------------------------------
    | Widget Runtime
    |--------------------------------------------------------------------------
    |
    | The package owns widget rendering for Laravel sites. Customers using this
    | package must not paste the standalone JavaScript snippet separately.
    |
    */
    'widget_container_id' => 'language-widget-slot',
    'protect_form_controls' => true,
    'navigation_mode' => 'redirect',
    'url_mode' => 'path',
    'request_language_attributes' => [
        'newtxt_language_code',
    ],
    'response_content_language_attributes' => [],
    'route_public_domain' => $translateSeoEnv('ROUTE_PUBLIC_DOMAIN', $translateSeoEnv('SITE_HOST')),
    'route_reserved_prefixes' => [
        '_debugbar',
        'admin',
        'app',
        'apps',
        'api',
        'broadcasting',
        'translateseo',
        'newtxt',
        'robots.txt',
        'sanctum',
        'site-sitemap.xml',
        'sitemap.xml',
        'translate-sitemap.xml',
        'up',
    ],

    /*
    |--------------------------------------------------------------------------
    | Local Rendered HTML Cache
    |--------------------------------------------------------------------------
    |
    | Store translated HTML in the configured Laravel cache store so repeat
    | visitors and crawlers can be served without a remote render request.
    |
    */
    'cache_store' => null,
    'cache_ttl' => 86400,
    'cache_prefix' => 'newtxt:rendered-pages',
    'refresh_rendered_pages_after_local_hit' => true,
    'rendered_page_refresh_ttl' => 300,
    'ignored_rendered_page_query_parameters' => [
        'utm',
        'utm_*',
        'gclid',
        'gbraid',
        'wbraid',
        'fbclid',
        'msclkid',
        'yclid',
        '_gl',
        '_ga',
        'ref',
        'ref_src',
    ],
    'rendered_page_query_parameters' => [],
    'reject_unsupported_rendered_page_queries' => true,
    'max_rendered_page_query_parameters' => 20,
    'max_rendered_page_query_length' => 1024,

    /*
    |--------------------------------------------------------------------------
    | Project-Local Translation Artifacts
    |--------------------------------------------------------------------------
    |
    | The package stores public-page artifacts under storage/app/newtxt by
    | default. These files support fast language switching, local debugging, and
    | deterministic invalidation without committing generated content.
    |
    */
    'storage_path' => storage_path('app/newtxt'),
    'store_hashed_translations' => true,
    'store_rendered_pages' => true,
    'store_rendered_html' => true,
    'store_source_page_hashes' => true,
    'store_source_html' => false,
    'sync_hashed_translations_on_render' => true,
    'sync_hashed_translations_after_response' => true,
    'sync_hashed_translations_on_prewarm' => true,
    'page_hash_version' => 'newtxt-laravel-v6-translateseo',
    'require_translated_render_marker' => true,

    /*
    |--------------------------------------------------------------------------
    | Translated Page Sitemap
    |--------------------------------------------------------------------------
    |
    | Ready translated page snapshots are published from a dedicated sitemap
    | on the customer site. The generated XML is stored below storage_path and
    | refreshed after successful renders and on public sitemap requests.
    |
    */
    'sitemap_enabled' => true,
    'sitemap_path' => '/translate-sitemap.xml',
    'sitemap_site_url' => null,
    'sitemap_include_query_strings' => false,
    'sitemap_preserve_existing' => true,
    'sitemap_max_urls' => 50000,
    'sitemap_max_bytes' => 50000000,
    'sitemap_http_cache_ttl' => 300,
    'sitemap_service_sync_enabled' => true,
    'sitemap_service_sync_ttl' => 300,
    'sitemap_service_sync_max_urls' => 5000,
    'sitemap_service_sync_cache_prefix' => 'newtxt:sitemap-publications',
    'sitemap_middleware' => [],
    'sitemap_path_policy' => null,

    /*
    |--------------------------------------------------------------------------
    | SEO Metadata Injection
    |--------------------------------------------------------------------------
    |
    | Rendered translated HTML returned by TranslateSEO is already SEO-aware. The
    | Laravel package still performs a local pass so canonical, Open Graph, and
    | robots tags remain present when cached or stored inside the project.
    |
    */
    'inject_seo_metadata' => true,
    'seo_robots' => 'index,follow',
    'incomplete_seo_robots' => 'noindex,follow',

    /*
    |--------------------------------------------------------------------------
    | Signed Service Callback
    |--------------------------------------------------------------------------
    |
    | The callback route is an optional server-to-server control channel used by
    | TranslateSEO to ask the Laravel app to clear local cache, prewarm rendered
    | pages, or sync local translation artifacts. Keep it disabled unless a
    | strong shared secret is configured in the deployment secret manager.
    |
    */
    'callback_enabled' => $translateSeoEnv('CALLBACK_ENABLED', false),
    'callback_path' => $translateSeoEnv('CALLBACK_PATH', '/translateseo/callback'),
    'callback_secret' => $translateSeoEnv('CALLBACK_SECRET', $translateSeoEnv('PRIVATE_KEY')),
    'callback_signature_header' => 'X-TranslateSEO-Signature',
    'callback_timestamp_header' => 'X-TranslateSEO-Timestamp',
    'callback_tolerance_seconds' => 300,
    'callback_replay_protection' => true,
    'callback_replay_cache_prefix' => 'newtxt:callback-replay',
    'callback_cache_store' => null,
    'callback_allowed_actions' => ['health.check', 'cache.clear', 'page.prewarm', 'translations.sync'],
    'callback_middleware' => ['throttle:30,1'],

    /*
    |--------------------------------------------------------------------------
    | Public Route Safety
    |--------------------------------------------------------------------------
    |
    | Middleware should run only on public HTML pages. These defaults exclude
    | private or non-page surfaces even when the middleware is registered widely.
    |
    */
    'excluded_paths' => [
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
    ],

    /*
    |--------------------------------------------------------------------------
    | Supported Target Languages
    |--------------------------------------------------------------------------
    |
    | These values are local fallbacks only. Normal installations read source
    | and target languages from the customer's TranslateSEO account settings.
    |
    */
    'source_language' => $translateSeoEnv('SOURCE_LANGUAGE', 'en'),
    'target_languages' => array_values(array_filter(array_map(
        static fn (string $language): string => strtolower(trim($language)),
        explode(',', (string) $translateSeoEnv('PATH_LANGUAGES', '')),
    ))),
];
