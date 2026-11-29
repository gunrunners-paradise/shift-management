# Password hashing and change-attempt limit — 2026-11-23

The user authorized both security fixes after reviewing their behavior and implementation. This is a Stage 7 follow-up delivered for review; it does not approve the office pilot or advance a stage.

For the later sign-in fix, see [How a login could undo a password change](#how-a-login-could-undo-a-password-change).

For sign-in throttling, see [How simultaneous logins share the attempt limits](#how-simultaneous-logins-share-the-attempt-limits).

For actions already in progress on another device, see [What happens to other sessions when you change your own password](#what-happens-to-other-sessions-when-you-change-your-own-password).

## Behavior

Every newly chosen password is explicitly hashed using Laravel's configured `Hash::make()` before assignment to `User`. Account creation, first-manager setup and profile changes now match the existing signup, CSV import and administrative-reset workflows. Short Argon2-looking passwords within the approved length range are treated as literal text, avoiding automatic-cast configuration exceptions and HTTP 500 responses.

The `User` hashed cast remains in place and accepts the generated hash unchanged. Signup approval still transfers the trusted stored hash unchanged. Existing passwords, legacy pending requests, the 8–20 character policy, NUL rejection, 72-byte safeguard and literal whitespace are preserved. Hashing algorithm, cost and automatic salt generation are unchanged.

Both workers and managers may make **five incorrect current-password checks within a fixed 15-minute window**:

- The first incorrect check starts the window. The first four failures show the ordinary incorrect-password error; the fifth shows the remaining cooldown.
- Once exhausted, further checks are rejected before password verification, including a correct password. Blocked requests do not extend the window.
- The allowance follows the account across sessions, CSRF tokens and IP addresses. Logout/login does not reset it.
- The account remains signed in and can use ordinary application pages. The password, remember token, account version, stored sessions and history are unchanged by rejection.
- At expiry another attempt is allowed. A successful password replacement provides a fresh allowance, preserves the current session and revokes other sessions through the existing workflow.
- Invalid forms stop before password verification and do not consume guesses. Native forms show Hebrew feedback with remaining seconds; JSON clients receive the same field error with HTTP 422. Password fields remain blank after errors.

## Code and transaction design

`config/passwords.php` defines `change_max_attempts = 5` and `change_decay_seconds = 900`, alongside the existing new-password length limits.

`ProfileService::changePassword()` acquires a database/account-specific MariaDB named gate, then `changePasswordUnderLock()` locks and rechecks the active account/session version. The row lock coordinates the allowance check, current-password verification and failure increment with other account workflows. The named gate remains held across commit and cleanup, when the row lock has already been released. Another password-change request must wait until cleanup finishes, preventing a successful change from erasing a later guess or incorrectly carrying old failures into a new password. The gate is released in `finally` after success or failure; MariaDB also releases it if the connection closes. An exhausted ten-second gate wait returns a normal Hebrew busy error without verifying a password or consuming a guess.

Laravel's `RateLimiter` uses the configured shared server cache. The default file cache suits the single-server deployment; an array cache is reserved for tests and cannot retain production counts between processes. Clearing the server cache also clears its attempt counters. The HTTP controller calls the service without an outer transaction, so commit callbacks complete before the named gate is released; future callers must preserve that transaction boundary.

A rejected attempt returns field errors from the transaction, then throws the validation exception after commit. This prevents a database-backed cache on the same connection from rolling back its failure count. Unexpected exceptions still roll back account writes normally.

The cache/named-lock key fingerprints only the database and stable account ID. It contains no password or password hash. A new browser/session/address produces the same key. Automatic login rehashing preserves the count too: refreshing a hash does not change the account's allowance. `DB::afterCommit()` clears the count only after a successful profile password change, while its named gate still prevents another guess. Manager password resets retain their existing session-revocation behavior and do not bypass an unexpired profile cooldown.

Explicit hashing lives at plaintext entry points, rather than in the shared `accountAttributes()` helper: import already supplies a generated hash to that helper, and signup approval supplies a trusted stored hash directly to `User`.

## Request-to-code reading guide

| Entry point | Coordination and persistence | Result |
|---|---|---|
| `POST /admin/users` (`admin.users.store`) | `StoreUserRequest` → `Admin/UserController::store()` → `AccountManagementService::create()` under `ManagerTransaction` → `Hash::make()` → `User` | Redirect to `admin/users/index.blade.php` |
| `php artisan app:create-manager` | `CreateFirstManager::handle()` validates the hidden, confirmed password → `AccountManagementService::bootstrap()` under the same manager gate → `Hash::make()` → `User` | Existing secure username/login instructions; no plaintext output |
| `PUT /profile/password` (`profile.password.update`) | `UpdatePasswordRequest` → `ProfileController::updatePassword()` → `ProfileService::changePassword()` acquires the account gate → `changePasswordUnderLock()` uses the locked account, `RateLimiter`, `Hash::check()`, then explicit `Hash::make()` and `User` save | Existing session rotation and redirect to `profile/edit.blade.php` |

`components/messages.blade.php` and `components/field.blade.php` render the cooldown error. Existing `public/js/app.js` only enhances dropdowns/password visibility. No route, controller, Blade, CSS or JavaScript changes are necessary. No migration or data conversion is required.

## Changed files

| Area | Files |
|---|---|
| Password workflows | `app/Services/AccountManagementService.php`, `app/Services/ProfileService.php`, `app/Console/Commands/CreateFirstManager.php` (comment updated) |
| Shared configuration | `config/passwords.php` |
| Automated coverage | `tests/Feature/PasswordLengthPolicyTest.php`, `tests/Feature/PasswordChangeRateLimitTest.php`, `tests/Feature/ProfileConcurrencyTest.php` |
| Policy and review documentation | `AGENTS.md`, `ROADMAP.md`, `README.md`, `docs/DEVELOPMENT.md`, `docs/EXTRA-FEATURES-REPORT.md`, `docs/PASSWORD-SECURITY.md` |

## Verification

- Final limiter/concurrency tests: **16 passed, 258 assertions, 11.577 seconds**.
- Final full MariaDB suite: **878 passed, 6,293 assertions, 126.577 seconds**, with zero failures, errors or skips; 44 scenarios were added to the previous 834-test suite.
- Global Laravel Pint, strict Composer validation, platform requirements and whitespace checks passed. All 139 local documentation file targets in the changed guides/instructions exist.

The new hash-looking input case reproduced an HTTP 500 before the service fix. Initial test setup attempts completed zero assertions because sandbox socket access was blocked and the detached local database then stopped. A foreground restart reused the existing MariaDB files without resetting data. Early new-test failures were fixtures: database defaults required refreshing the comparison model, repeated browser requests needed a fresh account instance and a persisted session cookie for the redirected GET, and the new cleanup race needed its test-only DB import. Those fixtures were corrected; no production session middleware or view change was needed.

The first implementation passed 877 tests / 6,286 assertions. Final review added an automatic-login-rehash case, which exposed that using the password hash in the cache key could reset the allowance during login. The final account-ID key and commit-spanning gate fix that case while also protecting cleanup from concurrent new guesses. The final results above supersede that intermediate run.

`PasswordLengthPolicyTest` adds literal Argon2i, Argon2id and version-header cases across all eight HTTP password-selection workflows and both CLI workflows. Its existing scenarios cover whitespace, Hebrew, length/byte boundaries, legacy login and unchanged pending hashes.

`PasswordChangeRateLimitTest` covers both roles, unchanged account/session state, continued ordinary access, expiry from the first failure, no extension on blocked requests, session/CSRF/IP changes, logout/login including automatic hash refresh, independent accounts, successful replacement, invalid forms, native/JSON errors, database-cache persistence and rollback on an unexpected write failure.

`ProfileConcurrencyTest` adds eight independent MariaDB processes using one isolated shared file cache. It verifies exactly five password checks, with three later requests rejected before verification. Another race opens the post-commit/pre-cleanup gap and verifies that a new guess waits for cleanup and receives the fresh allowance. Existing simultaneous password-change and deactivation races remain applicable.

Run the suite only with the [dedicated MariaDB test configuration](DEVELOPMENT.md#automated-verification):

```bash
php vendor/bin/phpunit tests/Feature/PasswordLengthPolicyTest.php tests/Feature/PasswordChangeRateLimitTest.php tests/Feature/ProfileConcurrencyTest.php
php vendor/bin/phpunit
vendor/bin/pint --test
```

## Deployment and manual review

Deploy the matching source, including `config/passwords.php`, through the existing deployment procedure. Rebuild configuration caches as appropriate. Preserve the private environment, persistent shared cache configuration and application data. Do not rerun first-manager setup on an existing installation; there is no migration, import or account-reset step for this fix.

On a disposable review installation using synthetic accounts:

1. Create a worker and a manager using an allowed short Argon2-looking literal password such as `$argon2id$`. Sign in using that exact text. Test first-manager setup only on a separate fresh installation.
2. Change a synthetic account's password through its profile to another allowed hash-looking string. Confirm success and subsequent login with the exact chosen text.
3. Submit four incorrect current passwords with otherwise valid new-password fields. Check the normal error. The fifth should show remaining seconds; verify the message on mobile and with JavaScript disabled.
4. Try a correct current password during cooldown. Confirm rejection, an unchanged password and continued access to the profile and role's home page.
5. Log out and back in or use another browser with the same account. Confirm that the cooldown remains. Another account should remain unaffected.
6. Wait until 15 minutes after the first failure, then change the password successfully. Verify that other sessions require a fresh login and the current browser remains signed in.

Automated test records use the dedicated test schema and isolated cache fixtures. Real-account passwords and real signup switches must not be changed for development verification. Owner browser acceptance, Raspberry Pi deployment and final office-pilot approval remain pending.

## How a login could undo a password change

The `users.password` column stores a bcrypt hash. At sign-in, Laravel checks the password the user typed against that hash. Occasionally the hash needs an upgrade, for example when the configured bcrypt work factor increases. Since Laravel already has the password the user just typed, it can generate a fresh hash using the current settings. The user keeps the same password. Most logins simply verify an up-to-date hash and skip this write.

### How two requests could both succeed

Consider a worker signing in on a phone while changing their password in an existing desktop session. Before the fix, the order below was possible. A manager resetting the worker's password could take the place of the desktop request.

| Order | Phone login | Desktop password change | What the database accepts |
|---|---|---|---|
| 1 | Verifies the old password and determines that its hash needs upgrading. | | Old password |
| 2 | Still holds the account as it was read in step 1. | Saves the new password's hash and reports success. | New password |
| 3 | Saves a fresh hash of the old password to the same account. | | **Old password again** |

At step 3 the hash was freshly generated, but its input was the password typed on the phone. The login saved it by account ID without checking which hash it was replacing. The worker could see a successful password change and then have their new password rejected. Anyone who still knew the old password could use it again. This is called a *lost update* because a write based on an earlier read overwrites a newer decision.

### How the database protects the password change

Commit `2f69424` introduced `AccountUserProvider::rehashPasswordIfRequired()`. It keeps the hash the login actually verified. When a rehash is needed, it issues one conditional MariaDB update. The row must have the same account ID, still be active, have the same session version, and contain exactly the verified hash. The session version catches a revocation since the login began. The hash comparison uses `BINARY` because each byte matters, including letter case. [Application user provider](../app/Auth/AccountUserProvider.php)

This pattern is called **compare-and-swap**. MariaDB evaluates the conditions as part of the write. Checking in PHP and then issuing an unconditional save would leave time for another password change between those operations.

- **If the password change commits first**, the stored hash has changed. The conditional update affects zero rows. The provider throws an authentication exception before Laravel creates an authenticated session. The phone shows the ordinary Hebrew sign-in error, and the worker can sign in with the new password. [Login request](../app/Http/Requests/LoginRequest.php)
- **If the login refreshes the hash first**, it binds its session to the hash it just wrote. The later password change then saves the new credential and the existing session checks can reject the earlier login. Binding the session to that specific hash avoids accidentally picking up a later password change's hash by rereading the account. [Login controller](../app/Http/Controllers/Auth/AuthenticatedSessionController.php)

### How the tests establish the result

The regression test saves a copy of the account as a login would have read it, completes a real profile password change or manager reset, then supplies the earlier copy to the login guard. This models the ordering in the table without relying on two requests happening to overlap. The guard verifies the password and the provider performs the conditional update against MariaDB. The test checks that the stale login stays signed out, the replacement hash survives byte for byte, and a fresh sign-in succeeds only with the new password. Three further cases cover an inactive account, a changed session version, and an ordinary successful hash upgrade. [Regression tests](../tests/Feature/LoginPasswordRehashTest.php) · [Recorded verification](SECURITY-AUDIT.md#login-password-rehash--2026-11-29)

## How simultaneous logins share the attempt limits

Suppose four logins have already failed for an account from one IP. If two more arrive together, only one may use the remaining attempt. MariaDB's username comparison can accept multiple spellings for the same account. All of those spellings share the same allowance, and users can keep the spelling already saved in their browser.

| Scope | What counts | When the allowance returns |
|---|---|---|
| Account ID and IP together | Five failed credential checks across all accepted spellings. A successful login clears failures for this pair. | 60 seconds after the first failure, or on a successful login admitted before the limit is reached |
| Unknown username and IP together | Five failures for that normalized name. Unknown names have separate counters from registered IDs. | 60 seconds after the first failure |
| IP across all usernames | Twenty admitted attempts, including successes | 60 seconds after the first admitted attempt |

`POST /login` passes through `AuthenticatedSessionController::store()` and `LoginRequest::authenticate()`. The request normalizes the username and validates the form. It gives `LoginAttemptLimiter::attempt()` the credential check to run if there is room. [Controller](../app/Http/Controllers/Auth/AuthenticatedSessionController.php) · [Login request](../app/Http/Requests/LoginRequest.php)

1. The limiter reads the ID using MariaDB's existing unique username index. It takes a named lock for the matched ID and IP, or for the normalized name and IP if no row exists. Requests for the same pair wait until the preceding attempt records its outcome.
2. While holding that lock, it briefly takes a second lock for the IP. It checks both budgets. If either is exhausted, the request receives the remaining wait in Hebrew. Otherwise, it counts one IP attempt and releases the IP lock. A coworker using another username can now start verification while the first worker's password is still being checked.
3. After admission, Laravel looks up the current active account using both the submitted username and the ID the limiter found. This fresh read matters if the password, active status or owner of a username changed during the wait. An attempt that started before an account was created cannot sign in to it. The guard keeps its normal password checking, rehashing and session handling. Under the pair's lock, a failure increments the counter and a success clears it. In the four-failure example, the waiting request sees either the fifth failure or a reset counter. [Limiter implementation](../app/Services/LoginAttemptLimiter.php) · [Login request](../app/Http/Requests/LoginRequest.php)

Blocked requests consume neither allowance and do not extend either window. If both limits apply, the login form reports the longer remaining wait. A request that times out waiting for a database lock receives a temporary busy message before password verification. These controls apply to sign-in. A signed-in user's profile password-change form has its own five-failure, 15-minute allowance.

**Deployment.** The account-ID lookup adds one indexed read per validated login submission. It uses the existing table, lock order and shared rate-limit cache. At rollout, registered accounts start a fresh per-account counter because their previous counters used the submitted spelling. Any previous window had at most 60 seconds remaining. The office-wide IP counter and unknown-name counters keep their existing keys and expiry. This update requires no migration, password change, session reset or cache flush.

## What happens to other sessions when you change your own password

Suppose a worker has the desk page open on a laptop and changes their password on a phone. Deleting the laptop's stored session signs it out on its next visit. A booking request that already passed the login check, however, carries the worker's identity in PHP memory. Previously, that request could wait for the worker's database row, acquire it after the password changed, and still write a booking. The same timing affected a manager who changed their own password while an administrative action from another device was waiting.

Each login carries the account's `session_version`. A successful `PUT /profile/password` now advances that number under the account row lock, in the same MariaDB transaction that saves the new password hash, rotates the remember token, and deletes the other session rows. An incorrect current password or an active cooldown leaves the version alone. [ProfileService::changePassword()](../app/Services/ProfileService.php)

The order in which the transactions commit determines the result.

| First transaction to commit | Effect on the laptop's booking |
|---|---|
| The booking | The booking stands. The later password change signs the laptop out. |
| The password change | When the booking acquires the worker's row lock, its saved version is older than the account's version. The service rejects the write. |

After the password transaction commits, the controller replaces the phone's session ID, destroys its old ID and puts the version returned by that transaction into the new session. The phone stays signed in. If a manager resets the worker's password a moment later, that reset advances the version again. The next request from the phone then requires a fresh login, even if the earlier password-change response finished late. The existing account middleware checks the version on each authenticated request, and protected writes check it again under lock. [Profile controller](../app/Http/Controllers/ProfileController.php) · [Account middleware](../app/Http/Middleware/EnsureAccountIsActive.php) · [Desk booking](../app/Services/DeskReservationService.php) · [Manager actions](../app/Services/ManagerTransaction.php)

**Verification.** For each role, the profile tests sign in twice using database-backed sessions. After one browser changes the password, a request with its new cookie opens the profile and a request with the other browser's cookie redirects to login. The workflow tests use the account version captured before the password change to check a worker's pending cancellation and a manager's pending account creation. Independent MariaDB processes also exercise overlapping profile password changes and manager resets. [Browser session tests](../tests/Feature/ProfileTest.php) · [Workflow tests](../tests/Feature/Stage7WorkflowTest.php) · [Profile concurrency tests](../tests/Feature/ProfileConcurrencyTest.php) · [Manager reset concurrency tests](../tests/Feature/ManagerPasswordResetConcurrencyTest.php)

On 2026-11-29 the full suite passed against the dedicated local MariaDB test database (897 tests, 6,492 assertions). Laravel Pint also passed.

**Manual check.** Sign in to a test account in two separate browser profiles. Change its password in the first and open the profile page again. The first browser should stay signed in. Refresh the second browser and confirm that it asks for a fresh login. The automated workflow tests cover the narrower case of an action already waiting to write.

**Deployment.** The project already uses the `users.session_version` column. This change takes effect on the next successful profile password change and requires no production migration or session purge.
