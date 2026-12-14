/* =====================================================================
   04_seed.sql  -  lookup data, demo accounts and monitoring stations
                   (FloodSense - Selangor edition)

   Accounts (CHANGE THESE PASSWORDS after first login):
     admin@floodrisk.local             / Admin@123      ADMIN      JPS Selangor (pre-seeded)
     jps.admin2@floodrisk.local        / Admin@123      ADMIN      JPS Selangor (pre-seeded)
     officer@floodrisk.local           / Authority@123  AUTHORITY  BOMBA Selangor, approved, Telegram 100200301
     pending.council@floodrisk.local   / Authority@123  AUTHORITY  MBSA Shah Alam, IsActive = 0 (awaiting JPS approval)
     resident@floodrisk.local          / Public@123     PUBLIC     Telegram 100200302, follows SGR-TSM and SGR-TTD

   ADMIN accounts exist ONLY because they are inserted here. The web portal
   cannot create or promote administrators.

   STATION THRESHOLDS - READ THIS
   The 10 Selangor stations and their Normal / Alert / Warning / Danger
   levels were supplied by the project owner. Before final submission,
   verify every value against the official JPS dataset (Public InfoBanjir /
   archive.data.gov.my) - either in Admin > Stations or by editing
   python/data/stations.csv and running:  python import_stations.py
   Coordinates are approximate and only used for the map.
   ===================================================================== */
USE FloodRiskDB;
GO

SET NOCOUNT ON;

INSERT INTO dbo.RiskLevels (RiskLevelID, LevelName, LevelNameMs, ColorHex, Description) VALUES
 (0, 'Normal',  N'Normal',  '#2E7D4F', N'River is within its normal range.'),
 (1, 'Alert',   N'Waspada', '#E3B505', N'River level has risen above normal.'),
 (2, 'Warning', N'Amaran',  '#E06C00', N'River is approaching flood level; residents should prepare to evacuate.'),
 (3, 'Danger',  N'Bahaya',  '#C62828', N'River has started to overflow; evacuation may be required.');
GO

INSERT INTO dbo.Users (FullName, Email, PasswordHash, Role, Phone, Organization, TelegramChatID, IsActive) VALUES
 (N'JPS Selangor Administrator', N'admin@floodrisk.local',
  N'$2y$10$to5vh2fBuZRS5dmxeSZak.Po/Aorah4uJa974WpX56ooYMDBRycmW', 'ADMIN', NULL, N'JPS Selangor', NULL, 1),
 (N'JPS Selangor Admin (Duty Officer)', N'jps.admin2@floodrisk.local',
  N'$2y$10$to5vh2fBuZRS5dmxeSZak.Po/Aorah4uJa974WpX56ooYMDBRycmW', 'ADMIN', NULL, N'JPS Selangor', NULL, 1),
 (N'BOMBA Selangor Duty Officer', N'officer@floodrisk.local',
  N'$2y$10$.AvZHwOWu.54Oqiu5pSfJ.3ZXAWH/lqSEOwpqfrXYPRkHHt/lCljS', 'AUTHORITY', N'+60 3-0000 0001', N'BOMBA Selangor', N'100200301', 1),
 (N'MBSA Shah Alam Flood Coordinator', N'pending.council@floodrisk.local',
  N'$2y$10$.AvZHwOWu.54Oqiu5pSfJ.3ZXAWH/lqSEOwpqfrXYPRkHHt/lCljS', 'AUTHORITY', N'+60 3-0000 0002', N'MBSA Shah Alam', NULL, 0),
 (N'Demo Resident', N'resident@floodrisk.local',
  N'$2y$10$6g6DDtiNkyPxaEOP45lG2.q2nSdxbjmhW4nBDZC3okBWzNqUUYvIO', 'PUBLIC', NULL, NULL, N'100200302', 1);
GO

INSERT INTO dbo.Stations
 (StationCode, StationName, RiverName, District, State, Region, Latitude, Longitude,
  NormalLevel, AlertLevel, WarningLevel, DangerLevel, ThresholdSource)
VALUES
 ('SGR-TSM', N'Sg. Klang at Taman Sri Muda', N'Sungai Klang', N'Petaling', N'Selangor', 'WEST', 3.028500, 101.536000, 2.50, 4.00, 4.50, 5.00, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-TTD', N'Sg. Damansara at TTDI Jaya', N'Sungai Damansara', N'Petaling', N'Selangor', 'WEST', 3.097000, 101.556000, 4.50, 6.00, 6.40, 7.00, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-KJG', N'Sg. Langat at Kajang', N'Sungai Langat', N'Hulu Langat', N'Selangor', 'WEST', 2.993000, 101.787000, 21.00, 23.00, 23.60, 24.50, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-DGL', N'Sg. Langat at Dengkil', N'Sungai Langat', N'Sepang', N'Selangor', 'WEST', 2.859000, 101.678000, 4.50, 6.10, 6.50, 7.10, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-JDR', N'Sg. Semenyih at Jenderam Hilir', N'Sungai Semenyih', N'Sepang', N'Selangor', 'WEST', 2.885000, 101.732000, 8.50, 10.50, 11.20, 12.00, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-RTP', N'Sg. Selangor at Rantau Panjang', N'Sungai Selangor', N'Kuala Selangor', N'Selangor', 'WEST', 3.402000, 101.442000, 4.00, 6.00, 6.70, 7.50, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-AMP', N'Sg. Selangor at Ampang Pecah', N'Sungai Selangor', N'Hulu Selangor', N'Selangor', 'WEST', 3.541000, 101.663000, 52.00, 54.00, 55.00, 56.00, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-BTP', N'Sg. Buloh at Parit Mahang', N'Sungai Buloh', N'Kuala Selangor', N'Selangor', 'WEST', 3.265000, 101.368000, 2.00, 3.20, 3.60, 4.00, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-GMB', N'Sg. Gombak at Kg. Padang Balang', N'Sungai Gombak', N'Gombak', N'Selangor', 'WEST', 3.214000, 101.698000, 29.00, 31.00, 31.80, 32.50, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission'),
 ('SGR-SKC', N'Sg. Bernam at Jambatan SKC', N'Sungai Bernam', N'Sabak Bernam', N'Selangor', 'WEST', 3.765000, 101.142000, 15.00, 17.50, 18.20, 19.00, N'Thresholds supplied by project owner (JPS Selangor station list) - verify against official JPS data before submission');
GO

-- the demo resident follows two Klang Valley stations
INSERT INTO dbo.Subscriptions (UserID, StationID)
SELECT u.UserID, s.StationID
FROM dbo.Users AS u
CROSS JOIN dbo.Stations AS s
WHERE u.Email = N'resident@floodrisk.local' AND s.StationCode IN ('SGR-TSM', 'SGR-TTD');
GO

INSERT INTO dbo.SystemLogs (LogLevel, Source, Message) VALUES ('INFO', 'setup', N'Database seeded.');
GO

PRINT 'Seed data inserted.';
