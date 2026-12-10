<?php

namespace App\Services\Study\Backup;

use Illuminate\Support\Facades\Cache;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Hourly copy of the study database. VACUUM INTO is one consistent snapshot while the workers keep writing
 * (a plain file copy could catch a half-written page). MySQL/MariaDB: a consistent mysqldump
 * (--single-transaction), streamed into a .sql.gz. Other drivers are refused.
 */
class StudyBackup
{
    /** The tables the restore test counts; one that does not exist is skipped. */
    private const TABLES = ['projects', 'messages', 'job_logs'];

    public function __construct(private readonly BackupVerifier $verifier) {}

    /**
     * @return array{path: string, bytes: int, counts: array<string, int>, tables: list<string>}
     *                                                                     counts: sqlite row counts; tables: the tables a mysql dump was checked for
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

        $dir = config('study.backup.path');
        $path = $dir.'/study-'.now()->format('Y-m-d-His').($mysql ? '.sql.gz' : '.sqlite');

        // Before the try: its cleanup would delete the good copy a run in the same second made.
        if (file_exists($path)) {
            throw new BackupFailed("{$path} exists already (two backups in one second)");
        }

        try {
            is_dir($dir) || mkdir($dir, 0755, true) || throw new BackupFailed("cannot create {$dir}");

            $counts = $tables = [];
            if ($mysql) {
                $tables = array_values(array_filter(self::TABLES, fn (string $t) => Schema::hasTable($t)));
                $this->dump($connection, $path);
                $this->verifier->verifyDump($path, $tables);
            } else {
                // Read before the copy: a row written in between may only make the copy bigger.
                foreach (self::TABLES as $table) {
                    Schema::hasTable($table) && $counts[$table] = DB::table($table)->count();
                }

                $connection->statement('VACUUM INTO '.$connection->getPdo()->quote($path));
                $counts = $this->verifier->verify($path, $counts);
            }
        } catch (Throwable $e) {
            @unlink($path);

            throw $e instanceof BackupFailed ? $e : new BackupFailed($e->getMessage(), 0, $e);
        }

        $this->rotate($dir);

        $result = ['path' => $path, 'bytes' => filesize($path), 'counts' => $counts, 'tables' => $tables];
        Cache::forever('study.backup.last', ['at' => now()->timestamp, 'path' => $path, 'bytes' => $result['bytes']]);

        return $result;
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
            config('study.backup.mysqldump') ?: 'mysqldump',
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

        // Exit code only: stderr may hold harmless warnings; verifyDump checks the content.
        $stderr = $result->errorOutput();
        if ($result->failed()) {
            $stderr = $password === '' ? $stderr : str_replace($password, '***', $stderr);

            throw new BackupFailed('mysqldump failed (exit '.$result->exitCode().'): '.mb_substr(trim($stderr), 0, 500));
        }
        $written || throw new BackupFailed("cannot write {$path}");
    }

    /** The timestamp in the name sorts like time; only our own files are ever deleted. */
    /**
     * The newest backup file in the backup folder, for when the cache entry is gone (cache:clear,
     * a fresh deploy): its mtime stands in for the time of the last successful backup.
     *
     * @return array{at: int, path: string, bytes: int}|null
     */
    public static function newestOnDisk(): ?array
    {
        $files = self::files((string) config('study.backup.path'));
        $newest = end($files);

        return $newest === false ? null : ['at' => filemtime($newest), 'path' => $newest, 'bytes' => filesize($newest)];
    }

    /** @return list<string> the study backups in $dir, oldest first (the names sort by time) */
    private static function files(string $dir): array
    {
        $files = [...(glob($dir.'/study-*.sqlite') ?: []), ...(glob($dir.'/study-*.sql.gz') ?: [])];
        sort($files);

        return $files;
    }

    private function rotate(string $dir): void
    {
        $files = self::files($dir);

        // At least 1: keep=0 or an empty env value must not delete the copy just verified.
        foreach (array_slice($files, 0, max(0, count($files) - max(1, (int) config('study.backup.keep')))) as $old) {
            @unlink($old);
        }
    }
}
