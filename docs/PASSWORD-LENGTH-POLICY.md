# New-password length policy — 2026-11-22

The owner approved 8–20 characters for newly chosen passwords, matching UI help and browser constraints, while preserving all existing credentials. This follow-up is delivered for review and does not change any stage approval.

## Resulting behavior

| Workflow | Policy |
|---|---|
| Both signup pages | Newly submitted passwords: 8–20 characters, matching confirmation |
| Manager creates a worker or manager | New password: 8–20 characters |
| Profile password change | New password: 8–20 characters; current password retains its previous verification limits |
| Administrative password reset | New password: 8–20 characters; existing session-revocation behavior remains intact |
| First-manager CLI setup | Chosen password: 8–20 characters; repeat setup preserves the existing manager |
| Worker CSV import | Submitted passwords use the new limits; existing accounts are still skipped without modification |
| Existing account login | Retains previous limits, including passwords longer than 20 characters |
| Existing pending signup approval | Moves the original stored hash unchanged, including legacy passwords longer than 20 characters |

All new-password fields show **הסיסמה חייבת להכיל בין 8 ל-20 תווים.** Their native minimum/maximum attributes use the same configuration as the server. Login and current-password fields do not receive the new 20-character cap.

Literal password whitespace, confirmation, NUL rejection and the bcrypt 72 UTF-8 byte safeguard remain in place. The character range does not remove the byte safeguard for multibyte characters. There is no change to bcrypt cost, random salts, account identity, roles, sessions or history merely from deploying the policy. A user voluntarily changing a password or a manager explicitly resetting one still triggers the existing session rules.

No migration, password reset, credential rewrite, forced password change or signup purge is required. No production account or registration setting was modified during implementation.

## Implementation and reading path

- config/passwords.php contains the single pair of new-password limits.
- StoreUserRequest::rules() uses that pair. SignupRequest reuses these rules; first-manager setup and WorkerCsvReader also use them.
- UpdatePasswordRequest::rules() uses the pair only for the new password. ManagerPasswordResetRequest reuses that new-password rule.
- The shared auth/signup, profile/edit, admin/users/index and admin/users/password-reset Blade views use the same pair for minimum/maximum attributes and Hebrew help.
- LoginRequest, PasswordByteLimit, the User hashing cast and SignupService's approval workflow are unchanged.

For a signup request, POST /signup/{signupRole} → SignupRequest → StoreUserRequest rules plus the shared configuration → SignupController::store() → SignupService::submit() stores the hash in PendingSignupRequest. Manager approval still uses SignupService::process() to copy the saved hash into User without imposing a new plaintext-length check.

For a profile change, PUT /profile/password → UpdatePasswordRequest → ProfileController::updatePassword() → unchanged ProfileService::changePassword() verifies the existing password under its row lock and saves the new hash. The existing Blade form renders the outcome. No JavaScript, CSS, route or controller change was needed.

Older tests used long synthetic passwords for successful creation/reset/import flows; these fixtures now fit the new range. Cases that formerly accepted a complete bcrypt hash as a new plaintext password now expect length rejection. Dedicated tests separately preserve long legacy login, current-password and pending-approval coverage. Historical delivery reports retain their original test totals.

## Verification

- Dedicated policy tests: **97 passed, 529 assertions, 3.671 seconds**.
- Focused policy/reset/workflow verification before the final byte-limit cases: **149 passed, 1097 assertions, 6.401 seconds**.
- Full MariaDB regression suite: **834 passed, 5924 assertions, 119.467 seconds**, with zero failures, errors or skips.
- Scoped Pint, Blade compilation, strict Composer validation and whitespace checks passed.

PasswordLengthPolicyTest covers eight HTTP selection workflows, 7/8/20/21 character boundaries, Hebrew input, literal whitespace, the retained byte limit, both CLI entry points, both existing account roles, 72-byte legacy passwords, both legacy pending-request roles and the real rendered form attributes/help.

Initial runs found obsolete test assumptions and a test-helper timing error: a retained PendingCommand had not executed before database assertions or temporary CSV cleanup. The fixtures and helper were corrected; no application data repair was needed. Tests used the dedicated MariaDB schema and synthetic records only.

## Deployment and manual review

Deploy the matching source and locked dependencies through the normal deployment procedure, preserving the private environment and application data. Include the new config/passwords.php file, clear/rebuild configuration and view caches as appropriate for the installation. This follow-up needs no migration or first-manager setup.

On a disposable review installation:

1. Open both signup forms and the manager/profile password forms. Check the 8–20 character help and that confirmation fields have the same limits.
2. Try 7, 8, 20 and 21 characters. The server rejects out-of-range values even if browser validation is bypassed.
3. Sign in using a pre-existing password longer than 20 characters. Use it as the current password when voluntarily choosing a valid replacement.
4. Approve a pre-existing pending worker or manager request with a longer password. Sign in with that original password.
5. Confirm ordinary login, password visibility and native forms still work on desktop/mobile and without JavaScript.

Rendered HTML/DOM checks were automated. A fresh visual browser review and deployment on the owner's Pi were not performed in this follow-up. No commit or push was made.
