<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_first_visit_is_sent_to_market_selection(): void
    {
        $response = $this->get('/');

        $response->assertRedirect(route('market.selection', ['return_to' => '/']));
    }
}
