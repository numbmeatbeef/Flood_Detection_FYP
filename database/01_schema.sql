/* =====================================================================
   Flood Risk Prediction and Monitoring System
   01_schema.sql  -  database and tables (Microsoft SQL Server 2016+)

   Run in SSMS in this order:
     01_schema.sql -> 02_views.sql -> 03_procedures.sql -> 04_seed.sql
     (optional) 00_create_login.sql to create the app's SQL login

   WARNING: re-running this script DROPS every table and its data.
   ===================================================================== */

IF DB_ID(N'FloodRiskDB') IS NULL
    CREATE DATABASE FloodRiskDB;
GO

USE FloodRiskDB;
GO

/* ---------- drop in reverse dependency order (dev convenience) ---------- */
DROP TABLE IF EXISTS dbo.Notifications;
DROP TABLE IF EXISTS dbo.Alerts;
DROP TABLE IF EXISTS dbo.Predictions;
DROP TABLE IF EXISTS dbo.ModelFeatureImportance;
DROP TABLE IF EXISTS dbo.ModelConfusion;
DROP TABLE IF EXISTS dbo.ModelClassMetrics;
DROP TABLE IF EXISTS dbo.ModelRuns;
DROP TABLE IF EXISTS dbo.Readings;
DROP TABLE IF EXISTS dbo.GeneratorState;
DROP TABLE IF EXISTS dbo.DataBatches;
DROP TABLE IF EXISTS dbo.Subscriptions;
DROP TABLE IF EXISTS dbo.SystemLogs;
DROP TABLE IF EXISTS dbo.Stations;
DROP TABLE IF EXISTS dbo.Users;
DROP TABLE IF EXISTS dbo.RiskLevels;
GO

/* ---------- lookup: the four JPS water-level statuses ---------- */
CREATE TABLE dbo.RiskLevels (
    RiskLevelID  TINYINT       NOT NULL CONSTRAINT PK_RiskLevels PRIMARY KEY,  -- 0..3
    LevelName    VARCHAR(10)   NOT NULL CONSTRAINT UQ_RiskLevels_Name UNIQUE,  -- Normal, Alert, Warning, Danger
    LevelNameMs  NVARCHAR(20)  NOT NULL,                                       -- Normal, Waspada, Amaran, Bahaya
    ColorHex     CHAR(7)       NOT NULL,
    Description  NVARCHAR(300) NOT NULL
);
GO

/* ---------- users and roles ---------- */
CREATE TABLE dbo.Users (
    UserID        INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Users PRIMARY KEY,
    FullName      NVARCHAR(100) NOT NULL,
    Email         NVARCHAR(255) NOT NULL CONSTRAINT UQ_Users_Email UNIQUE,
    PasswordHash  NVARCHAR(255) NOT NULL,
    Role          VARCHAR(20)   NOT NULL CONSTRAINT CK_Users_Role CHECK (Role IN ('ADMIN','AUTHORITY','PUBLIC')),
    Phone         NVARCHAR(20)  NULL,
    Organization  NVARCHAR(150) NULL,                 -- JPS / BOMBA / local council (authority users)
    TelegramChatID NVARCHAR(64) NULL,                 -- Telegram Bot chat id for instant alerts
    EmailAlerts   BIT           NOT NULL CONSTRAINT DF_Users_EmailAlerts DEFAULT (1),   -- now the 'Telegram Bot alerts' switch (column name kept for compatibility)
    IsActive      BIT           NOT NULL CONSTRAINT DF_Users_IsActive DEFAULT (1),
    ApprovedAt    DATETIME2(0)  NULL,                 -- set once an Authority account has been approved
    CreatedAt     DATETIME2(0)  NOT NULL CONSTRAINT DF_Users_CreatedAt DEFAULT (SYSDATETIME()),
    LastLoginAt   DATETIME2(0)  NULL
);
GO

/* ---------- monitoring stations and their JPS thresholds (metres) ---------- */
CREATE TABLE dbo.Stations (
    StationID        INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Stations PRIMARY KEY,
    StationCode      VARCHAR(20)   NOT NULL CONSTRAINT UQ_Stations_Code UNIQUE,
    StationName      NVARCHAR(150) NOT NULL,
    RiverName        NVARCHAR(100) NOT NULL,
    District         NVARCHAR(100) NOT NULL,
    State            NVARCHAR(50)  NOT NULL,
    Region           VARCHAR(10)   NOT NULL CONSTRAINT CK_Stations_Region CHECK (Region IN ('EAST','WEST','SOUTH')),
    Latitude         DECIMAL(9,6)  NULL,
    Longitude        DECIMAL(9,6)  NULL,
    NormalLevel      DECIMAL(7,2)  NOT NULL,
    AlertLevel       DECIMAL(7,2)  NOT NULL,   -- Waspada
    WarningLevel     DECIMAL(7,2)  NOT NULL,   -- Amaran
    DangerLevel      DECIMAL(7,2)  NOT NULL,   -- Bahaya
    ThresholdSource  NVARCHAR(300) NULL,
    IsActive         BIT           NOT NULL CONSTRAINT DF_Stations_IsActive DEFAULT (1),
    CreatedAt        DATETIME2(0)  NOT NULL CONSTRAINT DF_Stations_CreatedAt DEFAULT (SYSDATETIME()),
    UpdatedAt        DATETIME2(0)  NULL,
    CONSTRAINT CK_Stations_Thresholds CHECK (NormalLevel < AlertLevel AND AlertLevel < WarningLevel AND WarningLevel < DangerLevel)
);
GO

/* ---------- public users subscribe to the stations near them ---------- */
CREATE TABLE dbo.Subscriptions (
    UserID     INT          NOT NULL CONSTRAINT FK_Subscriptions_Users REFERENCES dbo.Users(UserID) ON DELETE CASCADE,
    StationID  INT          NOT NULL CONSTRAINT FK_Subscriptions_Stations REFERENCES dbo.Stations(StationID) ON DELETE CASCADE,
    CreatedAt  DATETIME2(0) NOT NULL CONSTRAINT DF_Subscriptions_CreatedAt DEFAULT (SYSDATETIME()),
    CONSTRAINT PK_Subscriptions PRIMARY KEY (UserID, StationID)
);
GO

/* ---------- every load of synthetic data is recorded as a batch ---------- */
CREATE TABLE dbo.DataBatches (
    BatchID            INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_DataBatches PRIMARY KEY,
    BatchType          VARCHAR(10)   NOT NULL CONSTRAINT CK_DataBatches_Type CHECK (BatchType IN ('FULL','APPEND','STORM','CSV')),
    CreatedAt          DATETIME2(0)  NOT NULL CONSTRAINT DF_DataBatches_CreatedAt DEFAULT (SYSDATETIME()),
    CreatedBy          INT           NULL CONSTRAINT FK_DataBatches_Users REFERENCES dbo.Users(UserID) ON DELETE SET NULL,
    PeriodStart        DATETIME2(0)  NOT NULL,
    PeriodEnd          DATETIME2(0)  NOT NULL,
    StationCount       INT           NOT NULL,
    RecordCount        INT           NOT NULL,
    RandomSeed         INT           NULL,
    IsSynthetic        BIT           NOT NULL CONSTRAINT DF_DataBatches_IsSynthetic DEFAULT (1),
    GeneratorVersion   VARCHAR(20)   NOT NULL,
    ValidationSummary  NVARCHAR(MAX) NULL      -- JSON from the generator's validation step
);
GO

/* ---------- hourly rainfall and water-level readings ---------- */
CREATE TABLE dbo.Readings (
    ReadingID    BIGINT IDENTITY(1,1) NOT NULL,
    StationID    INT          NOT NULL CONSTRAINT FK_Readings_Stations REFERENCES dbo.Stations(StationID),
    ReadingTime  DATETIME2(0) NOT NULL,
    RainfallMM   DECIMAL(7,2) NOT NULL CONSTRAINT CK_Readings_Rain CHECK (RainfallMM >= 0),
    WaterLevelM  DECIMAL(7,2) NOT NULL,
    RiskLevel    TINYINT      NOT NULL CONSTRAINT FK_Readings_RiskLevels REFERENCES dbo.RiskLevels(RiskLevelID),
    IsSynthetic  BIT          NOT NULL CONSTRAINT DF_Readings_IsSynthetic DEFAULT (1),
    BatchID      INT          NULL CONSTRAINT FK_Readings_Batches REFERENCES dbo.DataBatches(BatchID),
    CONSTRAINT PK_Readings PRIMARY KEY NONCLUSTERED (ReadingID),
    CONSTRAINT UQ_Readings_StationTime UNIQUE CLUSTERED (StationID, ReadingTime)
);
GO
CREATE NONCLUSTERED INDEX IX_Readings_Time ON dbo.Readings (ReadingTime) INCLUDE (RainfallMM, WaterLevelM, RiskLevel);
GO

/* ---------- generator parameters per station (lets "append" continue a series) ---------- */
CREATE TABLE dbo.GeneratorState (
    StationID   INT           NOT NULL CONSTRAINT PK_GeneratorState PRIMARY KEY
                              CONSTRAINT FK_GeneratorState_Stations REFERENCES dbo.Stations(StationID) ON DELETE CASCADE,
    ParamsJson  NVARCHAR(MAX) NOT NULL,
    UpdatedAt   DATETIME2(0)  NOT NULL CONSTRAINT DF_GeneratorState_UpdatedAt DEFAULT (SYSDATETIME())
);
GO

/* ---------- trained models and their evaluation ---------- */
CREATE TABLE dbo.ModelRuns (
    ModelRunID         INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_ModelRuns PRIMARY KEY,
    SessionTag         VARCHAR(30)   NOT NULL,      -- groups the models trained together
    Algorithm          VARCHAR(30)   NOT NULL CONSTRAINT CK_ModelRuns_Algorithm
                                     CHECK (Algorithm IN ('RandomForest','LogisticRegression','XGBoost')),
    HorizonHours       TINYINT       NOT NULL CONSTRAINT DF_ModelRuns_Horizon DEFAULT (6),
    TrainedAt          DATETIME2(0)  NOT NULL CONSTRAINT DF_ModelRuns_TrainedAt DEFAULT (SYSDATETIME()),
    TrainedBy          INT           NULL CONSTRAINT FK_ModelRuns_Users REFERENCES dbo.Users(UserID) ON DELETE SET NULL,
    TrainStart         DATETIME2(0)  NOT NULL,
    TrainEnd           DATETIME2(0)  NOT NULL,
    TestStart          DATETIME2(0)  NOT NULL,
    TestEnd            DATETIME2(0)  NOT NULL,
    TrainRows          INT           NOT NULL,
    TestRows           INT           NOT NULL,
    Accuracy           DECIMAL(6,4)  NOT NULL,
    PrecisionMacro     DECIMAL(6,4)  NOT NULL,
    RecallMacro        DECIMAL(6,4)  NOT NULL,
    F1Macro            DECIMAL(6,4)  NOT NULL,
    F1Weighted         DECIMAL(6,4)  NOT NULL,
    HighRiskRecall     DECIMAL(6,4)  NOT NULL,      -- recall of (Warning or Danger) vs the rest
    HighRiskPrecision  DECIMAL(6,4)  NOT NULL,
    TrainSeconds       DECIMAL(9,2)  NOT NULL,
    Features           NVARCHAR(MAX) NOT NULL,      -- JSON array
    Hyperparameters    NVARCHAR(MAX) NOT NULL,      -- JSON object
    ModelPath          NVARCHAR(400) NOT NULL,      -- relative to the python/ folder
    IsActive           BIT           NOT NULL CONSTRAINT DF_ModelRuns_IsActive DEFAULT (0)
);
GO
-- at most one active model at any time
CREATE UNIQUE NONCLUSTERED INDEX UX_ModelRuns_OneActive ON dbo.ModelRuns (IsActive) WHERE IsActive = 1;
GO

CREATE TABLE dbo.ModelClassMetrics (
    ModelRunID      INT          NOT NULL CONSTRAINT FK_ModelClassMetrics_Runs REFERENCES dbo.ModelRuns(ModelRunID) ON DELETE CASCADE,
    RiskLevel       TINYINT      NOT NULL CONSTRAINT FK_ModelClassMetrics_Levels REFERENCES dbo.RiskLevels(RiskLevelID),
    PrecisionScore  DECIMAL(6,4) NOT NULL,
    RecallScore     DECIMAL(6,4) NOT NULL,
    F1Score         DECIMAL(6,4) NOT NULL,
    Support         INT          NOT NULL,
    CONSTRAINT PK_ModelClassMetrics PRIMARY KEY (ModelRunID, RiskLevel)
);
GO

CREATE TABLE dbo.ModelConfusion (
    ModelRunID      INT     NOT NULL CONSTRAINT FK_ModelConfusion_Runs REFERENCES dbo.ModelRuns(ModelRunID) ON DELETE CASCADE,
    ActualLevel     TINYINT NOT NULL,
    PredictedLevel  TINYINT NOT NULL,
    Cnt             INT     NOT NULL,
    CONSTRAINT PK_ModelConfusion PRIMARY KEY (ModelRunID, ActualLevel, PredictedLevel)
);
GO

CREATE TABLE dbo.ModelFeatureImportance (
    ModelRunID   INT           NOT NULL CONSTRAINT FK_ModelFeatureImportance_Runs REFERENCES dbo.ModelRuns(ModelRunID) ON DELETE CASCADE,
    FeatureName  VARCHAR(60)   NOT NULL,
    Importance   DECIMAL(10,6) NOT NULL,
    CONSTRAINT PK_ModelFeatureImportance PRIMARY KEY (ModelRunID, FeatureName)
);
GO

/* ---------- 6-hour-ahead predictions ---------- */
CREATE TABLE dbo.Predictions (
    PredictionID    BIGINT IDENTITY(1,1) NOT NULL,
    StationID       INT          NOT NULL CONSTRAINT FK_Predictions_Stations REFERENCES dbo.Stations(StationID),
    ModelRunID      INT          NOT NULL CONSTRAINT FK_Predictions_Runs REFERENCES dbo.ModelRuns(ModelRunID),
    IssuedAt        DATETIME2(0) NOT NULL,   -- time of the latest reading the model used
    TargetTime      DATETIME2(0) NOT NULL,   -- IssuedAt + horizon
    PredictedLevel  TINYINT      NOT NULL CONSTRAINT FK_Predictions_Predicted REFERENCES dbo.RiskLevels(RiskLevelID),
    ProbNormal      DECIMAL(5,4) NOT NULL,
    ProbAlert       DECIMAL(5,4) NOT NULL,
    ProbWarning     DECIMAL(5,4) NOT NULL,
    ProbDanger      DECIMAL(5,4) NOT NULL,
    CurrentLevel    TINYINT      NOT NULL CONSTRAINT FK_Predictions_Current REFERENCES dbo.RiskLevels(RiskLevelID),
    ActualLevel     TINYINT      NULL     CONSTRAINT FK_Predictions_Actual REFERENCES dbo.RiskLevels(RiskLevelID),
    IsBackfill      BIT          NOT NULL CONSTRAINT DF_Predictions_IsBackfill DEFAULT (0),
    CreatedAt       DATETIME2(0) NOT NULL CONSTRAINT DF_Predictions_CreatedAt DEFAULT (SYSDATETIME()),
    CONSTRAINT PK_Predictions PRIMARY KEY NONCLUSTERED (PredictionID),
    CONSTRAINT UQ_Predictions UNIQUE CLUSTERED (StationID, ModelRunID, IssuedAt)
);
GO
CREATE NONCLUSTERED INDEX IX_Predictions_Target ON dbo.Predictions (StationID, TargetTime) INCLUDE (ActualLevel);
GO

/* ---------- alerts raised from predictions, and who was notified ---------- */
CREATE TABLE dbo.Alerts (
    AlertID       INT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Alerts PRIMARY KEY,
    StationID     INT            NOT NULL CONSTRAINT FK_Alerts_Stations REFERENCES dbo.Stations(StationID),
    PredictionID  BIGINT         NOT NULL CONSTRAINT FK_Alerts_Predictions REFERENCES dbo.Predictions(PredictionID),
    RiskLevel     TINYINT        NOT NULL CONSTRAINT FK_Alerts_Levels REFERENCES dbo.RiskLevels(RiskLevelID),
    IssuedAt      DATETIME2(0)   NOT NULL,
    TargetTime    DATETIME2(0)   NOT NULL,
    Probability   DECIMAL(5,4)   NOT NULL,
    Title         NVARCHAR(200)  NOT NULL,
    Message       NVARCHAR(1000) NOT NULL,
    CreatedAt     DATETIME2(0)   NOT NULL CONSTRAINT DF_Alerts_CreatedAt DEFAULT (SYSDATETIME())
);
GO
CREATE NONCLUSTERED INDEX IX_Alerts_Station ON dbo.Alerts (StationID, IssuedAt DESC);
GO

CREATE TABLE dbo.Notifications (
    NotificationID  BIGINT IDENTITY(1,1) NOT NULL CONSTRAINT PK_Notifications PRIMARY KEY,
    AlertID         INT           NOT NULL CONSTRAINT FK_Notifications_Alerts REFERENCES dbo.Alerts(AlertID) ON DELETE CASCADE,
    UserID          INT           NOT NULL CONSTRAINT FK_Notifications_Users REFERENCES dbo.Users(UserID) ON DELETE CASCADE,
    IsPriority      BIT           NOT NULL CONSTRAINT DF_Notifications_IsPriority DEFAULT (0),   -- authority users
    IsRead          BIT           NOT NULL CONSTRAINT DF_Notifications_IsRead DEFAULT (0),       -- portal notification
    -- delivery status of the Telegram Bot alert (column keeps its original name):
    --   SENT = sent via Telegram Bot, LOGGED = logged to local outbox, PENDING, FAILED, SKIPPED
    EmailStatus     VARCHAR(10)   NOT NULL CONSTRAINT DF_Notifications_EmailStatus DEFAULT ('PENDING')
                                  CONSTRAINT CK_Notifications_EmailStatus CHECK (EmailStatus IN ('PENDING','SENT','LOGGED','FAILED','SKIPPED')),
    EmailAttempts   TINYINT       NOT NULL CONSTRAINT DF_Notifications_Attempts DEFAULT (0),
    EmailSentAt     DATETIME2(0)  NULL,
    EmailError      NVARCHAR(500) NULL,
    CreatedAt       DATETIME2(0)  NOT NULL CONSTRAINT DF_Notifications_CreatedAt DEFAULT (SYSDATETIME()),
    CONSTRAINT UQ_Notifications_AlertUser UNIQUE (AlertID, UserID)
);
GO
CREATE NONCLUSTERED INDEX IX_Notifications_User ON dbo.Notifications (UserID, IsRead) INCLUDE (CreatedAt);
CREATE NONCLUSTERED INDEX IX_Notifications_Email ON dbo.Notifications (EmailStatus) WHERE EmailStatus IN ('PENDING','FAILED');
GO

/* ---------- audit and system log ---------- */
CREATE TABLE dbo.SystemLogs (
    LogID      BIGINT IDENTITY(1,1) NOT NULL CONSTRAINT PK_SystemLogs PRIMARY KEY,
    LoggedAt   DATETIME2(0)   NOT NULL CONSTRAINT DF_SystemLogs_LoggedAt DEFAULT (SYSDATETIME()),
    LogLevel   VARCHAR(10)    NOT NULL CONSTRAINT CK_SystemLogs_Level CHECK (LogLevel IN ('INFO','WARNING','ERROR','AUDIT')),
    Source     VARCHAR(30)    NOT NULL,    -- web, auth, generator, trainer, predictor, alerts, pipeline
    UserID     INT            NULL CONSTRAINT FK_SystemLogs_Users REFERENCES dbo.Users(UserID) ON DELETE SET NULL,
    Message    NVARCHAR(1000) NOT NULL,
    Details    NVARCHAR(MAX)  NULL,
    IpAddress  VARCHAR(45)    NULL
);
GO
CREATE NONCLUSTERED INDEX IX_SystemLogs_LoggedAt ON dbo.SystemLogs (LoggedAt DESC) INCLUDE (LogLevel, Source);
GO

PRINT 'Schema created.';
