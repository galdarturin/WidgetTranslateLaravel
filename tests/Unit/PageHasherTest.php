<?php

namespace Newtxt\Laravel\Tests\Unit;

use Newtxt\Laravel\Html\PageHasher;
use PHPUnit\Framework\TestCase;

class PageHasherTest extends TestCase
{
    public function test_text_hash_is_stable_across_whitespace_only_changes(): void
    {
        $hasher = new PageHasher();

        $this->assertSame(
            $hasher->textHash("Hello\nworld"),
            $hasher->textHash(' Hello   world ')
        );
    }

    public function test_page_hash_changes_when_route_context_changes(): void
    {
        $hasher = new PageHasher();

        $this->assertNotSame(
            $hasher->pageHash('site-a', 'fr', 'path', '/about', '<html>Hello</html>', 'v1'),
            $hasher->pageHash('site-a', 'de', 'path', '/about', '<html>Hello</html>', 'v1')
        );
    }

    public function test_html_hash_ignores_request_specific_security_values(): void
    {
        $hasher = new PageHasher();
        $first = '<html><head><meta name="csrf-token" content="token-one"><script nonce="nonce-one"></script></head>'
            .'<body><form><input type="hidden" name="_token" value="token-one"></form></body></html>';
        $second = '<html><head><meta name="csrf-token" content="token-two"><script nonce="nonce-two"></script></head>'
            .'<body><form><input type="hidden" name="_token" value="token-two"></form></body></html>';

        $this->assertSame($hasher->htmlHash($first), $hasher->htmlHash($second));
    }

    public function test_asset_hash_is_stable_across_markup_order_and_content_changes(): void
    {
        $hasher = new PageHasher();

        $first = <<<'HTML'
            <html><head>
                <link rel="stylesheet" href="/build/app-a.css">
                <link rel="modulepreload" href="/build/vendor-a.js">
                <script type="module" src="/build/app-a.js"></script>
            </head><body>Hello</body></html>
            HTML;
        $second = <<<'HTML'
            <html><head>
                <script src="/build/app-a.js" type="module"></script>
                <link href="/build/vendor-a.js" rel="modulepreload">
                <link href="/build/app-a.css" rel="stylesheet">
            </head><body>Translated copy</body></html>
            HTML;

        $this->assertSame($hasher->assetHash($first), $hasher->assetHash($second));
    }

    public function test_asset_hash_changes_when_a_frontend_asset_changes(): void
    {
        $hasher = new PageHasher();

        $this->assertNotSame(
            $hasher->assetHash('<html><head><link rel="stylesheet" href="/build/app-a.css"></head></html>'),
            $hasher->assetHash('<html><head><link rel="stylesheet" href="/build/app-b.css"></head></html>')
        );
    }

    public function test_asset_hash_ignores_cloudflare_email_decoder_injected_after_origin_rendering(): void
    {
        $hasher = new PageHasher();
        $origin = <<<'HTML'
            <html><head>
                <link rel="stylesheet" href="/build/app-a.css">
                <script type="module" src="/build/app-a.js"></script>
            </head><body>Hello</body></html>
            HTML;
        $edgeResponse = <<<'HTML'
            <html><head>
                <link rel="stylesheet" href="/build/app-a.css">
                <script type="module" src="/build/app-a.js"></script>
                <script src="/cdn-cgi/scripts/5c5dd728/cloudflare-static/email-decode.min.js"></script>
            </head><body>Hello</body></html>
            HTML;

        $this->assertSame($hasher->assetHash($origin), $hasher->assetHash($edgeResponse));
    }

    public function test_asset_hash_keeps_unrecognized_cloudflare_scripts_in_the_fingerprint(): void
    {
        $hasher = new PageHasher();

        $this->assertNotSame(
            $hasher->assetHash('<html><head><script src="/build/app-a.js"></script></head></html>'),
            $hasher->assetHash('<html><head><script src="/build/app-a.js"></script><script src="/cdn-cgi/custom.js"></script></head></html>')
        );
    }
}
