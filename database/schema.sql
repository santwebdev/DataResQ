-- Run inside the configured DataResQ metadata database. No application credentials are seeded.
IF OBJECT_ID(N'dbo.users', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.users (
        id UNIQUEIDENTIFIER NOT NULL PRIMARY KEY,
        name NVARCHAR(100) NOT NULL,
        email NVARCHAR(254) NOT NULL UNIQUE,
        password_hash NVARCHAR(255) NOT NULL,
        failed_attempts INT NOT NULL DEFAULT 0,
        locked_until DATETIME2 NULL,
        created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
        last_login_at DATETIME2 NULL
    );
END;
GO
IF OBJECT_ID(N'dbo.operations', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.operations (
        id UNIQUEIDENTIFIER NOT NULL PRIMARY KEY,
        request_key UNIQUEIDENTIFIER NOT NULL UNIQUE,
        database_name NVARCHAR(128) NOT NULL,
        operation_type VARCHAR(10) NOT NULL DEFAULT 'backup' CONSTRAINT ck_operations_type CHECK (operation_type IN ('backup', 'restore')),
        status VARCHAR(20) NOT NULL DEFAULT 'queued'
            CHECK (status IN ('queued', 'running', 'succeeded', 'failed', 'needs_review')),
        backup_path NVARCHAR(400) NOT NULL,
        created_by UNIQUEIDENTIFIER NOT NULL REFERENCES dbo.users(id),
        created_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME(),
        started_at DATETIME2 NULL,
        finished_at DATETIME2 NULL,
        message NVARCHAR(1000) NULL,
        error_reference VARCHAR(24) NULL
    );
    CREATE INDEX ix_operations_created ON dbo.operations(created_at DESC);
    CREATE UNIQUE INDEX ux_operations_active_database ON dbo.operations(database_name)
        WHERE status IN ('queued', 'running', 'needs_review');
END;
GO
IF OBJECT_ID(N'dbo.backup_files', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.backup_files (
        id UNIQUEIDENTIFIER NOT NULL PRIMARY KEY,
        operation_id UNIQUEIDENTIFIER NOT NULL UNIQUE REFERENCES dbo.operations(id),
        database_name NVARCHAR(128) NOT NULL,
        backup_path NVARCHAR(400) NOT NULL UNIQUE,
        verified_at DATETIME2 NOT NULL DEFAULT SYSUTCDATETIME()
    );
END;
GO
IF OBJECT_ID(N'dbo.worker_status', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.worker_status (
        id INT NOT NULL PRIMARY KEY CHECK (id = 1),
        last_seen_at DATETIME2 NOT NULL
    );
    INSERT INTO dbo.worker_status (id, last_seen_at) VALUES (1, '2000-01-01');
END;
