-- Optional metadata role creation. Run inside DataResQ_Metadata as the setup identity.
-- This script creates roles only, not logins or users. Assign your dedicated existing
-- database users with ALTER ROLE ... ADD MEMBER ... after reviewing permissions.
IF DB_NAME() IN ('master', 'model', 'msdb', 'tempdb')
    THROW 50001, 'Select the DataResQ metadata database first.', 1;

IF DATABASE_PRINCIPAL_ID('dataresq_web') IS NULL
    EXEC('CREATE ROLE dataresq_web');
IF DATABASE_PRINCIPAL_ID('dataresq_worker') IS NULL
    EXEC('CREATE ROLE dataresq_worker');

GRANT SELECT, UPDATE ON dbo.users TO dataresq_web;
GRANT SELECT, INSERT ON dbo.operations TO dataresq_web;
GRANT SELECT ON dbo.worker_status TO dataresq_web;

GRANT SELECT, INSERT, UPDATE ON dbo.operations TO dataresq_worker;
GRANT SELECT, INSERT, UPDATE ON dbo.backup_files TO dataresq_worker;
GRANT SELECT ON dbo.backup_files TO dataresq_web;
GRANT SELECT, UPDATE ON dbo.workspace_settings TO dataresq_web;
GRANT SELECT ON dbo.workspace_settings TO dataresq_worker;
GRANT SELECT, INSERT ON dbo.settings_audit TO dataresq_web;
GRANT SELECT, UPDATE ON dbo.worker_status TO dataresq_worker;

-- Example only; substitute users that already exist in this metadata database:
-- ALTER ROLE dataresq_web ADD MEMBER [YourRuntimeDatabaseUser];
-- ALTER ROLE dataresq_worker ADD MEMBER [YourRuntimeDatabaseUser];
--
-- The CLI currently uses DB_USERNAME/DB_PASSWORD for metadata operations, so the
-- main identity needs BOTH roles when running the worker with that configuration.
-- WORKER_DB_USERNAME changes the master/target connection only.
-- Configure engine permissions separately for backup, backup media inspection,
-- new-database restore, and DBCC CHECKDB on the restored database.
