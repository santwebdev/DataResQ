# DataResQ

DataResQ is a local Windows app for creating and verifying SQL Server backups. The app lists approved databases, queues full copy-only backups, and records results in History. Restore and Reports are planned. See [implementation progress](docs/PROGRESS.md) for the feature roadmap.

## Local setup for a new team member

Use an x64 Windows machine and a local SQL Server instance for development. The steps below use a sample database called `DataResQ_Demo` and save backups to `C:\DataResQ\Backups`. DataResQ runs directly in PHP with the extensions below.

### 1. Open the cloned project

Clone the team repository using its GitHub **Code** menu, or open your existing clone. Open PowerShell in the folder containing `README.md`, `public`, and `scripts`. Use that folder for all project commands below, including when you open a second terminal.

### 2. Install and connect to SQL Server

1. Install SQL Server Developer with **Database Engine Services**. During setup, add your Windows account as a SQL Server administrator. Use this edition for local development and testing. [SQL Server downloads](https://www.microsoft.com/en-us/sql-server/sql-server-downloads)
2. Install SQL Server Management Studio (SSMS). Connect with **Windows Authentication** using `localhost` for a default instance, or `localhost\INSTANCE_NAME` for a named instance. For example, an instance named SQLEXPRESS uses `localhost\SQLEXPRESS`. Record the server name that connects successfully. [Install SSMS](https://learn.microsoft.com/en-us/ssms/install/install)
3. If SSMS reports an untrusted certificate on your local development instance, enable **Trust server certificate** in its connection options. Use a trusted certificate for a shared or deployed instance.

### 3. Install PHP and its SQL Server driver

1. Install the x64 Visual C++ Redistributable and the x64 Microsoft ODBC Driver 18 for SQL Server. [Visual C++ Redistributable](https://learn.microsoft.com/en-us/cpp/windows/latest-supported-vc-redist) · [ODBC Driver 18](https://learn.microsoft.com/en-us/sql/connect/odbc/download-odbc-driver-for-sql-server)
2. Download the PHP **8.4 x64 Non Thread Safe** ZIP and extract it so that `php.exe` is at `C:\php\php.exe`. Add `C:\php` to your Windows user **Path** using **Edit environment variables for your account**, then open a new PowerShell window. [PHP for Windows](https://windows.php.net/download/)
3. Download Microsoft’s matching PDO_SQLSRV package for PHP 8.4, x64, NTS. Extract the ZIP and copy `php_pdo_sqlsrv-v5.14.0-8.4-nts-vs17-x86_64.dll` to `C:\php\ext`. [PHP 8.4 x64 NTS driver ZIP](https://github.com/microsoft/msphpsql_pdo_sqlsrv/releases/download/v5.14.0/php_pdo_sqlsrv-v5.14.0-8.4-nts-vs17-x86_64.zip)
4. If `C:\php\php.ini` is missing, create it by copying `C:\php\php.ini-development` to `C:\php\php.ini`. Open `php.ini` and add these settings. If `extension_dir` is already set, update it in place. Use the actual PHP path and driver filename if you installed a different compatible build.

```ini
extension_dir = "C:\php\ext"
extension=php_pdo_sqlsrv-v5.14.0-8.4-nts-vs17-x86_64.dll
```

Verify that PHP loads the configuration and the driver before continuing.

```powershell
php -v
php --ini
php --ri pdo_sqlsrv
```

Expect PHP 8.4 x64 NTS, a loaded `php.ini`, and `pdo_sqlsrv support => enabled`.

### 4. Configure the app and backup folder

From the project folder, create your local config if you have not already done so.

```powershell
if (-not (Test-Path -LiteralPath .env)) {
    Copy-Item -LiteralPath .env.example -Destination .env
}
notepad .env
```

- Set `DB_SERVER` to the server name you connected to in SSMS. Leave `DB_USERNAME` and `DB_PASSWORD` blank to use your Windows login.
- Keep `DB_DATABASE=DataResQ_Metadata` for the app’s accounts and job history and `MANAGED_DATABASES=DataResQ_Demo` for the sample backup target.
- Keep `DB_ENCRYPT=yes`. The example uses `DB_TRUST_SERVER_CERTIFICATE=yes` for a local self-signed certificate. For a shared or deployed SQL Server, use a trusted certificate and set this to `no`.
- Use separate local `.env` files for each team member. Commit changes to [`.env.example`](.env.example) when you need to share new defaults. Git ignores `.env`, local logs, and backup files.

Create the backup folder and find the SQL Server service account.

```powershell
New-Item -Path 'C:\DataResQ\Backups' -ItemType Directory -Force
Get-CimInstance Win32_Service |
    Where-Object { $_.Name -eq 'MSSQLSERVER' -or $_.Name -like 'MSSQL$*' } |
    Select-Object Name, StartName, State
```

SQL Server writes the `.bak` file. Grant **Modify** on the folder to the `StartName` for your instance in the folder’s **Properties → Security** tab. For a default instance running as `NT SERVICE\MSSQLSERVER`, you can use this command. Substitute the service account shown above for a named instance. If Windows denies the folder creation or permission change, run that step in an administrator PowerShell window.

```powershell
icacls 'C:\DataResQ\Backups' /grant 'NT SERVICE\MSSQLSERVER:(OI)(CI)M'
```

If you choose a different folder, set `BACKUP_DIRECTORY` to its full local Windows path in `.env` and apply these permissions there.

### 5. Initialize the databases and create your app account

Run each command from the project folder and check its output before moving on.

```powershell
php scripts/console.php check
php scripts/console.php install
php scripts/console.php create-admin
```

`check` should print the SQL Server version and confirm the connection. `install` creates the dedicated metadata database and its tables as needed, preserving existing data. `create-admin` prompts for your name, email, password, and confirmation. Choose a password of 12–72 bytes and enter it directly in PowerShell. Use the email and password from this step to sign in to the app.

In SSMS, open [`database/demo.sql`](database/demo.sql), connect to the same instance, and execute the entire script. It creates `DataResQ_Demo` with three sample customers. Skip this script if that sample database already exists. If `sqlcmd` is already installed, run the equivalent command below. Replace `localhost` with your server name if you use a named instance.

```powershell
sqlcmd -S localhost -E -C -b -i database/demo.sql
```

For a shared installation, see [runtime role grants](database/runtime-roles.sql) for the metadata account. Confirm that the worker identity can back up approved databases and run `RESTORE VERIFYONLY` before switching to dedicated runtime identities. See [the architecture notes](docs/ARCHITECTURE.md) for details on the web and worker connections.

### 6. Start DataResQ and verify a sample backup

Open two PowerShell terminals in the project folder. In the first terminal, start the web server.

```powershell
php -S 127.0.0.1:8000 -t public
```

In the second terminal, start the worker.

```powershell
php scripts/console.php worker
```

Keep both terminals open. The development server serves only `public/` and listens on the local machine. Press Ctrl+C in each terminal when you finish. The matching PowerShell launchers are [`scripts/start-web.ps1`](scripts/start-web.ps1) and [`scripts/start-worker.ps1`](scripts/start-worker.ps1).

1. Open [http://127.0.0.1:8000](http://127.0.0.1:8000) and sign in with the app account you created.
2. Open **Databases** and confirm that `DataResQ_Demo` is online.
3. Open **Create backup**, select `DataResQ_Demo`, and queue a backup.
4. Open **History** and select **Refresh history** until the job shows **Succeeded**. Expand the job details and confirm that the listed `.bak` file exists in `C:\DataResQ\Backups`. A successful job means the worker completed the backup and SQL Server verified it with `RESTORE VERIFYONLY`.

## Configuration notes

- The `MANAGED_DATABASES` value is a comma-separated allowlist. Names must match SQL Server discovery results. The app excludes system databases, the metadata database, and databases that are offline or read-only.
- To use SQL Authentication, set `DB_USERNAME` and `DB_PASSWORD` to a dedicated SQL login. The optional `WORKER_DB_USERNAME` and `WORKER_DB_PASSWORD` override only the worker’s target-database connection. Metadata operations continue to use the main database credentials.
- The `.env` parser preserves backslashes, equals signs, `#`, and `$` literally. Optional matching quotes are removed. Environment variables override file values.
- Use `php scripts/console.php worker --once` to process at most one job and exit. The dashboard refreshes counters every 10 seconds. Worker heartbeats update between jobs, so a long backup can delay the next heartbeat.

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

See [Windows/SQL Server acceptance checks](docs/TESTING.md) for the full test checklist.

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
| PHP not recognized or wrong version | Run `Get-Command php` to see which executable PowerShell found. Add the correct PHP folder to Path and reopen PowerShell. |
| pdo_sqlsrv missing | Check `php --ini`, matching DLL version/architecture/NTS, ODBC, and VC++ runtime. |
| Sign-in unavailable | Run `check`, `install`, and `create-admin`; confirm the correct instance and Windows/SQL identity. |
| Empty database list | Run the sample SQL script on the configured instance. Check the allowlist, database state, and visibility for your SQL login. |
| Certificate error | Configure a trusted certificate; use the supplied local-only trust setting for a self-signed development instance. |
| Job remains queued | Start the worker and check its terminal for errors. |
| Needs review | Check SQL Server activity, its error log, and whether the service account can write to the backup folder. Follow the interruption steps above before closing the job. |
| Port 8000 is in use | Stop an existing DataResQ development server, or use another local port such as 8001 in both the launch command and browser URL. |
| Account locked | Wait 15 minutes after five consecutive failed attempts. |

The private log at `storage/app.log` records a reference, exception class, SQLSTATE, and native SQL error number when available. It deliberately omits raw exception messages, SQL text, and credentials. Use the corresponding SQL Server logs/SSMS permissions check for detailed server diagnostics. Common native errors include 18456 (login), 4060 (database access), 208 (missing table), 229 (permission), and 3201 (backup device access).
