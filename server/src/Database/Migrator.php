<?php
declare(strict_types=1);

namespace SMSHarbor\Server\Database;

use PDO;
use SMSHarbor\Server\Support\Uuid;

final class Migrator
{
    public static function migrate(PDO $pdo, string $driver, string $migrationsDir): array
    {
        $suffix = $driver === 'sqlite' ? 'sqlite.sql' : 'mysql.sql';
        $files = glob(rtrim($migrationsDir, '/') . '/*_' . $suffix);
        if ($files === false) {
            return [];
        }
        sort($files);
        $applied = [];

        foreach ($files as $file) {
            $version = basename($file, '.sql');
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new \RuntimeException("Cannot read migration: $file");
            }
            // Strip full-line SQL comments before splitting statements
            $cleanSql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
            foreach (array_filter(array_map('trim', explode(';', $cleanSql))) as $stmt) {
                if ($stmt !== '') {
                    $pdo->exec($stmt);
                }
            }
            $check = $pdo->prepare('SELECT version FROM schema_versions WHERE version = :v');
            $check->execute([':v' => $version]);
            if (!$check->fetch()) {
                $ins = $pdo->prepare('INSERT INTO schema_versions (version, applied_at) VALUES (:v, :at)');
                $ins->execute([':v' => $version, ':at' => Uuid::nowUtc()]);
                $applied[] = $version;
            }
        }
        return $applied;
    }
}
