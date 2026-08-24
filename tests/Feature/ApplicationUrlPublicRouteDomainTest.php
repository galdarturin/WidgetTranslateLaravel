<?php

namespace Newtxt\Laravel\Tests\Feature;

use Newtxt\Laravel\Tests\TestCase;

class ApplicationUrlPublicRouteDomainTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('newtxt.route_public_domain', null);
        $app['config']->set('app.url', 'https://public.example.test');
    }

    public function test_application_url_restricts_the_translated_sitemap_route_by_default(): void
    {
        $this->get('https://public.example.test/translate-sitemap.xml')->assertOk();
        $this->get('https://panel.example.test/translate-sitemap.xml')->assertNotFound();
        $this->get('https://api.example.test/translate-sitemap.xml')->assertNotFound();
    }
}
