/* =====================================================================
   02_views.sql  -  views used by the PHP portal and by Power BI
   vw_*     : operational views used by the portal
   vw_bi_*  : analytical views to import into Power BI
   ===================================================================== */
USE FloodRiskDB;
GO

/* ---------- latest reading per station ---------- */
CREATE OR ALTER VIEW dbo.vw_StationLatestReading
AS
SELECT s.StationID, r.ReadingTime, r.RainfallMM, r.WaterLevelM, r.RiskLevel
FROM dbo.Stations AS s
CROSS APPLY (
    SELECT TOP (1) rd.ReadingTime, rd.RainfallMM, rd.WaterLevelM, rd.RiskLevel
    FROM dbo.Readings AS rd
    WHERE rd.StationID = s.StationID
    ORDER BY rd.ReadingTime DESC
) AS r;
GO

/* ---------- latest prediction per station from the ACTIVE model ---------- */
CREATE OR ALTER VIEW dbo.vw_StationLatestPrediction
AS
SELECT s.StationID, p.PredictionID, p.ModelRunID, p.IssuedAt, p.TargetTime, p.PredictedLevel,
       p.ProbNormal, p.ProbAlert, p.ProbWarning, p.ProbDanger, p.CurrentLevel
FROM dbo.Stations AS s
CROSS APPLY (
    SELECT TOP (1) pr.PredictionID, pr.ModelRunID, pr.IssuedAt, pr.TargetTime, pr.PredictedLevel,
                   pr.ProbNormal, pr.ProbAlert, pr.ProbWarning, pr.ProbDanger, pr.CurrentLevel
    FROM dbo.Predictions AS pr
    INNER JOIN dbo.ModelRuns AS m ON m.ModelRunID = pr.ModelRunID AND m.IsActive = 1
    WHERE pr.StationID = s.StationID
    ORDER BY pr.IssuedAt DESC
) AS p;
GO

/* ---------- one row per station: thresholds + current + predicted ---------- */
CREATE OR ALTER VIEW dbo.vw_StationStatus
AS
SELECT s.StationID, s.StationCode, s.StationName, s.RiverName, s.District, s.State, s.Region,
       s.Latitude, s.Longitude, s.NormalLevel, s.AlertLevel, s.WarningLevel, s.DangerLevel, s.IsActive,
       lr.ReadingTime, lr.RainfallMM, lr.WaterLevelM,
       lr.RiskLevel        AS CurrentLevel,
       rc.LevelName        AS CurrentLevelName,
       lp.PredictionID, lp.IssuedAt, lp.TargetTime,
       lp.PredictedLevel,
       rp.LevelName        AS PredictedLevelName,
       lp.ProbNormal, lp.ProbAlert, lp.ProbWarning, lp.ProbDanger,
       CAST(CASE WHEN lp.IssuedAt IS NOT NULL AND lp.IssuedAt >= DATEADD(HOUR, -1, lr.ReadingTime) THEN 1 ELSE 0 END AS BIT) AS PredictionIsFresh,
       rain.Rain24h
FROM dbo.Stations AS s
OUTER APPLY (
    SELECT TOP (1) rd.ReadingTime, rd.RainfallMM, rd.WaterLevelM, rd.RiskLevel
    FROM dbo.Readings AS rd WHERE rd.StationID = s.StationID ORDER BY rd.ReadingTime DESC
) AS lr
OUTER APPLY (
    SELECT TOP (1) pr.PredictionID, pr.IssuedAt, pr.TargetTime, pr.PredictedLevel,
                   pr.ProbNormal, pr.ProbAlert, pr.ProbWarning, pr.ProbDanger
    FROM dbo.Predictions AS pr
    INNER JOIN dbo.ModelRuns AS m ON m.ModelRunID = pr.ModelRunID AND m.IsActive = 1
    WHERE pr.StationID = s.StationID ORDER BY pr.IssuedAt DESC
) AS lp
OUTER APPLY (
    SELECT SUM(rd.RainfallMM) AS Rain24h
    FROM dbo.Readings AS rd
    WHERE rd.StationID = s.StationID
      AND rd.ReadingTime > DATEADD(HOUR, -24, lr.ReadingTime)
      AND rd.ReadingTime <= lr.ReadingTime
) AS rain
LEFT JOIN dbo.RiskLevels AS rc ON rc.RiskLevelID = lr.RiskLevel
LEFT JOIN dbo.RiskLevels AS rp ON rp.RiskLevelID = lp.PredictedLevel;
GO

/* =====================================================================
   Power BI views
   ===================================================================== */

CREATE OR ALTER VIEW dbo.vw_bi_Stations
AS
SELECT StationID, StationCode, StationName, RiverName, District, State,
       CASE Region WHEN 'EAST' THEN 'East coast' WHEN 'WEST' THEN 'West coast' ELSE 'South' END AS Region,
       Latitude, Longitude, NormalLevel, AlertLevel, WarningLevel, DangerLevel, IsActive,
       CONCAT(StationName, N' (', RiverName, N')') AS StationLabel
FROM dbo.Stations;
GO

CREATE OR ALTER VIEW dbo.vw_bi_RiskLevels
AS
SELECT RiskLevelID, LevelName, LevelNameMs, ColorHex FROM dbo.RiskLevels;
GO

CREATE OR ALTER VIEW dbo.vw_bi_Readings
AS
SELECT r.ReadingID, r.StationID, r.ReadingTime,
       CAST(r.ReadingTime AS DATE)      AS ReadingDate,
       DATEPART(HOUR, r.ReadingTime)    AS ReadingHour,
       YEAR(r.ReadingTime)              AS YearNum,
       MONTH(r.ReadingTime)             AS MonthNum,
       CASE WHEN MONTH(r.ReadingTime) IN (11,12,1,2,3) THEN 'Northeast monsoon'
            WHEN MONTH(r.ReadingTime) IN (4,10)        THEN 'Inter-monsoon'
            ELSE 'Southwest monsoon' END AS Season,
       r.RainfallMM, r.WaterLevelM, r.RiskLevel, r.IsSynthetic
FROM dbo.Readings AS r;
GO

/* pre-aggregated daily table - keeps Power BI fast on 100k+ hourly rows */
CREATE OR ALTER VIEW dbo.vw_bi_DailyStation
AS
SELECT r.StationID,
       CAST(r.ReadingTime AS DATE)                                 AS ReadingDate,
       SUM(r.RainfallMM)                                           AS TotalRainMM,
       MAX(r.RainfallMM)                                           AS MaxHourlyRainMM,
       AVG(CAST(r.WaterLevelM AS DECIMAL(9,3)))                    AS AvgLevelM,
       MAX(r.WaterLevelM)                                          AS MaxLevelM,
       MAX(r.RiskLevel)                                            AS MaxRiskLevel,
       SUM(CASE WHEN r.RiskLevel = 1 THEN 1 ELSE 0 END)            AS HoursAlert,
       SUM(CASE WHEN r.RiskLevel = 2 THEN 1 ELSE 0 END)            AS HoursWarning,
       SUM(CASE WHEN r.RiskLevel = 3 THEN 1 ELSE 0 END)            AS HoursDanger,
       COUNT(*)                                                    AS HoursRecorded
FROM dbo.Readings AS r
GROUP BY r.StationID, CAST(r.ReadingTime AS DATE);
GO

CREATE OR ALTER VIEW dbo.vw_bi_Predictions
AS
SELECT p.PredictionID, p.StationID, p.ModelRunID, m.Algorithm, m.IsActive AS FromActiveModel,
       p.IssuedAt, p.TargetTime, CAST(p.TargetTime AS DATE) AS TargetDate,
       p.CurrentLevel, p.PredictedLevel, p.ActualLevel,
       p.ProbNormal, p.ProbAlert, p.ProbWarning, p.ProbDanger,
       CASE WHEN p.ActualLevel IS NULL THEN NULL
            WHEN p.ActualLevel = p.PredictedLevel THEN 1 ELSE 0 END             AS IsCorrect,
       CASE WHEN p.PredictedLevel >= 2 THEN 1 ELSE 0 END                         AS PredictedHighRisk,
       CASE WHEN p.ActualLevel IS NULL THEN NULL
            WHEN p.ActualLevel >= 2 THEN 1 ELSE 0 END                            AS ActualHighRisk,
       p.IsBackfill
FROM dbo.Predictions AS p
INNER JOIN dbo.ModelRuns AS m ON m.ModelRunID = p.ModelRunID;
GO

CREATE OR ALTER VIEW dbo.vw_bi_ModelRuns
AS
SELECT ModelRunID, SessionTag, Algorithm, HorizonHours, TrainedAt, TrainStart, TrainEnd, TestStart, TestEnd,
       TrainRows, TestRows, Accuracy, PrecisionMacro, RecallMacro, F1Macro, F1Weighted,
       HighRiskRecall, HighRiskPrecision, TrainSeconds, IsActive
FROM dbo.ModelRuns;
GO

CREATE OR ALTER VIEW dbo.vw_bi_ModelClassMetrics
AS
SELECT cm.ModelRunID, m.SessionTag, m.Algorithm, cm.RiskLevel, rl.LevelName,
       cm.PrecisionScore, cm.RecallScore, cm.F1Score, cm.Support
FROM dbo.ModelClassMetrics AS cm
INNER JOIN dbo.ModelRuns  AS m  ON m.ModelRunID = cm.ModelRunID
INNER JOIN dbo.RiskLevels AS rl ON rl.RiskLevelID = cm.RiskLevel;
GO

CREATE OR ALTER VIEW dbo.vw_bi_ModelConfusion
AS
SELECT c.ModelRunID, m.Algorithm, m.SessionTag,
       c.ActualLevel, ra.LevelName AS ActualName,
       c.PredictedLevel, rp.LevelName AS PredictedName,
       c.Cnt
FROM dbo.ModelConfusion AS c
INNER JOIN dbo.ModelRuns  AS m  ON m.ModelRunID = c.ModelRunID
INNER JOIN dbo.RiskLevels AS ra ON ra.RiskLevelID = c.ActualLevel
INNER JOIN dbo.RiskLevels AS rp ON rp.RiskLevelID = c.PredictedLevel;
GO

CREATE OR ALTER VIEW dbo.vw_bi_FeatureImportance
AS
SELECT f.ModelRunID, m.Algorithm, m.SessionTag, f.FeatureName, f.Importance
FROM dbo.ModelFeatureImportance AS f
INNER JOIN dbo.ModelRuns AS m ON m.ModelRunID = f.ModelRunID;
GO

CREATE OR ALTER VIEW dbo.vw_bi_Alerts
AS
SELECT a.AlertID, a.StationID, a.RiskLevel, rl.LevelName, a.IssuedAt, a.TargetTime,
       CAST(a.IssuedAt AS DATE) AS AlertDate, a.Probability, a.Title,
       (SELECT COUNT(*) FROM dbo.Notifications n WHERE n.AlertID = a.AlertID)                                AS Recipients,
       (SELECT COUNT(*) FROM dbo.Notifications n WHERE n.AlertID = a.AlertID AND n.EmailStatus IN ('SENT','LOGGED')) AS EmailsDelivered,
       (SELECT COUNT(*) FROM dbo.Notifications n WHERE n.AlertID = a.AlertID AND n.EmailStatus = 'FAILED')   AS EmailsFailed,
       (SELECT COUNT(*) FROM dbo.Notifications n WHERE n.AlertID = a.AlertID AND n.IsPriority = 1)           AS AuthorityRecipients
FROM dbo.Alerts AS a
INNER JOIN dbo.RiskLevels AS rl ON rl.RiskLevelID = a.RiskLevel;
GO

PRINT 'Views created.';
