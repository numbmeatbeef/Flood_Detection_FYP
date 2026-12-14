/* =====================================================================
   06_triggers.sql  -  database triggers (safe to run more than once)
   Run after 01 to 04, or on an existing database; it keeps all data.
     sqlcmd -S localhost -E -I -i database\06_triggers.sql
   ===================================================================== */
USE FloodRiskDB;
GO
SET QUOTED_IDENTIFIER ON;
SET ANSI_NULLS ON;
GO

/* ---------------------------------------------------------------------
   trg_Stations_AuditThresholds
   Whenever a station's JPS thresholds change, write an AUDIT entry with
   the old and new values to dbo.SystemLogs. The database records the
   change itself, whichever tool made it (portal, import_stations.py, SSMS).
   --------------------------------------------------------------------- */
CREATE OR ALTER TRIGGER dbo.trg_Stations_AuditThresholds
ON dbo.Stations
AFTER UPDATE
AS
BEGIN
    SET NOCOUNT ON;
    IF NOT (UPDATE(NormalLevel) OR UPDATE(AlertLevel) OR UPDATE(WarningLevel) OR UPDATE(DangerLevel))
        RETURN;

    INSERT INTO dbo.SystemLogs (LogLevel, Source, Message, Details)
    SELECT 'AUDIT', 'database',
           CONCAT(N'Thresholds changed for ', i.StationCode, N' (trigger)'),
           CONCAT(N'{"normal":[', d.NormalLevel, N',', i.NormalLevel,
                  N'],"alert":[', d.AlertLevel, N',', i.AlertLevel,
                  N'],"warning":[', d.WarningLevel, N',', i.WarningLevel,
                  N'],"danger":[', d.DangerLevel, N',', i.DangerLevel, N']}')
    FROM inserted AS i
    INNER JOIN deleted AS d ON d.StationID = i.StationID
    WHERE i.NormalLevel <> d.NormalLevel OR i.AlertLevel <> d.AlertLevel
       OR i.WarningLevel <> d.WarningLevel OR i.DangerLevel <> d.DangerLevel;
END;
GO

/* ---------------------------------------------------------------------
   trg_Users_BlockAdminPromotion
   JPS Administrator accounts are pre-seeded only (04_seed.sql). Refuse any
   UPDATE that turns an existing Public or Authority account into ADMIN,
   so the rule holds even outside the web portal.
   --------------------------------------------------------------------- */
CREATE OR ALTER TRIGGER dbo.trg_Users_BlockAdminPromotion
ON dbo.Users
AFTER UPDATE
AS
BEGIN
    SET NOCOUNT ON;
    IF NOT UPDATE(Role)
        RETURN;

    IF EXISTS (SELECT 1
               FROM inserted AS i
               INNER JOIN deleted AS d ON d.UserID = i.UserID
               WHERE i.Role = 'ADMIN' AND d.Role <> 'ADMIN')
    BEGIN
        ROLLBACK TRANSACTION;
        THROW 50001, N'Administrator accounts are pre-seeded in SQL Server and cannot be created by promoting another account.', 1;
    END;
END;
GO

PRINT 'Triggers ready: trg_Stations_AuditThresholds, trg_Users_BlockAdminPromotion.';
GO
