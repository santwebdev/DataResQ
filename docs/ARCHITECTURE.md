# Architecture — milestone 1

DataResQ is one server-rendered PHP application and a separate PHP CLI worker. Both connect to the same SQL Server instance. All assets are local; there is no cloud/API dependency.

```mermaid
flowchart TD
    Browser[Browser on localhost] --> Web[PHP web application]
    Web --> Metadata[SQL Server metadata database]
    Web --> Catalog[SQL Server database discovery]
    Worker[PHP CLI worker] --> Metadata
    Worker --> Target[Approved SQL Server database]
    Target --> Disk[SQL Server host backup directory]
    Worker --> Verify[RESTORE VERIFYONLY]
    Verify --> Metadata
```

## Request flow

1. PHP starts a strict, HTTP-only, SameSite session and checks authentication/CSRF before allowing a mutation.
2. An administrator chooses a live, explicitly approved user database. The web backend validates its name/state and generates a UUID-based filename under the configured directory.
3. A queued operation is inserted with a unique request key. A filtered unique index prevents multiple queued/running/unresolved operations for the same database, including concurrent submissions.
4. The worker atomically claims a queued operation using a SQL UPDATE with locking hints and OUTPUT. The claim commits before running BACKUP; no SQL transaction is held around the backup command.
5. The worker revalidates the configured destination and current database allowlist/state. It executes a full copy-only backup with checksums and consumes every result set before continuing.
6. The worker runs `RESTORE VERIFYONLY ... WITH CHECKSUM`, consumes its result sets, then transactionally inserts the verified backup record and sets the operation succeeded.
7. If the result becomes uncertain after starting execution, the job becomes needs_review. A crashed worker may leave running. Neither is retried automatically. The CLI can close a manually checked job as failed.

An operation's finished_at records when the application recorded its outcome, including an uncertain outcome; it is not proof that a disconnected SQL command finished. The page never reports a progress percentage because the current worker has no reliable live SQL progress feed.

## Metadata

| Table | Purpose |
| --- | --- |
| users | Administrator identity, password hash, login lockout |
| operations | Durable queued jobs, immutable source/path, status, actor, timestamps, error reference |
| backup_files | Only backups whose execution and verification have both completed |
| worker_status | Most recent heartbeat between operations |

Database discovery comes from `sys.databases`; approved names and settings currently come from .env. Managed database/configuration tables will be added only when editable settings are implemented. This avoids maintaining two competing configuration sources in the first milestone.

## Boundaries and limitations

- Target database names must be on the exact allowlist; SQL identifiers are additionally bracket-escaped. Values and paths are parameterized.
- System and metadata databases are excluded. Native Windows folders are used; network shares, uploads, and cloud object storage are not supported yet.
- Files are written by the SQL Server service identity. Windows folder permissions are independent of the PHP identity's SQL permissions.
- This is a local administrator tool. No public registration, browser SQL editor, arbitrary path selector, shell-triggered backup command, or paid external service exists.
- SQL Server permissions still define the real database boundary; a configured allowlist is application validation, not a substitute for restricted SQL identities.
- With Windows Authentication, PHP's Windows identity is the SQL login. Install/admin commands may require more permissions than the runtime account.
- Logs omit raw server errors/credentials. SQL Server logs provide operational details keyed by time and database; application logs provide correlation references and error numbers.
- Backup verification does not prove application recovery. Restore/data validation remains a required second-milestone deliverable.
- Local session storage and a local worker are intended for one-machine use. There is no distributed authentication, worker supervisor, availability guarantee, or automatic interrupted-job recovery.
