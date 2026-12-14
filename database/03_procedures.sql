/* =====================================================================
   03_procedures.sql  -  functions and stored procedures
   ===================================================================== */
USE FloodRiskDB;
GO

/* ---------- classify a water level against JPS thresholds ---------- */
CREATE OR ALTER FUNCTION dbo.fn_RiskLevel
(
    @Level   DECIMAL(7,2),
    @Alert   DECIMAL(7,2),
    @Warning DECIMAL(7,2),
    @Danger  DECIMAL(7,2)
)
RETURNS TINYINT
AS
BEGIN
    RETURN CASE
        WHEN @Level >= @Danger  THEN 3
        WHEN @Level >= @Warning THEN 2
        WHEN @Level >= @Alert   THEN 1
        ELSE 0
    END;
END;
GO

/* ---------- re-label readings after an admin edits a station's thresholds ---------- */
CREATE OR ALTER PROCEDURE dbo.sp_RecomputeRiskLevels
    @StationID INT = NULL      -- NULL = every station
AS
BEGIN
    SET NOCOUNT ON;

    UPDATE r
    SET r.RiskLevel = dbo.fn_RiskLevel(r.WaterLevelM, s.AlertLevel, s.WarningLevel, s.DangerLevel)
    FROM dbo.Readings AS r
    INNER JOIN dbo.Stations AS s ON s.StationID = r.StationID
    WHERE (@StationID IS NULL OR r.StationID = @StationID);

    DECLARE @Updated INT = @@ROWCOUNT;

    -- keep prediction "actuals" consistent with the new labels
    UPDATE p
    SET p.ActualLevel = r.RiskLevel
    FROM dbo.Predictions AS p
    INNER JOIN dbo.Readings AS r ON r.StationID = p.StationID AND r.ReadingTime = p.TargetTime
    WHERE (@StationID IS NULL OR p.StationID = @StationID);

    SELECT @Updated AS ReadingsUpdated;
END;
GO

/* ---------- switch the model used for live predictions ---------- */
CREATE OR ALTER PROCEDURE dbo.sp_ActivateModel
    @ModelRunID INT
AS
BEGIN
    SET NOCOUNT ON;
    IF NOT EXISTS (SELECT 1 FROM dbo.ModelRuns WHERE ModelRunID = @ModelRunID)
        THROW 50001, 'Model run not found.', 1;

    -- single statement, so the filtered unique index never sees two active rows
    UPDATE dbo.ModelRuns
    SET IsActive = CASE WHEN ModelRunID = @ModelRunID THEN 1 ELSE 0 END
    WHERE IsActive = 1 OR ModelRunID = @ModelRunID;
END;
GO

/* ---------- fill ActualLevel once the target hour has been observed ---------- */
CREATE OR ALTER PROCEDURE dbo.sp_BackfillPredictionActuals
AS
BEGIN
    SET NOCOUNT ON;

    UPDATE p
    SET p.ActualLevel = r.RiskLevel
    FROM dbo.Predictions AS p
    INNER JOIN dbo.Readings AS r ON r.StationID = p.StationID AND r.ReadingTime = p.TargetTime
    WHERE p.ActualLevel IS NULL;

    SELECT @@ROWCOUNT AS PredictionsUpdated;
END;
GO

/* ---------- wipe operational data before a full synthetic regeneration ---------- */
CREATE OR ALTER PROCEDURE dbo.sp_ClearOperationalData
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    BEGIN TRANSACTION;
        DELETE FROM dbo.Notifications;
        DELETE FROM dbo.Alerts;
        DELETE FROM dbo.Predictions;
        DELETE FROM dbo.Readings;
        DELETE FROM dbo.GeneratorState;
    COMMIT TRANSACTION;
END;
GO

/* ---------------------------------------------------------------------
   Raise alerts from the latest predictions and queue notifications.
   - Only fresh predictions (based on the station's latest reading).
   - Only Warning (2) or Danger (3) by default.
   - De-duplicated: no new alert if the same station already had an alert
     at the same or higher level within @DedupeHours. Escalation from
     Warning to Danger always creates a new alert.
   - Public users get notifications for the stations they subscribe to.
   - Authority users get a priority notification for every station.
   --------------------------------------------------------------------- */
CREATE OR ALTER PROCEDURE dbo.sp_GenerateAlerts
    @MinLevel    TINYINT = 2,
    @DedupeHours INT     = 6
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;

    DECLARE @New TABLE (AlertID INT NOT NULL, StationID INT NOT NULL);
    DECLARE @PublicCount INT = 0, @AuthorityCount INT = 0;

    BEGIN TRANSACTION;

    WITH Candidates AS (
        SELECT lp.StationID, lp.PredictionID, lp.IssuedAt, lp.TargetTime, lp.PredictedLevel,
               CASE WHEN lp.PredictedLevel = 3 THEN lp.ProbDanger
                    ELSE lp.ProbWarning + lp.ProbDanger END AS Probability,
               s.StationName, s.RiverName, s.District, s.State,
               lr.WaterLevelM, lr.RiskLevel AS CurrentLevel
        FROM dbo.vw_StationLatestPrediction AS lp
        INNER JOIN dbo.Stations AS s ON s.StationID = lp.StationID AND s.IsActive = 1
        INNER JOIN dbo.vw_StationLatestReading AS lr ON lr.StationID = lp.StationID
        WHERE lp.PredictedLevel >= @MinLevel
          AND lp.IssuedAt >= DATEADD(HOUR, -1, lr.ReadingTime)
    )
    INSERT INTO dbo.Alerts (StationID, PredictionID, RiskLevel, IssuedAt, TargetTime, Probability, Title, Message)
    OUTPUT inserted.AlertID, inserted.StationID INTO @New (AlertID, StationID)
    SELECT c.StationID, c.PredictionID, c.PredictedLevel, c.IssuedAt, c.TargetTime,
           CAST(CASE WHEN c.Probability > 1 THEN 1 ELSE c.Probability END AS DECIMAL(5,4)),
           CONCAT(rl.LevelName, N' level expected at ', c.StationName),
           CONCAT(N'The model predicts that ', c.RiverName, N' at ', c.StationName, N' (', c.District, N', ', c.State,
                  N') will reach ', UPPER(rl.LevelName), N' (', rl.LevelNameMs, N') level around ',
                  FORMAT(c.TargetTime, 'dd MMM yyyy, HH:mm'),
                  N'. Confidence: ', FORMAT(CASE WHEN c.Probability > 1 THEN 1 ELSE c.Probability END, 'P0'),
                  N'. Latest reading: ', FORMAT(c.WaterLevelM, '0.00'), N' m (', rc.LevelName, N') at ',
                  FORMAT(c.IssuedAt, 'HH:mm'), N'. Follow instructions from the authorities.')
    FROM Candidates AS c
    INNER JOIN dbo.RiskLevels AS rl ON rl.RiskLevelID = c.PredictedLevel
    INNER JOIN dbo.RiskLevels AS rc ON rc.RiskLevelID = c.CurrentLevel
    WHERE NOT EXISTS (
        SELECT 1 FROM dbo.Alerts AS a
        WHERE a.StationID = c.StationID
          AND a.RiskLevel >= c.PredictedLevel
          AND a.IssuedAt > DATEADD(HOUR, -@DedupeHours, c.IssuedAt)
    );

    -- public subscribers
    INSERT INTO dbo.Notifications (AlertID, UserID, IsPriority, EmailStatus)
    SELECT n.AlertID, u.UserID, 0, CASE WHEN u.EmailAlerts = 1 THEN 'PENDING' ELSE 'SKIPPED' END
    FROM @New AS n
    INNER JOIN dbo.Subscriptions AS sub ON sub.StationID = n.StationID
    INNER JOIN dbo.Users AS u ON u.UserID = sub.UserID AND u.IsActive = 1 AND u.Role = 'PUBLIC';
    SET @PublicCount = @@ROWCOUNT;

    -- authority users: priority alert for every station
    INSERT INTO dbo.Notifications (AlertID, UserID, IsPriority, EmailStatus)
    SELECT n.AlertID, u.UserID, 1, CASE WHEN u.EmailAlerts = 1 THEN 'PENDING' ELSE 'SKIPPED' END
    FROM @New AS n
    CROSS JOIN dbo.Users AS u
    WHERE u.Role = 'AUTHORITY' AND u.IsActive = 1;
    SET @AuthorityCount = @@ROWCOUNT;

    COMMIT TRANSACTION;

    SELECT (SELECT COUNT(*) FROM @New) AS AlertsCreated,
           @PublicCount                AS PublicNotifications,
           @AuthorityCount             AS AuthorityNotifications;
END;
GO

PRINT 'Functions and procedures created.';
