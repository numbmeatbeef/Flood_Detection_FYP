/* Run ONCE on an existing database (SSMS). Adds one column and keeps all your data.
   Do NOT re-run 01_schema.sql for this: it drops every table. */
USE FloodRiskDB;
GO
IF COL_LENGTH('dbo.Users', 'ApprovedAt') IS NULL
    ALTER TABLE dbo.Users ADD ApprovedAt DATETIME2(0) NULL;
GO
-- active Authority accounts were already approved
UPDATE dbo.Users SET ApprovedAt = SYSDATETIME()
WHERE Role = 'AUTHORITY' AND IsActive = 1 AND ApprovedAt IS NULL;
GO
