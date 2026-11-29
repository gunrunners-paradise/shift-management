<?php

namespace Tests\Feature;

use App\Auth\AccountUserProvider;
use App\Models\User;
use App\Services\AccountManagementService;
use App\Services\ProfileService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LoginPasswordRehashTest extends TestCase
{
    use DatabaseMigrations;

    private const OLD_PASSWORD = 'Earlier-password';

    private const NEW_PASSWORD = 'Replacement-password';

    #[DataProvider('passwordChanges')]
    public function test_a_login_with_an_old_snapshot_preserves_the_committed_password_and_stays_signed_out(bool $managerReset): void
    {
        $account = User::factory()->create(['password' => self::OLD_PASSWORD])->refresh();
        $loginSnapshot = clone $account;
        Hash::driver()->setRounds(5);

        if ($managerReset) {
            $manager = User::factory()->manager()->create();
            app(AccountManagementService::class)->resetPassword($manager, $account, self::NEW_PASSWORD);
        } else {
            app(ProfileService::class)->changePassword($account, self::OLD_PASSWORD, self::NEW_PASSWORD, 'profile-session');
        }
        $committedHash = $account->fresh()->password;

        // Supply the account as previously read by an overlapping login. Only the
        // initial read is stubbed. The guard, password check and MariaDB write are real.
        $guard = Auth::guard();
        $provider = $guard->getProvider();
        $this->assertInstanceOf(AccountUserProvider::class, $provider);
        $snapshotProvider = Mockery::mock(AccountUserProvider::class, [$provider->getHasher(), User::class])->makePartial();
        $snapshotProvider->shouldReceive('retrieveByCredentials')->once()->andReturn($loginSnapshot);
        $guard->setProvider($snapshotProvider);

        $this->from(route('login'))->post(route('login.store'), [
            'username' => $account->username, 'password' => self::OLD_PASSWORD,
        ])->assertRedirect(route('login'))->assertSessionHasErrors([
            'username' => 'שם המשתמש או הסיסמה שגויים, או שהחשבון אינו פעיל.',
        ])->assertSessionMissing($guard->getName());
        $this->assertGuest();
        $this->assertSame($committedHash, $account->fresh()->password);

        $guard->setProvider($provider);
        $this->post(route('login.store'), [
            'username' => $account->username, 'password' => self::OLD_PASSWORD,
        ])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->post(route('login.store'), [
            'username' => $account->username, 'password' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route($account->homeRoute()));
        $this->assertAuthenticatedAs($account);
    }

    public static function passwordChanges(): array
    {
        return ['profile change' => [false], 'manager reset' => [true]];
    }

    #[DataProvider('revokedAccountStates')]
    public function test_a_rehash_requires_an_active_account_with_the_verified_session_version(array $revocation): void
    {
        $snapshot = User::factory()->create(['password' => self::OLD_PASSWORD])->refresh();
        Hash::driver()->setRounds(5);
        DB::table('users')->where('id', $snapshot->id)->update($revocation);

        try {
            Auth::guard()->getProvider()->rehashPasswordIfRequired($snapshot, ['password' => self::OLD_PASSWORD]);
            $this->fail('The provider must reject a revoked account snapshot.');
        } catch (AuthenticationException) {
            $this->assertSame($snapshot->password, $snapshot->fresh()->password);
        }
    }

    public static function revokedAccountStates(): array
    {
        return [
            'account is inactive' => [['is_active' => false]],
            'active account has a newer session version' => [['session_version' => 1]],
        ];
    }

    public function test_an_ordinary_login_upgrades_the_hash_and_binds_its_session_to_that_hash(): void
    {
        $account = User::factory()->create(['password' => self::OLD_PASSWORD]);
        $originalHash = $account->password;
        Hash::driver()->setRounds(5);

        $this->post(route('login.store'), [
            'username' => $account->username, 'password' => self::OLD_PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route($account->homeRoute()));

        $newHash = $account->fresh()->password;
        $this->assertNotSame($originalHash, $newHash);
        $this->assertFalse(Hash::needsRehash($newHash));
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $newHash));
        $this->assertSame(Auth::guard()->hashPasswordForCookie($newHash), session('password_hash_web'));
        $this->assertAuthenticatedAs($account);
    }
}
