-- Run after milestone2.sql in the DataResQ metadata database.
SET XACT_ABORT ON;
BEGIN TRANSACTION;

IF COL_LENGTH(N'dbo.operations', N'restore_mode') IS NULL
BEGIN
    ALTER TABLE dbo.operations DROP CONSTRAINT ck_operations_type, ck_operations_restore_fields;
    ALTER TABLE dbo.operations ALTER COLUMN created_by UNIQUEIDENTIFIER NULL;
    ALTER TABLE dbo.operations ADD restore_mode VARCHAR(8) NULL, restore_at DATETIME2(3) NULL;

    ALTER TABLE dbo.operations ADD CONSTRAINT ck_operations_type
        CHECK (operation_type IN ('backup', 'base', 'log_backup', 'restore'));
    EXEC(N'ALTER TABLE dbo.operations ADD CONSTRAINT ck_operations_restore_fields CHECK (
        (operation_type <> ''restore'' AND restore_target IS NULL AND restore_backup_id IS NULL
            AND restore_mode IS NULL AND restore_at IS NULL)
        OR (operation_type = ''restore'' AND created_by IS NOT NULL AND restore_target IS NOT NULL
            AND restore_backup_id IS NOT NULL AND ((restore_mode IS NULL AND restore_at IS NULL)
                OR (restore_mode IS NOT NULL AND restore_mode = ''existing'' AND restore_target = database_name)))
    )');

    ALTER TABLE dbo.backup_files ADD media_header NVARCHAR(MAX) NULL, unusable_at DATETIME2 NULL;
    ALTER TABLE dbo.workspace_settings ADD scheduled_databases NVARCHAR(MAX) NULL;
END;

COMMIT TRANSACTION;
