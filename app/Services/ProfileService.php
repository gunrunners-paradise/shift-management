<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProfileService
{
    public function __construct(private readonly AvatarStorage $avatars) {}

    /**
     * Update only the authenticated user's personal fields and optional photo.
     * The user row lock serializes this write with deactivation and concurrent
     * photo replacements. Database rollback never deletes the previous photo.
     * The HTTP action calls this without another application transaction around
     * it, so this method can clean up a staged file if its transaction fails.
     */
    public function update(User $actor, array $attributes, ?UploadedFile $photo = null): User
    {
        $newPhotoPath = null;
        $profileCommitted = false;

        try {
            if ($photo !== null) {
                $newPhotoPath = $this->avatars->store($photo);
            }

            return DB::transaction(function () use ($actor, $attributes, $newPhotoPath, &$profileCommitted): User {
                $user = $this->lockActiveUser($actor);
                $oldPhotoPath = $user->photo_path;

                $user->first_name = $attributes['first_name'];
                $user->last_name = $attributes['last_name'];
                $user->gender = $attributes['gender'];
                $user->birth_date = $attributes['birth_date'] ?? null;

                if ($newPhotoPath !== null) {
                    $user->photo_path = $newPhotoPath;
                }

                $user->save();

                if ($newPhotoPath !== null) {
                    // Each replacement has its own random filename. Cleanup
                    // therefore cannot delete a later request's chosen image.
                    DB::afterCommit(function () use ($oldPhotoPath, &$profileCommitted): void {
                        // Mark the commit before cleanup. If the filesystem or
                        // logger throws, the new file still belongs to this row.
                        $profileCommitted = true;
                        $this->avatars->delete($oldPhotoPath);
                    });
                }

                return $user;
            }, 3);
        } catch (Throwable $exception) {
            // The staged file is unused when authorization or a DB write fails.
            if (! $profileCommitted) {
                $this->avatars->delete($newPhotoPath);
            }

            throw $exception;
        }
    }

    /**
     * Verify the latest password under the user lock, replace its secure hash,
     * advance the session version, rotate the remember token and revoke other
     * stored sessions in the same transaction.
     * A per-account MariaDB gate spans commit and counter cleanup; the row lock
     * coordinates authority/password changes with other account workflows.
     * Rejections leave the password, account and authenticated sessions intact.
     * HTTP calls have no outer transaction, so rejected counts commit before
     * the validation response. Callers supply validated literal passwords.
     * The controller regenerates the current session after this commit.
     */
    public function changePassword(User $actor, string $currentPassword, string $newPassword, string $currentSessionId): User
    {
        $connection = DB::connection();
        $lockName = $this->passwordChangeAttemptKey($actor);
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lockName]);

        if ((int) $lock->acquired !== 1) {
            throw ValidationException::withMessages([
                'current_password' => 'שינוי הסיסמה עסוק כרגע. נסו שוב בעוד מספר שניות.',
            ]);
        }

        try {
            return $this->changePasswordUnderLock($actor, $currentPassword, $newPassword, $currentSessionId);
        } finally {
            // Named locks survive COMMIT/ROLLBACK. Release after afterCommit
            // cleanup, so it cannot erase a later password-change failure.
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
        }
    }

    /** The caller holds the account gate until the top-level HTTP transaction commits. */
    private function changePasswordUnderLock(User $actor, string $currentPassword, string $newPassword, string $currentSessionId): User
    {
        $result = DB::transaction(function () use ($actor, $currentPassword, $newPassword, $currentSessionId): User|array {
            $user = $this->lockActiveUser($actor);
            $attemptKey = $this->passwordChangeAttemptKey($user);
            $maxAttempts = (int) config('passwords.change_max_attempts');

            if (RateLimiter::tooManyAttempts($attemptKey, $maxAttempts)) {
                return $this->passwordChangeCooldownErrors($attemptKey);
            }

            if (! Hash::check($currentPassword, $user->password)) {
                RateLimiter::hit($attemptKey, (int) config('passwords.change_decay_seconds'));

                if (RateLimiter::tooManyAttempts($attemptKey, $maxAttempts)) {
                    return $this->passwordChangeCooldownErrors($attemptKey);
                }

                // Return errors until after commit: throwing here would undo
                // the failure counter if the operator uses a database cache.
                return [
                    'current_password' => 'הסיסמה הנוכחית אינה נכונה.',
                ];
            }

            // Hash-looking input is still the literal newly chosen password.
            $user->password = Hash::make($newPassword);
            $user->remember_token = Str::random(60);
            // Requests already past middleware still carry the old version
            // when they acquire the account row lock to make a protected write.
            $user->session_version = $user->session_version + 1;
            $user->save();

            DB::table('sessions')
                ->where('user_id', $user->getKey())
                ->where('id', '!=', $currentSessionId)
                ->delete();

            // Clear only after a successful commit. The account gate is still
            // held even after the row lock is released, keeping cleanup ahead
            // of the next request's failure check/increment.
            DB::afterCommit(fn () => RateLimiter::clear($attemptKey));

            return $user;
        }, 3);

        if (is_array($result)) {
            throw ValidationException::withMessages($result);
        }

        return $result;
    }

    /**
     * Scope attempts to this database/account, independently of its password
     * hash. Login may rehash the same password and must not reset the budget.
     * The 64-character key also fits MariaDB's named-lock length limit.
     */
    private function passwordChangeAttemptKey(User $user): string
    {
        $accountScope = $user->getConnection()->getDatabaseName().'|'.$user->getKey();

        return 'password-change:'.substr(hash('sha256', $accountScope), 0, 48);
    }

    /** Ordinary form errors also support native forms and JSON validation responses. */
    private function passwordChangeCooldownErrors(string $attemptKey): array
    {
        $seconds = max(1, RateLimiter::availableIn($attemptKey));

        return [
            'current_password' => "בוצעו יותר מדי ניסיונות לשינוי סיסמה. נסו שוב בעוד {$seconds} שניות. אפשר להמשיך להשתמש במערכת.",
        ];
    }

    /** The deactivation workflow uses the same user row as its first lock. */
    private function lockActiveUser(User $actor): User
    {
        $user = User::query()->lockForUpdate()->find($actor->getKey());

        // Check the login version under the same lock as the profile/password
        // write so a pre-deactivation request cannot resume after reactivation.
        if ($user === null || ! $user->is_active || ! in_array($user->role, ['worker', 'manager'], true)
            || $user->session_version !== (int) $actor->session_version) {
            throw new AuthorizationException('אין הרשאה לעדכן את הפרופיל.');
        }

        return $user;
    }
}
