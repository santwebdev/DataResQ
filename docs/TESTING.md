# Verification and Windows acceptance

## Verification record

The local Windows run on 9 December 2026 used PHP 8.4.28, PDO_SQLSRV 5.14.0, ODBC Driver 18, and SQL Server 2025 Developer Edition. It exercised the application against isolated metadata using the three-row `DataResQ_Demo` sample. The existing local metadata database was also upgraded and retained its administrator, backup operation, and verified backup record.

| Check | Observed result |
| --- | --- |
| Automated PHP and HTTP suites | 23 PHP checks passed. The HTTP suite covered route protection, CSRF, cookies, headers, private paths, and static assets. |
| Metadata migration | A clean install created the six metadata tables and restore constraints. The original schema upgraded successfully, and a repeated install preserved it. |
| Backup and duplicate submission | The real copy-only backup succeeded after verification. Repeating a request returned the same operation. Two concurrent workers claimed the job exactly once. |
| Restore and data comparison | The copy was online with new physical file paths. All three customer rows matched the source. An independent `DBCC CHECKDB` returned no errors. |
| Restore rejection | The source database name, a duplicate target, and a missing backup file were rejected. Missing media failed before creating a database. |
| Reports | History and CSV included the matching restore. An invalid date was rejected. Edge rendered the filtered print view as a PDF. |
| Configuration | A timezone change persisted and appeared in the audit. In the initial test, protected sources and stale saves were rejected. Saving the same settings kept the audit count unchanged. Removing approval stopped a queued backup before SQL execution. |
| File access | A missing directory and an ACL that denied SQL Server write access left the backup unresolved. The ACL case produced no file or verified backup record. |
| Worker interruption | Exiting immediately after claiming a job left it running. A second worker skipped it, and the source became available again after the checked CLI close. |
| Live database discovery | While DataResQ was running, a new SQL Server database appeared unchecked after refresh. Approving it enabled a verified backup. Revoking approval blocked a queued job. Approved read-only databases stayed visible in Configuration. |

Local evidence generated during the run is under `storage/evidence/`. It contains dashboard, restore history, filtered report, and configuration screenshots and a PDF of the filtered report. The storage folder is ignored by Git.

## Repeatable demo

Run `php tests/sql_recovery.php --run` against a local SQL Server 2022 or newer development instance. It creates disposable source, restore, and metadata databases and writes test media to the configured backup folder. It checks duplicate schedule submissions, a two-log point-in-time restore, restore to a new database, preflight rejection of missing media, recovery of an offline database using its original files, and the reservation left by interrupted log replay. The PHP unit suite exercises the 72-hour boundary with recorded timestamps so the test need not wait three days.

The [use-case guide](USE_CASES.md) lists the expected outcome and failure paths for each workflow.

1. Follow the [README](../README.md) to connect PHP to a dedicated development SQL Server, install the metadata schema, seed the demo, and start the web app and worker.
2. Queue a sample backup while the worker is stopped. Start the worker and confirm **Succeeded** in **History** after verification. Independently verify the recorded backup with `RESTORE VERIFYONLY FROM DISK = N'<recorded path>' WITH CHECKSUM;`.
3. Open **Restore**, choose that backup, and restore into `DataResQ_Demo_Recovery`. In **History**, confirm success and expand the operation to review its file mapping. Run the validation below.
4. Filter **Reports** by today's local request date, **Restore**, and **Succeeded**. Compare the count and target to History. Open **Download CSV** and **Print view**, and verify that both contain the matching restore.
5. To test discovery, create a disposable user database on the same instance, then refresh **Configuration**. Confirm it appears unchecked. Approve it, verify that it appears in **Create backup**, then revoke approval and verify that it disappears from the backup form.
6. Change the display timezone in **Configuration**. Reload the page and confirm that the audit identifies the administrator, old value, new value, and time. Restore the original timezone for the rest of the demo.

### Demo data validation

Run these in SSMS against the same instance. Substitute the destination if you entered another name.

```sql
SELECT id, name, city FROM DataResQ_Demo.dbo.customers ORDER BY id;
SELECT id, name, city FROM DataResQ_Demo_Recovery.dbo.customers ORDER BY id;
DBCC CHECKDB (N'DataResQ_Demo_Recovery') WITH NO_INFOMSGS, ALL_ERRORMSGS;
```

The ordered results should contain the same three customers. Review the actual database state and physical paths with the History details or SSMS.

## Checks for a target deployment

- Confirm that the selected SQL and Windows identities can access the approved databases and folders, and that the restore worker can create databases and run its consistency check.
- Verify the app account creation prompt in an interactive PowerShell terminal, five-attempt login lockout, and idle expiry against the deployment’s session settings.
- In a dedicated test environment, interrupt a sufficiently long SQL operation after it starts. Check SQL Server activity and any output before manually closing the resulting job. The verification record above covers interruption immediately after the claim.
- Check that the dashboard, reports, History, and approved configuration work without an internet connection.

Run `php tests/run.php` for the PHP checks and `python tests/http_smoke.py` for the local HTTP smoke test. These suites run without a SQL Server connection.
