<?php

namespace Newtxt\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Newtxt\Laravel\NewtxtManager;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class ResolveNewtxtLanguageRoute
{
    public function __construct(private readonly NewtxtManager $newtxt)
    {
    }

    /**
     * Rewrite path- and subdomain-based language URLs to source application routes.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->newtxt->enabled()) {
            return $next($request);
        }

        $isSafeNavigation = $request->isMethod('GET') || $request->isMethod('HEAD');

        $request = $this->resolveLanguageSubdomain($request);
        if ($request->attributes->has('newtxt_language_code')) {
            return $next($request);
        }

        if (!$this->isPublicPathHost($request)) {
            return $next($request);
        }

        $segments = $this->pathSegments($request);
        $languageCode = strtolower((string) ($segments[0] ?? ''));

        if (in_array($languageCode, $this->reservedTargetPrefixes(), true)) {
            return $next($request);
        }

        if (!$this->isLanguageCode($languageCode)) {
            return $next($request);
        }

        $sourceLanguage = $this->newtxt->sourceLanguage();
        if ($languageCode !== $sourceLanguage
            && !in_array($languageCode, $this->newtxt->targetLanguages(), true)) {
            return $next($request);
        }

        $targetSegments = array_slice($segments, 1);
        $targetPath = '/' . implode('/', $targetSegments);

        if ($languageCode === $sourceLanguage) {
            if (!$isSafeNavigation) {
                return $next($request);
            }

            $sourceRequest = $this->duplicateWithPath($request, $targetPath);
            $response = $next($sourceRequest);

            return $response instanceof RedirectResponse
                ? $response
                : new RedirectResponse($this->pathWithQuery($targetPath, $request), 301);
        }

        $targetPrefix = strtolower((string) ($targetSegments[0] ?? ''));
        if ($targetPrefix !== '' && in_array($targetPrefix, $this->reservedTargetPrefixes(), true)) {
            return $next($request);
        }

        $localizedRequest = $this->duplicateWithPath($request, $targetPath);
        $localizedRequest->attributes->set('newtxt_language_code', $languageCode);
        $localizedRequest->attributes->set('newtxt_url_mode', 'path');

        return $next($localizedRequest);
    }

    private function resolveLanguageSubdomain(Request $request): Request
    {
        $publicDomain = $this->publicDomain();
        if ($publicDomain === '') {
            return $request;
        }

        $host = strtolower($request->getHost());
        $suffix = '.' . $publicDomain;
        if (!str_ends_with($host, $suffix)) {
            return $request;
        }

        $languageCode = substr($host, 0, -strlen($suffix));
        if (!$this->isLanguageCode($languageCode)
            || !in_array(strtolower($languageCode), $this->newtxt->targetLanguages(), true)) {
            return $request;
        }

        $server = $request->server->all();
        $server['HTTP_HOST'] = $this->hostWithOriginalPort($publicDomain, $request);
        $server['SERVER_NAME'] = $publicDomain;

        $localizedRequest = $request->duplicate(server: $server);
        $localizedRequest->attributes->set('newtxt_language_code', strtolower($languageCode));
        $localizedRequest->attributes->set('newtxt_url_mode', 'subdomain');

        return $localizedRequest;
    }

    /**
     * @return list<string>
     */
    private function pathSegments(Request $request): array
    {
        return array_values(array_filter(
            explode('/', trim($request->getPathInfo(), '/')),
            static fn (string $segment): bool => $segment !== '',
        ));
    }

    private function pathWithQuery(string $path, Request $request): string
    {
        $path = $path !== '' ? $path : '/';
        $query = $request->getQueryString();

        return $path . (is_string($query) && $query !== '' ? '?' . $query : '');
    }

    private function duplicateWithPath(Request $request, string $path): Request
    {
        $server = $request->server->all();
        $server['REQUEST_URI'] = $this->pathWithQuery($path, $request);
        $server['PATH_INFO'] = $path;

        return $request->duplicate(server: $server);
    }

    private function publicDomain(): string
    {
        $configured = strtolower(trim((string) config('newtxt.route_public_domain', '')));
        if ($configured !== '') {
            return trim($configured, '.');
        }

        $host = parse_url((string) config('app.url', ''), PHP_URL_HOST);

        return is_string($host) ? strtolower(trim($host, '.')) : '';
    }

    private function isPublicPathHost(Request $request): bool
    {
        $publicDomain = $this->publicDomain();

        return $publicDomain === '' || strtolower($request->getHost()) === $publicDomain;
    }

    private function hostWithOriginalPort(string $host, Request $request): string
    {
        $httpHost = (string) $request->server->get('HTTP_HOST', '');
        if (!str_contains($httpHost, ':')) {
            return $host;
        }

        $port = parse_url('http://' . $httpHost, PHP_URL_PORT);

        return is_int($port) && $port > 0 ? $host . ':' . $port : $host;
    }

    private function isLanguageCode(string $value): bool
    {
        return preg_match('/^[A-Za-z]{2}(?:-[A-Za-z]{2,8})?$/', $value) === 1;
    }

    /**
     * @return list<string>
     */
    private function reservedTargetPrefixes(): array
    {
        return collect((array) config('newtxt.route_reserved_prefixes', []))
            ->filter(static fn (mixed $value): bool => is_string($value) && trim($value) !== '')
            ->map(static fn (string $value): string => strtolower(trim($value, " /\t\n\r\0\x0B")))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
