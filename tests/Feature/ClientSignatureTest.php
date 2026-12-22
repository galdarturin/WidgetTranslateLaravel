<?php

namespace Newtxt\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Newtxt\Laravel\NewtxtClient;
use Newtxt\Laravel\Tests\TestCase;

class ClientSignatureTest extends TestCase
{
    public function test_client_ignores_placeholder_credentials_from_env_templates(): void
    {
        config()->set('newtxt.public_key', 'replace-with-dashboard-public-key');
        config()->set('newtxt.private_key', 'placeholder-private-key');
        config()->set('newtxt.api_key', 'replace-with-dashboard-api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        app(NewtxtClient::class)->renderPage('fr', '/about', ['urlMode' => 'path']);

        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && !$request->hasHeader('X-TranslateSEO-Api-Key')
                && !$request->hasHeader('X-TranslateSEO-Public-Key')
                && !$request->hasHeader('X-TranslateSEO-Signature')
                && !$request->hasHeader('X-TranslateSEO-Private-Key');
        });
    }

    public function test_client_signs_the_exact_post_body_sent_to_laravel_integration_api(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'siteId' => '00000000-0000-0000-0000-000000000001',
                'languageCode' => 'fr',
                'path' => '/about',
                'urlMode' => 'path',
                'originalUrl' => 'https://example.test/about',
                'translatedUrl' => 'https://example.test/fr/about',
                'fromCache' => false,
                'cacheEnabled' => true,
                'cachedAtUtc' => '2026-07-14T00:00:00Z',
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        app(NewtxtClient::class)->renderPage('fr', '/about', ['urlMode' => 'path']);

        Http::assertSent(function ($request) {
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.POST./localization/integrations/laravel/pages/render.' . $request->body(),
                'private-key',
            );

            return $request->method() === 'POST'
                && str_contains((string) $request->url(), '/integrations/laravel/pages/render')
                && str_contains($request->body(), '"path":"/about"')
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('X-TranslateSEO-Api-Key', 'api-key')
                && $request->hasHeader('X-TranslateSEO-Public-Key', 'public-key')
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature)
                && !$request->hasHeader('X-TranslateSEO-Private-Key');
        });
    }

    public function test_client_includes_explicit_render_query_in_signed_post_body(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        app(NewtxtClient::class)->renderPage('fr', '/vehicles', [
            'urlMode' => 'path',
            'query' => 'city=tbilisi&sort=price',
        ]);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.POST./localization/integrations/laravel/pages/render.' . $request->body(),
                'private-key',
            );

            return $request->method() === 'POST'
                && is_array($payload)
                && ($payload['query'] ?? null) === 'city=tbilisi&sort=price'
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature);
        });
    }

    public function test_client_keeps_render_timeout_out_of_signed_post_body(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        app(NewtxtClient::class)->renderPage('fr', '/about', [
            'urlMode' => 'path',
            'requestTimeout' => 180,
        ]);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.POST./localization/integrations/laravel/pages/render.' . $request->body(),
                'private-key',
            );

            return $request->method() === 'POST'
                && is_array($payload)
                && !array_key_exists('requestTimeout', $payload)
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature);
        });
    }

    public function test_client_sends_source_snapshot_refresh_separately_from_cache_refresh(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        app(NewtxtClient::class)->renderPage('fr', '/about', [
            'urlMode' => 'path',
            'forceRefreshCache' => true,
            'refreshSourceSnapshot' => false,
        ]);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);

            return $request->method() === 'POST'
                && is_array($payload)
                && ($payload['forceRefreshCache'] ?? null) === true
                && ($payload['refreshSourceSnapshot'] ?? null) === false;
        });
    }

    public function test_client_includes_php_rendered_source_html_in_signed_render_body(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        $sourceHtml = '<html><head><title>Recipes</title></head><body><main><h1>Recipes</h1></main></body></html>';
        app(NewtxtClient::class)->renderPage('fr', '/recipes', [
            'urlMode' => 'path',
            'sourceHtmlSnapshot' => $sourceHtml,
            'refreshSourceSnapshot' => false,
        ]);

        Http::assertSent(function ($request) use ($sourceHtml) {
            $payload = json_decode($request->body(), true);
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.POST./localization/integrations/laravel/pages/render.' . $request->body(),
                'private-key',
            );

            return $request->method() === 'POST'
                && is_array($payload)
                && ($payload['sourceHtmlSnapshot'] ?? null) === $sourceHtml
                && ($payload['refreshSourceSnapshot'] ?? null) === false
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature);
        });
    }

    public function test_client_includes_source_seo_metadata_in_signed_render_body(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/render' => Http::response([
                'html' => '<html><body>Bonjour</body></html>',
            ]),
        ]);

        app(NewtxtClient::class)->renderPage('fr', '/about', [
            'urlMode' => 'path',
            'sourceSeoMetadata' => [
                'title' => 'Source title',
                'description' => 'Source description',
            ],
        ]);

        Http::assertSent(function ($request) {
            $payload = json_decode($request->body(), true);
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.POST./localization/integrations/laravel/pages/render.' . $request->body(),
                'private-key',
            );

            return $request->method() === 'POST'
                && is_array($payload)
                && ($payload['sourceSeoMetadata']['title'] ?? null) === 'Source title'
                && ($payload['sourceSeoMetadata']['description'] ?? null) === 'Source description'
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature);
        });
    }

    public function test_client_signs_page_translation_sync_query_requests(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/translations*' => Http::response([
                'nodes' => [],
            ]),
        ]);

        app(NewtxtClient::class)->pageTranslations('fr', '/about', [
            'urlMode' => 'path',
            'autoTranslateIfMissing' => true,
            'includeHtml' => true,
            'allowPartialHtml' => true,
        ]);

        Http::assertSent(function ($request) {
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $target = '/localization/integrations/laravel/pages/translations'
                . '?path=%2Fabout&languageCode=fr&urlMode=path'
                . '&autoTranslateIfMissing=1&includeHtml=1&allowPartialHtml=1';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.GET.' . $target . '.',
                'private-key',
            );

            return $request->method() === 'GET'
                && str_contains((string) $request->url(), $target)
                && $request->hasHeader('X-TranslateSEO-Api-Key', 'api-key')
                && $request->hasHeader('X-TranslateSEO-Public-Key', 'public-key')
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature)
                && !$request->hasHeader('X-TranslateSEO-Private-Key');
        });
    }

    public function test_client_signs_remote_page_cache_reset_requests(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/cache/reset' => Http::response([
                'ok' => true,
            ]),
        ]);

        app(NewtxtClient::class)->resetRemotePageCache('/about', 'fr', 'path');

        Http::assertSent(function ($request) {
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.POST./localization/integrations/laravel/pages/cache/reset.' . $request->body(),
                'private-key',
            );

            return $request->method() === 'POST'
                && str_contains((string) $request->url(), '/integrations/laravel/pages/cache/reset')
                && str_contains($request->body(), '"path":"/about"')
                && str_contains($request->body(), '"languageCode":"fr"')
                && str_contains($request->body(), '"urlMode":"path"')
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('X-TranslateSEO-Api-Key', 'api-key')
                && $request->hasHeader('X-TranslateSEO-Public-Key', 'public-key')
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature)
                && !$request->hasHeader('X-TranslateSEO-Private-Key');
        });
    }

    public function test_client_signs_the_service_publication_manifest_query(): void
    {
        config()->set('newtxt.public_key', 'public-key');
        config()->set('newtxt.private_key', 'private-key');
        config()->set('newtxt.api_key', 'api-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/pages/publications*' => Http::response([
                'pages' => [],
            ]),
        ]);

        app(NewtxtClient::class)->publishedPages('path', 250);

        Http::assertSent(function ($request) {
            $timestamp = $request->header('X-TranslateSEO-Timestamp')[0] ?? '';
            $target = '/localization/integrations/laravel/pages/publications?urlMode=path&limit=250';
            $expectedSignature = 'sha256=' . hash_hmac(
                'sha256',
                $timestamp . '.GET.' . $target . '.',
                'private-key',
            );

            return $request->method() === 'GET'
                && str_contains((string) $request->url(), $target)
                && $request->hasHeader('X-TranslateSEO-Api-Key', 'api-key')
                && $request->hasHeader('X-TranslateSEO-Public-Key', 'public-key')
                && $request->hasHeader('X-TranslateSEO-Signature', $expectedSignature)
                && !$request->hasHeader('X-TranslateSEO-Private-Key');
        });
    }
}
