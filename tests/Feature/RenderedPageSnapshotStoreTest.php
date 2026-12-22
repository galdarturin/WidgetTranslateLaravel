<?php

namespace Newtxt\Laravel\Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use Newtxt\Laravel\Storage\RenderedPageSnapshotStore;
use Newtxt\Laravel\Tests\TestCase;

class RenderedPageSnapshotStoreTest extends TestCase
{
    public function test_sitemap_uses_only_current_indexed_snapshots_without_deleting_history(): void
    {
        $root = sys_get_temp_dir() . '/translateseo-sitemap-' . bin2hex(random_bytes(6));
        config()->set('newtxt.storage_path', $root);
        $store = app(RenderedPageSnapshotStore::class);

        try {
            foreach (['previous' => 'v1', 'superseded' => 'v2', 'current' => 'v2'] as $hash => $version) {
                $store->put([
                    'siteId' => 'demo',
                    'languageCode' => 'fr',
                    'path' => '/pricing',
                    'urlMode' => 'path',
                    'pageHash' => $hash,
                    'pageHashVersion' => $version,
                    'html' => '<html><body>Pricing</body></html>',
                ], true);
            }

            $this->assertSame(['current'], array_column($store->allForSitemap('demo', ['fr'], 'v2'), 'pageHash'));
            $this->assertSame(['previous'], array_column($store->allForSitemap('demo', ['fr'], 'v1'), 'pageHash'));
            $this->assertSame([], $store->allForSitemap('demo', ['es'], 'v2'));
            $this->assertSame([], $store->allForSitemap('another-site', ['fr'], 'v2'));
            $this->assertFileExists($root . '/pages/demo/fr/superseded.html');
        } finally {
            (new Filesystem())->deleteDirectory($root);
        }
    }

    public function test_forget_removes_unreferenced_snapshot_artifacts(): void
    {
        $storagePath = sys_get_temp_dir() . '/newtxt-laravel-store-forget-' . bin2hex(random_bytes(6));
        config()->set('newtxt.storage_path', $storagePath);

        try {
            $store = app(RenderedPageSnapshotStore::class);
            $store->put([
                'siteId' => 'site-one',
                'languageCode' => 'fr',
                'path' => '/about',
                'query' => '',
                'urlMode' => 'path',
                'pageHash' => 'page-hash-one',
                'pageHashVersion' => 'newtxt-laravel-v6-translateseo',
                'html' => '<html><head><title>Bonjour</title></head><body><main>Bonjour page</main></body></html>',
            ], true);

            $directory = $storagePath . '/pages/site-one/fr';
            $this->assertFileExists($directory . '/page-hash-one.json');
            $this->assertFileExists($directory . '/page-hash-one.html');

            $store->forget('site-one', 'fr', 'path', '/about', '', 'newtxt-laravel-v6-translateseo');

            $this->assertFileDoesNotExist($directory . '/page-hash-one.json');
            $this->assertFileDoesNotExist($directory . '/page-hash-one.html');
        } finally {
            (new Filesystem())->deleteDirectory($storagePath);
        }
    }
}
