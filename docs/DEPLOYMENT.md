# Local setup and deployment guide

Run application commands from the repository root as the deployment account. Replace example hostnames, filesystem paths and password placeholders with values chosen by the operator. Keep credentials in private environment files; never add them to source control.

For the simple Pi setup accessed directly over Wi-Fi on **port 8000**, follow [PI-INSTALLATION.md](PI-INSTALLATION.md). It uses system MariaDB and a systemd-managed Artisan server in the cloned project folder. The prepared-workspace database commands below apply to the development workspace; the Apache/HTTPS section describes the separate production deployment path.

Stage 7 is authorized for **local verification only** (2026-10-25). The owner will verify the Raspberry Pi later. The [Stage 7 report](STAGE7-REPORT.md) records the actual local checks, recovery rehearsal and remaining device checks; the commands in this guide are operator instructions unless that report explicitly records their execution. A successful local rehearsal does not approve the office pilot.

The 2026-11-03 signup follow-up adds `2026_11_03_000000_create_signup_tables`, creating `signup_settings` and `pending_signup_requests` through the existing migration procedure. Worker and manager registration both start closed; migration creates no accounts and changes no existing history. The two unlinked pages accept pending requests only when an active manager opens the relevant switch, and account creation still requires manager approval. No new package, queue, scheduler or environment variable is needed. See [the signup guide](ACCOUNT-SIGNUP.md) for operation, update commands and verification. Back up both new tables as confidential account data; after restoring, check the saved registration settings before exposing the site.

Stage 6 adds only an explicit manager CSV download and needs no migration, queue, scheduler, storage link or new dependency. Its fourth `קבלות` column reads the manager's selected receipt month independently of the workday range. Its request-local `php://temp` output stays in memory up to 2 MiB, then PHP uses system temporary storage removed when the stream closes. Keep the PHP temporary directory writable and private to the service account, with ordinary OS cleanup; reports are not retained as application files or backups. Database reads use a single joined snapshot with PDO buffering, so very large historical ranges still consume memory for the selected result. Measure realistic ranges before pilot approval rather than claiming unlimited export size. See [the Stage 6 report](STAGE6-REPORT.md).

Stage 5 adds worker desk reservations and manager desk administration. Apply `2026_10_22_000000_create_desk_booking_tables` with `php artisan migrate` locally, or the private migration environment described below on a server. It creates `desks` and `desk_reservations`, including nine initial desks once; existing account, shift, event and receipt rows are preserved. Normal page visits never reseed desks. No queue, scheduled task or new storage link is required. Raspberry Pi installation, HTTPS configuration and a backup/restore rehearsal have **not** been performed on the target device. The later approved desk-deletion action removes a desk and all its reservations; there is no desk-deactivation action. Keep device results pending until the operator performs them.

The authorized account-deletion follow-up adds `2026_10_22_000001_allow_deleted_account_actors`, applied by the same migration command. It makes `blocked_dates.blocked_by` and `calendar_events.created_by`/`updated_by` nullable while retaining restrictive foreign keys. It does not purge data. A manager may then permanently delete an inactive account, its owned history, sessions and photo through the confirmed form. Shared office state remains with absent actor identities. After an actor is removed, rolling back this migration refuses to invent that identity; use an appropriate reviewed backup for recovery. Existing backups are separate copies and are not rewritten by account deletion. See [the account deletion report](ACCOUNT-DELETION-REPORT.md).

The reactivation follow-up adds `2026_10_22_000002_add_session_version_to_users`, also applied with the existing migration command. It adds `users.session_version` with default zero, preserving account credentials, active flags and existing sessions. Reactivating an inactive account advances that version and clears stored sessions; a late write of an old session cannot restore access. New logins record the current version. Only the manager's explicit reactivation action changes account activity. See [the reactivation report](ACCOUNT-REACTIVATION-REPORT.md).

The prepared development workspace now uses persistent MariaDB files under `.local/mariadb/`. The workspace procedure below manages that local instance; the separate server procedure remains the deployment path for a fresh checkout or Raspberry Pi.

## Runtime requirements

- PHP 8.3 or a newer version accepted by `composer.lock`, with matching CLI and Apache PHP installations.
- Composer 2, Apache 2.4, MariaDB with InnoDB, and the MariaDB client utilities.
- PHP extensions: Ctype, cURL, DOM, Fileinfo, Filter, Hash, Mbstring, OpenSSL, PCRE, PDO, Session, Tokenizer and XML. This application also needs `pdo_mysql`; ZIP and Intl support the development workflow. GD is used by the generated-image upload test fixtures.
- Writable `storage/` and `bootstrap/cache/` directories.

These requirements follow the [Laravel 13 deployment documentation](https://laravel.com/framework/docs/13.x/deployment). The development environment has PHP 8.3.6, MariaDB 10.11.14 and Apache 2.4.58. Their presence here does not verify a Raspberry Pi installation.

On a Debian-family system, first confirm that its supported repositories provide PHP 8.3 or later. Package names vary by distribution and PHP version; an illustrative package set is:

```bash
sudo apt install apache2 mariadb-server mariadb-client php-cli libapache2-mod-php php-mysql php-mbstring php-xml php-curl php-zip php-intl php-gd php-bcmath composer unzip
php --version
php --modules
composer install
composer check-platform-reqs
```

Use a supported operating-system release and maintained packages on the Pi. Composer checks the actual locked dependencies instead of assuming that an operating-system image contains suitable PHP packages.

## Prepared workspace database

The prepared instance stores database files in `.local/mariadb/data/` and uses the Unix socket `.local/mariadb/mariadb.sock`. Its PID and diagnostic log are `.local/mariadb/mariadb.pid` and `.local/mariadb/server.log`. The directory is private to the owning Linux user. MariaDB listens only on its socket, with no TCP listener.

Private `.env` connects to `shift_management_local`; private `.env.testing` connects to the separate `shift_management_test` schema. Their random database credentials are restricted to the respective schemas. Local administrative access uses the owning Linux account's socket authentication, so managing this instance does not require the system MariaDB administrator password. Preserve these files and the existing `APP_KEY`.

Run commands from the repository root as that Linux user:

```bash
bash scripts/local-database.sh start
bash scripts/local-database.sh status
php artisan config:clear
php artisan migrate
php artisan app:create-manager
php artisan serve --host=127.0.0.1 --port=8000
```

Run `app:create-manager` in a private interactive terminal and choose the credentials yourself, as described in [first manager and sign-in](#first-manager-and-sign-in). The database script only starts, checks or gracefully stops an initialized instance; it does not create databases, run migrations or create accounts. Starting an already running instance is safe.

The database files survive stopping the process and rebooting the machine. The process is **not configured to start automatically**: after reboot, run `bash scripts/local-database.sh start` before starting the Laravel development server. Use `bash scripts/local-database.sh stop` for a graceful database shutdown when finished. This is local development tooling, not a production service setup.

Deleting this project or `.local/` loses its local database files. `.local/` is ignored by Git and is not a backup; retain separate confidential database and environment backups. Adapt the server backup examples below to this workspace's schema and socket.

If `/login` returns HTTP 500 and `storage/logs/` reports a database connection failure with a missing socket, first run:

```bash
bash scripts/local-database.sh start
bash scripts/local-database.sh status
php artisan config:clear
```

Refresh the page afterward. If startup fails, inspect `.local/mariadb/server.log`. Preserve the data directory and environment files while investigating; the script reports missing initialization rather than silently creating a replacement database.

## Persistent server MariaDB setup

Use this section for a fresh checkout or a separately managed server. The prepared workspace above already has its own database and private environment configuration.

Create databases using a MariaDB administrator, not the application account. If root uses Unix-socket authentication:

```bash
sudo env MYSQL_HISTFILE=/dev/null mariadb
```

For password-based administration, use `MYSQL_HISTFILE=/dev/null mariadb --user=ADMIN_USERNAME --password`; the client prompts for the password. Never append the password to `--password` or put it in a shell command. Enter account-creation SQL in a private administrative terminal with client history disabled. Replace each password placeholder with a different strong database password.

```sql
CREATE DATABASE shift_management CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'shift_app'@'localhost' IDENTIFIED BY 'REPLACE_WITH_PRIVATE_RUNTIME_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE ON shift_management.* TO 'shift_app'@'localhost';

CREATE USER 'shift_migrate'@'localhost' IDENTIFIED BY 'REPLACE_WITH_PRIVATE_MIGRATION_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
    ON shift_management.* TO 'shift_migrate'@'localhost';
```

Both accounts are limited to this schema and have no global privileges or permission to grant privileges. The runtime account can operate users and database sessions. The migration account can also change the schema. If connecting over TCP rather than a local socket, have the administrator select the matching MariaDB account host and keep that access local to the intended application server.

After generating the installation key below, create a mode-`0600` private `.env.migrate` alongside `.env`. Copy the application configuration, including its `APP_KEY`, then change only the database credentials to the migration account. This file is ignored by `.gitignore`. Run schema changes explicitly with `php artisan migrate --env=migrate`; add `--force` on production. The application normally reads `.env` with runtime credentials. Do not run deployment migrations against a cached runtime configuration: run `php artisan config:clear` first, then rebuild the production cache after migration.

For a small local-only installation, one schema-scoped account with both privilege sets may be used for development. Keep the separate runtime/migration accounts for production and never use MariaDB root as `DB_USERNAME`.

## Fresh checkout configuration

For a fresh checkout:

```bash
cp .env.example .env
chmod 600 .env
```

If `.env` already exists, edit it in place instead of overwriting its key or credentials. Set `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, and either the correct `DB_HOST`/`DB_PORT` or `DB_SOCKET` for the chosen server. Passwords with spaces or reserved dotenv characters need correct dotenv quoting.

For a separately provisioned local server, use the following values with its private credentials. The prepared workspace already has its own database name and socket settings:

```dotenv
APP_ENV=local
APP_DEBUG=false
APP_URL=http://127.0.0.1:8000
DB_CONNECTION=mariadb
DB_DATABASE=shift_management
DB_USERNAME=shift_app
DB_SOCKET=
SESSION_DRIVER=database
SESSION_LIFETIME=43200
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=false
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
CACHE_STORE=file
LOG_CHANNEL=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=7
```

The business timezone is configured as `Asia/Jerusalem` in `config/app.php`. User passwords are hashed in MariaDB; they are never configuration entries in `.env`.

Generate the application key only for a new installation:

```bash
php artisan key:generate
php artisan config:clear
```

For separate database accounts, now create the private migration environment and edit its `DB_USERNAME`/`DB_PASSWORD` before proceeding:

```bash
cp .env .env.migrate
chmod 600 .env.migrate
```

Prepare the database, choose the first manager's credentials, and start the local server:

```bash
php artisan migrate --env=migrate
php artisan app:create-manager
php artisan serve --host=127.0.0.1 --port=8000
```

If using one combined local database account, use `php artisan migrate` instead of the migration-environment command. Do not regenerate an existing installation's `APP_KEY`: it protects encrypted application data and sessions.

## First manager and sign-in

Run `php artisan app:create-manager` in a private interactive terminal on the server. If a manager is already active, the command prints the oldest active manager's username and login URL. Sign in with that account's existing password. If there are zero active managers, the command prompts for a new account.

1. `Username`
2. `First name`
3. `Last name`
4. `Gender`: `female`, `male`, or `other`
5. `Password` — hidden terminal input
6. `Confirm password` — hidden terminal input

Choose the username and password yourself in a private terminal. Use 8–20 characters for a newly chosen password. The command refuses an insecure visible-input fallback. Password validation matches account creation and requires confirmation. On success it prints the chosen username, `Role: manager`, and `Login URL:` derived from `APP_URL`; it never prints the password. Open that URL, sign in with the credentials you chose, and use account administration to create a worker or another manager.

**Recovery when all managers are inactive.** Run the same command from the project directory and choose an unused username. It creates a separate active manager. The inactive accounts retain their IDs, credentials, inactive status and history. Open the printed URL with the new credentials and confirm that the manager dashboard loads. This recovery uses the existing tables and requires no migration.

If two operators start recovery together, the command checks for an active manager again under the shared MariaDB account lock. One operator creates the account. The other sees the active manager's username. The password set by the operator who created the account is the one that works. [Command](../app/Console/Commands/CreateFirstManager.php) · [Locked creation](../app/Services/AccountManagementService.php)

Verify the manager lands on `/admin` and can create a worker, then sign out and verify the worker lands on `/worker`. Each role must receive HTTP 403 on the other role's page. Deactivating an account must block its next authenticated request; the last active manager must remain protected.

## MariaDB test environment

Tests intentionally migrate and erase their dedicated database. Never point them at a database containing accounts you want to retain. The test harness requires `APP_ENV=testing`, a MariaDB server, and a database name ending in `_test`.

In the prepared workspace, `.env.testing` already contains the separate test schema's private connection settings. Start the workspace database, preserve this file and its key, then run `php artisan config:clear` and `php artisan test`. The remaining setup instructions are for a fresh test environment.

Create `shift_management_test` and a separate `shift_test` account using the same administrative connection. Grant the migration privileges listed above on `shift_management_test.*` only. For a new test environment, create the ignored configuration below; edit an existing `.env.testing` in place:

```bash
cp .env.testing.example .env.testing
chmod 600 .env.testing
```

Fill in its private credentials and connection settings, preserving `APP_ENV=testing`, `DB_DATABASE=shift_management_test`, `CACHE_STORE=array`, `SESSION_DRIVER=array`, and `BCRYPT_ROUNDS=4`. Generate a key only when creating a new test environment without one:

```bash
php artisan config:clear
php artisan key:generate --env=testing
```

Keep an existing test environment's key. To run the configured suite:

```bash
php artisan config:clear
php artisan test
vendor/bin/pint --test
```

Use the Artisan commands above with the workspace's Composer 2.7.1. That Composer version passes the test shortcut's `@no_additional_args` marker directly to Artisan, which rejects it. The concurrency scenarios require PHP `pcntl` and local socket pairs. Check the test output for skipped scenarios.

## Raspberry Pi and Apache configuration

Use a portable application directory such as `/srv/shift-management`, owned by the deployment account. Replace that path and `attendance.example.internal` throughout the example. Apache must serve **only `public/`**; repository-root deployment exposes secrets and the read-only HTML references.

Install production dependencies from the reviewed lock file with `composer install --no-dev --optimize-autoloader`, and run `composer check-platform-reqs --no-dev`. Run `composer audit --locked --no-dev` when advisory access is available; investigate findings before deployment and record a network failure as an incomplete advisory check. Do not run `composer update` during deployment. Configure PHP through the distribution's supported Apache module or PHP-FPM setup. Match its version/extensions to the checked CLI runtime.

Copy [the Apache virtual-host example](deployment/apache-vhost.conf) to the distribution's sites directory after replacing its paths and hostname. It uses an organization-approved certificate trusted by office browsers. Configure the distribution's PHP handler separately; an FPM installation needs its supported FPM handler configuration. The key directives are:

```apache
<VirtualHost *:80>
    ServerName attendance.example.internal
    Redirect permanent / https://attendance.example.internal/
</VirtualHost>

<VirtualHost *:443>
    ServerName attendance.example.internal
    DocumentRoot /srv/shift-management/public

    SSLEngine on
    SSLCertificateFile /PATH/TO/CERTIFICATE_CHAIN.pem
    SSLCertificateKeyFile /PATH/TO/PRIVATE_KEY.pem

    <Directory /srv/shift-management>
        AllowOverride None
        Require all denied
    </Directory>

    <Directory /srv/shift-management/public>
        Options -Indexes -ExecCGI +FollowSymLinks
        AllowOverride All
        Require all granted
        DirectoryIndex index.php

        <FilesMatch "(?i)\.(php[0-9]*|phtml|phar|phps)$">
            Require expr "%{REQUEST_FILENAME} == '/srv/shift-management/public/index.php'"
        </FilesMatch>
        <FilesMatch "^\.">
            Require all denied
        </FilesMatch>
    </Directory>

    <Directory /srv/shift-management/storage>
        AllowOverride None
        Require all denied
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/shift-management-error.log
    CustomLog ${APACHE_LOG_DIR}/shift-management-access.log combined
</VirtualHost>
```

The supplied `public/.htaccess` routes requests to Laravel. The parent directory denial protects code outside `public/`; the explicit storage denial keeps private uploads unavailable through an accidental filesystem alias. Dotfiles are denied within `public/`. The PHP rule compares the full mapped filename with the exact front-controller path, so a nested `index.php` is denied too. Replace that expression's path whenever changing `DocumentRoot`. Apache documents [directory access](https://httpd.apache.org/docs/2.4/mod/core.html#directory), [expression authorization](https://httpd.apache.org/docs/2.4/mod/mod_authz_core.html#reqexpr) and the [mapped filename variable](https://httpd.apache.org/docs/2.4/expr.html#vars). Enable the chosen configuration, then validate it before reloading:

```bash
sudo a2enmod rewrite ssl
sudo a2ensite shift-management.conf
sudo apache2ctl configtest
sudo apache2ctl -S
sudo systemctl reload apache2
```

Restrict the host firewall to the office network and approved administration path; do not forward this office pilot through the public router. Keep MariaDB on the local socket or an explicitly private interface. Verify that DNS resolves the chosen hostname and that the certificate chain and hostname are trusted on an actual office browser. Check expiry/renewal ownership before relying on it. Do not use a browser certificate exception as the HTTPS verification result. If a reverse proxy is introduced later, configure only its known trusted addresses and HTTPS forwarding after reviewing that topology; no wildcard proxy trust is required for the direct Apache setup.

For an explicitly local HTTP development virtual host, use the `DocumentRoot`/`Directory` directives on port 80 without the redirect, and retain `SESSION_SECURE_COOKIE=false`. The production HTTPS environment must use:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://attendance.example.internal
SESSION_DRIVER=database
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
LOG_CHANNEL=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=7
```

Give the web process read access to application code and `.env`, and write access only to Laravel's writable directories. Run these examples from the application directory, replacing `www-data` if the web group differs:

```bash
sudo chgrp www-data .env
chmod 640 .env
sudo chgrp -R www-data storage bootstrap/cache
find storage bootstrap/cache -type d -exec chmod 2770 {} +
find storage bootstrap/cache -type f -exec chmod 660 {} +
chmod 600 .env.migrate
```

The deployment account must own those files or have the necessary group access. Avoid world-writable permissions. Run Composer/Artisan as that account so later deployments retain consistent ownership.

Keep code and `public/` unwritable by the web process. Review parent-directory traversal permissions as well as individual files. The web group may read the runtime `.env` but must not read `.env.migrate`, the certificate private key, administrative DB option files or backup archives. Laravel's `bootstrap/cache/config.php` contains resolved secrets when configuration is cached: keep `bootstrap/cache/` outside the document root and restricted to the deployment/web accounts, and do not publish or copy that cache between environments.

Profile photos are private files under `storage/app/private/avatars/`, with random server-generated filenames and private visibility. Keep this directory outside Apache's `public/` document root and do not expose it through a symlink or alias. The authenticated avatar controller serves approved image MIME types; uploaded SVGs and arbitrary paths are rejected. No `storage:link` is required for Stage 3. Back up this directory with the database, preserve private permissions after restore, and verify an authenticated photo request as part of recovery. Replaced photos are removed after commit; filesystem cleanup failures produce a path-free warning in Laravel's log.

The application accepts JPG, PNG and WebP files up to 2048KB, with width/height at most 2048 pixels. Configure the web PHP installation with `upload_max_filesize` at least `2M` and `post_max_size` at least `8M`, then reload the applicable PHP/Apache service. Keep the form's documented application limit even if the server allows larger uploads. Monitor private upload storage as part of the Pi's disk checks.

For an existing installation, take an [off-device backup](#off-device-backup-and-restore-rehearsal) and keep the site in maintenance mode through the update. Deploy the reviewed source revision and its matching `composer.lock`. From the deployed directory, run each command in order and stop if one fails.

```bash
composer install --no-dev --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan --version
php artisan config:clear
```

Confirm that the reported Laravel version matches the reviewed release. If the release includes pending application migrations, run `php artisan migrate --env=migrate --force` now. For the framework-only update to 13.44.1 on an up-to-date schema, proceed directly to rebuilding the caches with the runtime configuration.

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan up
```

Check Apache and application logs after deployment. `/up` confirms that Laravel booted; it does not prove database connectivity or a successful login. Once the site is up, verify:

- HTTP redirects to the configured HTTPS hostname; HTTPS `/login` succeeds without a certificate exception and sets session cookies with `Secure`, `HttpOnly` and `SameSite=Lax`. The idle lifetime remains 30 days. Logout/deactivation still revoke access immediately.
- `/.env`, `/.env.migrate`, `/composer.lock`, `/AGENTS.md`, the five reference `.html` filenames and `/storage/app/private/` return 403 or 404 without file content. Temporary harmless non-front-controller `.php` and nested `index.php` probes under `public/` must be denied; remove them after the check. Do not use executable or secret-bearing probes.
- An unauthenticated avatar request requires login. An authenticated upload of a supported image remains readable after a reload, while its raw storage path stays inaccessible. The front controller, CSS, JavaScript, logo and default avatar load successfully.
- A manager and worker each reach their own destination, role-exclusive endpoints reject the other role, and the workflow described in the [Stage 7 report](STAGE7-REPORT.md) works with `APP_DEBUG=false`. Check a fresh browser session, native forms and mobile RTL layout before handing over the pilot.

When updating, do not use `migrate:rollback` as an automatic recovery step: deletion and edited business records may make a reverse migration unsafe. Keep the old reviewed source revision and pre-update database/files backup available. If an update fails, keep maintenance mode while diagnosing; an operator chooses a compatible code rollback or a reviewed full restore. Record any data written since the backup before choosing to discard it.

For production PHP, set expose_php=Off in the web runtime's PHP configuration, reload its service and verify that responses omit X-Powered-By. Set Apache's server-wide ServerTokens Prod and ServerSignature Off to reduce version disclosure. These host settings are separate from Laravel's response middleware; confirm them on the actual server. The [local security audit](SECURITY-AUDIT.md) used a loopback development server and does not verify production HTTPS or these host settings.

## Admin dashboard 500 after an update

An existing Raspberry Pi installation reported HTTP `500` while a manager was signed in. Its log identified the missing signup settings table, and migration status showed the signup migration had not run:

```text
SQLSTATE[42S02]: Base table or view not found: 1146 Table 'shift_management.signup_settings' doesn't exist
2026_11_03_000000_create_signup_tables ... Pending
```

The database name may differ on another installation. This diagnosis applies when the missing table and pending migration match; other `500` errors need their own log investigation.

**Cause:** updated application code was running against the older database schema. `Admin/UserController::index()` reads `signup_settings` and `pending_signup_requests` on every dashboard request, even when registration is closed. An authenticated manager visiting `/login` is redirected to `/admin`, so the browser can appear stuck on the error page. Forcing logout does not create the missing tables.

**Confirm on the affected server:** use its terminal or SSH as the deployment account. For the documented Pi project path, run:

```bash
cd ~/shift-management
tail -n 80 storage/logs/laravel*.log
php artisan migrate:status
```

Use the actual project directory if it differs. Keep `APP_DEBUG=false`; inspect logs privately and redact credentials, tokens and personal details before sharing an exception. For the port-8000 service, startup/logging failures can also be inspected with `sudo journalctl -u shift-management -n 80 --no-pager`.

**Repair the confirmed pending migration:**

1. Complete the [database and private-files backup](#off-device-backup-and-restore-rehearsal), preserving `.env`, `.env.migrate` and the original `APP_KEY`. Omit the two missing signup tables from pre-migration table-count checks.
2. Check that the existing [private migration environment](PI-INSTALLATION.md#4-create-envmigrate) points to the same application database/socket as normal `.env`, using its migration credentials. From the project root, run these commands individually:

   ```bash
   php artisan down --retry=60
   php artisan config:clear
   php artisan migrate --env=migrate --force
   ```

   Clearing configuration first lets Laravel load `.env.migrate` instead of cached runtime credentials. An installation using one schema-scoped account with migration privileges and no `.env.migrate` should use `php artisan migrate --force` for the last command.
3. Continue only after the signup migration reports `DONE`. If it fails, keep maintenance mode and investigate the exact error before continuing. Once it succeeds, rebuild caches using the normal runtime environment, then reopen the site:

   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan up
   ```

   Run these commands individually and stop on failure. In particular, run `config:cache` without `--env=migrate` so web requests retain runtime database credentials.
4. For the [Pi port-8000 systemd installation](PI-INSTALLATION.md#6-run-the-site-as-a-service), restart its service:

   ```bash
   sudo systemctl restart shift-management
   ```

   This service command applies to that installation; use the existing Apache/PHP service procedure for an Apache deployment.
5. Run `php artisan migrate:status` again and confirm `2026_11_03_000000_create_signup_tables` shows `Ran`. Refresh `/admin` in the manager's browser and verify the dashboard loads, including the signup-request section. The migration creates `signup_settings` and `pending_signup_requests`, starts both registration switches closed, and preserves existing accounts, passwords, sessions and work history. A forced logout is unnecessary for this repair.

When upgrading from a revision that predates signup, apply the [signup update procedure](ACCOUNT-SIGNUP.md#install-or-update) before reopening the site and verify the manager dashboard afterward. Pulling code or restarting the server alone does not apply database migrations. These are operator recovery instructions; the reported log and pending status confirmed the cause, but successful Pi recovery still requires the checks above.

## Off-device backup and restore rehearsal

Back up the database, the private `.env` containing the original `APP_KEY`, `storage/app/`, and the exact source revision/`composer.lock`. Protect backups as confidential account data and store them on encrypted off-device media or a secured backup server. Copying backups elsewhere on the Pi's own SD card does not protect against device failure. Agree who owns backup execution, its frequency and retention before the pilot; no scheduled backup or report job is installed by this application.

For the current application tables, a dedicated database backup account needs `SELECT` and `SHOW VIEW` on the application schema. Create it in the private administrative SQL session:

```sql
CREATE USER 'shift_backup'@'localhost' IDENTIFIED BY 'REPLACE_WITH_PRIVATE_BACKUP_PASSWORD';
GRANT SELECT, SHOW VIEW ON shift_management.* TO 'shift_backup'@'localhost';
```

The following manual procedure writes directly to an already mounted off-device directory. Replace the mount path and dated backup directory before use. Check every command's exit status and stop on failure; do not declare a failed or partial dump usable. Maintenance mode blocks new application requests while the database and files are copied together. Wait for already running writes to finish, and pause other administrative writers and schema deployments during this short backup window.

```bash
umask 077
mountpoint /mnt/office-backups
mkdir /mnt/office-backups/shift-management-YYYYMMDD-HHMMSS
php artisan down --retry=60
mariadb-dump --host=localhost --user=shift_backup --password --single-transaction --quick --skip-lock-tables --skip-triggers --result-file=/mnt/office-backups/shift-management-YYYYMMDD-HHMMSS/database.sql shift_management
tar --create --gzip --file=/mnt/office-backups/shift-management-YYYYMMDD-HHMMSS/private-files.tar.gz -- .env storage/app
cp composer.lock /mnt/office-backups/shift-management-YYYYMMDD-HHMMSS/composer.lock
git rev-parse HEAD > /mnt/office-backups/shift-management-YYYYMMDD-HHMMSS/source-revision.txt
```

Record any reviewed, uncommitted deployment changes separately; a commit ID alone cannot recover them. From the completed backup directory, generate checksums with `sha256sum database.sql private-files.tar.gz composer.lock source-revision.txt > SHA256SUMS`. Store the matching source bundle or ensure the recorded revision is recoverable. If a command fails, preserve the partial backup for diagnosis, mark it incomplete, and explicitly decide whether to retry or bring the unchanged site back with `php artisan up`; do not leave maintenance mode unnoticed.

While writers are paused, also save a private recovery manifest with exact table counts and a checksum for each avatar. Record `COUNT(*)` for `users`, `shifts`, `desk_reservations`, `monthly_receipts`, `calendar_events`, `blocked_dates`, `desks`, `calendar_dates`, `signup_settings` and `pending_signup_requests`, plus canceled-shift and canceled-reservation counts (`WHERE cancelled_at IS NOT NULL`). Include the signup tables after applying their 2026-11-03 migration. Use a read-only administrative/backup connection; no personal fields need to be listed. The manifest belongs beside the confidential backup, not in Git. This makes restoration verifiable even if the live office database changes afterward.

Once the dump, files and manifest are complete, resume the original site:

```bash
php artisan up
```

`--single-transaction` provides an InnoDB snapshot; avoid schema changes during the dump. The current schema defines no triggers, procedures or database events, so `--skip-triggers` supports the restricted backup account. Keep all tables, stable desk identities, cancellation history and permanent date-lock records. Preserve generated `shifts.active_slot` and `desk_reservations.active_slot` columns, uniqueness and CHECK constraints when restoring. Desk overlap safety also depends on the application transactions, not only schema constraints. Revisit that choice if approved schema changes introduce triggers. Use compatible MariaDB dump/import clients. These details follow the [MariaDB dump documentation](https://mariadb.com/docs/server/clients-and-utilities/backup-restore-and-import-clients/mariadb-dump).

Rehearse restoration into a **separate application directory and a new disposable schema**, never over the live database:

1. Verify the archive with `sha256sum --check SHA256SUMS` from its directory. Restore the matching source revision and run Composer using its lock file.
2. Have the database administrator create `shift_management_restore` and a `shift_restore` account with schema-scoped migration privileges. Do not grant that account access to the live schema.
3. Import with `mariadb --host=localhost --user=shift_restore --password shift_management_restore < database.sql`. The dump names no destination database, so the command selects the disposable schema.
4. Extract `private-files.tar.gz` **inside the new application directory**. Edit the restored `.env` before running Artisan: select the restore schema/account, a distinct test URL, and `SESSION_COOKIE=shift_management_restore_session`. Preserve the backed-up `APP_KEY`; do not run `key:generate` on a restored installation.
5. Clear restored database sessions with `mariadb --host=localhost --user=shift_restore --password shift_management_restore --execute='DELETE FROM sessions'`. This prevents copied sessions from authenticating users in the rehearsal.
6. Restore writable-directory permissions and run `php artisan config:clear` before any other Artisan command so an old cached configuration cannot select the live database. Keep `APP_DEBUG=false`. Serve the rehearsal at its separate URL, using `SESSION_SECURE_COOKIE=false` only if that URL is local HTTP.
7. Compare database table counts against the backup manifest, including active/canceled shifts, desk reservations, receipts, events/blocks, `calendar_dates` and the signup tables when present. Check `SHOW CREATE TABLE shifts`, `SHOW CREATE TABLE desk_reservations` and `SHOW CREATE TABLE monthly_receipts`: generated active-slot columns, unique indexes, foreign keys and CHECK constraints must still exist. Verify all application tables use InnoDB. Clear only the restored sessions as described above; do not remove date-lock keys or cancellation history. Check the restored worker/manager signup switches before exposing the rehearsal; their saved enabled state is part of the restored database.
8. Compare a checksum of every restored avatar against the source backup, then request one through the authenticated avatar route. Verify manager login with the known existing credentials, creation of a disposable worker, role isolation and account deactivation. Exercise a shift, desk booking, date closure/reopening and a CSV download to show that restored data and permissions support the application. Use only synthetic accounts when rehearsing locally; do not reset a real user's password to make a rehearsal convenient.
9. Record the source revision, runtime/client versions, start/end times, dump/import exit statuses, row/constraint/file comparisons, sign-in/workflow results, backup location and any recovery issues in a private operator record. Never put the original key, passwords, private backup content or user data into a public report.

Keep the live site available during the isolated rehearsal. A real recovery requires an explicit operator decision to switch the reviewed application/database into service. The same environment-based configuration and database/files backup support migration to the company's central server: provision a new schema and accounts, restore the matching source/files/key, change only environment-specific connection/URL/cookie settings, rebuild caches there, and verify it at a separate URL before switching office DNS. Arrange one active writer during cutover so changes are not split between servers. Retire access to the old instance only after the operator accepts the new one.

The Stage 7 local rehearsal uses disposable synthetic data and is recorded in [its report](STAGE7-REPORT.md). A local `/tmp` archive demonstrates recovery mechanics; it is not the office's off-device backup. Pi restore timing, actual backup-media access and the office cutover remain pending.

## Storage, logs and Raspberry Pi resource checks

The 8 GB RAM / 32 GB storage target is a deployment constraint, not a measured result on this development host. Record the following on the actual Pi before approving the pilot:

```bash
free -h
df -h /
df -i /
du -sh storage/app/private/avatars storage/logs bootstrap/cache vendor
sudo journalctl --disk-usage
```

Use the administrator's private DB connection to measure table/index usage without exporting worker data:

```sql
SELECT TABLE_NAME, ENGINE, TABLE_ROWS,
       ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 2) AS size_mib
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'shift_management'
ORDER BY TABLE_NAME;
```

`TABLE_ROWS` is an estimate for InnoDB; use explicit counts when comparing a backup and restore. Include OS packages, MariaDB's data/log files, PHP temporary files, updates and filesystem overhead in the free-space measurement. Keep backup archives off the SD card. Each retained avatar is limited to 2 MiB, so 1,000 current photos alone can approach 2 GiB before filesystem overhead. Replaced photos are cleaned up after commit, but failed cleanup is logged; investigate it rather than deleting arbitrary application files.

Laravel's `daily` channel retains seven daily files with the supplied environment settings. That limits retained days, not bytes written within one day. Use the distribution's existing Apache and MariaDB rotation policies; check that the `shift-management-*.log` files match the Apache policy and avoid adding a second policy for the same files. On a distribution using logrotate, `sudo logrotate --debug /etc/logrotate.conf` previews its rules without rotating files. Check the actual configured journal retention as well; `journalctl --disk-usage` only measures it. Choose caps appropriate to the measured free space and organization retention needs.

During the pilot, review free space and unexpected log growth daily and after updates; investigate before space falls below the operator's agreed threshold. If disk pressure occurs, preserve diagnostic evidence, move completed backup copies off-device and rotate logs according to the reviewed policy. Do not delete the live MariaDB directory, account history, date-lock rows or application photos as an improvised cleanup. No automatic history purge is installed.

Measure page response time and PHP/MariaDB memory while two workers contend for one desk and while a manager downloads a representative long historical report. Record worker count, date range, returned CSV size, elapsed time and peak PHP memory without retaining account data in the public report. PDO buffers CSV query results, so the 2 MiB output-stream threshold is not a bound on total PHP memory. Set Apache/FPM worker limits from measured per-worker memory and leave room for MariaDB, the OS and maintenance tasks. A local host result cannot establish the Pi's safe concurrency limit; repeat the measurements on the device.

## Device handover evidence still required

The owner deferred these checks until the Raspberry Pi is available:

- Supported Pi OS/PHP/Composer installation, production extensions and InnoDB with schema-scoped runtime/migration/backup users.
- Real Apache virtual-host selection and permissions, office-trusted HTTPS chain and hostname, HTTP redirect, production session cookies, private upload access and denial of repository files.
- End-to-end manager/worker checks on the office network, including mobile RTL and a simultaneous desk-booking attempt from two browsers.
- A successful off-device backup plus isolated restore on the intended equipment, with original key/files, constraints, counts, avatar checksums and sign-in verified.
- Pi disk/RAM measurements under representative use, effective log rotation, backup ownership/retention, reboot/service recovery and power-loss recovery arrangements.

Keep these items marked **pending** until the operator records evidence and explicitly approves office pilot readiness.
