<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

class CorsAndSecurityHeadersTest extends TestCase
{
    public function test_operations_cors_uses_explicit_origins_methods_and_headers_with_credentials(): void
    {
        $cors = config('cors');

        $this->assertTrue((bool) ($cors['supports_credentials'] ?? false));
        $this->assertNotContains('*', $cors['allowed_origins'] ?? []);
        $this->assertNotContains('*', $cors['allowed_methods'] ?? []);
        $this->assertNotContains('*', $cors['allowed_headers'] ?? []);

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            $this->assertContains($method, $cors['allowed_methods'] ?? []);
        }

        foreach (['Authorization', 'Content-Type', 'X-XSRF-TOKEN', 'X-App-Key', 'X-Tenant-ID', 'X-Device-Id', 'X-Bakong-Token'] as $header) {
            $this->assertContains($header, $cors['allowed_headers'] ?? []);
        }
    }

    public function test_operations_responses_include_xss_and_csp_security_headers(): void
    {
        $response = $this->get('/up');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
    }
}
