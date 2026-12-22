<?php

namespace Newtxt\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Newtxt\Laravel\Tests\TestCase;

class WidgetDirectiveTest extends TestCase
{
    public function test_published_legacy_loader_config_is_upgraded_without_losing_query(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-widget-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.newtxt.io/widget/v1/loader.js?v=existing');

        $html = Blade::render('@newtxtWidget()');

        $this->assertStringContainsString('src="https://cdn.translateseo.com/widget/v1/loader.js?v=existing"', $html);
        $this->assertStringNotContainsString('cdn.newtxt.io', $html);
    }

    public function test_similar_custom_loader_host_is_preserved(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-widget-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.newtxt.io.example.test/widget.js');

        $this->assertStringContainsString('src="https://cdn.newtxt.io.example.test/widget.js"', Blade::render('@newtxtWidget()'));
    }

    public function test_blade_directive_renders_configured_widget_script(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-widget-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.example.test/widget/v1/loader.js');
        config()->set('newtxt.navigation_mode', 'replace');
        config()->set('newtxt.private_key', 'server-private-key');
        config()->set('newtxt.api_key', 'server-api-key');

        $html = Blade::render('@newtxtWidget()');

        $this->assertStringContainsString('src="https://cdn.example.test/widget/v1/loader.js"', $html);
        $this->assertStringContainsString('data-site-key="public-widget-key"', $html);
        $this->assertStringContainsString('data-navigation-mode="replace"', $html);
        $this->assertStringContainsString('window.__newtxtFormControlProtection', $html);
        $this->assertStringContainsString("element.setAttribute('translate', 'no')", $html);
        $this->assertLessThan(
            strpos($html, 'https://cdn.example.test/widget/v1/loader.js'),
            strpos($html, 'window.__newtxtFormControlProtection'),
        );
        $this->assertStringNotContainsString('server-private-key', $html);
        $this->assertStringNotContainsString('server-api-key', $html);
    }

    public function test_blade_directive_returns_empty_output_when_disabled(): void
    {
        config()->set('newtxt.enabled', false);
        config()->set('newtxt.public_key', 'public-widget-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.example.test/widget/v1/loader.js');

        $this->assertSame('', Blade::render('@newtxtWidget()'));
    }

    public function test_blade_directive_accepts_an_isolated_surface_identity(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'main-site-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.example.test/widget/v1/loader.js');

        $html = Blade::render("@newtxtWidget(['data-site-key' => 'mini-app-site-key', 'data-navigation-mode' => 'replace'])");

        $this->assertStringContainsString('data-site-key="mini-app-site-key"', $html);
        $this->assertStringContainsString('data-navigation-mode="replace"', $html);
        $this->assertStringNotContainsString('main-site-key', $html);
    }

    public function test_widget_does_not_render_placeholder_surface_identity(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', null);
        config()->set('newtxt.widget_loader_url', 'https://cdn.example.test/widget/v1/loader.js');

        $html = Blade::render("@newtxtWidget(['data-site-key' => 'replace-with-mini-app-site-key'])");

        $this->assertSame('', $html);
    }

    public function test_form_control_protection_can_be_disabled(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-widget-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.example.test/widget/v1/loader.js');
        config()->set('newtxt.protect_form_controls', false);

        $html = Blade::render('@newtxtWidget()');

        $this->assertStringNotContainsString('window.__newtxtFormControlProtection', $html);
        $this->assertStringContainsString('https://cdn.example.test/widget/v1/loader.js', $html);
    }

    public function test_consent_and_csp_attributes_apply_to_both_widget_scripts(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-widget-key');
        config()->set('newtxt.widget_loader_url', 'https://cdn.example.test/widget/v1/loader.js');

        $html = Blade::render(<<<'BLADE'
            @newtxtWidget([
                'type' => 'text/plain',
                'nonce' => 'safe-csp-nonce',
                'data-consent-script' => true,
                'data-functional-provider' => 'newtxt',
            ])
            BLADE);

        $this->assertSame(2, substr_count($html, 'type="text/plain"'));
        $this->assertSame(2, substr_count($html, 'nonce="safe-csp-nonce"'));
        $this->assertSame(2, substr_count($html, 'data-consent-script'));
        $this->assertSame(2, substr_count($html, 'data-functional-provider="newtxt"'));
        $this->assertStringNotContainsString('safe-csp-nonce&lt;', $html);
    }
}
