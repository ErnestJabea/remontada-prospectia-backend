<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoginLockoutTest extends TestCase
{
    use DatabaseTransactions;

    private function createTestUser(array $overrides = []): array
    {
        $tag = strtolower(substr(uniqid(), -6));
        $username = "locktest-{$tag}";
        $id = DB::table('users')->insertGetId(array_merge([
            'username' => $username,
            'password' => password_hash('Valid-Pass-123!', PASSWORD_BCRYPT, ['cost' => 4]),
            'full_name' => "Lock Test {$tag}",
            'email' => "{$username}@example.test",
            'role' => 'DIRECTION',
            'is_active' => 1,
            'is_verified' => 1,
            'mfa_enabled' => 0,
            'failed_login_attempts' => 0,
            'blocked_until' => null,
        ], $overrides));

        return ['id' => $id, 'username' => $username];
    }

    public function test_lockout_blocks_user_after_five_failures_when_enabled(): void
    {
        config(['remontada.login_lockout_disabled' => false]);
        $user = $this->createTestUser(['failed_login_attempts' => 4]);

        $this->postJson('/api/v1/auth/login', [
            'username' => $user['username'],
            'password' => 'Wrong-Pass-123!',
            'clientType' => 'web_portal',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'username' => $user['username'],
            'password' => 'Valid-Pass-123!',
            'clientType' => 'web_portal',
        ])->assertStatus(403)
            ->assertJson(['error' => 'Compte temporairement bloque.']);
    }

    public function test_lockout_is_bypassed_when_disabled(): void
    {
        config(['remontada.login_lockout_disabled' => true]);
        $user = $this->createTestUser([
            'failed_login_attempts' => 5,
            'blocked_until' => date('Y-m-d H:i:s', time() + 1800),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'username' => $user['username'],
            'password' => 'Wrong-Pass-123!',
            'clientType' => 'web_portal',
        ])->assertStatus(401);

        $row = DB::selectOne('SELECT failed_login_attempts, blocked_until FROM users WHERE id = ?', [$user['id']]);
        $this->assertSame(5, (int) $row->failed_login_attempts);
        $this->assertNotNull($row->blocked_until);

        $this->postJson('/api/v1/auth/login', [
            'username' => $user['username'],
            'password' => 'Valid-Pass-123!',
            'clientType' => 'web_portal',
        ])->assertStatus(200);
    }
}
