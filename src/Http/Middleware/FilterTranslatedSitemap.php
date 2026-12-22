<?php

namespace Newtxt\Laravel\Http\Middleware;

use Closure;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use Illuminate\Contracts\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Newtxt\Laravel\Contracts\TranslatedSitemapPathPolicy;
use Newtxt\Laravel\Storage\TranslatedSitemapStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class FilterTranslatedSitemap
{
    public function __construct(
        private readonly Container $container,
        private readonly Filesystem $files,
        private readonly TranslatedSitemapStore $sitemapStore,
    ) {
    }

    /**
     * Serve the last stored artifact when available and apply the host path policy.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $conditionalHeaders = $this->removeConditionalHeaders($request);

        try {
            $response = $this->cachedSitemapResponse() ?? $next($request);
        } finally {
            $this->restoreConditionalHeaders($request, $conditionalHeaders);
        }

        if ($response->getStatusCode() !== Response::HTTP_OK) {
            return $response;
        }

        $xml = trim((string) $response->getContent());
        if ($xml === '') {
            return $response;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previousInternalErrors = libxml_use_internal_errors(true);

        try {
            if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) {
                return $response;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousInternalErrors);
        }

        $urls = [];
        foreach ($document->getElementsByTagNameNS('*', 'url') as $url) {
            if ($url instanceof DOMElement) {
                $urls[] = $url;
            }
        }

        $sitemapUrls = [];
        foreach ($urls as $url) {
            $location = $url->getElementsByTagNameNS('*', 'loc')->item(0);
            $sourcePath = $location instanceof DOMElement
                ? $this->sourcePathFromLocalizedUrl(trim($location->textContent))
                : null;

            if ($sourcePath !== null) {
                $sitemapUrls[] = ['element' => $url, 'sourcePath' => $sourcePath];
            } else {
                $url->parentNode?->removeChild($url);
            }
        }

        $allowedSourcePaths = array_fill_keys($this->allowedSourcePaths(array_values(array_unique(array_column(
            $sitemapUrls,
            'sourcePath',
        )))), true);

        foreach ($sitemapUrls as $sitemapUrl) {
            if (isset($allowedSourcePaths[$sitemapUrl['sourcePath']])) {
                continue;
            }

            $sitemapUrl['element']->parentNode?->removeChild($sitemapUrl['element']);
        }

        $filteredXml = $document->saveXML();
        if (!is_string($filteredXml) || $filteredXml === '') {
            return $response;
        }

        $response->setContent($filteredXml);
        $response->headers->remove('Content-Length');
        $response->setEtag(hash('sha256', $filteredXml));
        $response->isNotModified($request);

        return $response;
    }

    private function cachedSitemapResponse(): ?Response
    {
        $path = $this->sitemapStore->path();
        if (!$this->files->isFile($path)) {
            return null;
        }

        try {
            $xml = $this->files->get($path);
            $lastModified = $this->files->lastModified($path);
        } catch (Throwable) {
            return null;
        }

        if (trim($xml) === '') {
            return null;
        }

        $response = response($xml, Response::HTTP_OK, [
            'Cache-Control' => 'public, max-age=' . max(0, (int) config('newtxt.sitemap_http_cache_ttl', 300)),
            'Content-Type' => 'application/xml; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'X-TranslateSEO-Sitemap-Source' => 'stored-artifact',
        ]);
        $response->setLastModified((new DateTimeImmutable())->setTimestamp($lastModified));

        return $response;
    }

    /**
     * @return array{if-none-match:list<string>,if-modified-since:list<string>}
     */
    private function removeConditionalHeaders(Request $request): array
    {
        $headers = [
            'if-none-match' => $request->headers->all('if-none-match'),
            'if-modified-since' => $request->headers->all('if-modified-since'),
        ];

        $request->headers->remove('If-None-Match');
        $request->headers->remove('If-Modified-Since');

        return $headers;
    }

    /**
     * @param  array{if-none-match:list<string>,if-modified-since:list<string>}  $headers
     */
    private function restoreConditionalHeaders(Request $request, array $headers): void
    {
        foreach ($headers as $name => $values) {
            if ($values !== []) {
                $request->headers->set($name, $values);
            }
        }
    }

    private function sourcePathFromLocalizedUrl(string $url): ?string
    {
        if (!$this->sitemapStore->acceptsLocation($url)) {
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || str_contains($path, "\0")) {
            return null;
        }

        $segments = array_values(array_filter(
            explode('/', trim(rawurldecode($path), '/')),
            static fn (string $segment): bool => $segment !== '',
        ));

        if ($this->usesPathLanguagePrefix($url) && isset($segments[0]) && $this->isLanguageCode($segments[0])) {
            array_shift($segments);
        }

        return '/' . implode('/', $segments);
    }

    private function usesPathLanguagePrefix(string $url): bool
    {
        $urlHost = strtolower((string) parse_url($url, PHP_URL_HOST));
        $siteUrl = trim((string) config('newtxt.sitemap_site_url', '')) ?: (string) config('app.url', '');
        $siteHost = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));

        return $urlHost === '' || $siteHost === '' || $urlHost === $siteHost;
    }

    /**
     * @param  list<string>  $sourcePaths
     * @return list<string>
     */
    private function allowedSourcePaths(array $sourcePaths): array
    {
        $sourcePaths = array_values(array_filter($sourcePaths, function (string $sourcePath): bool {
            $normalized = strtolower(ltrim($sourcePath, '/'));
            foreach ((array) config('newtxt.excluded_paths', []) as $pattern) {
                if (Str::is(strtolower(ltrim((string) $pattern, '/')), $normalized)) {
                    return false;
                }
            }

            return true;
        }));

        $policyClass = trim((string) config('newtxt.sitemap_path_policy', ''));
        if ($policyClass === '') {
            return $sourcePaths;
        }

        $policy = $this->container->make($policyClass);

        return $policy instanceof TranslatedSitemapPathPolicy
            ? $policy->allowedSourcePaths($sourcePaths)
            : [];
    }

    private function isLanguageCode(string $value): bool
    {
        return preg_match('/^[A-Za-z]{2}(?:-[A-Za-z]{2,8})?$/', $value) === 1;
    }
}
