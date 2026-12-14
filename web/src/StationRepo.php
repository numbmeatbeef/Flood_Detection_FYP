<?php
declare(strict_types=1);

/** Station queries shared by several pages. */
final class StationRepo
{
    /** Current and predicted status of every station, most at-risk first. */
    public static function statuses(bool $activeOnly = true): array
    {
        return Database::all('
            SELECT * FROM dbo.vw_StationStatus' . ($activeOnly ? ' WHERE IsActive = 1' : '') . '
            ORDER BY COALESCE(PredictedLevel, -1) DESC, COALESCE(CurrentLevel, -1) DESC, StationName');
    }

    public static function status(int $id): ?array
    {
        return Database::one('SELECT * FROM dbo.vw_StationStatus WHERE StationID = ?', [$id]);
    }

    /** Hourly readings for the last $hours hours of the station's data. */
    public static function series(int $id, int $hours): array
    {
        return Database::all('
            SELECT ReadingTime, RainfallMM, WaterLevelM, RiskLevel
            FROM dbo.Readings
            WHERE StationID = ?
              AND ReadingTime > DATEADD(HOUR, ?, (SELECT MAX(ReadingTime) FROM dbo.Readings WHERE StationID = ?))
            ORDER BY ReadingTime', [$id, -$hours, $id]);
    }

    public static function recentPredictions(int $id, int $limit = 12): array
    {
        $limit = max(1, min($limit, 200));
        return Database::all("
            SELECT TOP ($limit) p.IssuedAt, p.TargetTime, p.CurrentLevel, p.PredictedLevel, p.ActualLevel,
                   p.ProbWarning, p.ProbDanger
            FROM dbo.Predictions AS p
            INNER JOIN dbo.ModelRuns AS m ON m.ModelRunID = p.ModelRunID AND m.IsActive = 1
            WHERE p.StationID = ?
            ORDER BY p.IssuedAt DESC", [$id]);
    }

    public static function options(bool $activeOnly = true): array
    {
        return Database::all('SELECT StationID, StationCode, StationName, RiverName, District, State FROM dbo.Stations'
            . ($activeOnly ? ' WHERE IsActive = 1' : '') . ' ORDER BY State, StationName');
    }

    /** Headline numbers for a set of station statuses. */
    public static function summarise(array $statuses): array
    {
        $out = ['stations' => count($statuses), 'predicted_high' => 0, 'current_alert' => 0, 'latest' => null];
        foreach ($statuses as $s) {
            if ($s['PredictedLevel'] !== null && (int) $s['PredictedLevel'] >= 2 && (int) $s['PredictionIsFresh']) {
                $out['predicted_high']++;
            }
            if ($s['CurrentLevel'] !== null && (int) $s['CurrentLevel'] >= 1) {
                $out['current_alert']++;
            }
            if ($s['ReadingTime'] !== null && ($out['latest'] === null || $s['ReadingTime'] > $out['latest'])) {
                $out['latest'] = $s['ReadingTime'];
            }
        }
        return $out;
    }
}
