# TranslateSEO Translate Laravel Integration

The Laravel package is the server-side TranslateSEO integration path. A Laravel site installs this package instead of the standalone JavaScript snippet.

## Responsibilities

- Treat the Laravel application as an unprepared host that should not build a
  separate translation subsystem.
- Render the language switcher from Laravel with `@newtxtWidget()`.
- Call the TranslateSEO API from the server with dashboard-issued API, public, and private keys.
- Read languages, URL mode, rendering mode, and rendered-page cache policy from the TranslateSEO account.
- Serve translated public HTML through `newtxt.render` middleware.
- Store API-rendered translated HTML in the configured Laravel cache store.
- Store API-provided source-text hash translations under the project storage directory.
- Store rendered page hashes and optional HTML snapshots for deterministic local invalidation.
- Inject canonical, hreflang, robots, Open Graph, Twitter, description, and table-of-contents metadata into public source and rendered translated HTML.
- Offer optional Artisan tools for local cache hydration and translation artifact sync.
- Read public sitemap URLs only when they already exist and are useful for local prewarm.
- Build translated sitemap entries from application-provided source sitemap entries without requiring a custom sitemap implementation.
- Include local rendered page snapshots in translated sitemap output when available.
- Publish ready translated page URLs from `/translate-sitemap.xml` and keep a local XML artifact under project storage.
- Keep crawling, discovery tools, AI translation, and translation orchestration inside the TranslateSEO service.
- Keep private routes, account pages, checkout pages, APIs, and webhooks out of translation middleware.

## Integration Model

TranslateSEO treats the Laravel application as an unprepared host. The host should not
need to build language routing, translation queues, crawler jobs, SEO translation
pipelines, or editor tooling only to become translatable.

This package is the Laravel edge for TranslateSEO:

- It renders the widget, signs server-side requests, protects private routes,
  serves translated public HTML, and keeps local cache/artifact adapters small.
- It sends heavy work to the TranslateSEO API, including rendered page generation,
  page translation lookup, account settings, and cache orchestration.
- It uses local source paths, public HTML responses, existing sitemap entries,
  and optional signed callbacks only as integration inputs for NewTXT-owned
  tools.

If a customer site has no sitemap, no translation tables, and no custom
multilingual code, that is a valid installation target. Do not add those systems
to the customer app just for this package.

## Release 1.18.0: TranslateSEO migration

The API and widget use the new TranslateSEO domain. Published configs that still
reference the exact managed legacy CDN origin are upgraded when rendering the
widget; custom endpoints are preserved. Runtime snapshot policy v6 prevents old
rendered HTML from bypassing the updated widget. Package names, namespaces,
configuration keys, callback paths and signature headers remain compatible.

Deploy the service and verify the new API/CDN first, then publish Git tag
`v1.18.0` and update installed applications. Add the new CDN/API origins to the
host application's CSP before upgrading. Keep the legacy service endpoints
available for installations that have not upgraded. No existing environment
values or host-published config files are overwritten by the package.

## Install

```bash
composer require newtxt/newtxt-translate
php artisan vendor:publish --tag=newtxt-config
```

To target the Laravel 13-compatible v1.18 release line explicitly:

```bash
composer require newtxt/newtxt-translate:^1.18 -W
```

## Compatibility

| Package line | Laravel | PHP |
| --- | --- | --- |
| `^1.15` | 10, 11, 12, 13 | 8.2 or newer, subject to the selected Laravel version |
| `^1.14` | 10, 11, 12 | 8.2 or newer |

CI validates fresh installs on Laravel 12 and 13. Laravel 10 and 11 remain in
the package constraints for existing applications, but Composer currently
blocks fresh resolution of their available framework releases because of
upstream security advisories. Upgrade maintained applications to Laravel 12 or
13 instead of disabling Composer security blocking.

## Composer Distribution

`composer require newtxt/newtxt-translate` works for customer projects only after the package is available through Composer package discovery.

The Composer package name is `newtxt/newtxt-translate`. Packagist package names require the `vendor/project` format, so `newtxt-translate` is used as the project segment under the `newtxt` vendor.

Public release options:

- Publish the package source repository as `https://github.com/galdarturin/WidgetTranslateLaravel`.
- Submit the repository to Packagist under the `newtxt/newtxt-translate` package name.
- Tag stable releases in the source repository, for example `v1.0.0`, so Composer can resolve installable versions.
- Make sure the Packagist account can publish packages under the protected `newtxt` vendor name.

Do not add a manual `version` field to `composer.json` for normal VCS releases. Composer reads installable versions from Git branches and tags.

Changes pushed to `main` update the `dev-main` package reference after Packagist refreshes its metadata, but customer applications only receive those changes after running `composer update newtxt/newtxt-translate` and deploying the updated lock file. Stable customer installs require a semantic version tag such as `v1.0.1`, `v1.1.0`, or `v2.0.0`.

Private or early-access release options:

- Use Private Packagist or another authenticated Composer repository.
- Configure the customer Laravel app with a VCS repository before running `composer require`:

```bash
composer config repositories.newtxt vcs https://github.com/galdarturin/WidgetTranslateLaravel.git
composer require newtxt/newtxt-translate
```

Packagist API tokens are deployment credentials. Do not commit them, add them to `composer.json`, place them in this package, or expose them to customer applications. Use them only in Packagist/GitHub webhook configuration or trusted CI secrets when package updates need to be triggered automatically.

## Environment

The API and CDN URLs are owned by the package because all customer installs use the same TranslateSEO infrastructure. Customers only need the keys generated in the TranslateSEO dashboard:

```dotenv
NEWTXT_ENABLED=true
NEWTXT_PUBLIC_KEY=replace-with-dashboard-public-key
NEWTXT_API_KEY=replace-with-dashboard-api-key
NEWTXT_PRIVATE_KEY=replace-with-dashboard-private-key
NEWTXT_CALLBACK_ENABLED=false
NEWTXT_ROUTE_PUBLIC_DOMAIN=www.example.com
NEWTXT_RENDER_SOURCE_MODE=crawler
NEWTXT_SOURCE_LANGUAGE=en
NEWTXT_PATH_LANGUAGES=de,fr,es
```

`NEWTXT_PUBLIC_KEY` is safe to render into the widget script tag. `NEWTXT_API_KEY`, `NEWTXT_PRIVATE_KEY`, and `NEWTXT_CALLBACK_SECRET` are server-only. The API key is sent only on signed server-side integration requests. The private key signs those requests and is never sent as a header value. Do not render server-only keys into Blade, JavaScript, logs, or cached HTML.

Template values such as `placeholder-*` or `replace-with-*` are treated as unset by the package. Applications should not add their own credential sanitizers around TranslateSEO config values.

Source language, target languages, URL mode, widget rendering mode, SEO mode, and translated-page cache policy are read from the customer's TranslateSEO account. Do not duplicate those values in application `.env` files.

`NEWTXT_RENDER_SOURCE_MODE` selects where translated-page source HTML comes from. Keep the default `crawler` mode for JavaScript applications whose complete DOM is produced by TranslateSEO's existing HTTP/Playwright process. Set it to `response` for server-rendered PHP/Laravel pages so `newtxt.render` submits the completed public application response and creates the translated cache without launching a separate browser-rendering process. The mode is explicit because a JavaScript application shell can be valid HTML while still missing its runtime content.

In `response` mode, the package masks CSP `nonce` attributes, Laravel `_token`
form values, and `csrf-token` metadata before hashing or sending source HTML to
TranslateSEO. Cached translated HTML is hydrated with the current response values
before delivery. Request-specific security values therefore remain private and
do not invalidate otherwise identical translated-page cache entries.

## Route Middleware

Attach the middleware only to public cacheable HTML routes:

```php
Route::middleware(['web', 'newtxt.render'])->group(function () {
    Route::view('/about', 'pages.about');
    Route::view('/pricing', 'pages.pricing');
});
```

Do not attach it to admin, auth, account, checkout, billing, API, or webhook routes.

Applications that use language prefixes or language subdomains can register the
package route resolver before their route and SEO middleware:

```php
$middleware->prepend([
    \Newtxt\Laravel\Http\Middleware\ResolveNewtxtLanguageRoute::class,
]);
```

The resolver rewrites localized URLs to source application routes and exposes
the trusted `newtxt_language_code` and `newtxt_url_mode` request attributes.
It also rewrites localized state-changing routes without translating their
responses, so forms can keep the language prefix while Laravel still performs
its normal CSRF, authentication, authorization, and validation checks.
Set `route_public_domain` when `app.url` does not identify the shared base domain.
The same value restricts the package-owned translated sitemap to the public
website host so it is not exposed on administration or API domains.

If the host application rewrites localized routes before route middleware runs,
the middleware can read the language from configured request attributes while
using the current request path as the source path. The default allow-list is:

```php
'request_language_attributes' => [
    'newtxt_language_code',
    'widget_language_prefix',
    'widget_language_subdomain',
],
```

Server-rendered applications can own content that is already written in the
requested language. In `response` mode, set `Content-Language` on that response,
or expose a trusted internal request attribute through the published config:

```php
'response_content_language_attributes' => [
    'content_locale',
],
```

When the declared language matches the requested target language, the package
preserves the application response and does not send it to the translation API.

## Widget Rendering

Render the switcher from the Laravel layout:

```blade
@newtxtWidget()
```

Hosts that activate optional scripts through a consent manager can pass the
execution policy directly to the directive. The same `type`, CSP `nonce`, and
consent attributes are applied to the form-control protection script and the
external loader so neither script runs before activation:

```blade
@newtxtWidget([
    'type' => 'text/plain',
    'nonce' => $cspNonce,
    'data-consent-script' => true,
    'data-functional-provider' => 'newtxt',
])
```

Do not paste the standalone JavaScript snippet when this package is installed. The package renders the shared widget runtime under Laravel control.
It also protects form controls and editable elements from automatic translation by default. Set `newtxt.protect_form_controls` to `false` only when the host application intentionally owns that behavior.

## Prewarm

```bash
php artisan newtxt:prewarm --language=fr --path=/
php artisan newtxt:prewarm --language=fr --sitemap=https://example.com/sitemap.xml
php artisan newtxt:prewarm --force --refresh-source --sitemap=https://example.com/sitemap.xml
```

Prewarm is optional local cache hydration. It is not a crawler and it is not a
translation engine. Use it when the application already has known public paths,
an existing public sitemap, or a deploy workflow that benefits from warmed local
HTML cache entries.

`--force` bypasses rendered HTML caches without repeatedly ingesting the origin
page. Add `--refresh-source` during a controlled deployment when the source HTML
must be fetched again; the command refreshes each source path once before
rendering all selected target languages.

When `sync_hashed_translations_on_prewarm` is enabled in the published package config, prewarm also syncs translated nodes into the local hashed translation store. If no `--language` option is passed, the command uses target languages from the TranslateSEO account.

The command exits with a non-zero status when any requested page is skipped or
fails to render. External translation and deployment services can therefore
treat a partial prewarm as incomplete without adding application-owned wrapper
scripts.

Rendered HTML is stored in the Laravel cache store and as a project-local HTML snapshot. If the Laravel cache entry is missing later, the middleware rehydrates it from `storage/app/newtxt` before making a remote render request.

In `response` source mode, `newtxt.render` executes the public Laravel route first and captures its successful anonymous HTML response. The package sends that HTML through the signed server-to-server render contract, replaces only the response body with complete translated HTML, and preserves application response headers. The source response hash is stored with the translated artifact, so unchanged pages use the cached translation while source-content changes invalidate and rebuild only that page. This path does not start a browser or a second SSR process. Authenticated, non-GET, non-HTML, non-200, and excluded responses are never submitted as translation sources.

In the default `crawler` source mode, translated requests keep the previous behavior: the package asks TranslateSEO for HTML created from the scanner snapshot and does not execute a client-rendered application route when a ready translation is available. This preserves full Playwright-rendered DOM content for Vue, React, Inertia, and other JavaScript-driven sites instead of replacing it with an incomplete application shell.

## Health Check

Run `php artisan newtxt:health` after installation or deployment. The command
checks package enablement, credential presence, `newtxt.render` attachment,
sitemap route registration, local storage writability, account SEO mode, target
languages, and API reachability without printing credential values. Use
`--json` for deployment health checks.

Sitemap prewarm accepts only public `http` and `https` URLs and blocks localhost, private IP, and reserved IP targets. The package does not crawl websites or generate translations by itself; it uses sitemap URLs only to collect source paths and then calls the TranslateSEO API for rendered pages and translated nodes. If the host does not already expose a sitemap, use request-time rendering, TranslateSEO dashboard discovery, or signed service callbacks instead of building a custom sitemap solely for this integration.

The hosted widget runtime keeps dynamic text translation and image text translation on separate request paths. Dynamic page text is prioritized first; image text translation remains a heavier TranslateSEO/CDN flow and starts after the text translation queue settles.

## Hashed Translation Store

```bash
php artisan newtxt:translations-sync --language=fr --path=/about
```

The package stores reusable translated fragments by source-text hash:

```text
storage/app/newtxt/translations/{siteId}/{languageCode}/{sourceHash}.json
```

Each entry includes `sourceHash`, `translationHash`, `sourceText`, `translatedText`, node metadata, and timestamps. Application code can read these entries through the facade:

```php
use Newtxt\Laravel\Facades\Newtxt;

$entry = Newtxt::hashedTranslation('fr', 'Source text');
Newtxt::putHashedTranslation('fr', 'Source text', 'Translated text', ['source' => 'manual']);
```

Manual writes are intended for controlled migrations, tests, or support tooling.
Normal customer installations should populate this store from TranslateSEO API
responses through `newtxt:prewarm`, `newtxt:translations-sync`, middleware
rendering, or signed service callbacks.

When `sync_hashed_translations_on_render` is enabled, every successful remote
translated page render also performs a best-effort node sync into this store.
If the sync endpoint is unavailable, the translated HTML response still succeeds
and the artifact sync can be retried later with `newtxt:translations-sync` or
`newtxt:prewarm`.

## Rendered Page Snapshots

Translated renders are hashed after the local SEO pass. The package writes metadata and optional HTML snapshots under:

```text
storage/app/newtxt/pages/{siteId}/{languageCode}/{pageHash}.json
storage/app/newtxt/pages/{siteId}/{languageCode}/{pageHash}.html
storage/app/newtxt/pages/{siteId}/{languageCode}/indexes/{lookupHash}.json
```

`pageHash` includes the package hash version, site ID, language, URL mode, source path, and normalized HTML hash. `lookupHash` includes the site ID, language, URL mode, source path, query string, and page hash version so translated requests can be served from local storage immediately after prewarm. Bump `page_hash_version` in the published package config when the application needs to invalidate old page artifacts after a rendering policy change.

For source pages, the middleware can record the Laravel-rendered source HTML response hash when `store_source_page_hashes` is enabled in the published package config. This snapshot is captured before the local SEO pass so generated head tags do not become translation source content. Full source HTML is stored locally only when `store_source_html` is enabled. In `response` source mode, request-time translated routes submit the same public HTML to the signed TranslateSEO render endpoint without writing that source HTML to local storage by default. Mark any public subtree that must not be read, stored, or translated with `data-cservice-ignore`.

The package render policy is `newtxt-laravel-v5-runtime-rendering`. This version invalidates snapshots created before request-specific CSP and CSRF values were masked, normalized, and rehydrated around the translated response cache. A published `page_hash_version` remains an application-controlled suffix for additional invalidation, so an older published value cannot bypass the package render-policy version.

Applications provide their source sitemap entries and let the package build the translated sitemap output:

```php
$entries = Newtxt::sitemapEntries($sourceEntries, 'https://example.com', ['urlMode' => 'path']);
```

The package reads target languages from TranslateSEO account settings or local fallback config, but publishes a translated sitemap location only after either the service or the package has stored complete rendered HTML for that language and path. By default, existing ready URLs are not removed from sitemap output just because widget translation is later disabled, a target language is disabled, or a path is excluded from widget runtime. TranslateSEO dashboard users can opt in to automatic sitemap cleanup for unavailable translated pages. Explicit page-level "remove from sitemap" rules always apply. Query-string snapshots, snapshots without stored HTML, and incomplete or older-version local snapshots are excluded.

## Translated Page Sitemap

The package exposes a dedicated public sitemap on the customer domain:

```text
https://example.com/translate-sitemap.xml
```

The XML is regenerated after a complete translated page snapshot is stored and whenever the public sitemap is requested. By default, the package also reads the signed TranslateSEO publication manifest and immediately includes service-rendered pages that have not been requested through the Laravel application yet. This does not start a crawler, SSR process, or translation provider call during the sitemap request: the service manifest contains only URLs already backed by complete rendered HTML cache. Refreshes preserve previously written sitemap URLs by default, so a temporary empty snapshot set during deployment or account-settings downtime does not clear already published translated URLs. Set `sitemap_service_sync_enabled` to `false` only when the application must publish project-local snapshots exclusively. Set `sitemap_preserve_existing` to `false` only when the application must rebuild the file strictly from currently available entries. The local artifact is written atomically to:

```text
storage/app/newtxt/sitemaps/translate-sitemap.xml
```

The signed manifest is cached for `sitemap_service_sync_ttl` seconds and is bounded by `sitemap_service_sync_max_urls`. These package settings are safe local performance controls; no service credentials or translated HTML are exposed in the public sitemap response.

Only absolute HTTP(S) URLs on the configured site origin or a language subdomain are written, and new URLs must be backed by complete rendered HTML in the service cache or a current-version local snapshot. Preserved artifacts are revalidated, so foreign hosts, unrelated subdomains, scheme downgrades, and unexpected ports are discarded. The route returns XML with `ETag`, `Last-Modified`, bounded public caching, and `X-Content-Type-Options: nosniff`. Query-string URLs remain excluded unless `sitemap_include_query_strings` is explicitly enabled.

Host applications may provide business-specific public path eligibility without
parsing translated XML themselves. Implement
`Newtxt\Laravel\Contracts\TranslatedSitemapPathPolicy`, set
`sitemap_path_policy` to that class, and add
`Newtxt\Laravel\Http\Middleware\FilterTranslatedSitemap` to
`sitemap_middleware`. The package owns cached-artifact serving, localized URL
normalization, XML filtering, conditional requests, and response validators.

Declare the sitemap from the root sitemap index or `public/robots.txt` so crawlers can discover it. The command below regenerates the XML and appends one missing `Sitemap:` directive without replacing existing robots directives:

```bash
php artisan newtxt:sitemap-refresh --register-robots
```

Without `--register-robots`, the command only regenerates the local XML and prints its public URL. The package does not overwrite an existing root sitemap and does not submit sites to Google Search Console because that requires property-owner authorization.

## SEO Metadata

When local SEO metadata injection is enabled in the package config or account settings, public source HTML and rendered translated HTML receive a local SEO pass. Translated HTML is processed before it is cached or written to storage. Source pages preserve native metadata and receive only missing values. Complete translated pages treat the translated render as authoritative and replace stale source-language title, description, canonical, robots, Open Graph, Twitter, and language-alternate values.

When a source page response already defines text-bearing SEO metadata, the middleware captures a bounded allow-list of `<title>`, description, keywords, Open Graph title/description, and Twitter title/description values before the local SEO pass. That source SEO context is sent only on signed server-side render requests so TranslateSEO can translate the existing head metadata for the selected language. URL, robots, canonical, and other control tags are not sent as translatable text.

- `<link rel="canonical">`
- `<link rel="alternate" hreflang="...">` for the source page, `x-default`, the current translated page, and other snapshot-backed ready languages
- `<title>` from supplied page title metadata or page headings when missing
- `<meta name="description">`
- `<meta property="og:url">`
- `<meta name="twitter:url">`
- `<meta name="robots">`
- Open Graph and Twitter title/description values
- `<meta name="newtxt:table-of-contents">` from supplied table-of-contents metadata or page headings
- `<html lang="...">` and page-level JSON-LD `inLanguage`, URL, title, and description values

For translated pages, the canonical URL comes from the TranslateSEO render response when available and falls back to the configured URL mode. For source pages, the canonical URL comes from `app.url` plus the source path. Only absolute `http` and `https` URLs are accepted for SEO URL tags.

An indexable translated response must contain the TranslateSEO translated-render marker, complete rendered HTML, a title, description, H1, meaningful main content, a safe canonical URL, a self-referencing hreflang, and the requested document language. Explicit partial, pending, failed, or missing-target render signals are rejected. If server credentials are unavailable or the render is incomplete, middleware serves the application response with `X-Robots-Tag: noindex, follow`, `<meta name="robots" content="noindex,follow">`, no language alternates, `Content-Language` set to the source language, and `X-NewTXT-Translation-Status: incomplete`. A ready server-rendered response uses `X-NewTXT-Translation-Status: ready` and the translated `Content-Language` value.

SSR rendering requires dashboard-issued `NEWTXT_API_KEY` and `NEWTXT_PRIVATE_KEY` values in addition to the public key. Placeholder credentials intentionally disable remote rendering; do not publish translated URLs until real server credentials are configured and canonical pages have been prewarmed or rendered successfully.

## Signed Service Callback

The package can expose an optional signed callback endpoint so TranslateSEO can ask the Laravel app to perform local operations after content or translation changes:

```text
POST /newtxt/callback
X-NewTXT-Timestamp: 1780000000
X-NewTXT-Signature: sha256=<hmac>
```

The HMAC is `hash_hmac('sha256', $timestamp . '.' . $rawBody, $callbackSecret)`. Requests outside `NEWTXT_CALLBACK_TOLERANCE_SECONDS` are rejected.

Supported actions are controlled by `callback_allowed_actions` in the published package config:

```json
{
  "requestId": "optional-idempotency-or-trace-id",
  "action": "page.prewarm",
  "data": {
    "languageCode": "fr",
    "path": "/about",
    "options": {
      "forceRefreshCache": true,
      "refreshSourceSnapshot": true
    }
  }
}
```

Built-in actions:

- `health.check` returns package health metadata.
- `cache.clear` clears one local rendered-page cache entry.
- `page.prewarm` renders and stores one translated page without returning full HTML. When a matching local snapshot already exists, it can rehydrate the Laravel cache from local storage instead of calling the remote render API.
- `translations.sync` writes page node translations into the local hashed translation store.

Leave `NEWTXT_CALLBACK_ENABLED=false` unless a strong callback secret is configured and the callback URL has been registered in TranslateSEO.

## Cache Clearing

```bash
php artisan newtxt:cache-clear --language=fr --path=/about
```

The package clears one local rendered HTML cache entry at a time. It also removes the matching local snapshot lookup index so stale translated HTML is not served after an explicit clear. It does not flush the whole Laravel cache store.

## Developer API

```php
use Newtxt\Laravel\Facades\Newtxt;

$rendered = Newtxt::rememberRenderedPage('fr', '/about');
$snippet = Newtxt::widgetSnippet();
$stored = Newtxt::syncHashedTranslations('fr', '/about');
$sitemap = Newtxt::sitemapEntries($sourceEntries, 'https://example.com', ['urlMode' => 'path']);
$sitemapEntries = Newtxt::renderedPageSitemapEntries('https://example.com');
$generatedSitemap = Newtxt::refreshSitemap('https://example.com');
```

Use direct API calls for controlled application workflows. Keep route middleware scoped to public pages for normal request handling.

## Development

```bash
composer install
composer run lint
composer run test
composer validate --strict
```

The package is intended for public Composer distribution. `composer.lock`, `vendor/`, and PHPUnit cache files are ignored so release tags stay source-only.

## Release Checklist

1. Confirm `composer validate --strict`, `composer run lint`, and `composer run test` pass.
2. Push the source repository to the public package host.
3. Submit the repository to Packagist as `newtxt/newtxt-translate`.
4. Create a stable semantic version tag, for example `v1.0.0`.
5. Verify a clean Laravel app can run `composer require newtxt/newtxt-translate`.

## License

The package is open-sourced under the MIT license.
