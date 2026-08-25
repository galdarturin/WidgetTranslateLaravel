<?php

namespace Newtxt\Laravel\Tests\Feature;

use Illuminate\Http\Request;
use Newtxt\Laravel\Http\Middleware\ResolveNewtxtLanguageRoute;
use Newtxt\Laravel\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

class RouteResolverTest extends TestCase
{
    public function test_language_path_is_rewritten_and_exposed_as_trusted_context(): void
    {
        config()->set('newtxt.source_language', 'en');
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('/fr/about?utm_source=test', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $localized): Response => response()->json([
                'path' => $localized->getPathInfo(),
                'query' => $localized->getQueryString(),
                'language' => $localized->attributes->get('newtxt_language_code'),
                'urlMode' => $localized->attributes->get('newtxt_url_mode'),
            ]),
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'path' => '/about',
            'query' => 'utm_source=test',
            'language' => 'fr',
            'urlMode' => 'path',
        ], json_decode((string) $response->getContent(), true));
    }

    public function test_localized_post_path_is_rewritten_without_changing_the_request_payload(): void
    {
        config()->set('newtxt.source_language', 'en');
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('/fr/favorites/recipe', 'POST', ['intent' => 'add']);

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $localized): Response => response()->json([
                'method' => $localized->getMethod(),
                'path' => $localized->getPathInfo(),
                'intent' => $localized->input('intent'),
                'language' => $localized->attributes->get('newtxt_language_code'),
            ]),
        );

        $this->assertSame([
            'method' => 'POST',
            'path' => '/favorites/recipe',
            'intent' => 'add',
            'language' => 'fr',
        ], json_decode((string) $response->getContent(), true));
    }

    public function test_source_language_path_redirects_to_the_canonical_source_path(): void
    {
        config()->set('newtxt.source_language', 'en');
        $request = Request::create('/en/about?utm_source=test', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (): Response => response('unexpected'),
        );

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('/about?utm_source=test', $response->headers->get('Location'));
    }

    public function test_source_language_path_preserves_a_business_canonical_redirect(): void
    {
        config()->set('newtxt.source_language', 'en');
        $request = Request::create('/en/blog/old-slug?utm_source=test', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static function (Request $sourceRequest): Response {
                self::assertSame('/blog/old-slug', $sourceRequest->getPathInfo());

                return new \Illuminate\Http\RedirectResponse('/blog/current-slug?utm_source=test', 301);
            },
        );

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('/blog/current-slug?utm_source=test', $response->headers->get('Location'));
    }

    public function test_reserved_application_paths_are_not_shadowed_by_a_language_prefix(): void
    {
        config()->set('newtxt.route_reserved_prefixes', ['dashboard']);
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('/fr/dashboard', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $unchanged): Response => response($unchanged->getPathInfo()),
        );

        $this->assertSame('/fr/dashboard', $response->getContent());
        $this->assertFalse($request->attributes->has('newtxt_language_code'));
    }

    public function test_two_letter_reserved_root_path_bypasses_language_resolution(): void
    {
        config()->set('newtxt.route_reserved_prefixes', ['up']);
        $request = Request::create('/up', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $unchanged): Response => response($unchanged->getPathInfo()),
        );

        $this->assertSame('/up', $response->getContent());
        $this->assertFalse($request->attributes->has('newtxt_language_code'));
    }

    public function test_language_subdomain_is_rewritten_to_the_public_application_host(): void
    {
        config()->set('newtxt.route_public_domain', 'example.test');
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('https://fr.example.test/about', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $localized): Response => response()->json([
                'host' => $localized->getHost(),
                'path' => $localized->getPathInfo(),
                'language' => $localized->attributes->get('newtxt_language_code'),
                'urlMode' => $localized->attributes->get('newtxt_url_mode'),
            ]),
        );

        $this->assertSame([
            'host' => 'example.test',
            'path' => '/about',
            'language' => 'fr',
            'urlMode' => 'subdomain',
        ], json_decode((string) $response->getContent(), true));
    }

    public function test_unknown_language_prefix_is_not_rewritten(): void
    {
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('/xx/about', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $unchanged): Response => response($unchanged->getPathInfo()),
        );

        $this->assertSame('/xx/about', $response->getContent());
        $this->assertFalse($request->attributes->has('newtxt_language_code'));
    }

    public function test_language_path_is_not_rewritten_on_non_public_domains(): void
    {
        config()->set('newtxt.route_public_domain', 'example.test');
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('https://panel.example.test/fr/about', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $unchanged): Response => response($unchanged->getPathInfo()),
        );

        $this->assertSame('/fr/about', $response->getContent());
        $this->assertFalse($request->attributes->has('newtxt_language_code'));
    }

    public function test_application_url_is_the_public_host_fallback(): void
    {
        config()->set('newtxt.route_public_domain', null);
        config()->set('app.url', 'https://example.test');
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('https://panel.example.test/fr/about', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $unchanged): Response => response($unchanged->getPathInfo()),
        );

        $this->assertSame('/fr/about', $response->getContent());
        $this->assertFalse($request->attributes->has('newtxt_language_code'));
    }

    public function test_disabled_integration_does_not_rewrite_language_routes(): void
    {
        config()->set('newtxt.enabled', false);
        config()->set('newtxt.target_languages', ['fr']);
        $request = Request::create('/fr/about', 'GET');

        $response = app(ResolveNewtxtLanguageRoute::class)->handle(
            $request,
            static fn (Request $unchanged): Response => response($unchanged->getPathInfo()),
        );

        $this->assertSame('/fr/about', $response->getContent());
        $this->assertFalse($request->attributes->has('newtxt_language_code'));
    }
}
