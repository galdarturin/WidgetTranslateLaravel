<?php

namespace Newtxt\Laravel\Tests\Unit;

use Newtxt\Laravel\Html\VolatileHtmlValues;
use PHPUnit\Framework\TestCase;

class VolatileHtmlValuesTest extends TestCase
{
    public function test_security_values_are_masked_and_restored_from_the_current_response(): void
    {
        $values = new VolatileHtmlValues();
        $source = '<html><head><meta name="csrf-token" content="current-meta"><script nonce="current-nonce"></script></head>'
            .'<body><form><input type="hidden" name="_token" value="current-token"></form></body></html>';

        $masked = $values->mask($source);

        $this->assertStringNotContainsString('current-meta', $masked);
        $this->assertStringNotContainsString('current-nonce', $masked);
        $this->assertStringNotContainsString('current-token', $masked);

        $restored = $values->restore($masked, $source);

        $this->assertStringContainsString('content="current-meta"', $restored);
        $this->assertStringContainsString('nonce="current-nonce"', $restored);
        $this->assertStringContainsString('value="current-token"', $restored);
    }
}
