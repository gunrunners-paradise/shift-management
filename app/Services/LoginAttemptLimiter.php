<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class LoginAttemptLimiter
{
    private const WINDOW_SECONDS = 60;

    /**
     * Admit a validated, username-normalized login and record its result.
     * The account/IP lock covers verification and failure bookkeeping so a
     * waiting request sees the preceding failure or successful reset.
     *
     * @param  Closure(?int): bool  $verifyCredentials  Verify the same account after admission.
     */
    public function attempt(Request $request, Closure $verifyCredentials): bool
    {
        $ip = (string) $request->ip();
        $username = $request->input('username');
        // Let the indexed username column resolve every spelling MariaDB accepts.
        // Unknown names keep separate budgets and cannot collide with numeric IDs.
        $accountId = User::where('username', $username)->value('id');
        $accountKey = $accountId === null
            ? 'login:account:'.hash('sha256', $username.'|'.$ip)
            : 'login:account-id:'.hash('sha256', $accountId.'|'.$ip);
        $addressKey = 'login:address:'.hash('sha256', $ip);

        $accountLock = $this->acquireLock($accountKey);
        try {
            $wait = $this->reserveAddressAttempt($accountKey, $addressKey);
            if ($wait > 0) {
                event(new Lockout($request));

                throw ValidationException::withMessages([
                    'username' => "בוצעו יותר מדי ניסיונות התחברות. נסו שוב בעוד {$wait} שניות.",
                ]);
            }

            $authenticated = $verifyCredentials($accountId);
            if ($authenticated) {
                RateLimiter::clear($accountKey);
            } else {
                RateLimiter::hit($accountKey, self::WINDOW_SECONDS);
            }

            return $authenticated;
        } finally {
            $this->releaseLock($accountLock);
        }
    }

    /**
     * With the account/IP lock already held, claim one IP attempt or return
     * the wait for exhausted limits. Other usernames at this IP only wait
     * for this cache operation, never for another worker's password check.
     */
    private function reserveAddressAttempt(string $accountKey, string $addressKey): int
    {
        $addressLock = $this->acquireLock($addressKey);
        try {
            $wait = max($this->remainingWait($accountKey, 5), $this->remainingWait($addressKey, 20));
            if ($wait === 0) {
                RateLimiter::hit($addressKey, self::WINDOW_SECONDS);
            }

            return $wait;
        } finally {
            $this->releaseLock($addressLock);
        }
    }

    private function remainingWait(string $key, int $limit): int
    {
        if (! RateLimiter::tooManyAttempts($key, $limit)) {
            return 0;
        }

        return max(1, RateLimiter::availableIn($key));
    }

    /** Scope MariaDB's server-wide lock names to this database and cache key. */
    private function acquireLock(string $key): string
    {
        $connection = DB::connection();
        $lockName = 'login:'.substr(hash('sha256', $connection->getDatabaseName().'|'.$key), 0, 56);
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName], false);

        if ((int) $lock->acquired !== 1) {
            throw ValidationException::withMessages([
                'username' => 'ההתחברות עמוסה כרגע. נסו שוב בעוד מספר שניות.',
            ]);
        }

        return $lockName;
    }

    private function releaseLock(string $lockName): void
    {
        DB::connection()->selectOne('SELECT RELEASE_LOCK(?)', [$lockName], false);
    }
}
