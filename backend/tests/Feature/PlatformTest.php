<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** HTTPS behind the proxy, guests on the API, the API documentation. */
class PlatformTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_guest_gets_401_whatever_the_accept_header(): void
    {
        $this->get('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('message', 'Unauthenticated.');
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_scheme_comes_from_the_https_proxy_but_client_ip_does_not(): void
    {
        Route::get('/_scheme', fn () => response()->json(['secure' => request()->isSecure(), 'ip' => request()->ip()]));
        $this->get('/_scheme', ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '6.6.6.6'])
            ->assertJsonPath('secure', true)
            ->assertJsonPath('ip', '127.0.0.1');            // a client-supplied address would dodge the login lockout
    }

    public function test_api_docs_are_served_with_their_own_narrow_policy(): void
    {
        $page = $this->get('/api/docs')->assertOk();
        $csp = $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringNotContainsString("script-src 'self' 'unsafe-inline'", $csp);
        $this->assertStringContainsString('/api/v1/einvoices', $page->getContent());
        $this->get('/api/docs.openapi')->assertOk();
        // The JSON API keeps the strict policy.
        $this->assertSame("default-src 'none'; frame-ancestors 'none'; base-uri 'none'",
            $this->getJson('/api/v1/auth/me')->headers->get('Content-Security-Policy'));
    }
}
