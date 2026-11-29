<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LoginAttemptLimiter;
use Closure;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\ConcurrentProcesses;
use Tests\TestCase;

class LoginAttemptLimiterTest extends TestCase
{
    // The forked PHP workers must see the same committed account IDs.
    use DatabaseMigrations;

    private string $cacheDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        // Each child has its own DB connection but sees the same counters, as
        // office PHP workers do. Never clear the application's file cache.
        $this->cacheDirectory = sys_get_temp_dir().'/login-limiter-'.Str::uuid();
        config(['cache.stores.login_test' => ['driver' => 'file', 'path' => $this->cacheDirectory]]);
        RateLimiter::swap(new CacheRateLimiter(Cache::store('login_test')));
    }

    protected function tearDown(): void
    {
        if (isset($this->cacheDirectory)) {
            File::deleteDirectory($this->cacheDirectory);
        }

        parent::tearDown();
    }

    #[DataProvider('lastAvailableAttempt')]
    public function test_only_one_verification_can_claim_the_last_attempt(bool $sameAccount): void
    {
        $this->requireProcesses();
        $worker = User::factory()->create(['username' => 'worker.one']);
        User::factory()->create(['username' => 'worker.two']);
        $accountKey = $this->accountKey($worker);
        $addressKey = 'login:address:'.hash('sha256', '127.0.0.1');
        $priorAttempts = $sameAccount ? 4 : 19;
        for ($i = 0; $i < $priorAttempts; $i++) {
            RateLimiter::hit($addressKey, 60);
            if ($sameAccount) {
                RateLimiter::hit($accountKey, 60);
            }
        }

        $usernames = ['worker.one', $sameAccount ? 'wórker.one' : 'worker.two'];
        $operations = [];
        foreach ($usernames as $username) {
            $operations[] = function () use ($username): string {
                $checks = 0;
                try {
                    $this->attempt($username, function () use (&$checks): bool {
                        $checks++;
                        usleep(100_000);

                        return false;
                    });

                    return 'admitted:'.$checks;
                } catch (ValidationException $exception) {
                    $this->assertStringContainsString('יותר מדי ניסיונות', $exception->errors()['username'][0]);

                    return 'throttled:'.$checks;
                }
            };
        }

        $results = array_values(ConcurrentProcesses::run($operations));
        sort($results);
        $this->assertSame(['admitted:1', 'throttled:0'], $results);
        $this->assertSame($priorAttempts + 1, RateLimiter::attempts($addressKey));
        if ($sameAccount) {
            $this->assertSame(5, RateLimiter::attempts($accountKey));
        }
    }

    public static function lastAvailableAttempt(): array
    {
        return ['fifth failure across two spellings of one account' => [true], 'twentieth attempt across accounts' => [false]];
    }

    public function test_workers_at_one_address_can_verify_their_credentials_at_the_same_time(): void
    {
        $this->requireProcesses();
        User::factory()->create(['username' => 'worker.one']);
        User::factory()->create(['username' => 'worker.two']);
        $operations = [];
        foreach (['worker.one' => 'worker.two', 'worker.two' => 'worker.one'] as $username => $coworker) {
            $operations[$username] = function () use ($username, $coworker): string {
                $this->attempt($username, function () use ($username, $coworker): bool {
                    $cache = Cache::store('login_test');
                    $cache->put($username, true, 30);
                    $deadline = microtime(true) + 5;
                    while (! $cache->has($coworker)) {
                        if (microtime(true) >= $deadline) {
                            throw new RuntimeException('The coworker could not enter verification.');
                        }
                        usleep(10_000);
                    }

                    return true;
                });

                return 'verified';
            };
        }

        $this->assertSame(['worker.one' => 'verified', 'worker.two' => 'verified'], ConcurrentProcesses::run($operations));
        $this->assertSame(2, RateLimiter::attempts('login:address:'.hash('sha256', '127.0.0.1')));
    }

    public function test_success_resets_only_the_matching_failures_and_counts_toward_the_address_limit(): void
    {
        $first = User::factory()->create(['username' => 'worker.one']);
        $second = User::factory()->create(['username' => 'worker.two']);
        $this->attempt('worker.one', fn () => false);
        $this->attempt('worker.two', fn () => false);
        $this->attempt('worker.one', fn () => false, '192.0.2.2');

        $this->assertTrue($this->attempt('wórker.one', fn () => true));

        $this->assertSame(0, RateLimiter::attempts($this->accountKey($first)));
        $this->assertSame(1, RateLimiter::attempts($this->accountKey($second)));
        $this->assertSame(1, RateLimiter::attempts($this->accountKey($first, '192.0.2.2')));
        $this->assertSame(3, RateLimiter::attempts('login:address:'.hash('sha256', '127.0.0.1')));
    }

    public function test_an_unknown_numeric_username_has_a_separate_budget_from_the_account_with_that_id(): void
    {
        $this->freezeSecond();
        $worker = User::factory()->create(['username' => 'office.worker']);
        $unknownUsername = (string) $worker->id;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->attempt($unknownUsername, fn () => false);
        }

        $this->assertWait($unknownUsername, 60);
        $this->assertTrue($this->attempt($worker->username, fn (?int $accountId) => $accountId === $worker->id));
    }

    public function test_denied_requests_neither_consume_attempts_nor_extend_either_window(): void
    {
        $this->freezeSecond();
        $addressKey = 'login:address:'.hash('sha256', '127.0.0.1');
        $this->attempt('coworker', fn () => true);
        $this->travel(20)->seconds();
        for ($i = 0; $i < 5; $i++) {
            $this->attempt('worker', fn () => false);
        }
        for ($i = 0; $i < 14; $i++) {
            $this->attempt('coworker', fn () => true);
        }

        $this->travel(30)->seconds();
        $this->assertWait('worker', 30);
        $this->assertWait('coworker', 10);
        $this->assertSame(20, RateLimiter::attempts($addressKey));
        $this->travel(10)->seconds();
        $this->assertTrue($this->attempt('coworker', fn () => true));
        $this->assertWait('worker', 20);
        $this->assertSame(1, RateLimiter::attempts($addressKey));
        $this->travel(20)->seconds();
        $this->assertTrue($this->attempt('worker', fn () => true));
    }

    public function test_an_address_lock_timeout_skips_verification_and_releases_the_account_lock(): void
    {
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'GET_LOCK(')) {
                $locks[] = $query->bindings[0];
            }
        });
        $this->attempt('worker', fn () => true);
        [$accountLock, $addressLock] = $locks;
        $holder = DB::connectUsing('login_lock_holder', DB::connection()->getConfig());
        $this->assertEquals(1, $holder->selectOne('SELECT GET_LOCK(?, 0) AS held', [$addressLock])->held);
        try {
            $this->attempt('worker', fn () => $this->fail('Busy login must skip verification.'));
            $this->fail('Expected a temporary busy error.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('עמוסה כרגע', $exception->errors()['username'][0]);
            $this->assertEquals(1, DB::selectOne('SELECT IS_FREE_LOCK(?) AS free', [$accountLock])->free);
            $this->assertSame(1, RateLimiter::attempts('login:address:'.hash('sha256', '127.0.0.1')));
        } finally {
            $holder->selectOne('SELECT RELEASE_LOCK(?)', [$addressLock]);
            DB::purge('login_lock_holder');
        }

        $this->assertTrue($this->attempt('worker', fn () => true));
    }

    private function assertWait(string $username, int $seconds): void
    {
        try {
            $this->attempt($username, fn () => $this->fail('Blocked login must skip verification.'));
            $this->fail('Expected the cooldown to be enforced.');
        } catch (ValidationException $exception) {
            $this->assertSame("בוצעו יותר מדי ניסיונות התחברות. נסו שוב בעוד {$seconds} שניות.", $exception->errors()['username'][0]);
        }
    }

    private function attempt(string $username, Closure $verify, string $ip = '127.0.0.1'): bool
    {
        $request = Request::create('/login', 'POST', ['username' => $username], server: ['REMOTE_ADDR' => $ip]);

        return app(LoginAttemptLimiter::class)->attempt($request, $verify);
    }

    private function accountKey(User $account, string $ip = '127.0.0.1'): string
    {
        return 'login:account-id:'.hash('sha256', $account->id.'|'.$ip);
    }

    private function requireProcesses(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair')) {
            $this->markTestSkipped('Independent MariaDB connections require pcntl and local socket pairs.');
        }
    }
}
