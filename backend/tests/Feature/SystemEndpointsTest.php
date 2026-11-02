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
            ->assertHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->assertHeaderMissing('X-Powered-By');
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_appearance_without_an_organization_returns_the_factory_defaults(): void
    {
        $this->getJson('/api/apariencia')
            ->assertOk()
            ->assertJsonPath('data.product_name', 'Sello de Software')
            ->assertJsonPath('data.primary', '#1D4F91')
            ->assertJsonPath('data.accent', '#D97706');
    }

    public function test_validation_and_limit_messages_are_in_spanish(): void
    {
        $this->postJson('/api/auth/ingresar', [])->assertStatus(422)->assertJsonPath('errors.email.0', 'Falta el correo.');

        for ($i = 0; $i < 60; $i++) {
            $this->postJson('/api/auth/recuperar', ['email' => 'x@ejemplo.test']);
        }
        $this->assertStringStartsWith('Demasiad', $this->postJson('/api/auth/recuperar', ['email' => 'x@ejemplo.test'])->assertStatus(429)->json('message'));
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
