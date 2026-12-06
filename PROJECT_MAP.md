# Project Map

## Metadata

- Schema version: 1
- Last updated (UTC): 2026-12-06T12:00:00Z
- Last verified commit: `c8bd516` plus local multilingual SEO changes
- Mapping coverage: partial
- Repository type: library

## Project Overview

- Product purpose: Connect Laravel applications to TranslateSEO translation and localized page delivery.
- Primary runtime components: service provider, HTTP client, middleware, local artifact stores, callbacks, and Artisan commands.
- Primary technologies: PHP, Laravel, Composer, DOMDocument; Orchestra Testbench and PHPUnit for tests.
- Primary data stores: host Laravel cache and package-owned filesystem snapshots.
- Deployment model: Composer package installed into a host Laravel application.

## Repository Landmarks

| Path | Kind | Responsibility | Notes |
| --- | --- | --- | --- |
| `composer.json` | manifest | Dependencies and provider discovery | Laravel 10 through 13 constraints |
| `src/NewtxtServiceProvider.php` | bootstrap | Container bindings, middleware aliases, routes, commands | Host application owns public routing |
| `src/NewtxtManager.php` | service | Settings, rendering, cache, SEO, translation hashes, sitemap | Central orchestration |
| `src/Html/` | library | Metadata, hashing, volatile content preservation | Preserve raw and mixed content |
| `src/Storage/` | persistence | Rendered snapshots, translations, sitemap | Host-configured private storage |
| `src/Http/` | HTTP | Public middleware, sitemap and signed callback controllers | Eligibility and signature checks |
| `src/Console/` | CLI | Installation, health, prewarm, sync, cache, sitemap | See command signatures |
| `config/newtxt.php` | configuration | Package defaults and environment names | Published copies belong to host apps |
| `tests/` | tests | Feature and unit suites | `phpunit.xml.dist` |
| `.github/workflows/ci.yml` | CI | Package verification | Release publication is separate |

## Module Registry

### MOD-DELIVERY: Localized Page Delivery

- Responsibility: Render public translated pages and preserve local cache isolation.
- Root path: `src/`
- Search aliases: translation, static HTML, canonical, hreflang, alternates, local cache, response mode, crawler mode
- Entry points: `src/NewtxtServiceProvider.php`, `src/Http/Middleware/ServeNewtxtTranslatedPages.php`
- Key files: `src/NewtxtManager.php`, `src/NewtxtClient.php`, `src/Html/SeoMetadataInjector.php`, `src/Storage/RenderedPageSnapshotStore.php`
- Public interfaces: `newtxt.render` middleware; manager rendering methods; signed NewTXT integration API.
- Data owned: local translated snapshots and hash-addressed translation artifacts.
- Depends on: Laravel HTTP client, cache, filesystem, remote NewTXT service.
- Used by: host application's public HTML routes and package commands.
- Tests: `tests/Feature/SeoMiddlewareIntegrationTest.php`, `tests/Unit/SeoMetadataInjectorTest.php`, `tests/Feature/ClientSignatureTest.php`
- Configuration keys: `NEWTXT_ENABLED`, `NEWTXT_PUBLIC_KEY`, `NEWTXT_API_KEY`, `NEWTXT_PRIVATE_KEY`, `NEWTXT_RENDER_SOURCE_MODE`
- Security boundaries: signed server requests, public-response eligibility, per-site/language/path/query cache scope, safe metadata URLs.
- Last verified commit: `c8bd516` plus working tree changes
- Confidence: verified

## Feature Locator

### FEAT-DOMAIN-MIGRATION: TranslateSEO migration

- User-visible purpose: Release 1.18.0 changes the visible brand and service origins while keeping installed-client identifiers and credentials compatible.
- Search aliases: TranslateSEO, rebrand, domain migration, legacy CDN, widget update
- Key files: `src/NewtxtClient.php`, `src/NewtxtManager.php`, `config/newtxt.php`, `tests/Feature/WidgetDirectiveTest.php`.
- Cache policy: `newtxt-laravel-v6-translateseo` invalidates legacy rendered HTML on demand; stored credentials and rows are retained.
- Release status: Prepared locally; publish only after the new service endpoints are live. No production deployment or registry publication performed.
- Last verified commit: `7d69e69` plus migration changes.


### FEAT-SEO: Multilingual Page Metadata

- User-visible purpose: Publish one self-canonical and all configured target-language alternates on each complete translated page.
- Search aliases: canonical, hreflang, all languages, readable HTML, formatted head, static pages
- Frontend paths: host application's rendered HTML.
- Backend/API paths: `src/NewtxtClient.php`
- Domain/service paths: `src/NewtxtManager.php`, `src/Html/SeoMetadataInjector.php`
- Database entities or tables: none owned by this package.
- Events, queues, or jobs: post-response refresh and translation synchronization in `src/NewtxtManager.php`.
- External integrations: NewTXT render/settings API.
- Tests: `tests/Feature/SeoMiddlewareIntegrationTest.php`, `tests/Unit/SeoMetadataInjectorTest.php`
- Related modules: MOD-DELIVERY
- Last verified commit: `c8bd516` plus working tree changes

## Runtime and Data Flows

### FLOW-RENDER: Translate and Cache a Public Page

1. `src/Http/Middleware/ServeNewtxtTranslatedPages.php` checks request eligibility and resolves language/path.
2. `src/NewtxtManager.php` reuses local cache/snapshots or calls `src/NewtxtClient.php`.
3. `src/NewtxtClient.php` signs the service request; response source mode can supply completed host HTML.
4. `src/Html/SeoMetadataInjector.php` updates metadata and formats direct head children while retaining original body HTML.
5. `src/Storage/RenderedPageSnapshotStore.php` persists ready results; `tests/Feature/SeoMiddlewareIntegrationTest.php` verifies delivery.

## API and Contract Index

- Remote `/localization/integrations/laravel/` settings, render, translations, publications and cache-reset contracts: `src/NewtxtClient.php`.
- Local signed callback and sitemap controllers: `src/Http/Controllers/`.
- Route eligibility and host-domain handling: `src/Http/Middleware/ResolveNewtxtLanguageRoute.php`.

## Data and Persistence Index

- `src/Storage/RenderedPageSnapshotStore.php`: metadata and rendered HTML.
- `src/Storage/HashedTranslationStore.php`: content-hash translation artifacts.
- `src/Storage/TranslatedSitemapStore.php`: sitemap artifacts.
- Laravel cache entries include site, language, URL mode, path, query and hash version.

## Configuration Index

- Names and defaults: `config/newtxt.php`.
- Server credentials: `NEWTXT_PUBLIC_KEY`, `NEWTXT_API_KEY`, `NEWTXT_PRIVATE_KEY`.
- Source mode: `NEWTXT_RENDER_SOURCE_MODE`; callbacks: `NEWTXT_CALLBACK_ENABLED`, `NEWTXT_CALLBACK_SECRET`.
- Host-published configuration is not automatically replaced by a package upgrade.

## Build, Test, and Run Commands

- Install: `composer install`
- Development: boot in a host Laravel application or use Orchestra Testbench.
- Build: no compiled package build.
- Unit tests / integration tests: `php vendor/bin/phpunit`
- Lint/type-check: `composer lint`
- Database migration: no package-owned database migration was found in the inspected runtime.

## Generated and Ignored Paths

- `vendor/`, `.phpunit.cache/`, `.phpunit.result.cache`, IDE metadata and host-generated storage.

## Known Gaps and Unverified Areas

- Callback and console modules are indexed but not fully audited here.
- No local Graphify index was available in this package; PHP source and executable tests were used.
- Existing host snapshots may retain previous metadata until cache refresh; release rollout must refresh affected snapshots.
- Source-language pages and sitemaps continue advertising snapshot-ready variants. Complete translated pages use the entire configured target set.
