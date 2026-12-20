<?php

namespace App\Services\Backup;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Scheduled copy of the database (hourly by default). VACUUM INTO is one consistent snapshot while workers keep writing
 * (a plain file copy could catch a half-written page). MySQL/MariaDB: a consistent mysqldump
 * (--single-transaction), streamed into a .sql.gz. Other drivers are refused.
 */
class DatabaseBackup
{
    /** The only names find() serves: no separator, no dots but the extension. */
    public const PATTERN = '/^backup-\d{4}-\d{2}-\d{2}-\d{6}\.(?:sqlite|sql\.gz)$/';

    /**
     * @return array{path: string, bytes: int}
     *
     * @throws BackupFailed the broken copy is deleted before this is thrown
     */
    public function run(): array
    {
        $connection = DB::connection();
        $driver = $this->driver();
        $mysql = in_array($driver, ['mysql', 'mariadb'], true);
        if (! $mysql && $driver !== 'sqlite') {
            throw new BackupFailed("Only sqlite and mysql are supported, the default connection is {$driver}.");
        }

        $dir = (string) config('backup.path');
        $path = $dir.'/backup-'.now()->format('Y-m-d-His').($mysql ? '.sql.gz' : '.sqlite');
        // Written under this name and renamed on success: a listing never shows a half-written copy.
        $part = $path.'.part';

        // Before the try: its cleanup would delete the good copy a run in the same second made.
        foreach ([$path, $part] as $existing) {
            if (file_exists($existing)) {
                throw new BackupFailed("{$existing} exists already (two backups in one second)");
            }
        }

        // Everything below surfaces as BackupFailed: the command reports only that.
        try {
            $this->removeStaleParts($dir);
            is_dir($dir) || mkdir($dir, 0755, true) || throw new BackupFailed("cannot create {$dir}");

            $mysql
                ? $this->dump($connection, $part)
                : $connection->statement('VACUUM INTO '.$connection->getPdo()->quote($part));

            rename($part, $path) || throw new BackupFailed("cannot move {$part} to {$path}");

            $this->rotate($dir);

            return ['path' => $path, 'bytes' => filesize($path) ?: throw new BackupFailed("cannot read {$path}")];
        } catch (Throwable $e) {
            @unlink($part);

            throw $e instanceof BackupFailed ? $e : new BackupFailed($e->getMessage(), 0, $e);
        }
    }

    /**
     * The finished backups, newest first. The mtime stands in for the time of the backup.
     *
     * @return list<array{name: string, path: string, at: int, bytes: int}>
     */
    public static function list(): array
    {
        $list = [];
        foreach (array_reverse(self::files((string) config('backup.path'))) as $path) {
            // A file can vanish between glob and stat (rotation of a running backup): skip it.
            $at = @filemtime($path);
            $bytes = @filesize($path);
            if ($at !== false && $bytes !== false) {
                $list[] = ['name' => basename($path), 'path' => $path, 'at' => $at, 'bytes' => $bytes];
            }
        }

        return $list;
    }

    /** The path of a backup by its name, or null: the strict name keeps every other file in reach of no one. */
    public static function find(string $name): ?string
    {
        $path = config('backup.path').'/'.$name;

        return preg_match(self::PATTERN, $name) === 1 && is_file($path) ? $path : null;
    }

    /** A killed run leaves its .part behind; older than the dump timeout (1 h) plus a margin, no run can still own it. */
    private function removeStaleParts(string $dir): void
    {
        foreach (glob($dir.'/backup-*.part') ?: [] as $part) {
            if (filemtime($part) < now()->subHours(2)->timestamp) {
                @unlink($part);
            }
        }
    }

    /** Seam for tests: the driver decides the backup kind. */
    protected function driver(): string
    {
        return DB::connection()->getDriverName();
    }

    /** mysqldump streamed into a gzip file; the password travels in MYSQL_PWD, never in the command line. */
    private function dump(ConnectionInterface $connection, string $path): void
    {
        $password = (string) $connection->getConfig('password');
        $socket = $connection->getConfig('unix_socket');
        $command = [
            config('backup.mysqldump') ?: 'mysqldump',
            '--single-transaction', '--quick', '--routines', '--no-tablespaces', '--hex-blob',
            ...($socket ? ['--socket='.$socket] : ['--host='.$connection->getConfig('host'), '--port='.$connection->getConfig('port')]),
            '--user='.$connection->getConfig('username'),
            $connection->getConfig('database'),
        ];

        $gz = gzopen($path, 'wb6') ?: throw new BackupFailed("cannot write {$path}");
        $written = true;
        try {
            // Chunk by chunk: the dump is never held in memory.
            // start()->wait(): unlike run(), a faked process also replays its output to the handler.
            $result = Process::env(['MYSQL_PWD' => $password])->timeout(3600)->start($command)->wait(function (string $type, string $output) use ($gz, &$written) {
                if ($type === 'out') {
                    $written = $written && gzwrite($gz, $output) !== false;
                }
            });
        } finally {
            gzclose($gz);
        }

        // Exit code only: stderr may hold harmless warnings.
        $stderr = $result->errorOutput();
        if ($result->failed()) {
            $stderr = $password === '' ? $stderr : str_replace($password, '***', $stderr);

            throw new BackupFailed('mysqldump failed (exit '.$result->exitCode().'): '.mb_substr(trim($stderr), 0, 500));
        }
        $written || throw new BackupFailed("cannot write {$path}");
    }

    /** @return list<string> the finished backups in $dir, oldest first (the names sort by time) */
    private static function files(string $dir): array
    {
        // The same PATTERN as find(): what is listed, downloadable and rotated is one set.
        $files = array_filter(glob($dir.'/backup-*') ?: [], fn (string $file) => preg_match(self::PATTERN, basename($file)) === 1);
        sort($files);

        return array_values($files);
    }

    /** The timestamp in the name sorts like time; only our own files are ever deleted. */
    private function rotate(string $dir): void
    {
        $files = self::files($dir);

        // At least 1: keep=0 must not delete the copy just made.
        foreach (array_slice($files, 0, max(0, count($files) - max(1, (int) config('backup.keep')))) as $old) {
            @unlink($old);
        }
    }
}
