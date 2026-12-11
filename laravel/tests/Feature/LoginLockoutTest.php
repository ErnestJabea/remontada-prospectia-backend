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
            ->assertJson(['code' => 'ACCOUNT_TEMPORARILY_LOCKED'])
            ->assertHeader('Retry-After');
    }

    public function test_lockout_is_bypassed_when_disabled(): void
    {
        config(['remontada.login_lockout_disabled' => true]);
        $user = $this->createTestUser([
            'failed_login_attempts' => 5,
            'blocked_until' => DB::raw('DATE_ADD(NOW(), INTERVAL 30 MINUTE)'),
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

    public function test_expired_lock_starts_a_new_attempt_window(): void
    {
        config(['remontada.login_lockout_disabled' => false]);
        $user = $this->createTestUser(['failed_login_attempts' => 9, 'blocked_until' => DB::raw('DATE_SUB(NOW(), INTERVAL 1 MINUTE)')]);
        $payload = ['username' => $user['username'], 'password' => 'Wrong-Pass-123!', 'clientType' => 'web_portal'];
        $this->postJson('/api/v1/auth/login', $payload)->assertStatus(401);
        $this->assertDatabaseHas('users', ['id' => $user['id'], 'failed_login_attempts' => 1, 'blocked_until' => null]);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/v1/auth/login', $payload)->assertStatus(401);
        }
        $this->postJson('/api/v1/auth/login', array_merge($payload, ['password' => 'Valid-Pass-123!']))
            ->assertStatus(403)->assertJson(['code' => 'ACCOUNT_TEMPORARILY_LOCKED']);
    }

    public function test_correct_password_works_after_expiry_even_with_another_php_timezone(): void
    {
        config(['remontada.login_lockout_disabled' => false]);
        $user = $this->createTestUser(['failed_login_attempts' => 5, 'blocked_until' => DB::raw('DATE_SUB(NOW(), INTERVAL 1 MINUTE)')]);
        $previous = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Honolulu');
            $this->postJson('/api/v1/auth/login', ['username' => $user['username'], 'password' => 'Valid-Pass-123!', 'clientType' => 'web_portal'])->assertOk();
        } finally {
            date_default_timezone_set($previous);
        }
        $this->assertDatabaseHas('users', ['id' => $user['id'], 'failed_login_attempts' => 0, 'blocked_until' => null]);
    }

    public function test_active_lock_is_not_extended_and_uses_database_clock(): void
    {
        config(['remontada.login_lockout_disabled' => false]);
        $user = $this->createTestUser(['failed_login_attempts' => 5, 'blocked_until' => DB::raw('DATE_ADD(NOW(), INTERVAL 30 MINUTE)')]);
        $before = DB::table('users')->where('id', $user['id'])->value('blocked_until');
        $previous = date_default_timezone_get();
        try {
            date_default_timezone_set('Pacific/Kiritimati');
            $response = $this->postJson('/api/v1/auth/login', ['username' => $user['username'], 'password' => 'Valid-Pass-123!', 'clientType' => 'web_portal'])->assertStatus(403);
            $this->assertGreaterThan(1700, $response->json('retryAfterSeconds'));
        } finally {
            date_default_timezone_set($previous);
        }
        $this->assertDatabaseHas('users', ['id' => $user['id'], 'failed_login_attempts' => 5, 'blocked_until' => $before]);
    }

    public function test_unlock_command_only_unlocks_target_and_keeps_password(): void
    {
        $target = $this->createTestUser(['failed_login_attempts' => 5, 'blocked_until' => DB::raw('DATE_ADD(NOW(), INTERVAL 30 MINUTE)')]);
        $other = $this->createTestUser(['failed_login_attempts' => 5]);
        $hash = DB::table('users')->where('id', $target['id'])->value('password');
        $this->artisan('remontada:unlock-account', ['username' => $target['username']])->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => $target['id'], 'failed_login_attempts' => 0, 'blocked_until' => null, 'password' => $hash]);
        $this->assertDatabaseHas('users', ['id' => $other['id'], 'failed_login_attempts' => 5]);
        $this->assertDatabaseHas('crm_audit_logs', ['user_id' => $target['id'], 'action_type' => 'ACCOUNT_UNLOCK_CLI', 'ip_address' => '127.0.0.1']);
    }

    public function test_unlock_command_refuses_inactive_or_missing_accounts(): void
    {
        $user = $this->createTestUser(['is_active' => 0, 'failed_login_attempts' => 5]);
        $this->artisan('remontada:unlock-account', ['username' => $user['username']])->assertFailed();
        $this->artisan('remontada:unlock-account', ['username' => 'absent-'.uniqid()])->assertFailed();
        $this->assertDatabaseHas('users', ['id' => $user['id'], 'is_active' => 0, 'failed_login_attempts' => 5]);
    }
}
