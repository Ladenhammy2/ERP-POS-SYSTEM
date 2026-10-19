<?php

namespace Tests\Feature;

use Tests\TestCase;

class SpaFallbackTest extends TestCase
{
    public function test_spa_deep_link_serves_app_shell(): void
    {
        $response = $this->get('/pos.sales');

        $response->assertOk();
        $response->assertViewIs('app');
    }

    public function test_spa_deep_link_with_dot_key_serves_app_shell(): void
    {
        $this->get('/hrm.attendance')->assertOk();
        $this->get('/launcher')->assertOk();
    }

    public function test_unmatched_api_get_still_returns_404(): void
    {
        $this->get('/api/this-route-does-not-exist')->assertNotFound();
    }

    public function test_unmatched_post_is_not_served_the_app(): void
    {
        // GET fallback exists for the path but POST is never routed to it.
        $this->post('/pos.sales')->assertStatus(405);
    }

    public function test_root_still_serves_app_shell(): void
    {
        $this->get('/')->assertOk();
    }
}
