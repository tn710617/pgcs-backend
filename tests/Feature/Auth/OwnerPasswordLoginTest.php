<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AccountHelpers;
use Tests\TestCase;

class OwnerPasswordLoginTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        $this->configureOwner();
    }

    public function test_hash_command_is_listed_and_produces_a_verifiable_hash(): void
    {
        Artisan::call('list');
        $this->assertStringContainsString('owner:hash-password', Artisan::output());

        $this->artisan('owner:hash-password')
            ->expectsQuestion('擁有者密碼', 'my secret pw')
            ->expectsQuestion('再輸入一次', 'my secret pw')
            ->expectsOutputToContain('OWNER_PASSWORD_HASH=')
            ->assertSuccessful();
    }

    public function test_hash_command_output_verifies_against_the_password(): void
    {
        Artisan::call('owner:hash-password', ['--password' => 'another pw']);
        preg_match("/OWNER_PASSWORD_HASH='([^']+)'/", Artisan::output(), $m);

        $this->assertNotEmpty($m[1] ?? null);
        $this->assertTrue(Hash::check('another pw', $m[1]));
    }

    public function test_correct_email_and_password_logs_in_as_owner(): void
    {
        $this->ownerPasswordLogin()
            ->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.has_passkey', false);

        $this->self()->assertOk()->assertJsonPath('data.role', 'owner');
        $this->assertSame(1, User::where('role', 'owner')->count());
    }

    public function test_wrong_password_is_rejected(): void
    {
        $this->ownerPasswordLogin(password: 'wrong')->assertUnprocessable();

        $this->self()->assertUnauthorized();
    }

    public function test_wrong_email_is_rejected(): void
    {
        $this->ownerPasswordLogin(email: 'someone@example.com')->assertUnprocessable();

        $this->self()->assertUnauthorized();
    }

    public function test_after_too_many_failures_even_the_correct_password_is_temporarily_rejected(): void
    {
        $max = config('accounts.owner_login.max_attempts');

        for ($i = 0; $i < $max; $i++) {
            $this->ownerPasswordLogin(password: 'wrong')->assertUnprocessable();
        }

        $this->ownerPasswordLogin()
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'retry_after']);
        $this->self()->assertUnauthorized();

        $this->travel(config('accounts.owner_login.lockout_seconds') + 1)->seconds();

        $this->ownerPasswordLogin()->assertOk();
    }

    public function test_owner_cannot_log_in_when_no_hash_is_configured(): void
    {
        config(['accounts.owner.password_hash' => null]);

        $this->ownerPasswordLogin()->assertUnprocessable();
    }
}
