<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsTest extends TestCase
{
    private function preflight(string $origin)
    {
        return $this->call('OPTIONS', '/api/organizations/by-url', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
    }

    public function test_any_sifu_subdomain_is_allowed(): void
    {
        foreach (['https://hong-ha.sifu.ro', 'https://demo.sifu.ro', 'https://sifu.ro'] as $origin) {
            $this->preflight($origin)->assertHeader('Access-Control-Allow-Origin', $origin);
        }
    }

    public function test_lookalike_origins_are_rejected(): void
    {
        foreach (['https://evil-sifu.ro', 'https://sifu.ro.evil.com', 'http://hong-ha.sifu.ro'] as $origin) {
            $this->assertNotSame($origin, $this->preflight($origin)->headers->get('Access-Control-Allow-Origin'));
        }
    }
}
