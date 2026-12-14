# DataResQ operations guide

Use the [Windows setup walkthrough](../README.md#local-setup-for-a-new-team-member) for a first installation and the [use-case guide](USE_CASES.md) for browser workflows. This guide covers the settings, identities, and commands used to operate an installed workspace.

## Deployment identities

| Identity | Used for |
| --- | --- |
| DataResQ administrator | Signs in to the browser with the email and password created by `create-admin`. |
| Setup SQL identity | Creates or upgrades the metadata database and provisions the initial app administrator through the CLI. |
| PHP metadata identity | Looks up administrators and stores jobs, verified backup records, settings, and audit history. With Windows Authentication this is the Windows identity running PHP. |
| Worker SQL identity | Discovers databases and executes backup, media inspection, restore, and consistency checks. It uses the main connection credentials by default. |
| SQL Server service account | Reads and writes the physical backup files and writes the restored database files on the SQL Server host. |

Apply the optional metadata roles inside the configured metadata database after running `install`. With one metadata identity shared by the web app and worker, that identity needs both roles. Grant the worker’s engine permissions separately for its SQL operations. [Runtime role script](../database/runtime-roles.sql)

## Configuration reference

Use [`.env.example`](../.env.example) as the starting point. Process environment variables take precedence over matching `.env` entries. For backup directory and display timezone, saved workspace values take precedence over those defaults. Manage database approvals in Configuration after reviewing the connected SQL Server’s discovered user databases. Workspace settings are loaded for authenticated requests and between queued jobs. Restart the web server and worker after changing host configuration.

| Setting | Value and purpose |
| --- | --- |
| `DB_SERVER` | Required SQL Server instance. The sample uses `localhost`. Use `localhost\INSTANCE` for a named local instance. |
| `DB_DATABASE` | Required separate metadata database. The sample uses `DataResQ_Metadata`. |
| `DB_USERNAME`, `DB_PASSWORD` | Main SQL Authentication credentials. Leave the username blank to use Windows Authentication. |
| `WORKER_DB_USERNAME`, `WORKER_DB_PASSWORD` | Optional SQL Authentication override for the worker's SQL engine connection. Metadata still uses the main identity. |
| `DB_ENCRYPT` | `yes` or `no`. Defaults to `yes`. |
| `DB_TRUST_SERVER_CERTIFICATE` | `yes` or `no`. The default is `no`. The local sample uses `yes` for a self-signed development certificate. |
| `MANAGED_DATABASES` | Optional comma-separated initial approvals and compatibility for existing installations. The sample starts with `DataResQ_Demo`. Future approvals can be managed in Configuration. |
| `BACKUP_DIRECTORY` | Drive-qualified folder on the SQL Server host. The sample uses `C:\DataResQ\Backups`. Create it and give the SQL Server service account appropriate access before queuing a backup. |
| `APP_TIMEZONE` | Display timezone and request-date filter timezone. Defaults to `Asia/Kolkata`. |
| `APP_ENV` | Defaults to `local`. The value `production` sets the Secure session cookie flag and requires an HTTPS URL for the browser session. |
| `SESSION_TIMEOUT_MINUTES` | Time between session requests before expiry, from 1 to 480. Defaults to 30. |
| `BACKUP_QUERY_TIMEOUT_SECONDS` | SQL statement timeout for backup, verification, restore, and restore checks, from 30 to 86,400 seconds. Defaults to 3,600. |

Use **Refresh database list** after creating a new SQL Server database. Check it and save to approve it. Previously approved sources that are no longer visible stay in the list so you can revoke their approval or keep using their verified backup files for restore.

To change the backup directory during operation, prepare the new folder and its Windows permissions before saving the setting. New requests get the new path. A queued backup with an outdated path fails validation, and previous verified backups continue to use their recorded paths. The restored database files go to SQL Server’s default data and log directories.

## Commands and upgrades

Run commands from the project root in PowerShell.

| Command | Purpose |
| --- | --- |
| `php scripts/console.php check` | Validate the configured defaults and test the connection to SQL Server. |
| `php scripts/console.php install` | Create the metadata database if needed and apply the schema and migration. |
| `php scripts/console.php create-admin` | Prompt for an administrator’s name, email, password, and confirmation. |
| `php -S 127.0.0.1:8000 -t public` | Start the local development site with `public/` as its web root. |
| `php scripts/console.php worker` | Process queued backup and restore jobs continuously. |
| `php scripts/console.php worker --once` | Process at most one job and exit. |
| `php scripts/console.php close-job <operation-id>` | Close a checked `running` or `needs_review` operation as `failed`. |
| `php scripts/console.php recheck-media <backup-id>` | Verify and reinstate a backup after file access is restored. |
| `php scripts/console.php help` | Show CLI commands. |

For an upgrade, let active work finish or review interrupted jobs, stop the web server and worker, and run `install` with the setup identity. Reapply `database/runtime-roles.sql` if the workspace uses the optional metadata roles. After restart, verify that the existing administrator can sign in and History still shows the previous operations. [Windows acceptance checks](TESTING.md)

## Scheduled protection and recovery

- Schedule only approved `FULL` recovery databases. Keep the worker running and monitor backup job results and recorded coverage on the Restore page. A missed interval can increase how much recent data would be lost after a failure. Coordinate regular full and log backups with other backup software, since log backups made outside DataResQ can be required to fill a gap in its catalogued chain.
- Keep the full backup that precedes the oldest recovery time you need, even if it is older than 72 hours. Keep every required `.trn` from that backup through the latest covered time and protect the backup directory from changes. DataResQ retains its backup files. Before manually archiving media, test the remaining recovery chain.
- An overwrite reuses the original files when the file layouts and database identity match. For an offline database or one that cannot start, the worker can use the primary file GUID from SQL Server’s master catalog when the database family GUID is unavailable. A changed layout or an unverifiable identity requires DBA review.
- If a media file fails validation, use the backup job’s details in History to find its recorded path and **Backup file ID**. Make the original file readable at that path, then run `recheck-media` with that ID. For older full backups the command can also record the missing header information.
- An interruption after an overwrite begins can leave the database `RESTORING`, single-user, or restricted. Check SQL Server and decide how to finish recovery before running `close-job`. The worker reserves the affected database until review is complete.

## Operation status and interruption handling

| Status | Meaning and response |
| --- | --- |
| **Queued** | The request awaits a worker. Start the worker if needed. |
| **Running** | A worker claimed the job. Check the worker terminal and SQL Server activity if the status persists after a worker exits. |
| **Succeeded** | A backup passed `RESTORE VERIFYONLY`, or a restored database came online and passed `DBCC CHECKDB`. |
| **Failed** | Pre-execution checks failed, or the operator closed a reviewed result. Correct the cause before making a new request. |
| **Needs review** | The worker could not confirm an operation that started. Check SQL Server and any output before closing the job. |

Queued, running, and needs-review jobs reserve the source database. A restore in one of those states also reserves the target. A worker logs its heartbeat between jobs, so use SQL Server activity and the worker terminal when investigating a stale heartbeat.

For an interrupted job, stop all workers, confirm the related SQL command has ended, and inspect the recorded backup file or restore target. Run `close-job` with the exact History ID and enter `CHECKED`. Restart the worker when review is complete. Manual closure records failure and releases the reservation. Any resulting SQL Server files and databases remain available for inspection.

## Diagnose a failed operation

1. Open **History** and capture the operation ID, source, target if present, request and finish times, and error reference.
2. Search `storage/app.log` for the reference. The log gives the exception category, SQLSTATE, and native error number when available.
3. Match the time and database name to SQL Server’s error log. If the error concerns the backup file, check the recorded file path and the SQL Server service account’s access to that path. For a restore, also confirm free space and permissions in SQL Server’s default data and log folders.
4. Follow the interruption procedure for **Running** or **Needs review**. For **Failed** pre-execution validation, correct the reported setting, approval, target name, or file access and submit the request again.

The [README troubleshooting table](../README.md#troubleshooting) covers common setup failures, and the [architecture guide](ARCHITECTURE.md) describes how the web app, worker, and metadata interact.
