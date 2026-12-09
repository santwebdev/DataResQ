-- Run inside the metadata database after schema.sql. Safe to rerun on existing installations.
SET XACT_ABORT ON;
BEGIN TRANSACTION;

IF COL_LENGTH(N'dbo.operations', N'restore_target') IS NULL
BEGIN
    ALTER TABLE dbo.operations ADD
        restore_target NVARCHAR(128) NULL,
        restore_backup_id UNIQUEIDENTIFIER NULL REFERENCES dbo.backup_files(id),
        restored_files NVARCHAR(MAX) NULL;

    -- Milestone 1 generated a name for the original type constraint.
    DECLARE @oldType SYSNAME;
    SELECT @oldType = name FROM sys.check_constraints
    WHERE parent_object_id = OBJECT_ID(N'dbo.operations')
      AND parent_column_id = COLUMNPROPERTY(OBJECT_ID(N'dbo.operations'), N'operation_type', 'ColumnId')
      AND name <> N'ck_operations_type';
    IF @oldType IS NOT NULL
    BEGIN
        DECLARE @dropType NVARCHAR(300) = N'ALTER TABLE dbo.operations DROP CONSTRAINT ' + QUOTENAME(@oldType);
        EXEC sys.sp_executesql @dropType;
        ALTER TABLE dbo.operations ADD CONSTRAINT ck_operations_type CHECK (operation_type IN ('backup', 'restore'));
    END;

    EXEC(N'ALTER TABLE dbo.operations ADD CONSTRAINT ck_operations_restore_fields CHECK (
         (operation_type = ''backup'' AND restore_target IS NULL AND restore_backup_id IS NULL)
         OR (operation_type = ''restore'' AND restore_target IS NOT NULL AND restore_backup_id IS NOT NULL)
    )');
    EXEC(N'CREATE UNIQUE INDEX ux_operations_active_restore_target ON dbo.operations (restore_target)
           WHERE restore_target IS NOT NULL AND status IN (''queued'', ''running'', ''needs_review'')');
END;

IF OBJECT_ID(N'dbo.workspace_settings', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.workspace_settings (
        id INT NOT NULL PRIMARY KEY CHECK (id = 1),
        revision INT NOT NULL DEFAULT 0,
        approved_databases NVARCHAR(MAX) NULL,
        backup_directory NVARCHAR(400) NULL,
        display_timezone NVARCHAR(100) NULL
    );
    INSERT INTO dbo.workspace_settings (id) VALUES (1);
END;

IF OBJECT_ID(N'dbo.settings_audit', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.settings_audit (
        revision INT NOT NULL PRIMARY KEY,
        changed_by UNIQUEIDENTIFIER NOT NULL REFERENCES dbo.users(id),
        changed_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
        previous_values NVARCHAR(MAX) NOT NULL,
        new_values NVARCHAR(MAX) NOT NULL
    );
END;

COMMIT TRANSACTION;
