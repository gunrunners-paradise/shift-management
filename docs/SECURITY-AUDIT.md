# Local security audit — 2026-11-22

The subsequent [password length follow-up](PASSWORD-LENGTH-POLICY.md) changes newly chosen passwords to 8–20 characters while preserving existing credentials. The audit results below describe the preceding policy and verification.

The owner authorized downloading security tools, testing the existing application and fixing confirmed security problems while preserving its functionality. This is a security follow-up to Stage 7, delivered for review. It does not approve the office pilot or complete Raspberry Pi verification.

## Results

| Check | Actual result |
|---|---|
| Baseline MariaDB suite | 720 tests, 5,261 assertions; passed in 111.213 seconds |
| New regression cases before fixes | 16 cases; 13 failed, reproducing the password/header problems |
| Focused tests after fixes | 201 tests, 1,322 assertions; passed in 7.019 seconds |
| Full MariaDB suite after fixes | **737 tests, 5,411 assertions; passed in 112.185 seconds**, with no failures, errors or skips |
| Functional HTTP checks | **93 passed, zero failed**, using disposable accounts |
| HTTP security probes | 48 checks before and after; no missing CSP headers in the repeated application-response probes |
| Composer dependency audit | Nine advisories across five packages before; **zero advisories or abandoned packages** after |
| Gitleaks Git history | 18 commits scanned; no secrets detected |
| Gitleaks current-source snapshot | No secrets detected; final snapshot also includes the new audit documentation/tests |
| Semgrep | Final scan: 91 PHP/JavaScript rules on 145 files, approximately 100% parsed lines; zero findings |
| ZAP active scan | Final bounded run: five explicit worker GET targets, four injection/traversal rules, 136 requests; all five scans finished with zero new alerts |
| Formatting and package checks | Scoped Pint, strict Composer validation, platform requirements and whitespace checks passed |
| Original installation preservation | Before/after database dumps, environment file and uploaded-file contents matched |

Automated checks do not prove that an application has no vulnerabilities. The scope and remaining scanner observations below are part of this result.

## Isolation and tools

Tools were installed under the ignored .local/security/tools/ directory: Gitleaks 8.30.1, Semgrep 1.186.0, ZAP 2.17.0 and a Temurin Java 21.0.13.1 runtime. Composer 2.7.1 was already available. The official Gitleaks, ZAP and Java archives were verified against their published SHA-256 digests. These are development tools, not new application or Raspberry Pi runtime dependencies. No Docker, paid scanner or cloud source-code upload was introduced. Semgrep metrics and version checks were disabled; ZAP ran in silent mode.

The suite used the existing dedicated MariaDB test schema. Website probes used a separate application copy, newly created MariaDB schema/account, random application key, distinct session cookie, private storage and five synthetic initial accounts. Only the synthetic signup switch was opened for its workflow check. Real registration settings and account passwords were not changed.

The scan site listened on loopback port 8019, and ZAP's proxy/API and auxiliary callback listener were restricted to loopback. There was no spider, external-target scan, production scan or load test. The temporary scan services and synthetic database/account were removed from service after verification. Private local evidence and backups remain under .local/security/; these are not off-device backups.

An initial database startup and test attempt could not maintain a connection in the execution environment. Keeping the existing MariaDB data directory open in a foreground session resolved it without resetting application data. Scanner setup also required correcting API parameters and handling ZAP's protected-mode scope check for previously recorded nodes. The completed bounded run used an explicit five-URL list in standard mode without recursion. Setup attempts are not counted as successful complete scans.

## Changes

### Patched dependencies

Only these five locked package versions changed; unrelated dependencies retain their previous versions.

| Package | Before | After |
|---|---|---|
| laravel/framework | 13.37.0 | 13.40.0 |
| symfony/http-foundation | 7.4.21 | 7.4.23 |
| symfony/http-kernel | 7.4.21 | 7.4.23 |
| symfony/mime | 7.4.19 | 7.4.22 |
| symfony/routing | 7.4.21 | 7.4.23 |

The Laravel minimum in composer.json is now ^13.40; composer.lock records the tested versions. Future deployments should use composer install to reproduce them.

The advisories cover Laravel concurrency-process output handling and Symfony proxy, URL, routing, fragment and MIME handling. Several affected framework features are unused by this application. Finding an affected dependency version does not establish nine exploitable application attacks. Updating removes the known affected versions without adding those features. See the [Laravel advisory](https://github.com/advisories/GHSA-63hm-g96r-2m2q), [Symfony proxy advisory](https://github.com/symfony/symfony/security/advisories/GHSA-xg2q-4rrq-657q) and [Symfony generated-URL advisory](https://github.com/symfony/symfony/security/advisories/GHSA-5mx8-mwrp-5693).

### Consistent password validation

PHP's bcrypt verification accepts the prefix before a NUL byte, whereas generating a bcrypt hash containing NUL throws an exception. Live probes reproduced login with a correct password followed by NUL and a suffix, and a 500 response when changing to a NUL-containing password. The login case still required knowing the correct password prefix; it was not password-free access.

PasswordByteLimit::validate() now rejects NUL before verification or hashing, using ordinary Hebrew validation feedback. Its existing byte limit remains intact. This shared rule already belongs to login, profile password changes, account creation, first-manager setup, CSV import, signup and administrative password resets. Redundant signup/reset-specific NUL checks were removed. Valid password whitespace, the 12-character minimum, the 72-byte maximum and hashing/session workflows remain unchanged.

### Security headers on early responses

SecureResponseHeaders previously ran late in the web group. Authentication redirects, inactive-account redirects, CSRF failures, unmatched routes and other early responses could skip it.

bootstrap/app.php now prepends this existing middleware to the global pipeline. Its header values are unchanged. Error codes, redirects and authorization still behave as before; their responses now also receive the application's CSP, framing restriction, content-type protection, referrer policy and private/no-store cache policy. The health endpoint receives them too.

## Scanner observations requiring interpretation

- **Path traversal, rated High with Low confidence:** an early ZAP setup scan supplied desk=\desks, an unused query parameter. DeskPageRequest validates desk_id, and the controller uses validated data. Replaying the alert, an unrelated value and an etc/passwd traversal value produced byte-identical desk pages with no password-file marker. No filesystem resource was selected. This is a false positive; the final scan used the actual desk_id parameter. Earlier alerts remain in the private combined evidence rather than being silently discarded.
- **Missing subresource integrity / external resources on /up:** Laravel's stock health HTML references a CDN script and external fonts. The global CSP now blocks those external resources. These references remain in vendor output; no third-party script execution was demonstrated. /up is still a boot/HTTP health check, not a database or full application-readiness check. Its HTML styling can be restricted by CSP; worker/manager pages use local assets.
- **Cookie without HttpOnly:** the alert names Laravel's XSRF-TOKEN cookie, intended for JavaScript CSRF clients. It does not identify the authenticated session cookie. Session cookies retained HttpOnly and SameSite=Lax.
- **Large redirect body:** the alert compared Laravel/Symfony's small generic redirect HTML with a size heuristic. The inspected bodies contained the redirect link, not account records or diagnostic details.
- **PHP response banner / local HTTP:** the PHP development server exposes an X-Powered-By header, and this loopback test intentionally used HTTP with its own non-Secure synthetic session cookie. This does not verify the deployed Apache/PHP configuration, HTTPS, Secure cookies or HSTS. Apply and verify the deployment guide on the actual server.

The final active scan covered /worker?week=..., /worker/desks?date=...&desk_id=..., /worker/today, /profile and a worker avatar URL. Enabled rules were Path Traversal, Reflected XSS, SQL Injection and Remote OS Command Injection. Request counts differ by endpoint because some have no injectable input. Mutation endpoints were exercised through the application's MariaDB suite and functional HTTP workflows, not an unrestricted scan of every form.

## Functionality and data preservation

The 93 HTTP checks exercised real native form submissions, CSRF, separate manager/worker sessions, five-period shift selection/replacement, desk booking and overlap rejection, cross-worker cancellation denial, current-month receipts, profile updates, safe avatar upload/access, escaped names/events, CSV encoding and formula protection, date closure/reopening, pending signup and approval, password reset, session revocation, deactivation/reactivation and local assets.

Private snapshots before and after the audit matched the original application's database SQL after removing dump comments, the exact .env bytes and every uploaded-file content hash. No real account, booking, receipt, event or signup setting was modified. The HTML design references were unchanged. No application migration, route, Blade layout, CSS or JavaScript change was needed.

Changed implementation files:

- composer.json, composer.lock
- bootstrap/app.php
- app/Rules/PasswordByteLimit.php
- app/Http/Requests/SignupRequest.php
- app/Http/Requests/ManagerPasswordResetRequest.php
- tests/Feature/SecurityAuditRegressionTest.php
- tests/Feature/WorkerImportTest.php

Documentation changes are this report, its README/development links, deployment banner guidance and the authorization/delivery note in ROADMAP.md.

## Code-reading guide

POST /login → global SecureResponseHeaders::handle() → web/session/CSRF middleware → LoginRequest and shared PasswordByteLimit::validate() → AuthenticatedSessionController::store() → Laravel's session guard and User in MariaDB → role redirect → existing worker/admin Blade view. Invalid NUL input stops during validation, before Auth::attempt(). Existing public/js/app.js still provides optional dropdown/password-visibility behavior.

PUT /profile/password → UpdatePasswordRequest using the same rule → ProfileController::updatePassword() → unchanged ProfileService::changePassword() user lock, current-password verification, hash update and session revocation → existing profile form. Account creation/import/bootstrap reuse StoreUserRequest's rule. Signup/reset continue through their existing services.

An unmatched path has no controller or web group. The global header middleware wraps routing, receives the rendered 404 and adds the same protections. Regression cases also cover 200, 302, 401, 403, 405, 419, 422 and 500 responses.

## Repeat checks and owner review

Use the [dedicated MariaDB test configuration](DEVELOPMENT.md#automated-verification); the suite recreates its test schema. Never point it at an application database.

    composer audit --locked
    php vendor/bin/phpunit tests/Feature/SecurityAuditRegressionTest.php
    php vendor/bin/phpunit
    vendor/bin/pint --test
    composer validate --strict
    composer check-platform-reqs

Gitleaks can be run against Git history with gitleaks git . --redact. Scan current source through a private snapshot containing Git-listed files, including intended untracked additions. Avoid a blanket directory scan of the working folder: it also reads intentionally ignored environment files, database binaries and downloaded tool fixtures. Never publish scanner sessions, request captures or raw reports without reviewing them for credentials/personal data.

For Semgrep, this audit downloaded the official p/php and p/javascript rule sets and used scan --metrics off --disable-version-check --no-git-ignore, with explicit application/test paths and vendor/.local excluded. Keep rules and tool versions recorded when comparing future results. Use an isolated synthetic installation for any future active scan; a database reset can invalidate scanner authentication.

For owner review, use disposable accounts to sign in as both roles, replace a future shift, reserve a desk, save receipts, update a profile/photo and download a CSV. Check password reset/deactivation with independent browser sessions. Check that forbidden pages and a missing page retain their expected status and security headers. A desktop/mobile visual review remains useful, although this follow-up changed no business-page markup or styles.

Actual Raspberry Pi capacity, office-network exposure, Apache public-root enforcement, production TLS/cookie behavior, reboot recovery, off-device backup/restore and final office-pilot acceptance remain pending. No stage checkbox or final approval was changed.

## Laravel 13.44.1 update — 2026-11-25

Raised the minimum `laravel/framework` version to `^13.44.1` and updated the lock file from 13.40.0 to 13.44.1. Laravel was the only package updated. This release includes the optional file-upload validation fix first shipped in 13.43.0. It applies to the profile photo field, where the application limits uploads to 2 MiB and 2048 pixels per dimension. [Laravel security advisory](https://github.com/laravel/framework/security/advisories/GHSA-hxc4-wvjf-r59p)

On PHP 8.3.6, `php artisan --version` reported 13.44.1. Strict Composer validation and platform checks passed. `composer audit --locked` reported zero security advisories. Configuration, route and Blade cache builds succeeded using temporary cache paths.

The full dedicated MariaDB suite passed **884 tests and 6,397 assertions in 123.83 seconds**, including the existing profile tests for valid and oversized photos. These tests cover ordinary upload handling. The advisory-specific fix was verified by checking the installed framework version against the patched release. The suite ran through Artisan after clearing configuration because Composer 2.7.1 rejected the existing test shortcut before it could start the tests.

Two login concurrency findings remain open. A login-time password rehash can overwrite a concurrent password change, and simultaneous login attempts can exceed the application's configured attempt limits. The upgrade addresses the upload advisory. Pi deployment and on-device sign-in and photo checks are pending operator verification. [Deployment procedure](DEPLOYMENT.md#raspberry-pi-and-apache-configuration)

## Login password rehash — 2026-11-29

For a worked example of the overlapping requests and the conditional database update, see [How a login could undo a password change](PASSWORD-SECURITY.md#how-a-login-could-undo-a-password-change).

When a login upgrades a password hash, MariaDB now updates the account only if it is still active, its session version matches, and its stored hash matches the verified hash byte for byte. If a profile change or manager reset committed first, the update affects zero rows. The login then receives the ordinary Hebrew credentials error before the session guard can sign the user in. If the rehash succeeds, the login session uses the hash written by that update.

`POST /login` runs `AuthenticatedSessionController::store()` and `LoginRequest::authenticate()`. The existing Laravel session guard calls the application's `AccountUserProvider::rehashPasswordIfRequired()` for the conditional write. The provider is registered in `AppServiceProvider` and selected in `config/auth.php`. Deploy the source and rebuild the configuration cache on installations that use it. This fix uses the existing users table. [Deployment procedure](DEPLOYMENT.md#raspberry-pi-and-apache-configuration)

All 889 tests passed on the dedicated MariaDB schema (6,438 assertions in 144.10 seconds). Five new cases cover a profile change, a manager reset, an inactive account, a revoked session version, and a successful hash upgrade. The first two supply an earlier account snapshot to the login guard after the change commits and verify that only the replacement password signs in. Pint passed for the changed PHP files. A fresh process using cached configuration resolved the new provider. [Login regression tests](../tests/Feature/LoginPasswordRehashTest.php)

For manual review, use a disposable worker to sign in, change its password, then sign in from a fresh browser session with the new password and open the profile. The separate login attempt-limit finding is covered below.

## Concurrent login attempt limits — 2026-11-29

The initial concurrency fix serialized the budget check and reservation across PHP workers. A username-and-IP lock covered the credential check and its outcome. A shorter IP lock protected the office-wide counter and was released before password verification. The subsequent account-ID fix below keeps that lock order. [Worked example and deployment notes](PASSWORD-SECURITY.md#how-simultaneous-logins-share-the-attempt-limits)

The regression tests use disposable shared cache files and independent MariaDB connections. With four failures for one pair or nineteen admitted attempts across an IP, the tests count how many requests enter the credential callback. They also check that two workers behind one IP can verify concurrently, that a success clears only the matching failures, that retries preserve expiry, and that a lock timeout releases the outer lock and allows a later retry. [Limiter tests](../tests/Feature/LoginAttemptLimiterTest.php) · [HTTP login tests](../tests/Feature/AuthenticationTest.php)

The full dedicated MariaDB suite passed **895 tests and 6,462 assertions in 140.00 seconds**. The focused login, limiter and rehash run passed 24 tests and 206 assertions. The three independent-process cases also passed three additional consecutive runs. Two database startup checks stopped before those repeats began. The workspace script subsequently verified the local instance, and it shut down cleanly after testing. Project-wide Pint passed. Laravel built the configuration and route caches in a temporary directory and resolved both login routes.

For manual review on a disposable installation, sign in with a test worker after four incorrect passwords. Success should clear the pair's failures. Then make five incorrect attempts and try the correct password again. The login form should show the Hebrew wait message. Once the window expires, the correct password should work. Use the automated tests for the simultaneous-request cases.

## Login attempt limits across equivalent usernames

MariaDB can match differently spelled usernames to the same account. The limiter previously keyed its five-failure counter by the submitted text. It now uses the matched account ID and IP for both the lock and counter, while retaining the existing address-wide budget. The guard verifies that same ID after waiting. A deleted account and a new account with its former username therefore have independent budgets.

The HTTP tests check that accepted spellings still sign in after expiry, that they share a cooldown, and that an account created during an attempt requires a fresh login. The MariaDB process tests check the final available attempt across two spellings, independent access for coworkers and isolation between IPs. [HTTP tests](../tests/Feature/AuthenticationTest.php) · [Limiter tests](../tests/Feature/LoginAttemptLimiterTest.php)

On 2026-11-29 the focused login suite passed 27 tests and 226 assertions. The full dedicated MariaDB suite passed 905 tests and 6,589 assertions in 142.58 seconds. Project-wide Laravel Pint passed.
