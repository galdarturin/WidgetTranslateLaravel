<?php

namespace Newtxt\Laravel\Html;

use DOMDocument;
use DOMElement;

class PageHasher
{
    public function __construct(
        private readonly VolatileHtmlValues $volatileHtml = new VolatileHtmlValues(),
    ) {
    }

    /**
     * Hash translated text by normalized content.
     *
     * The source hash is stable across whitespace-only changes so local
     * translation memory can be reused for equivalent fragments.
     */
    public function textHash(string $text): string
    {
        return hash('sha256', $this->normalizeText($text));
    }

    /**
     * Hash a full HTML document after lightweight normalization.
     */
    public function htmlHash(string $html): string
    {
        return hash('sha256', $this->normalizeHtml($html));
    }

    /**
     * Hash executable and stylesheet asset references in an HTML document.
     *
     * The hash intentionally ignores content and markup ordering so a frontend
     * deployment invalidates incompatible translated snapshots without making
     * ordinary text changes synchronous.
     */
    public function assetHash(string $html): ?string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_NONET | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return null;
        }

        $assets = [];
        foreach ($document->getElementsByTagName('script') as $script) {
            if (!$script instanceof DOMElement) {
                continue;
            }

            $this->appendAssetReference($assets, 'script', $script->getAttribute('src'));
        }

        foreach ($document->getElementsByTagName('link') as $link) {
            if (!$link instanceof DOMElement) {
                continue;
            }

            $relations = preg_split('/\s+/u', strtolower(trim($link->getAttribute('rel')))) ?: [];
            if (!array_intersect($relations, ['modulepreload', 'stylesheet'])) {
                continue;
            }

            $this->appendAssetReference($assets, 'link', $link->getAttribute('href'));
        }

        $assets = array_values(array_unique($assets));
        sort($assets, SORT_STRING);

        return $assets === [] ? null : hash('sha256', implode("\n", $assets));
    }

    /**
     * Hash a rendered page with route and language context.
     */
    public function pageHash(string $siteId, string $languageCode, string $urlMode, string $path, string $html, string $version): string
    {
        return hash('sha256', json_encode([
            'version' => $version,
            'siteId' => $siteId,
            'languageCode' => strtolower(trim($languageCode)),
            'urlMode' => strtolower(trim($urlMode)),
            'path' => '/' . ltrim($path, '/'),
            'htmlHash' => $this->htmlHash($html),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Normalize text fragments before hashing.
     */
    private function normalizeText(string $text): string
    {
        return preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
    }

    /**
     * Normalize page HTML before hashing while preserving semantic content.
     */
    private function normalizeHtml(string $html): string
    {
        $html = $this->volatileHtml->mask($html);
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
        $html = preg_replace('/\s+/u', ' ', trim($html)) ?? trim($html);

        return $html;
    }

    /**
     * Add one normalized asset reference to the hash input.
     *
     * @param list<string> $assets
     */
    private function appendAssetReference(array &$assets, string $kind, string $reference): void
    {
        $reference = trim(html_entity_decode($reference, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($reference === '' || $this->isEdgeInjectedRuntimeAsset($kind, $reference)) {
            return;
        }

        $assets[] = $kind . ':' . $reference;
    }

    /**
     * Ignore runtime assets injected after the application response leaves the origin.
     */
    private function isEdgeInjectedRuntimeAsset(string $kind, string $reference): bool
    {
        if ($kind !== 'script') {
            return false;
        }

        $path = parse_url($reference, PHP_URL_PATH);

        return is_string($path)
            && preg_match('#^/cdn-cgi/scripts/[^/]+/cloudflare-static/email-decode\.min\.js$#i', $path) === 1;
    }
}
