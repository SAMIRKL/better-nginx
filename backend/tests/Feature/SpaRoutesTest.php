<?php

namespace Tests\Feature;

use Tests\TestCase;

class SpaRoutesTest extends TestCase
{
    public function test_pages_that_start_like_reserved_paths_still_get_the_spa(): void
    {
        // /updates used to fall through to a 404 because it starts with "up"
        foreach (['/updates', '/upstreams', '/apis-page', '/websites/3'] as $path) {
            $status = $this->get($path)->getStatusCode();
            $this->assertContains($status, [200, 503], "{$path} gave {$status}");
        }
        $this->get('/up')->assertOk();
        $this->getJson('/api/v1/nope')->assertNotFound();
        $this->get('/sanctum/nope')->assertNotFound();
    }
}
