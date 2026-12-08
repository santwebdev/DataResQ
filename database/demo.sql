-- SSMS only. Run as ONE batch; an existing database is never modified.
USE [master];
IF DB_ID(N'DataResQ_Demo') IS NOT NULL
    THROW 50001, 'DataResQ_Demo already exists. Use the existing database; nothing was changed.', 1;
EXEC(N'CREATE DATABASE [DataResQ_Demo]');
EXEC(N'USE [DataResQ_Demo];
CREATE TABLE dbo.customers (
    id INT IDENTITY PRIMARY KEY,
    name NVARCHAR(100) NOT NULL,
    city NVARCHAR(100) NOT NULL
);
INSERT INTO dbo.customers (name, city) VALUES
    (N''Asha Patil'', N''Pune''), (N''Rahul Sharma'', N''Mumbai''), (N''Neha Rao'', N''Bengaluru'');
SELECT * FROM dbo.customers;');
