# DataResQ use cases

DataResQ gives a local administrator one place to request SQL Server backups, restore a full backup to a new or existing database, and review the outcome of each operation. The sample workflow uses `DataResQ_Demo` as the source and `DataResQ_Demo_Recovery` as the new target.

## Actors

| Actor | Responsibility |
| --- | --- |
| Application administrator | Signs in, requests backups and restores, follows their progress, exports reports, and edits workspace settings. |
| Windows and SQL Server operator | Installs or upgrades the app, provisions administrators, starts the worker, and reviews interrupted jobs. |
| DataResQ worker | Claims queued operations, runs validation and SQL commands, and records the result. |
| SQL Server | Supplies database state, writes and validates backup files, and creates and checks restored databases. |

The application administrator and the Windows and SQL Server operator can be the same person. The browser account, PHP runtime SQL identity, and SQL Server service account serve different purposes. [Operations guide](OPERATIONS.md#deployment-identities)

```mermaid
flowchart LR
    Admin[Application administrator]
    Operator[Windows and SQL Server operator]
    SQL[SQL Server]
    subgraph DataResQ
        Workspace[Sign in and view databases]
        Backup[Queue full or log backup]
        Restore[Restore a full backup]
        Reports[Review history and export reports]
        Settings[Edit settings and review audit]
        CLI[Install and resolve interrupted jobs]
        Worker[Process queued operations]
    end
    Admin --> Workspace
    Admin --> Backup
    Admin --> Restore
    Admin --> Reports
    Admin --> Settings
    Operator --> CLI
    Operator --> Worker
    Backup --> Worker
    Restore --> Worker
    Worker --> SQL
```

## UC-01 Install the app and provision an administrator

**Actor** — Windows and SQL Server operator.

**Preconditions** — PHP with PDO_SQLSRV can connect to the intended SQL Server, and the setup identity can create or upgrade the metadata database.

1. Configure the server, metadata database, and backup directory.
2. Run `check` and `install`.
3. Run `create-admin` for each new administrator and start the web server and worker.

**Outcome** — The administrator can sign in. During an upgrade, existing accounts, operation history, and verified backup records carry forward. [Windows setup](../README.md#local-setup-for-a-new-team-member)

## UC-02 Sign in and sign out

**Actor** — Application administrator.

**Preconditions** — An administrator account exists and the metadata database is reachable.

1. Open the local DataResQ site and enter the account email and password.
2. After sign-in, use the sidebar to open the workspace.
3. Select **Sign out** when finished.

**Outcome** — A valid sign-in opens the dashboard. The fifth consecutive incorrect password locks a known account for 15 minutes. Signing out ends the session. A session that has been idle past the configured timeout requires sign-in again.

## UC-03 Check a source database’s readiness

**Actor** — Application administrator.

**Preconditions** — The administrator is signed in. The database is visible to the configured SQL identity.

1. Open **Configuration** to review discovered databases and confirm the source is approved.
2. Open **Databases** to review its state, recovery model, and access mode.
3. For a full backup, confirm the database is online and writable before opening **Create backup**.

**Outcome** — The dashboard and database list reflect the approved databases visible on the instance. The backup form offers eligible sources. Restore uses recorded backup media, so its source can be offline or absent while its name remains approved.

## UC-04 Create and verify a full backup

**Actors** — Application administrator, DataResQ worker, and SQL Server.

**Preconditions** — The source is approved, online, and writable. SQL Server can write to the configured backup directory and read the resulting file for verification.

1. Open **Create backup**, choose the source, and select **Queue backup**.
2. Open **History** and identify the request by its operation ID.
3. The worker rechecks the approval and destination, creates a regular full backup with checksums, and runs `RESTORE VERIFYONLY`.
4. Open **Operation details** to see the recorded file path after the job succeeds.

**Outcome** — A verified backup record becomes available on **Restore**. The request stays **Queued** until a worker claims it. A folder or approval change can cause a queued request to fail validation. An uncertain result after execution starts becomes **Needs review**. [Operation status and interruption handling](OPERATIONS.md#operation-status-and-interruption-handling)

## UC-05 Restore and validate a separate database

**Actors** — Application administrator, DataResQ worker, and SQL Server.

**Preconditions** — A verified DataResQ backup from an approved source is readable at its recorded path. The worker can create a database and run `DBCC CHECKDB` on the result.

1. Open **Restore** and select the verified backup.
2. Enter an unused target name that starts with a letter and contains up to 128 letters, digits, or underscores.
3. Select **Queue restore**. The worker checks the backup and maps its logical files to fresh paths in SQL Server’s default data and log directories.
4. In **History**, confirm that the restore succeeded and review the logical-to-physical file mapping.
5. For the demo, compare the customer rows in the source and target in SSMS. [Demo data validation queries](TESTING.md#demo-data-validation)

**Outcome** — The worker records success after the new database is online and passes its consistency check. An existing name is rejected. Missing backup media fails before the new database is created. A result the worker cannot confirm after starting the restore requires review.

## UC-06 Track operations

**Actor** — Application administrator.

**Preconditions** — The administrator is signed in.

1. Use **Overview** for worker heartbeat, verified backup count, job counts, and recent activity.
2. Open **History** and filter by operation type, status, or inclusive request dates.
3. Expand a row to see the operation ID, file path, recorded timestamps, and restore paths when available. Use the displayed error reference to look up a failure.

**Outcome** — The administrator can identify the current recorded status and correlate it with the worker or SQL Server logs. A long-running job can delay the worker heartbeat. [Operations guide](OPERATIONS.md#diagnose-a-failed-operation)

## UC-07 Export or print an operation report

**Actor** — Application administrator.

**Preconditions** — The administrator is signed in.

1. Open **Reports** and select the operation type, status, and request date range.
2. Apply the filters and review the status totals.
3. Select **Download CSV** for a spreadsheet-ready export, or open **Print view** and select **Print report**.

**Outcome** — The export and print view include all records matching those filters. Dates refer to when the request was made and follow the configured display timezone. A malformed date or reversed range must be corrected before submitting the report.

## UC-08 Change workspace settings and review the audit

**Actor** — Application administrator.

**Preconditions** — The administrator is signed in. A new backup directory must be a drive-qualified Windows path that the SQL Server service can use.

1. Open **Configuration**.
2. Select the SQL Server databases you want to approve. Use **Refresh database list** to discover a database added since the page opened. Update the backup directory or display timezone as needed.
3. Save. Review **Configuration changes** for the administrator, time, and before and after values.

**Outcome** — The settings and audit entry are committed together. A stale form requires a refresh before saving again. An unchanged save leaves the audit count intact. Older verified backups keep their original file paths. [Configuration reference](OPERATIONS.md#configuration-reference)

## UC-09 Resolve an interrupted or uncertain job

**Actor** — Windows and SQL Server operator.

**Preconditions** — A job is still **Running** after an interruption or is marked **Needs review**. The operator can inspect SQL Server activity and the recorded output paths.

1. Stop all DataResQ workers.
2. Use the operation ID, source, target, and recorded times to check SQL Server activity and any resulting backup file or restored database.
3. Once the SQL command has ended, run `php scripts/console.php close-job <operation-id>` and enter `CHECKED`.
4. Restart the worker and submit a fresh request if the operation is still needed.

**Outcome** — The reviewed job is recorded as **Failed** and releases its reservation. The operator assesses any resulting files and databases separately. [Operations guide](OPERATIONS.md#operation-status-and-interruption-handling)

## UC-10 Restore an existing database from a full backup

1. Open **Restore existing database** and choose a known-good verified `.bak` by date.
2. Type the original database name and queue the overwrite. The worker verifies the full backup and reuses the existing files when the identity and layout match.
3. In **History**, confirm that the original database came online and passed `DBCC CHECKDB`.
