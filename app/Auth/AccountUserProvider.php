<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

class AccountUserProvider extends EloquentUserProvider
{
    /**
     * Upgrade the exact credential verified by this request while its account is active.
     * A stale write must abort before the session guard signs the user in.
     *
     * @param  User  $user
     *
     * @throws AuthenticationException
     */
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        $verifiedHash = $user->getAuthPassword();

        if (! $force && ! $this->hasher->needsRehash($verifiedHash)) {
            return;
        }

        $newHash = $this->hasher->make($credentials['password']);

        // MariaDB checks these conditions and replaces the hash in a single write.
        // Hashes are case-sensitive even when the password column's collation is not.
        $updated = $this->newModelQuery($user)
            ->whereKey($user->getKey())
            ->where('is_active', true)
            ->where('session_version', $user->session_version)
            ->whereRaw('BINARY password = ?', [$verifiedHash])
            ->update(['password' => $newHash]);

        if ($updated !== 1) {
            throw new AuthenticationException;
        }

        // The login controller binds the session to this hash. Reloading the row
        // here could instead bind the session to a later password change.
        $user->forceFill(['password' => $newHash])->syncOriginalAttribute('password');
    }
}
