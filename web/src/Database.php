<?php
declare(strict_types=1);

/** Thin PDO wrapper for Microsoft SQL Server (pdo_sqlsrv). */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        if (!in_array('sqlsrv', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('The pdo_sqlsrv PHP extension is not loaded. Install the Microsoft Drivers for PHP '
                . 'for SQL Server and enable extension=pdo_sqlsrv in php.ini (see README).');
        }
        $dsn = sprintf(
            'sqlsrv:Server=%s;Database=%s;Encrypt=%d;TrustServerCertificate=%d;LoginTimeout=10',
            Config::get('database', 'server', 'localhost'),
            Config::get('database', 'name', 'FloodRiskDB'),
            Config::bool('database', 'encrypt', true) ? 1 : 0,
            Config::bool('database', 'trust_server_certificate', true) ? 1 : 0
        );
        $user = Config::get('database', 'username');
        $pdo = $user === ''
            ? new PDO($dsn)                                              // Windows authentication
            : new PDO($dsn, $user, Config::get('database', 'password'));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        if (defined('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE')) {
            $pdo->setAttribute(constant('PDO::SQLSRV_ATTR_FETCHES_NUMERIC_TYPE'), true);
        }
        return self::$pdo = $pdo;
    }

    private static function run(string $sql, array $params): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $i = 1;
        foreach ($params as $value) {
            $type = match (true) {
                is_int($value), is_bool($value) => PDO::PARAM_INT,
                $value === null                 => PDO::PARAM_NULL,
                default                         => PDO::PARAM_STR,
            };
            $stmt->bindValue($i++, is_bool($value) ? (int) $value : $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public static function exec(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /** Streams rows one at a time (CSV exports). */
    public static function cursor(string $sql, array $params = []): Generator
    {
        $stmt = self::run($sql, $params);
        while (($row = $stmt->fetch()) !== false) {
            yield $row;
        }
    }

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
