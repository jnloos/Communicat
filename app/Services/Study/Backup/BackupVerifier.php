<?php

namespace App\Services\Study\Backup;

use PDO;
use PDOException;
use Pdo\Sqlite;

/**
 * The restore test: a backup nobody opened is a hope. Sqlite: opens the copy on its own read-only connection,
 * so it proves the file stands alone, and checks structure and row counts.
 * MySQL: see verifyDump(), a weaker check.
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

    /**
     * Checks a gzipped mysqldump without restoring it (the DB user may not create a scratch database).
     * It proves the dump is COMPLETE: the gzip stream reads to its end, mysqldump wrote its final
     * "-- Dump completed" line and every expected table has a CREATE TABLE. It does NOT prove the dump
     * restores; test that now and then by hand on another machine (docs/study.md).
     *
     * @param  list<string>  $tables  tables the source has and the dump must contain
     * @return list<string> the tables found
     *
     * @throws BackupFailed
     */
    public function verifyDump(string $path, array $tables): array
    {
        if (! is_file($path) || filesize($path) === 0) {
            throw new BackupFailed("dump missing or empty: {$path}");
        }

        $gz = @gzopen($path, 'rb');
        if ($gz === false) {
            throw new BackupFailed("cannot open {$path}");
        }

        $missing = array_fill_keys($tables, true);
        $carry = $tail = '';
        try {
            while (! gzeof($gz)) {
                $chunk = @gzread($gz, 1 << 20);
                if ($chunk === false) {
                    throw new BackupFailed('gzip stream is corrupt');
                }

                // The overlap catches a marker split across two chunks.
                $window = $carry.$chunk;
                foreach ($missing as $table => $_) {
                    str_contains($window, "CREATE TABLE `{$table}`") && ($missing[$table] = null);
                }
                $missing = array_filter($missing);
                $carry = substr($window, -64);
                $tail = substr($tail.$chunk, -2048);
            }
        } finally {
            gzclose($gz);
        }

        if (! str_contains($tail, '-- Dump completed')) {
            throw new BackupFailed('dump is incomplete: no "-- Dump completed" line at the end');
        }
        if ($missing !== []) {
            throw new BackupFailed('dump has no CREATE TABLE for '.implode(', ', array_keys($missing)));
        }

        return $tables;
    }
}
