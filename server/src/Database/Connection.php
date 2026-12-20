<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Database;

use PDO;

final class Connection
{
    public static function make(array $dbConfig): PDO
    {
        $driver = $dbConfig['driver'] ?? 'mysql';
        if ($driver === 'sqlite') {
            $path = $dbConfig['sqlite_path'] ?? ':memory:';
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            if ($path !== ':memory:') {
                $pdo->exec('PRAGMA journal_mode = WAL;');
            }
            return $pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $dbConfig['host'] ?? '127.0.0.1',
            (int) ($dbConfig['port'] ?? 3306),
            $dbConfig['database'] ?? 'smsharbor'
        );
        return new PDO($dsn, $dbConfig['username'] ?? '', $dbConfig['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
