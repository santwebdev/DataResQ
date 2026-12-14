# DataResQ

DataResQ is a local Windows app for backing up and restoring SQL Server databases. It verifies full and transaction log backups, supports scheduled protection, and restores either to a new database or over the original database. Administrators can filter and export results and audit workspace configuration changes.

## Documentation

| Guide | What it covers |
| --- | --- |
| [Use cases](docs/USE_CASES.md) | Actor diagram, prerequisites, steps, expected results, and failure paths for each workflow |
| [Operations guide](docs/OPERATIONS.md) | Configuration reference, permissions, CLI commands, upgrades, and interrupted jobs |
| [Architecture](docs/ARCHITECTURE.md) | Components, browser routes, operation lifecycle, and metadata |
| [Testing and demo walkthrough](docs/TESTING.md) | Windows acceptance results, sample data validation, and evidence |
| [Implementation progress](docs/PROGRESS.md) | Implemented features and verification status |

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
- Keep `DB_DATABASE=DataResQ_Metadata` for the app’s accounts and job history. The sample configuration starts with `DataResQ_Demo` approved.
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

For an existing installation, stop the web server and worker, run `php scripts/console.php install` with the setup identity, and restart both processes. The installer migrates the metadata database in place. Existing accounts, jobs, and verified backups carry forward.

In SSMS, open [`database/demo.sql`](database/demo.sql), connect to the same instance, and execute the entire script. It creates `DataResQ_Demo` with three sample customers. Skip this script if that sample database already exists. If `sqlcmd` is already installed, run the equivalent command below. Replace `localhost` with your server name if you use a named instance.

```powershell
sqlcmd -S localhost -E -C -b -i database/demo.sql
```

For a shared installation, see [runtime role grants](database/runtime-roles.sql) for the metadata account. Confirm that the worker identity can back up the approved databases, inspect and verify backup media, create a new database through RESTORE, and run `DBCC CHECKDB` on the restored copy before switching to dedicated runtime identities. See [the architecture notes](docs/ARCHITECTURE.md) for details on the web and worker connections.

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
2. Open **Configuration** and confirm that `DataResQ_Demo` is checked. Then open **Databases** to confirm it is online.
3. Open **Create backup**, select `DataResQ_Demo`, and queue a backup.
4. Open **History** and select **Refresh history** until the job shows **Succeeded**. Expand the job details and confirm that the listed `.bak` file exists in `C:\DataResQ\Backups`. A successful job means the worker completed the backup and SQL Server verified it with `RESTORE VERIFYONLY`.

### 7. Restore, validate, and export the result

1. Open **Restore**, select the verified `DataResQ_Demo` backup, and enter a new name such as `DataResQ_Demo_Recovery`.
2. Queue the restore. In **History**, wait for **Succeeded** and expand **Operation details** to see the logical files and their new physical paths. The worker checks the restored database with `DBCC CHECKDB`.
3. In SSMS, run both queries in [the verification checklist](docs/TESTING.md#demo-data-validation) and compare the three customer rows.
4. Open **Reports** and filter by the requested date, status, and operation type. **Download CSV** includes all matches. **Print view** opens the same matches in a printer-friendly layout for printing or saving as PDF.

## Configuration notes

- Open **Configuration → Approved source databases** to see user databases discovered on the connected SQL Server. To enable a newly created database, refresh the list, select it, and save. Configuration also lets you set the backup directory and display timezone. Each change records the administrator and timestamp.
- Backups require an online, writable, approved source. Restore to a new database generates separate paths in SQL Server’s default directories. Restore to the original database uses its existing paths after checking their compatibility with the backup.
- The backup directory applies to new backup requests. To read an older backup after changing the directory, keep its recorded file where SQL Server can read it.
- To use SQL Authentication, set `DB_USERNAME` and `DB_PASSWORD` to a dedicated SQL login. The optional `WORKER_DB_USERNAME` and `WORKER_DB_PASSWORD` override only the worker’s target-database connection. Metadata operations continue to use the main database credentials.
- The `.env` parser preserves backslashes, equals signs, `#`, and `$` literally. Optional matching quotes are removed. Environment variables override file values.
- Use `php scripts/console.php worker --once` to process at most one job and exit. The dashboard refreshes counters every 10 seconds. Worker heartbeats update between jobs, so a long backup or restore can delay the next heartbeat.

## Scheduled backups and recovery

1. Use SQL Server’s `FULL` recovery model for the approved database. In **Configuration**, enable **Scheduled database protection** for it. The worker establishes a recovery full backup, then takes daily recovery full backups and transaction log backups every 15 minutes while it is running. The **Create backup** screen also supports both job types manually.
2. Open **Restore** to see recorded coverage for the last 72 hours. Choose **Restore existing database from a full backup** to recover to that backup’s state, or **Restore existing database to a specific time** on SQL Server 2022 and later. Point-in-time coverage requires a full backup and a continuous sequence of verified logs through the selected time. A new schedule builds this history as it runs.
3. Type the original database name to confirm an overwrite. Schedule a maintenance window so users can disconnect. The worker validates the media and original file paths, takes exclusive access, and checks the recovered database with `DBCC CHECKDB`.

Keep the full backup preceding the oldest recovery time you need and every log backup required after it. DataResQ retains verified media by default. See [operating scheduled protection and recovery](docs/OPERATIONS.md#scheduled-protection-and-recovery) for storage and troubleshooting.

## Failure and interruption handling

- Jobs stay queued until a worker claims them.
- Repeating a request returns its original operation ID. SQL Server allows one active or unresolved job per source database and one active or unresolved restore per target.
- The worker revalidates approvals, backup files, and destinations before execution.
- A failure after a backup or restore starts can leave a job in `needs_review`. A worker that exits after claiming a job can leave it `running`. Both statuses hold the associated databases until manual review.

To resolve a stuck or uncertain operation, stop **all** workers, inspect SQL Server activity and any resulting files or database, then confirm the SQL command has ended before running this command.

```powershell
php scripts/console.php close-job OPERATION-UUID-FROM-HISTORY
```

Type `CHECKED` after completing those checks. The command marks the record failed and releases the associated databases. Restart the worker to resume queued operations.

## Tests and project layout

```powershell
php tests/run.php
```

These dependency-free checks use in-memory test doubles and temporary files. They never connect to SQL Server or execute a backup. If Python is installed, run `python tests/http_smoke.py` for a temporary localhost-only HTTP/session smoke test. The `--php` argument selects a non-PATH PHP executable.

See [Windows/SQL Server acceptance checks](docs/TESTING.md) for the full test checklist.

```text
public/             Web entry point and local CSS/JavaScript
src/                Configuration, sessions/authentication, SQL access, backup and restore worker
views/              Server-rendered page templates
database/           Metadata schema, sample data, optional runtime roles
scripts/            Administrative CLI and Windows launchers
tests/              Application and HTTP smoke checks
storage/            Private diagnostic logs and local demo evidence
docs/               Architecture, use cases, operations, testing, and progress
```

## Troubleshooting

| Symptom | Check |
| --- | --- |
| PHP not recognized or wrong version | Run `Get-Command php` to see which executable PowerShell found. Add the correct PHP folder to Path and reopen PowerShell. |
| pdo_sqlsrv missing | Check `php --ini`, matching DLL version/architecture/NTS, ODBC, and VC++ runtime. |
| Sign-in unavailable | Confirm the SQL Server instance and identity with `check`. Run `install` if the schema needs setup or an upgrade, and use `create-admin` if you need a new account. |
| Empty database list | Run the sample SQL script on the configured instance. In **Configuration**, check database discovery and approvals. Check the source’s state and visibility for your SQL login. |
| Restore fails before execution | Check the chosen target name, access to the recorded backup file, the SQL Server default data and log folders, and the worker identity’s restore permissions. |
| Certificate error | Configure a trusted certificate. For a local development instance with a self-signed certificate, use the supplied local trust setting. |
| Job remains queued | Start the worker and check its terminal for errors. |
| Needs review | Check SQL Server activity, its error log, and whether the service account can write to the backup folder. Follow the interruption steps above before closing the job. |
| Port 8000 is in use | Stop an existing DataResQ development server, or use another local port such as 8001 in both the launch command and browser URL. |
| Account locked | Wait 15 minutes after five consecutive failed attempts. |

The private log at `storage/app.log` records a reference, exception class, SQLSTATE, and native SQL error number when available. It deliberately omits raw exception messages, SQL text, and credentials. Use the corresponding SQL Server logs/SSMS permissions check for detailed server diagnostics. Common native errors include 18456 (login), 4060 (database access), 208 (missing table), 229 (permission), and 3201 (backup device access).
