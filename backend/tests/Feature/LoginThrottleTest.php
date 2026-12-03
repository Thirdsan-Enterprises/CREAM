<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_guessing_passwords_is_stopped_after_ten_tries_a_minute(): void
    {
        User::factory()->create(['phone' => '0700111222', 'password' => 'right-password']);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/login', ['phone' => '0700111222', 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->postJson('/api/auth/login', ['phone' => '0700111222', 'password' => 'right-password'])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->postJson('/api/auth/login', ['phone' => '0700111222', 'password' => 'right-password'])->assertOk();
    }
}
