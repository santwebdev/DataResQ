# Verification and Windows acceptance checklist

## Checks executed during implementation

- Local host: macOS ARM64, standalone PHP 8.6.0 used only for testing (not a production app dependency).
- Automated application checks and template rendering: passed.
- Local HTTP/session/security smoke checks: passed.
- PHP source lint and JavaScript syntax check: passed.
- SQL Server/PDO_SQLSRV, Windows PowerShell launchers/password prompts, and real backup/restore: **not executed on this host**. Complete the checklist below on the target Windows machine.

## Automated application checks

Run `php tests/run.php`. The tests cover UUIDs/idempotency identifiers, protected database selection, SQL identifier escaping, Windows backup path validation, CSRF, password length/hashing, HTML escaping, literal .env parsing/environment overrides, backup/verify ordering, revoked access, changed destinations, uncertain backup failure, failed verification, metadata write failure, idle queue, credential-free logs, and rendering every page template.

Run `python tests/http_smoke.py` if Python is installed. It starts and terminates a local PHP development server automatically and checks login rendering, session cookie flags, no-store/CSP headers, authentication on protected pages/status, rejection of missing CSRF, rejection of unauthenticated backup requests, private source/config isolation, 404 behavior, and static CSS.

Neither suite performs a SQL Server backup. Backup tests use test doubles to verify application behavior when the SQL layer succeeds/fails. SQL syntax, PDO_SQLSRV behavior, permissions, concurrent database constraints, and actual filesystem output need the following Windows integration checks.

## Windows / SQL Server checks — pending

Use only a dedicated sample database and development SQL Server instance. Record the PHP, PDO_SQLSRV, ODBC, SQL Server, and Windows versions.

- [ ] `php scripts/console.php check` connects with the intended identity and encryption settings.
- [ ] `install` creates a separate metadata database; running it again preserves existing tables/data.
- [ ] `create-admin` hides interactive password input, rejects mismatched/short passwords, and creates a hash rather than plaintext.
- [ ] Correct credentials sign in; incorrect credentials fail and the fifth wrong attempt locks that account for 15 minutes.
- [ ] Sign out and idle expiry prevent further access to every protected page and status endpoint.
- [ ] Database listing shows only allowed user databases; master/model/msdb/tempdb/metadata remain unavailable even if mistakenly allowlisted.
- [ ] A forged database name, array input, missing CSRF, or arbitrary path cannot start a backup.
- [ ] Submit a backup while the worker is stopped; it remains queued and no file/success appears.
- [ ] Start the worker; the job progresses to running and then succeeded only after a real `.bak` file and verification exist.
- [ ] In SSMS, independently run `RESTORE VERIFYONLY FROM DISK = N'<actual file path>' WITH CHECKSUM;` on the generated file.
- [ ] Browser refresh/repeat submission of the same request does not create two jobs.
- [ ] Two simultaneous requests for the same database produce at most one active/unresolved operation.
- [ ] Two worker terminals never execute the same claimed operation.
- [ ] Revoke allowlist permission or change the folder after queuing; the stale job fails before execution.
- [ ] Remove SQL Server service folder access and run a sample backup; the job never reports success and the result is available for review.
- [ ] A verification error never creates a row in backup_files or increments the success counter.
- [ ] Stop a worker during a sufficiently large test backup. The record is not automatically requeued; the database remains blocked until manually inspected and closed.
- [ ] Run close-job only after stopping all workers and confirming the SQL command is no longer running. Restart the worker and verify subsequent operations work.
- [ ] Operation timestamps are correctly converted from SQL UTC to the configured display timezone.
- [ ] Authenticated failures display safe messages; `.env`, SQL source, storage logs, and credentials are inaccessible over HTTP.
- [ ] Local assets load with no internet connection after installation.

## Second milestone acceptance

- [ ] Inspect a recorded backup's logical files and restore into a new database name/path without touching the source database.
- [ ] Validate restored rows against the sample source, and run consistency checks.
- [ ] Confirm invalid/duplicate restore targets and unavailable files fail safely.
- [ ] Verify report/date filters, CSV escaping, and printable output against actual operation records.
- [ ] Capture screenshots and a short demonstration with setup/recovery instructions for the dissertation.

Never treat a checksummed file or VERIFYONLY as equivalent to a tested restore.
