# DataResQ — SQL Server Backup & Restore Management

A local Windows web application using HTML, CSS, JavaScript, PHP, and Microsoft SQL Server. No paid hosting, API, framework, or application subscription is required. Use an existing Windows computer and local storage. SQL Server Developer is for development/testing; use an appropriately licensed edition for actual business operations.

## Branch and current milestone

Suggested branch: `feature/dataresq-mvp`.

The supplied workspace had no Git repository. These files have not been committed or pushed. After connecting this folder to your GitHub repository, use the branch you created there. If creating it locally instead:

```powershell
git switch -c feature/dataresq-mvp
```

This command requires an existing local Git checkout. If the remote branch already exists, fetch it and switch to it instead of creating another branch.

This is the first of two implementation milestones, approximately 50% of the agreed demo scope **by feature grouping, not a claim that Windows integration is verified**.

Implemented:

- Dependency-free PHP application with responsive sidebar/dashboard and no external assets.
- Administrator creation, password hashing, idle expiry, CSRF protection, session renewal, and per-account lockout after five failed logins.
- SQL Server connection checks and discovery restricted to an explicit database allowlist.
- Full, copy-only backup requests, unique server-side filenames, durable operation queue, and background CLI worker.
- Checksummed backup followed by `RESTORE VERIFYONLY`; success recorded only after both complete.
- Duplicate request protection, one unresolved operation per database, status history/filter, operation details, and worker heartbeat.
- Read-only configuration view, metadata schema, sample database script, Windows launchers, and automated application/HTTP tests.

Second milestone:

- Restore to a new database with logical-file mapping, target validation, and recovery checks.
- Date-range reports, CSV export, printable summaries, and dashboard reporting.
- Editable approved configuration with validation/audit records.
- Windows/SQL Server integration testing, real restore tests, and dissertation evidence.

Restore and Reports pages are labeled planned. They do not execute simulated operations. Scheduling, notifications, multiple SQL instances, and advanced roles are outside the initial ₹7,000 demo scope.

## 1. Install the free Windows prerequisites

Use Windows 11 on an Intel/AMD x64 computer. The following instructions assume Windows SQL Server is running locally; native SQL Server installation on ARM is outside this setup guide.

1. Install [SQL Server Developer](https://www.microsoft.com/en-us/sql-server/sql-server-downloads), selecting Database Engine Services. Add your setup Windows identity as a SQL administrator and record the instance name, such as `localhost` or `localhost\SQLEXPRESS`.
2. Install [SSMS](https://learn.microsoft.com/en-us/ssms/install/install) and confirm a connection using Windows Authentication.
3. Install a maintained PHP **8.4 x64 NTS** build from [PHP for Windows](https://www.php.net/downloads.php?os=windows). Extract it to `C:\php`, add it to PATH, and copy `php.ini-development` to `php.ini`.
4. Install the Visual C++ Redistributable required by that PHP build and [Microsoft ODBC Driver 18](https://learn.microsoft.com/en-us/sql/connect/odbc/download-odbc-driver-for-sql-server).
5. Install the compatible Microsoft `pdo_sqlsrv` extension following the [Windows driver instructions](https://learn.microsoft.com/en-us/sql/connect/php/windows-install). The extension must match PHP's minor version, x64 architecture, and NTS mode. With a manually downloaded PHP 8.4 NTS x64 driver, configure:

```ini
extension_dir = "C:\php\ext"
extension=php_pdo_sqlsrv_84_nts_x64.dll
```

Use the actual matching DLL filename from the package. PHP 8.5/8.6 can also be used with compatible drivers; do not mix DLL versions. Open a new PowerShell window after changing PATH.

```powershell
php -v
php --ini
php -m | findstr /I "PDO pdo_sqlsrv"
```

Composer, Node.js, Docker, XAMPP, React, and a cloud account are not needed to run this app. `composer.json` records requirements and an optional test command; there are no third-party PHP packages to install.

## 2. Configure this project

Place this project at, for example, `C:\Projects\DataResQ`:

```powershell
Set-Location C:\Projects\DataResQ
Copy-Item .env.example .env
New-Item -ItemType Directory -Force C:\DataResQ\Backups
```

Edit `.env`:

```dotenv
DB_SERVER=localhost
DB_DATABASE=DataResQ_Metadata
DB_USERNAME=
DB_PASSWORD=
MANAGED_DATABASES=DataResQ_Demo
BACKUP_DIRECTORY=C:\DataResQ\Backups
```

Blank database username/password uses the Windows identity running PHP. For SQL Authentication configure an existing dedicated login; SQL Server must be configured to accept it. The separate WORKER_DB credentials are optional and apply to the target-database connection; metadata operations still use the main DB identity. An account named `sa` is not required.

The parser preserves backslashes, equals signs, `#`, and `$` literally. Values may optionally be enclosed in matching quotes; interpolation is not supported. OS environment variables override `.env`. Never commit `.env`.

Encryption is requested by default. `DB_TRUST_SERVER_CERTIFICATE=yes` is supplied only to accommodate a local self-signed development certificate. Use a trusted SQL Server certificate and set this to `no` when deploying beyond that local setup.

Open SQL Server Configuration Manager, identify the SQL Server service account, and grant that identity read/write access to `C:\DataResQ\Backups` in Windows folder security. This is often `NT SERVICE\MSSQLSERVER` for the default instance, but check the actual service. SQL Server writes the backup; PHP does not copy the database or create this directory. Only drive-qualified local Windows folders are supported in milestone 1.

## 3. Install the metadata schema and create an administrator

Run these commands from the project folder using your setup identity:

```powershell
php scripts/console.php check
php scripts/console.php install
php scripts/console.php create-admin
```

`install` creates the configured metadata database if needed and creates absent tables. Existing tables/data are preserved; it is an initial installer rather than a future schema migration system. The setup identity needs permission to create the database/tables. Metadata must be a dedicated user database, never master/model/msdb/tempdb.

The admin command prompts for name, email, password, and confirmation. Passwords must contain 12–72 bytes. Interactive passwords are hidden using PowerShell secure input on Windows. There is no default admin account/password and no public registration or web installer.

For a first-run local dissertation demo you can test using your setup SQL identity, but it has elevated permissions. Before sharing the installation, use dedicated runtime identities with permissions limited to metadata operations, database discovery, backup of approved databases, and backup verification. See `database/runtime-roles.sql` for metadata role grants. Target backup permissions generally use `db_backupoperator`; `RESTORE VERIFYONLY` additionally requires the documented backup-information/CREATE DATABASE permission. Validate permissions on the actual SQL Server version. Do not resolve a permission error by putting a shared `sa` password in this app.

## 4. Create the sample database

In SSMS, run `database/demo.sql` as a whole script using your setup identity. It creates `DataResQ_Demo` and three customer records. It stops if that database already exists. The metadata database is excluded from backup selections even if accidentally added to the allowlist.

Database names in MANAGED_DATABASES must match discovery results exactly. An empty allowlist permits no databases. System, offline, and read-only databases cannot be submitted for backup in this milestone.

## 5. Start the web application and worker

Use **two PowerShell terminals** in the project folder.

Terminal 1:

```powershell
php -S 127.0.0.1:8000 -t public
```

Terminal 2:

```powershell
php scripts/console.php worker
```

Then open **http://127.0.0.1:8000** and sign in using your created account. Optional wrappers are `scripts/start-web.ps1` and `scripts/start-worker.ps1`, if your Windows script execution policy permits running local scripts. You can always use the PHP commands directly without changing that policy.

Always serve **public/**, never the repository root. The PHP development server is for local development/demonstration. Keep it bound to 127.0.0.1. Once prerequisites are downloaded, the app uses local assets and needs no internet connection to operate.

In the browser:

1. Open Databases and confirm `DataResQ_Demo` appears online.
2. Open Create backup, select it, and queue a backup.
3. Open History and refresh to see queued → running → succeeded.
4. Expand operation details and locate the uniquely named `.bak` file on the SQL Server host.

The worker can process one job and exit with `php scripts/console.php worker --once`. The dashboard refreshes counters every 10 seconds; history rows refresh when you select Refresh history. Heartbeats update between operations, so a long backup can make the last heartbeat appear stale.

## Failure and interruption handling

- No worker: jobs remain queued; no success is fabricated.
- Repeated submission: request identifiers deduplicate the same request; SQL Server enforces one active/unresolved job per source database.
- Configuration/allowlist changes are revalidated immediately before execution.
- Execution or verification failure: `needs_review` blocks another job for that database. A file or SQL command may still exist; no automatic retry or delete occurs.
- A worker killed mid-operation may leave the job `running`. It stays visible and blocks another backup until manually checked.

To resolve a stuck/uncertain operation, stop **all** workers, inspect SQL Server activity and the backup file, ensure no related backup command remains active, and then run:

```powershell
php scripts/console.php close-job OPERATION-UUID-FROM-HISTORY
```

Type `CHECKED` only after those checks. This marks the record failed and releases the database; it never deletes a file, kills a SQL session, or labels an uncertain backup successful. Restart the worker afterward.

`VERIFYONLY` is not a substitute for restoring and checking data. Backups on the same disk are a demonstration, not protection against loss of that disk. Actual restore testing is part of the second milestone.

## Tests and project layout

```powershell
php tests/run.php
```

These dependency-free checks use in-memory test doubles and temporary files. They never connect to SQL Server or execute a backup. If Python is installed, run `python tests/http_smoke.py` for a temporary localhost-only HTTP/session smoke test. The `--php` argument selects a non-PATH PHP executable.

See `docs/TESTING.md` for required SQL Server acceptance checks and `docs/PROGRESS.md` for the remaining milestone. Validation on a different OS does not prove SQL Server integration.

```text
public/             Web entry point and local CSS/JavaScript
src/                Configuration, sessions/authentication, SQL access, backup worker
views/              Server-rendered page templates
database/           Metadata schema, sample data, optional runtime roles
scripts/            Administrative CLI and Windows launchers
tests/              Application and HTTP smoke checks
storage/            Private, ignored diagnostic logs
docs/               Architecture, test checklist, progress
```

## Troubleshooting

| Symptom | Check |
| --- | --- |
| PHP not recognized | Add PHP's folder to PATH and reopen PowerShell. |
| pdo_sqlsrv missing | Check `php --ini`, matching DLL version/architecture/NTS, ODBC, and VC++ runtime. |
| Sign-in unavailable | Run `check`, `install`, and `create-admin`; confirm the correct instance and Windows/SQL identity. |
| Empty database list | Check exact allowlist names, database state, and visibility for the configured SQL login. |
| Certificate error | Configure a trusted certificate; use the supplied local-only trust setting for a self-signed development instance. |
| Queued forever | Start/inspect the worker terminal. |
| Needs review | Inspect SQL Server error logs/activity and backup-folder ACLs; use close-job only after checking. |
| Account locked | Wait 15 minutes after five consecutive failed attempts. |

The private log at `storage/app.log` records a reference, exception class, SQLSTATE, and native SQL error number when available. It deliberately omits raw exception messages, SQL text, and credentials. Use the corresponding SQL Server logs/SSMS permissions check for detailed server diagnostics. Common native errors include 18456 (login), 4060 (database access), 208 (missing table), 229 (permission), and 3201 (backup device access).
