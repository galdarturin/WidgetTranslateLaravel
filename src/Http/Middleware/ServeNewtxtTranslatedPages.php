<?php

namespace Newtxt\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Newtxt\Laravel\NewtxtManager;
use Newtxt\Laravel\Html\VolatileHtmlValues;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ServeNewtxtTranslatedPages
{
    public function __construct(
        private readonly NewtxtManager $newtxt,
        private readonly VolatileHtmlValues $volatileHtml,
    ) {
    }

    /**
     * Serve translated HTML for safe public page requests.
     *
     * The middleware intentionally skips unsafe methods, authenticated users,
     * excluded paths, and non-HTML requests to avoid caching private or mutable
     * responses.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->shouldProcessPage($request)) {
            return $next($request);
        }

        $translationContext = $this->translatedRequestContext($request);
        $redirectTarget = $this->newtxt->redirectTargetForPath('/' . ltrim($request->path(), '/'));
        if ($redirectTarget === null && $translationContext !== null) {
            $redirectTarget = $this->newtxt->redirectTargetForPath($translationContext[1]);
        }

        if ($redirectTarget !== null) {
            return response('', 301)->header('Location', $redirectTarget);
        }

        if ($translationContext === null) {
            $response = $next($request);
            $this->recordSourceResponse($request, $response);

            return $this->applySourceSeoMetadata($request, $response);
        }

        [$languageCode, $sourcePath] = $translationContext;
        $renderOptions = [
            'query' => $request->getQueryString() ?? '',
        ];

        if (!$this->usesApplicationResponseAsSource()) {
            $rendered = $this->newtxt->canRenderTranslatedPages()
                ? $this->newtxt->rememberRenderedPage($languageCode, $sourcePath, $renderOptions)
                : null;

            if (!is_array($rendered) || !$this->newtxt->isRenderedPageReady($rendered, $languageCode)) {
                return $this->applyIncompleteTranslatedPageSeo(
                    $next($request),
                    $languageCode,
                    $sourcePath,
                );
            }

            $this->newtxt->queueRenderedPageRefresh($languageCode, $sourcePath, $renderOptions, $rendered);

            return $this->replaceResponseWithRenderedHtml(
                response('', 200),
                $rendered,
                $languageCode,
            );
        }

        $response = $next($request);

        if (!$this->isRenderedPublicHtmlResponse($request, $response)) {
            return $this->applyIncompleteTranslatedPageSeo($response, $languageCode, $sourcePath);
        }

        if ($this->responseAlreadyUsesLanguage($request, $response, $languageCode)) {
            return $response;
        }

        $sourceHtml = $response->getContent();
        if (!is_string($sourceHtml) || trim($sourceHtml) === '') {
            return $this->applyIncompleteTranslatedPageSeo($response, $languageCode, $sourcePath);
        }

        $this->recordSourceResponse($request, $response, $sourcePath);
        $renderOptions['sourceHtmlSnapshot'] = $this->volatileHtml->mask($sourceHtml);
        $renderOptions['refreshSourceSnapshot'] = false;

        $rendered = $this->newtxt->canRenderTranslatedPages()
            ? $this->newtxt->rememberRenderedPage($languageCode, $sourcePath, $renderOptions)
            : null;

        if (!is_array($rendered) || !$this->newtxt->isRenderedPageReady($rendered, $languageCode)) {
            return $this->applyIncompleteTranslatedPageSeo($response, $languageCode, $sourcePath);
        }

        $this->newtxt->queueRenderedPageRefresh($languageCode, $sourcePath, $renderOptions, $rendered);

        return $this->replaceResponseWithRenderedHtml($response, $rendered, $languageCode, $sourceHtml);
    }

    /**
     * Replace only the response representation while preserving host headers.
     */
    private function replaceResponseWithRenderedHtml(
        Response $response,
        array $rendered,
        string $languageCode,
        ?string $sourceHtml = null,
    ): Response {
        $html = $rendered['html'];
        if ($sourceHtml !== null) {
            $html = $this->volatileHtml->restore($html, $sourceHtml);
        }

        $response->setContent($html);
        $response->setStatusCode(200);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->headers->set('Content-Language', $languageCode);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-TranslateSEO-Cache', $this->cacheHeader($rendered));
        $response->headers->set('X-TranslateSEO-Translation-Status', 'ready');
        foreach (['Content-Length', 'Content-MD5', 'Digest', 'ETag', 'Last-Modified'] as $staleEntityHeader) {
            $response->headers->remove($staleEntityHeader);
        }

        foreach (['pageHash' => 'X-TranslateSEO-Page-Hash', 'htmlHash' => 'X-TranslateSEO-Html-Hash'] as $key => $header) {
            if (isset($rendered[$key]) && is_string($rendered[$key]) && $rendered[$key] !== '') {
                $response->headers->set($header, $rendered[$key]);
            }
        }

        return $response;
    }

    /**
     * Use the completed Laravel response only when explicitly configured.
     */
    private function usesApplicationResponseAsSource(): bool
    {
        return strtolower(trim((string) config('newtxt.render_source_mode', 'crawler'))) === 'response';
    }

    /**
     * Preserve application-owned content that is already localized.
     */
    private function responseAlreadyUsesLanguage(Request $request, Response $response, string $languageCode): bool
    {
        $targetLanguage = $this->normalizeContentLanguage($languageCode);
        $contentLanguage = $this->normalizeContentLanguage($response->headers->get('Content-Language', ''));

        if ($contentLanguage !== null) {
            return $contentLanguage === $targetLanguage;
        }

        foreach ((array) config('newtxt.response_content_language_attributes', []) as $attribute) {
            $attribute = trim((string) $attribute);
            if ($attribute === '') {
                continue;
            }

            $contentLanguage = $this->normalizeContentLanguage($request->attributes->get($attribute));
            if ($contentLanguage === $targetLanguage) {
                $response->headers->set('Content-Language', $contentLanguage);

                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a language declaration supplied by trusted application code.
     */
    private function normalizeContentLanguage(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $languageCode = strtolower(str_replace('_', '-', trim((string) $value)));

        return preg_match('/^[a-z0-9][a-z0-9-]{1,19}$/', $languageCode) === 1
            ? $languageCode
            : null;
    }

    /**
     * Resolve translated request language and source path.
     *
     * Some host applications rewrite localized paths before route middleware
     * runs. In that case, trusted request attributes can carry the language
     * while the current request path already points at the source page.
     *
     * @return array{0:string,1:string}|null
     */
    private function translatedRequestContext(Request $request): ?array
    {
        $attributeLanguage = $this->languageFromRequestAttributes($request);
        if ($attributeLanguage !== null) {
            return [$attributeLanguage, '/' . ltrim($request->path(), '/')];
        }

        $languageCode = $this->newtxt->extractLanguageFromPath($request->path());
        if ($languageCode === null) {
            return null;
        }

        return [
            $languageCode,
            $this->newtxt->sourcePathForTranslatedPath($request->path(), $languageCode),
        ];
    }

    /**
     * Read a route-safe language code from configured request attributes.
     */
    private function languageFromRequestAttributes(Request $request): ?string
    {
        $targetLanguages = $this->newtxt->targetLanguages();

        foreach ((array) config('newtxt.request_language_attributes', []) as $attribute) {
            $attribute = trim((string) $attribute);
            if ($attribute === '') {
                continue;
            }

            $candidate = $request->attributes->get($attribute);
            if (!is_scalar($candidate)) {
                continue;
            }

            $languageCode = strtolower(str_replace('_', '-', trim((string) $candidate)));
            if (preg_match('/^[a-z0-9][a-z0-9_-]{1,19}$/', $languageCode) !== 1) {
                continue;
            }

            if ($targetLanguages === [] || in_array($languageCode, $targetLanguages, true)) {
                return $languageCode;
            }
        }

        return null;
    }

    /**
     * Expose the cache source without leaking internal storage paths.
     */
    private function cacheHeader(array $rendered): string
    {
        if (
            in_array($rendered['cacheSource'] ?? null, ['local-snapshot', 'laravel-cache'], true)
            || ($rendered['fromLocalSnapshot'] ?? false) === true
            || ($rendered['fromLocalCache'] ?? false) === true
        ) {
            return 'local-hit';
        }

        return ($rendered['fromCache'] ?? false) ? 'remote-hit' : 'remote-miss';
    }

    /**
     * Check request-level safety before any remote call or cache lookup.
     */
    private function shouldProcessPage(Request $request): bool
    {
        if (!$this->newtxt->enabled()) {
            return false;
        }

        if (!$this->isPublicHost($request)) {
            return false;
        }

        if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
            return false;
        }

        if (Auth::check()) {
            return false;
        }

        if (!$request->acceptsHtml()) {
            return false;
        }

        foreach ((array) config('newtxt.excluded_paths', []) as $pattern) {
            if ($pattern !== '' && $request->is($pattern)) {
                return false;
            }
        }

        return !Str::startsWith($request->path(), ['_', '.']);
    }

    /**
     * Restrict translation handling to the configured public application host.
     */
    private function isPublicHost(Request $request): bool
    {
        $publicDomain = strtolower(trim((string) config('newtxt.route_public_domain', '')));

        return $publicDomain === '' || strtolower($request->getHost()) === trim($publicDomain, '.');
    }

    /**
     * Keep incomplete localized URLs out of search indexes.
     */
    private function applyIncompleteTranslatedPageSeo(
        Response $response,
        string $languageCode,
        string $sourcePath,
    ): Response {
        $response->headers->set('X-TranslateSEO-Translation-Status', 'incomplete');
        $response->headers->set('X-Robots-Tag', 'noindex, follow');
        $response->headers->set('Content-Language', $this->newtxt->sourceLanguage());

        if (!$this->isHtmlResponse($response)) {
            return $response;
        }

        $content = $response->getContent();
        if (!is_string($content) || trim($content) === '') {
            return $response;
        }

        try {
            $html = $this->newtxt->applyIncompleteTranslatedPageSeo(
                $languageCode,
                $sourcePath,
                $content,
            );
        } catch (Throwable) {
            return $response;
        }

        if ($html !== $content) {
            $response->setContent($html);
            $response->headers->remove('Content-Length');
        }

        return $response;
    }

    /**
     * Persist the source page hash for public HTML responses.
     */
    private function recordSourceResponse(Request $request, Response $response, ?string $sourcePath = null): void
    {
        if (!$request->isMethod('GET') || $response->getStatusCode() !== 200 || !$this->isHtmlResponse($response)) {
            return;
        }

        $content = $response->getContent();
        if (!is_string($content) || trim($content) === '') {
            return;
        }

        try {
            $this->newtxt->recordSourcePage($sourcePath ?? '/' . ltrim($request->path(), '/'), $content, [
                'query' => $request->getQueryString() ?? '',
            ]);
        } catch (Throwable) {
            // Source-page snapshot failures must not break customer pages.
        }
    }

    /**
     * Inject source-page SEO tags only into safe public HTML responses.
     */
    private function applySourceSeoMetadata(Request $request, Response $response): Response
    {
        if (!$request->isMethod('GET') || !$this->isHtmlResponse($response)) {
            return $response;
        }

        $response->headers->set('Content-Language', $this->newtxt->sourceLanguage());

        $content = $response->getContent();
        if (!is_string($content) || trim($content) === '') {
            return $response;
        }

        try {
            $html = $this->newtxt->applySourcePageSeo('/' . ltrim($request->path(), '/'), $content, [
                'query' => $request->getQueryString() ?? '',
            ]);
        } catch (Throwable) {
            return $response;
        }

        if ($html !== $content) {
            $response->setContent($html);
            $response->headers->remove('Content-Length');
        }

        return $response;
    }

    /**
     * Detect cacheable HTML responses without parsing response bodies.
     */
    private function isHtmlResponse(Response $response): bool
    {
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));

        return str_contains($contentType, 'text/html');
    }

    /**
     * Accept only successful public GET HTML responses as translation sources.
     */
    private function isRenderedPublicHtmlResponse(Request $request, Response $response): bool
    {
        return $request->isMethod('GET')
            && $response->getStatusCode() === 200
            && $this->isHtmlResponse($response);
    }
}
