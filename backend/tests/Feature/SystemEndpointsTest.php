<?php

namespace Tests\Feature;

use Tests\TestCase;

class SystemEndpointsTest extends TestCase
{
    public function test_status_responds_with_security_headers(): void
    {
        $response = $this->getJson('/api/estado');

        $response->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeaderMissing('X-Powered-By');
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_appearance_without_an_organization_returns_the_factory_defaults(): void
    {
        $this->getJson('/api/apariencia')
            ->assertOk()
            ->assertJsonPath('data.product_name', 'TaskFlow Audit')
            ->assertJsonPath('data.primary', '#0A3A73')
            ->assertJsonPath('data.accent', '#F4B400');
    }

    public function test_the_root_does_not_reveal_the_framework_version(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $this->assertStringNotContainsString('Laravel', $response->getContent());
        $this->assertStringNotContainsString(app()->version(), $response->getContent());
    }

    public function test_errors_do_not_reveal_internal_details(): void
    {
        $response = $this->getJson('/api/no-existe');

        $response->assertNotFound();
        $this->assertStringNotContainsString('vendor', $response->getContent());
    }
}
