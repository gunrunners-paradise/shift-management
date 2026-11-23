<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ProfileService;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PasswordChangeRateLimitTest extends TestCase
{
    // Real commits are needed to exercise failure persistence and afterCommit.
    use DatabaseMigrations;

    private const CURRENT_PASSWORD = 'Existing-long-password-93';

    private const NEW_PASSWORD = 'New-password-84';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-23 12:00:00', 'Asia/Jerusalem'));
    }

    #[DataProvider('roles')]
    public function test_five_wrong_attempts_block_only_password_changes_and_preserve_account_and_sessions(string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'password' => self::CURRENT_PASSWORD]);
        $originalAccount = $user->refresh()->getAttributes();
        DB::table('sessions')->insert([
            'id' => 'other-device', 'user_id' => $user->id,
            'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);

        $this->recordFailures($user, 4);
        $this->assertCooldown($this->attempt($user), 900);
        $this->assertCooldown($this->attempt($user, self::CURRENT_PASSWORD), 900);

        $this->assertSame($originalAccount, $user->fresh()->getAttributes());
        $this->assertDatabaseHas('sessions', ['id' => 'other-device']);
        $this->assertAuthenticatedAs($user);
        // Carry the session cookie into the redirected GET, as a browser does.
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->get(route('profile.edit'))->assertOk()->assertSee('יותר מדי ניסיונות');
        $this->get(route($user->homeRoute()))->assertOk();
        foreach (['current_password', 'password', 'password_confirmation'] as $field) {
            $this->assertNull(session('_old_input.'.$field));
        }
    }

    public static function roles(): array
    {
        return ['worker' => ['worker'], 'manager' => ['manager']];
    }

    public function test_window_starts_at_first_failure_and_blocked_requests_do_not_extend_it(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $this->recordFailures($user, 1);

        $this->travel(14)->minutes();
        $this->recordFailures($user, 3);
        $this->assertCooldown($this->attempt($user), 60);

        $this->travel(30)->seconds();
        $this->assertCooldown($this->attempt($user, self::CURRENT_PASSWORD), 30);
        $this->travel(30)->seconds();

        $this->attempt($user, self::CURRENT_PASSWORD)->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_failures_below_the_limit_expire_and_start_a_new_window(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $this->recordFailures($user, 4);

        $this->travel(15)->minutes();

        $this->recordFailures($user, 4);
        $this->attempt($user, self::CURRENT_PASSWORD)->assertSessionHasNoErrors();
    }

    public function test_new_sessions_csrf_tokens_and_addresses_cannot_reset_the_account_allowance(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($attempt + 1)]);
            $this->withSession(['_token' => 'synthetic-csrf-'.$attempt]);
            $this->recordFailures($user, 1);
        }
        $this->assertCooldown($this->attempt($user), 900);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10']);
        $this->post(route('login.store'), [
            'username' => $user->username, 'password' => self::CURRENT_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route($user->homeRoute()));

        $this->assertCooldown($this->attempt($user, self::CURRENT_PASSWORD), 900);
        $this->assertAuthenticatedAs($user);
    }

    public function test_one_accounts_lockout_does_not_block_another_account(): void
    {
        $firstUser = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $secondUser = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $this->recordFailures($firstUser, 4);
        $this->assertCooldown($this->attempt($firstUser), 900);
        $this->flushSession();

        $this->attempt($secondUser, self::CURRENT_PASSWORD)->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $secondUser->fresh()->password));
        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $firstUser->fresh()->password));
    }

    public function test_successful_password_change_provides_a_fresh_failure_allowance(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $this->recordFailures($user, 4);

        $this->attempt($user, self::CURRENT_PASSWORD)->assertSessionHasNoErrors();

        $this->recordFailures($user, 4);
        $this->attempt($user, self::NEW_PASSWORD, 'Second-password-75')->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Second-password-75', $user->fresh()->password));
    }

    public function test_invalid_forms_do_not_consume_current_password_checks(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->attempt($user, 'Incorrect-password', 'short')->assertSessionHasErrors('password');
        }

        $this->attempt($user, self::CURRENT_PASSWORD)->assertSessionHasNoErrors();
    }

    public function test_json_clients_receive_hebrew_validation_feedback_during_cooldown(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $this->recordFailures($user, 4);
        $this->assertCooldown($this->attempt($user), 900);

        $this->actingAs($user)->putJson(route('profile.password.update'), [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password')
            ->assertJsonPath('errors.current_password.0', $this->cooldownMessage(900));

        $this->assertAuthenticatedAs($user);
    }

    public function test_database_backed_failure_counts_commit_before_validation_is_reported(): void
    {
        // This optional cache table exists only in the disposable test schema.
        // It catches a rollback bug hidden by ordinary in-memory/file caches.
        Schema::create('password_attempt_test_cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });

        try {
            config(['cache.stores.password_attempt_test' => [
                'driver' => 'database', 'table' => 'password_attempt_test_cache',
            ]]);
            RateLimiter::swap(new CacheRateLimiter(Cache::store('password_attempt_test')));
            $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);

            $this->recordFailures($user, 4);
            $this->assertCooldown($this->attempt($user), 900);
            $this->assertCooldown($this->attempt($user, self::CURRENT_PASSWORD), 900);

            $this->assertSame(2, DB::table('password_attempt_test_cache')->count());
        } finally {
            Schema::dropIfExists('password_attempt_test_cache');
        }
    }

    public function test_an_unexpected_password_write_failure_preserves_the_existing_attempt_budget(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $originalHash = $user->password;
        $this->recordFailures($user, 4);
        $failWrite = true;
        User::updating(function (User $updatedUser) use ($user, &$failWrite): void {
            if ($failWrite && $updatedUser->is($user) && $updatedUser->isDirty('password')) {
                throw new RuntimeException('Synthetic password write failure.');
            }
        });

        try {
            app(ProfileService::class)->changePassword($user, self::CURRENT_PASSWORD, self::NEW_PASSWORD, 'current-device');
            $this->fail('The synthetic database write should fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic password write failure.', $exception->getMessage());
        } finally {
            $failWrite = false;
        }

        $this->assertSame($originalHash, $user->fresh()->password);
        $this->assertCooldown($this->attempt($user), 900);
        $this->assertCooldown($this->attempt($user, self::CURRENT_PASSWORD), 900);
    }

    public function test_login_hash_refresh_preserves_the_account_cooldown(): void
    {
        $user = User::factory()->create(['password' => self::CURRENT_PASSWORD]);
        $originalHash = $user->password;
        $this->recordFailures($user, 4);
        $this->assertCooldown($this->attempt($user), 900);
        $this->post(route('logout'))->assertRedirect(route('login'));

        // Exercise Laravel's automatic login rehash, without changing any
        // deployment configuration or the account's actual password.
        Hash::driver()->setRounds(5);
        $this->post(route('login.store'), [
            'username' => $user->username, 'password' => self::CURRENT_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route($user->homeRoute()));

        $this->assertNotSame($originalHash, $user->fresh()->password);
        $this->assertCooldown($this->attempt($user, self::CURRENT_PASSWORD), 900);
    }

    private function recordFailures(User $user, int $count): void
    {
        for ($attempt = 0; $attempt < $count; $attempt++) {
            $this->attempt($user)->assertSessionHasErrors([
                'current_password' => 'הסיסמה הנוכחית אינה נכונה.',
            ]);
        }
    }

    private function attempt(User $user, string $currentPassword = 'Incorrect-password', string $newPassword = self::NEW_PASSWORD): TestResponse
    {
        return $this->actingAs($user->fresh())->from(route('profile.edit'))->put(route('profile.password.update'), [
            'current_password' => $currentPassword,
            'password' => $newPassword, 'password_confirmation' => $newPassword,
        ]);
    }

    private function assertCooldown(TestResponse $response, int $seconds): void
    {
        $response->assertRedirect(route('profile.edit'))->assertSessionHasErrors([
            'current_password' => $this->cooldownMessage($seconds),
        ]);
    }

    private function cooldownMessage(int $seconds): string
    {
        return "בוצעו יותר מדי ניסיונות לשינוי סיסמה. נסו שוב בעוד {$seconds} שניות. אפשר להמשיך להשתמש במערכת.";
    }
}
