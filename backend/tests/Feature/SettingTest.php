<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_with_dotted_keys_and_stored_values_win(): void
    {
        config(['betternginx.defaults' => ['acme.directory' => 'letsencrypt', 'backups.retention_count' => 14]]);
        $this->assertSame('letsencrypt', Setting::get('acme.directory'));
        $this->assertSame(14, Setting::get('backups.retention_count'));
        $this->assertSame('fallback', Setting::get('no.such.key', 'fallback'));

        Setting::put('acme.directory', 'custom');
        $this->assertSame('custom', Setting::get('acme.directory'));
    }
}
