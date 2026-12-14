/* =====================================================================
   00_create_login.sql  (optional, run AFTER 01_schema.sql)
   Creates a SQL Server login for the PHP portal and the Python scripts.
   SQL authentication must be enabled: SSMS > server Properties >
   Security > "SQL Server and Windows Authentication mode", then restart
   the SQL Server service.
   Change the password before running.
   ===================================================================== */
USE master;
GO
IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'flood_app')
    CREATE LOGIN flood_app WITH PASSWORD = N'Change_Me_2026!', CHECK_POLICY = ON;
GO

USE FloodRiskDB;
GO
IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'flood_app')
    CREATE USER flood_app FOR LOGIN flood_app;
GO
ALTER ROLE db_datareader ADD MEMBER flood_app;
ALTER ROLE db_datawriter ADD MEMBER flood_app;
GRANT EXECUTE TO flood_app;   -- stored procedures and dbo.fn_RiskLevel
GO
PRINT 'Login flood_app ready.';
