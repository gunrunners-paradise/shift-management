<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AccountManagementService
{
    public function __construct(
        private readonly ManagerTransaction $managerTransaction,
        private readonly ShiftSchedulingService $shiftScheduling,
        private readonly DeskReservationService $deskReservations,
    ) {}

    /** Create an account after rechecking the manager inside the account lock. */
    public function create(User $actor, array $attributes): User
    {
        return $this->managerTransaction->run($actor, function () use ($attributes): User {
            $this->ensureUsernameIsAvailable($attributes['username']);

            // Input is always a literal chosen password, even when PHP thinks
            // it resembles a hash. Only our generated hash reaches the cast.
            $attributes['password'] = Hash::make($attributes['password']);

            return User::create($this->accountAttributes($attributes));
        });
    }

    /**
     * Replace another worker's or manager's password from validated manager input.
     * The manager gate rechecks the actor after waiting, then the target row
     * lock serializes this write with self-service changes and account removal.
     * A password reset never activates an inactive account or changes its history.
     *
     * Advancing the session version rejects even a late old request that writes
     * its session after deletion. Version, hash and session removal commit together.
     * The acting manager's own password and sessions are left intact.
     */
    public function resetPassword(User $actor, User $target, string $newPassword): void
    {
        $this->managerTransaction->run($actor, function () use ($actor, $target, $newPassword): void {
            $account = User::query()->lockForUpdate()->findOrFail($target->getKey());

            if ($account->is($actor) || ! in_array($account->role, ['worker', 'manager'], true)) {
                throw new AuthorizationException('אין הרשאה לשנות את הסיסמה של חשבון זה. לשינוי הסיסמה שלך יש להשתמש בפרופיל.');
            }

            // Treat even hash-looking text as the literal chosen password.
            // The model's hashed cast accepts this generated hash unchanged.
            $account->password = Hash::make($newPassword);
            $account->remember_token = null;
            $account->session_version = $account->session_version + 1;
            $account->save();

            DB::table('sessions')->where('user_id', $account->getKey())->delete();
        });
    }

    /**
     * Import an entirely validated CLI batch; never update an existing account.
     * The shared account gate serializes imports with manager account creation
     * and deletion. Recheck each username under that gate, and commit the batch
     * together so any unexpected failure rolls back all of its new accounts.
     * This trusted CLI entry point does not relax create()'s manager checks.
     *
     * @param  list<array<string, mixed>>  $workers
     * @return array{created: int, skipped: list<string>}
     */
    public function importWorkers(array $workers): array
    {
        return $this->managerTransaction->run(null, function () use ($workers): array {
            $created = 0;
            $skipped = [];

            foreach ($workers as $attributes) {
                if (User::where('username', $attributes['username'])->exists()) {
                    $skipped[] = $attributes['username'];

                    continue;
                }

                $attributes['role'] = 'worker';

                // CSV passwords are literal plaintext, even if their bytes
                // resemble an existing hash. Hash once; User's hashed cast
                // recognizes this generated hash and does not hash it again.
                $attributes['password'] = Hash::make($attributes['password']);
                User::create($this->accountAttributes($attributes));
                $created++;
            }

            return ['created' => $created, 'skipped' => $skipped];
        });
    }

    /**
     * Deactivate without deleting the stable user ID, and revoke stored sessions.
     * The account lock prevents concurrent managers from removing the last one.
     * Future and in-progress shifts are canceled; completed history is retained.
     * Future and in-progress desk reservations are canceled in this transaction.
     */
    public function deactivate(User $actor, User $target): void
    {
        $this->managerTransaction->run($actor, function () use ($actor, $target): void {
            $account = User::query()->lockForUpdate()->findOrFail($target->getKey());

            if (! $account->is_active) {
                return;
            }

            if ($account->isManager() && User::activeManagers()->count() <= 1) {
                throw ValidationException::withMessages([
                    'account' => 'לא ניתן להשבית את חשבון המנהל הפעיל האחרון.',
                ]);
            }

            if ($account->role === 'worker') {
                $this->shiftScheduling->cancelForDeactivation($account, $actor);
                $this->deskReservations->cancelForDeactivation($account, $actor);
            }

            $account->is_active = false;
            $account->remember_token = null;
            $account->save();

            DB::table('sessions')->where('user_id', $account->getKey())->delete();
        });
    }

    /**
     * Restore an inactive account with its existing identity and password hash.
     * The manager gate and fresh target lock serialize reactivation with account
     * deletion/deactivation and recheck the actor's authority after any wait.
     * Canceled shifts and reservations stay canceled; no history is rewritten.
     * Advancing the session version keeps even late writes of old sessions
     * revoked. The user signs in again with their existing credentials.
     */
    public function reactivate(User $actor, User $target): void
    {
        $this->managerTransaction->run($actor, function () use ($target): void {
            $account = User::query()->lockForUpdate()->findOrFail($target->getKey());

            // Repeated submissions must not revoke a newly established login.
            if ($account->is_active) {
                return;
            }

            $account->is_active = true;
            $account->session_version = $account->session_version + 1;
            $account->remember_token = null;
            $account->save();

            DB::table('sessions')->where('user_id', $account->getKey())->delete();
        });
    }

    /**
     * Create an active manager from validated CLI input, returning null if one
     * is already active. The gate serializes recovery even when the initial
     * lookup found only inactive accounts and two operators were prompted.
     */
    public function bootstrap(array $attributes): ?User
    {
        return $this->managerTransaction->run(null, function () use ($attributes): ?User {
            if (User::activeManagers()->exists()) {
                return null;
            }

            $this->ensureUsernameIsAvailable($attributes['username']);
            $attributes['role'] = 'manager';
            $attributes['password'] = Hash::make($attributes['password']);

            return User::create($this->accountAttributes($attributes));
        });
    }

    private function ensureUsernameIsAvailable(string $username): void
    {
        if (User::where('username', $username)->exists()) {
            throw ValidationException::withMessages(['username' => 'שם המשתמש כבר קיים במערכת.']);
        }
    }

    /** Select permitted account fields; callers supply an explicitly generated hash. */
    private function accountAttributes(array $attributes): array
    {
        return [
            'username' => $attributes['username'],
            'first_name' => $attributes['first_name'],
            'last_name' => $attributes['last_name'],
            'gender' => $attributes['gender'],
            'birth_date' => $attributes['birth_date'] ?? null,
            'role' => $attributes['role'],
            'password' => $attributes['password'],
            'is_active' => true,
        ];
    }
}
