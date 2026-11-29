<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountManagementService;
use App\Services\ProfileService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\ConcurrentProcesses;
use Tests\TestCase;

class ProfileConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('The MariaDB races require PHP pcntl and local socket pairs.');
        }
    }

    public function test_two_simultaneous_password_changes_cannot_both_reuse_the_old_current_password(): void
    {
        $currentPassword = 'Current-test-password-93';
        $firstPassword = 'First-new-pass-84';
        $secondPassword = 'Second-new-pass-75';
        $user = User::factory()->create(['password' => $currentPassword]);

        $results = ConcurrentProcesses::run([
            'first-device' => function () use ($user, $currentPassword, $firstPassword): string {
                try {
                    app(ProfileService::class)->changePassword($user, $currentPassword, $firstPassword, 'first-device');

                    return 'changed';
                } catch (AuthorizationException) {
                    return 'rejected';
                }
            },
            'second-device' => function () use ($user, $currentPassword, $secondPassword): string {
                try {
                    app(ProfileService::class)->changePassword($user, $currentPassword, $secondPassword, 'second-device');

                    return 'changed';
                } catch (AuthorizationException) {
                    return 'rejected';
                }
            },
        ]);

        sort($results);
        $this->assertSame(['changed', 'rejected'], $results);
        $hash = $user->fresh()->password;
        $firstWon = Hash::check($firstPassword, $hash);
        $secondWon = Hash::check($secondPassword, $hash);
        $this->assertNotSame($firstWon, $secondWon);
        $this->assertFalse(Hash::check($currentPassword, $hash));
    }

    public function test_profile_update_racing_deactivation_never_reactivates_or_elevates_the_worker(): void
    {
        $manager = User::factory()->manager()->create();
        $worker = User::factory()->create(['first_name' => 'Original']);

        $results = ConcurrentProcesses::run([
            'profile' => function () use ($worker): string {
                try {
                    app(ProfileService::class)->update($worker, [
                        'first_name' => 'Updated',
                        'last_name' => 'Worker',
                        'gender' => 'other',
                        'birth_date' => null,
                    ]);

                    return 'updated';
                } catch (AuthorizationException) {
                    return 'rejected';
                }
            },
            'deactivate' => function () use ($manager, $worker): string {
                app(AccountManagementService::class)->deactivate($manager, $worker);

                return 'deactivated';
            },
        ]);

        $this->assertSame('deactivated', $results['deactivate']);
        $this->assertContains($results['profile'], ['updated', 'rejected']);
        $worker->refresh();
        $this->assertFalse($worker->is_active);
        $this->assertSame('worker', $worker->role);
        $this->assertSame($results['profile'] === 'updated' ? 'Updated' : 'Original', $worker->first_name);
    }

    public function test_simultaneous_guesses_share_five_checks_across_independent_processes(): void
    {
        $user = User::factory()->create(['password' => 'Current-test-password-93']);
        $originalHash = $user->password;
        $cacheDirectory = sys_get_temp_dir().'/profile-password-race-'.Str::uuid();

        try {
            // Unlike the usual array cache, these files are shared by every
            // fork, matching Apache workers on the single-server deployment.
            config(['cache.stores.password_race' => [
                'driver' => 'file', 'path' => $cacheDirectory,
            ]]);
            RateLimiter::swap(new CacheRateLimiter(Cache::store('password_race')));
            $operations = [];

            for ($attempt = 0; $attempt < 8; $attempt++) {
                $operations['device-'.$attempt] = function () use ($user, $attempt): string {
                    $checks = 0;
                    Hash::partialMock()->shouldReceive('check')->andReturnUsing(
                        function (string $password, string $hash) use (&$checks): bool {
                            $checks++;

                            return password_verify($password, $hash);
                        }
                    );

                    try {
                        app(ProfileService::class)->changePassword($user, 'Incorrect-password', 'New-password-84', 'device-'.$attempt);

                        return 'unexpected-success';
                    } catch (ValidationException $exception) {
                        $message = $exception->errors()['current_password'][0];
                        $outcome = str_contains($message, 'יותר מדי ניסיונות') ? 'cooldown' : 'incorrect';

                        return $outcome.':'.$checks;
                    }
                };
            }

            $results = array_values(ConcurrentProcesses::run($operations));

            // Four ordinary errors, a fifth checked guess announcing lockout,
            // then three rejections before any expensive password verification.
            $this->assertSame(4, count(array_keys($results, 'incorrect:1', true)));
            $this->assertSame(1, count(array_keys($results, 'cooldown:1', true)));
            $this->assertSame(3, count(array_keys($results, 'cooldown:0', true)));
            $this->assertSame($originalHash, $user->fresh()->password);
        } finally {
            File::deleteDirectory($cacheDirectory);
        }
    }

    public function test_a_new_guess_waits_for_successful_password_change_cleanup(): void
    {
        $user = User::factory()->create(['password' => 'Current-test-password-93']);
        $cacheDirectory = sys_get_temp_dir().'/profile-password-cleanup-race-'.Str::uuid();

        try {
            config(['cache.stores.password_cleanup_race' => [
                'driver' => 'file', 'path' => $cacheDirectory,
            ]]);
            $cache = Cache::store('password_cleanup_race');
            RateLimiter::swap(new CacheRateLimiter($cache));

            for ($attempt = 0; $attempt < 4; $attempt++) {
                try {
                    app(ProfileService::class)->changePassword($user, 'Incorrect-password', 'New-password-84', 'old-device');
                    $this->fail('The incorrect password should be rejected.');
                } catch (ValidationException $exception) {
                    $this->assertSame('הסיסמה הנוכחית אינה נכונה.', $exception->errors()['current_password'][0]);
                }
            }

            $waitForFlag = static function (string $key) use ($cache): void {
                $deadline = microtime(true) + 5;

                while (! $cache->get($key)) {
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException('The password-cleanup race barrier timed out.');
                    }

                    usleep(10_000);
                }
            };

            $results = ConcurrentProcesses::run([
                'change' => function () use ($user, $cache, $waitForFlag): string {
                    User::updated(function (User $changedUser) use ($user, $cache, $waitForFlag): void {
                        if ($changedUser->is($user) && $changedUser->wasChanged('password')) {
                            // Open the gap after the row lock is released but
                            // before the service clears its attempt counter.
                            DB::afterCommit(function () use ($cache, $waitForFlag): void {
                                $cache->put('password-committed', true, 10);
                                $waitForFlag('guess-starting');
                                usleep(150_000);
                            });
                        }
                    });

                    app(ProfileService::class)->changePassword($user, 'Current-test-password-93', 'New-password-84', 'current-device');

                    return 'changed';
                },
                'guess' => function () use ($user, $cache, $waitForFlag): string {
                    $waitForFlag('password-committed');
                    // This guess comes from a login authorized after the change.
                    $currentUser = $user->fresh();
                    $cache->put('guess-starting', true, 10);

                    try {
                        app(ProfileService::class)->changePassword($currentUser, 'Incorrect-password', 'Second-password-75', 'other-device');

                        return 'unexpected-success';
                    } catch (ValidationException $exception) {
                        return $exception->errors()['current_password'][0];
                    }
                },
            ]);

            $this->assertSame('changed', $results['change']);
            $this->assertSame('הסיסמה הנוכחית אינה נכונה.', $results['guess']);
            $this->assertTrue(Hash::check('New-password-84', $user->fresh()->password));
        } finally {
            File::deleteDirectory($cacheDirectory);
        }
    }
}
