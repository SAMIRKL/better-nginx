<?php

namespace Tests\Unit\Nginx;

use App\Services\Nginx\CapabilityRegistry;
use PHPUnit\Framework\TestCase;

class CapabilityRegistryTest extends TestCase
{
    public function test_ubuntu_1_24_build_from_the_sandbox(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__ . '/../../Fixtures/agent/sandbox.json'), true);
        $build = $fixture['nginx.detect []']['install']['build'];
        $caps = CapabilityRegistry::detect($build, []);

        $this->assertSame('available', $caps['ssl']);
        $this->assertSame('available', $caps['http2']);
        // 1.24 has no `http2 on;` and Ubuntu doesn't build http_v3
        $this->assertSame('unavailable', $caps['http2_directive']);
        $this->assertSame('unavailable', $caps['http3']);
        $this->assertSame('available', $caps['stub_status']);
        $this->assertSame('available', $caps['gzip']);
        // --with-stream=dynamic but not loaded in this config
        $this->assertSame('unavailable', $caps['stream']);
        $this->assertSame('available', CapabilityRegistry::detect($build, ['modules/ngx_stream_module.so'])['stream']);
        $this->assertSame('unavailable', $caps['brotli']);
    }

    public function test_without_flags_and_unknown(): void
    {
        $caps = CapabilityRegistry::detect(['version' => '1.27.0', 'configure_args' => ['--without-http_gzip_module', '--with-http_v2_module'], 'with' => ['http_v2_module'], 'without' => ['http_gzip_module']]);
        $this->assertSame('unavailable', $caps['gzip']);
        $this->assertSame('available', $caps['http2_directive']);

        // no configure args at all: we don't know, so don't claim either way
        $caps = CapabilityRegistry::detect(['version' => '1.25.3']);
        $this->assertSame('unknown', $caps['gzip']);
        $this->assertSame('unknown', $caps['ssl']);
    }

    public function test_third_party_and_editions(): void
    {
        $caps = CapabilityRegistry::detect(['version' => '1.25.3', 'edition' => 'openresty', 'configure_args' => ['--x'], 'add_modules' => ['/build/ngx_brotli']]);
        $this->assertSame('available', $caps['brotli']);
        $this->assertSame('available', $caps['lua']);
        $this->assertSame('unavailable', $caps['plus_api']);
        $this->assertSame('available', CapabilityRegistry::detect(['edition' => 'plus'])['plus_api']);
    }
}
