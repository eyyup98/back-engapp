<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_returns_ok(): void
    {
        $this->get('/api/health')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }
}
