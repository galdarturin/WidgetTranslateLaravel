<?php

namespace Newtxt\Laravel\Tests\Feature;

use Newtxt\Laravel\Tests\TestCase;

class PublicRouteDomainTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('newtxt.route_public_domain', 'public.example.test');
    }

    public function test_translated_sitemap_route_is_restricted_to_the_public_domain(): void
    {
        $this->get('https://public.example.test/translate-sitemap.xml')->assertOk();
        $this->get('https://panel.example.test/translate-sitemap.xml')->assertNotFound();
        $this->get('https://api.example.test/translate-sitemap.xml')->assertNotFound();
    }
}
