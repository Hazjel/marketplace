<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * An API call without a token answers 401 JSON whatever the Accept header.
 * Without the header it used to fail with 500 "Route [login] not defined"
 * (seen on GET /api/withdrawal from curl in the 2026-12-10 incident).
 */
class UnauthenticatedApiTest extends TestCase
{
    use RefreshDatabase;

    private function assertUnauthenticated(TestResponse $response): void
    {
        $response->assertStatus(401)
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'success' => false,
                'message' => 'Sesi telah berakhir, silakan login kembali',
            ]);
    }

    public function test_without_token_and_without_accept_header_is_401_json(): void
    {
        $this->assertUnauthenticated($this->get('/api/withdrawal'));
    }

    public function test_without_token_and_with_a_browser_accept_header_is_401_json(): void
    {
        $this->assertUnauthenticated($this->get('/api/withdrawal', ['Accept' => 'text/html']));
    }

    public function test_without_token_and_with_json_accept_header_is_401_json(): void
    {
        $this->assertUnauthenticated($this->getJson('/api/withdrawal'));
    }

    public function test_a_write_without_token_and_without_accept_header_is_401_json(): void
    {
        $this->assertUnauthenticated($this->post('/api/withdrawal', ['amount' => 50000]));
    }
}
