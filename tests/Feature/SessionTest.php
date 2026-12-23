<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_manually_created_account_can_log_in_and_out(): void
    {
        $this->artisan('engapp:user:create')
            ->expectsQuestion('Name', 'EngApp learner')
            ->expectsQuestion('Email', 'LEARNER@example.com')
            ->expectsQuestion('Password', 'example-test-password')
            ->expectsQuestion('Confirm password', 'example-test-password')
            ->assertSuccessful();

        $user = User::query()->sole();
        $this->assertSame('learner@example.com', $user->email);
        $this->assertTrue(Hash::check('example-test-password', $user->password));

        $this->get('/api/me')->assertUnauthorized();
        $this->get('/api/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
        $this->postJson('/api/login', [
            'email' => 'LEARNER@example.com',
            'password' => 'example-test-password',
        ])->assertOk()->assertExactJson([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'can_sync_english_galaxy' => false,
                'study_settings' => ['methods' => ['ru_card', 'en_card'], 'accent' => 'en-GB', 'tasks_per_word' => 'all', 'show_illustrations' => true],
            ],
        ]);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.id', $user->id);
        $this->postJson('/api/logout')->assertNoContent();
        $this->getJson('/api/me')->assertUnauthorized();
    }
}
