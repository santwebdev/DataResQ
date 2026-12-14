# DataResQ architecture

The PHP web app and CLI worker connect to the same SQL Server instance. The metadata database stores administrators, operations, verified backup records, settings, and settings history.

```mermaid
flowchart LR
    Browser --> Web[PHP web application]
    Web --> Metadata[(Metadata database)]
    Web --> Catalog[SQL Server catalog]
    Worker[PHP CLI worker] --> Metadata
    Worker --> Engine[SQL Server backup and restore]
    Engine --> BackupFiles[Backup directory]
    Engine --> RestoreFiles[SQL Server data and log directories]
```

## Browser entry points

All pages use `public/index.php`. The views render HTML on the server, and the dashboard polls the authenticated status endpoint for counters and the worker heartbeat.

| Page key | Purpose |
| --- | --- |
| `login` | Sign in and start an administrator session. |
| `dashboard` | Show counters, heartbeat, and recent operations. |
| `databases` | List approved databases visible on the SQL Server instance. |
| `backup`, `restore` | Validate requests and record queued operations. |
| `history`, `reports` | Filter recorded operations, with CSV and print views available under Reports. |
| `settings` | Read and save workspace settings and show audit history. |
| `status` | Return JSON for the dashboard’s authenticated polling. |

## Operation lifecycle

1. An authenticated administrator submits a CSRF-protected form, or the worker enqueues a due backup for an opted-in database. Backup requests require an approved, online, writable source. Overwrites require confirmation of the original database name.
2. The request key deduplicates repeat submissions. A transaction-scoped queue lock checks reservations across both source and restore destination. Filtered unique indexes reinforce one active or unresolved operation per source and restore destination. The worker claims a job atomically before executing it.
3. The worker validates the approval, recovery model, and configured path before taking a full copy-only backup, a regular recovery full backup, or a transaction log backup with checksums. `RESTORE VERIFYONLY` and header validation precede the transaction that records verified media and success.
4. A restore to a new database assigns each logical file a unique path. An existing-database recovery validates database identity and its original file layout. For a selected time, the worker resolves a full backup and consecutive log backups using their log sequence numbers and recovery fork, then verifies each file before overwriting the target. SQL Server applies the full and log backups through the requested time. Both restore modes require an online database and a successful `DBCC CHECKDB` before success. History stores the file mapping. [SQL Server point-in-time restore](https://learn.microsoft.com/en-us/sql/relational-databases/backup-restore/restore-a-sql-server-database-to-a-point-in-time-full-recovery-model)
5. Failures before execution become `failed`. An uncertain result after SQL starts becomes `needs_review`. A worker exit can leave the job `running`. The administrator can close either state through the CLI after inspecting SQL Server. A job’s completion timestamp records when DataResQ saved its outcome.

### Status transitions

```mermaid
stateDiagram-v2
    [*] --> queued
    queued --> running: Worker claims
    running --> succeeded: Verification completes
    running --> failed: Validation fails or operator closes job
    running --> needs_review: Result cannot be confirmed
    needs_review --> failed: Operator closes reviewed job
```

A verified backup belongs to its original backup operation. A restore operation references that verified backup. The original operation ID and backup record remain available after subsequent restores.

## Metadata tables

| Table | Purpose |
| --- | --- |
| `users` | Administrator accounts, password hashes, and login lockout |
| `operations` | Durable backup and restore queue, results, timestamps, and restore file maps |
| `backup_files` | Files from successfully completed and verified backups |
| `worker_status` | Most recent heartbeat |
| `workspace_settings` | Current approved sources, backup directory, display timezone, and revision |
| `settings_audit` | Before and after settings, administrator, and change time |

## Settings and reports

- The server environment and `.env` supply SQL connection settings and optional initial approvals. Configuration reads the live SQL Server catalog for approval candidates. The app saves administrator approvals in the metadata database and uses them alongside SQL Server permissions. Verified backups retain their original paths.
- Settings saves use a locked revision check and write the audit entry in the same transaction. The worker reloads saved settings between jobs.
- History and Reports share the same operation type, status, and request date filters. An inclusive date range in the configured timezone becomes a half-open UTC range for the SQL query. Reports expose the matching totals and allow CSV export or printing of all matching operations.

## Code map

| Component | Entry points |
| --- | --- |
| Browser routes and rendering | [public/index.php](../public/index.php), `views/`, and `public/assets/` |
| Authentication and configuration | [Auth.php](../src/Auth.php), [Security.php](../src/Security.php), and [WorkspaceSettings.php](../src/WorkspaceSettings.php) |
| Queue and worker | [console.php](../scripts/console.php), [BackupRunner.php](../src/BackupRunner.php), and [SqlOperationStore.php](../src/SqlOperationStore.php) |
| SQL Server backup and restore | [SqlServerBackupExecutor.php](../src/SqlServerBackupExecutor.php) and [SqlServerRestoreExecutor.php](../src/SqlServerRestoreExecutor.php) |
| History and export | [OperationFilter.php](../src/OperationFilter.php) and [OperationReport.php](../src/OperationReport.php) |
| Metadata install and upgrade | [schema.sql](../database/schema.sql), [milestone2.sql](../database/milestone2.sql), and [recovery.sql](../database/recovery.sql) |

## Deployment boundaries

- The SQL Server service identity reads and writes backup and restore files. The PHP runtime identity connects to SQL Server and needs the applicable metadata and engine permissions.
- Use local, drive-qualified Windows folders. SQL Server assigns default data and log directories for each restored database, and DataResQ generates file paths within them.
- The deployment runs on one machine. Backend logs record exception types, SQLSTATE, native error numbers, and references. Use SQL Server logs for detailed engine diagnostics.
