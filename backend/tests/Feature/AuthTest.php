<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function spa()
    {
        // sanctum only starts the session for requests coming from the stateful domain
        return $this->withHeaders(['Referer' => 'http://localhost:5173', 'Accept' => 'application/json']);
    }

    public function test_admin_can_login_and_fetch_profile(): void
    {
        $user = User::factory()->create(['username' => 'admin', 'password' => 'correct-horse-battery']);

        $this->spa()->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'correct-horse-battery'])
            ->assertOk()
            ->assertJsonPath('data.username', 'admin')
            ->assertJsonMissingPath('data.password');

        $this->spa()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id', $user->id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'status' => 'success', 'user_id' => $user->id]);
    }

    public function test_wrong_password_is_rejected_and_audited(): void
    {
        User::factory()->create(['username' => 'admin', 'password' => 'correct-horse-battery']);

        $this->spa()->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'nope-nope-nope'])
            ->assertStatus(422)
            ->assertJsonPath('errors.username.0', 'The provided credentials are incorrect.');

        $log = AuditLog::where('action', 'auth.login')->where('status', 'failure')->first();
        $this->assertNotNull($log);
        // the attempted password must never be stored
        $this->assertStringNotContainsString('nope-nope-nope', json_encode($log->context));
    }

    public function test_account_locks_after_too_many_failures(): void
    {
        $user = User::factory()->create(['username' => 'admin', 'password' => 'correct-horse-battery']);
        $user->failed_attempts = 9;
        $user->save();

        $this->spa()->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'wrong-password'])->assertStatus(422);
        $this->assertTrue($user->fresh()->isLocked());

        // even the right password is refused while locked
        $this->spa()->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'correct-horse-battery'])->assertStatus(423);
    }

    public function test_login_is_rate_limited(): void
    {
        User::factory()->create(['username' => 'admin', 'password' => 'correct-horse-battery']);

        for ($i = 0; $i < 5; $i++) {
            $this->spa()->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'x' . $i]);
        }
        $this->spa()->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'correct-horse-battery'])
            ->assertStatus(429);
    }

    public function test_validation_errors_use_the_envelope(): void
    {
        $this->spa()->postJson('/api/v1/auth/login', [])
            ->assertStatus(400)
            ->assertJsonStructure(['status', 'message', 'data', 'errors' => ['username', 'password']]);
    }

    public function test_guest_gets_401_envelope(): void
    {
        $this->spa()->getJson('/api/v1/auth/me')->assertStatus(401)->assertJsonPath('message', 'Unauthenticated');
    }

    public function test_password_change_requires_current_password(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->actingAs($user)->spa()->putJson('/api/v1/auth/password', [
            'current_password' => 'wrong-one-here',
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertStatus(422);

        $this->actingAs($user)->spa()->putJson('/api/v1/auth/password', [
            'current_password' => 'correct-horse-battery',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(400);

        $this->actingAs($user)->spa()->putJson('/api/v1/auth/password', [
            'current_password' => 'correct-horse-battery',
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertOk();

        $this->assertTrue(password_verify('a-brand-new-password', $user->fresh()->password));
    }

    public function test_cli_admin_command_refuses_second_admin(): void
    {
        $this->artisan('bn:admin', ['username' => 'admin', '--password' => 'long-enough-pass'])->assertSuccessful();
        $this->artisan('bn:admin', ['username' => 'other', '--password' => 'long-enough-pass'])->assertFailed();
        $this->assertSame(1, User::count());
    }
}
