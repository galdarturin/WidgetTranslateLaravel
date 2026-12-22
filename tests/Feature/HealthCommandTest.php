<?php

namespace Newtxt\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Newtxt\Laravel\Tests\TestCase;

class HealthCommandTest extends TestCase
{
    public function test_health_command_reports_ready_server_rendering_without_exposing_credentials(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-health-key');
        config()->set('newtxt.api_key', 'api-health-key');
        config()->set('newtxt.private_key', 'private-health-key');
        Route::middleware('translateseo.render')->get('/public-health-page', fn () => 'ok');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'translationMode' => 'seo',
                'targetLanguages' => [
                    ['languageCode' => 'en', 'isDefault' => true],
                    ['languageCode' => 'de', 'isDefault' => false],
                    ['languageCode' => 'fr', 'isDefault' => false],
                ],
            ]),
        ]);

        $this->assertSame(0, Artisan::call('translateseo:health', ['--json' => true]));

        $output = Artisan::output();
        $this->assertStringContainsString('"serverRenderingReady":true', $output);
        $this->assertStringNotContainsString('public-health-key', $output);
        $this->assertStringNotContainsString('api-health-key', $output);
        $this->assertStringNotContainsString('private-health-key', $output);
    }

    public function test_health_command_fails_safely_when_server_credentials_are_missing(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'replace-with-dashboard-public-key');
        config()->set('newtxt.api_key', null);
        config()->set('newtxt.private_key', null);

        Http::fake();

        $this->assertSame(1, Artisan::call('newtxt:health', ['--json' => true]));

        $output = Artisan::output();
        $this->assertStringContainsString('"publicKeyConfigured":false', $output);
        $this->assertStringContainsString('"apiReachable":null', $output);
        $this->assertStringContainsString('"serverRenderingReady":false', $output);

        Http::assertNothingSent();
    }

    public function test_health_command_rejects_client_only_account_mode(): void
    {
        config()->set('newtxt.enabled', true);
        config()->set('newtxt.public_key', 'public-health-key');
        config()->set('newtxt.api_key', 'api-health-key');
        config()->set('newtxt.private_key', 'private-health-key');

        Http::fake([
            'https://api-v1.translateseo.com/api/v1/localization/integrations/laravel/settings' => Http::response([
                'widgetSettings' => ['translationMode' => 'client'],
                'targetLanguages' => [
                    ['languageCode' => 'de', 'isDefault' => false],
                ],
            ]),
        ]);

        $this->assertSame(1, Artisan::call('newtxt:health', ['--json' => true]));

        $output = Artisan::output();
        $this->assertStringContainsString('"translationMode":"client"', $output);
        $this->assertStringContainsString('"serverRenderingReady":false', $output);
    }
}
