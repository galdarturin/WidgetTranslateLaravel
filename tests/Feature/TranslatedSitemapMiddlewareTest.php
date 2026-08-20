<?php

namespace Newtxt\Laravel\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Newtxt\Laravel\Contracts\TranslatedSitemapPathPolicy;
use Newtxt\Laravel\Http\Middleware\FilterTranslatedSitemap;
use Newtxt\Laravel\Storage\TranslatedSitemapStore;
use Newtxt\Laravel\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

class TranslatedSitemapMiddlewareTest extends TestCase
{
    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir() . '/newtxt-sitemap-middleware-' . bin2hex(random_bytes(6));
        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.storage_path', $this->storagePath);
        config()->set('newtxt.excluded_paths', ['private*']);
        config()->set('newtxt.sitemap_path_policy', TestSitemapPathPolicy::class);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    public function test_stored_artifact_is_filtered_by_package_and_host_path_policy(): void
    {
        app(TranslatedSitemapStore::class)->put([
            ['loc' => 'https://example.test/fr/about'],
            ['loc' => 'https://example.test/fr/private/account'],
            ['loc' => 'https://example.test/fr/blog/draft-post'],
            ['loc' => 'https://fr.example.test/about'],
        ], ['preserveExisting' => false]);

        $request = Request::create('/translate-sitemap.xml', 'GET');
        $response = app(FilterTranslatedSitemap::class)->handle(
            $request,
            static fn (): Response => response('', 503),
        );
        $xml = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('stored-artifact', $response->headers->get('X-NewTXT-Sitemap-Source'));
        $this->assertStringContainsString('https://example.test/fr/about', $xml);
        $this->assertStringContainsString('https://fr.example.test/about', $xml);
        $this->assertStringNotContainsString('/private/account', $xml);
        $this->assertStringNotContainsString('/blog/draft-post', $xml);
        $this->assertNotNull($response->getEtag());
    }
}

class TestSitemapPathPolicy implements TranslatedSitemapPathPolicy
{
    public function allowedSourcePaths(array $sourcePaths): array
    {
        return array_values(array_filter(
            $sourcePaths,
            static fn (string $sourcePath): bool => $sourcePath !== '/blog/draft-post',
        ));
    }
}
