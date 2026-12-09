<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_the_api_is_available_at_both_supported_prefixes(): void
    {
        foreach (['/api/health', '/backend/api/health'] as $path) {
            $this->getJson($path)->assertOk()->assertExactJson(['status' => 'ok']);
        }
    }
}
