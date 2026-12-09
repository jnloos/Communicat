<?php

namespace App\Services\Study\Backup;

use PDO;
use PDOException;
use Pdo\Sqlite;

/**
 * The restore test: a backup nobody opened is a hope. Opens the copy on its own read-only connection,
 * so it proves the file stands alone, and checks structure and row counts.
 */
class BackupVerifier
{
    /**
     * @param  array<string, int>  $minCounts  table => rows the source had BEFORE the copy; workers keep writing,
     *                                         so the copy may hold more, never fewer
     * @return array<string, int> table => rows in the copy
     *
     * @throws BackupFailed
     */
    public function verify(string $path, array $minCounts): array
    {
        if (! is_file($path)) {
            throw new BackupFailed("copy missing: {$path}");
        }

        try {
            $pdo = new PDO('sqlite:'.$path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY,
            ]);

            $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
            if ($integrity !== 'ok') {
                throw new BackupFailed("integrity_check: {$integrity}");
            }

            $counts = [];
            foreach ($minCounts as $table => $min) {
                $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn();
                if ($counts[$table] < $min) {
                    throw new BackupFailed("{$table}: copy has {$counts[$table]} rows, source had {$min}");
                }
            }

            return $counts;
        } catch (PDOException $e) {
            throw new BackupFailed($e->getMessage(), 0, $e);
        }
    }
}
