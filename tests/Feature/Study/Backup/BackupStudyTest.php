<?php

namespace Tests\Feature\Study\Backup;

use App\Models\StudyEvent;
use App\Services\Study\Backup\BackupFailed;
use App\Services\Study\Backup\BackupVerifier;
use App\Services\Study\Backup\StudyBackup;
use App\Services\Study\Watch\AlertLevel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Its own sqlite file, migrated per test, instead of RefreshDatabase: VACUUM cannot run inside the
 * test transaction, and RefreshDatabase without one leaves the shared in-memory database empty for
 * every later test in the process.
 */
class BackupStudyTest extends TestCase
{
    private const CONNECTION = 'backup_test';

    private string $dir;

    private string $database;

    private const DUMP = "-- MySQL dump\nCREATE TABLE `projects` (\n  `id` bigint\n);\nCREATE TABLE `messages` (\n  `id` bigint\n);\nCREATE TABLE `job_logs` (\n  `id` bigint\n);\n-- Dump completed on 2026-01-01\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = tempnam(sys_get_temp_dir(), 'study-backup-db-');
        config([
            'database.connections.'.self::CONNECTION => ['driver' => 'sqlite', 'database' => $this->database, 'prefix' => '', 'foreign_key_constraints' => true],
            'database.default' => self::CONNECTION,
        ]);
        $this->artisan('migrate', ['--database' => self::CONNECTION, '--force' => true]);
        $this->beforeApplicationDestroyed(function () {
            config(['database.default' => 'sqlite']);
            DB::purge(self::CONNECTION);
            @unlink($this->database);
        });

        $this->dir = sys_get_temp_dir().'/study-backup-'.uniqid();
        config(['study.backup.path' => $this->dir, 'study.backup.keep' => 48, 'study.alerts.mail' => null, 'study.discord.token' => null]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->dir));
    }

    public function test_it_writes_a_verified_copy_and_reports_path_size_and_counts(): void
    {
        // One info line: expectsOutputToContain matches each expectation against a separate write.
        $this->assertSame(0, Artisan::call('study:backup'));
        $output = Artisan::output();
        $this->assertStringContainsString('study-', $output);
        $this->assertStringContainsString('projects=', $output);
        $this->assertStringContainsString('job_logs=', $output);

        $files = glob($this->dir.'/study-*.sqlite');
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/study-\d{4}-\d{2}-\d{2}-\d{6}\.sqlite$/', $files[0]);
        $this->assertSame('ok', $this->integrity($files[0]));
        $this->assertSame(0, StudyEvent::where('kind', 'backup_failed')->count());
    }

    public function test_it_remembers_the_last_success_in_the_cache(): void
    {
        $this->artisan('study:backup')->assertSuccessful();

        $last = Cache::get('study.backup.last');
        $file = glob($this->dir.'/study-*.sqlite')[0];
        $this->assertSame($file, $last['path']);
        $this->assertSame(filesize($file), $last['bytes']);
        $this->assertEqualsWithDelta(now()->timestamp, $last['at'], 5);
    }

    public function test_it_keeps_only_the_newest_copies_and_touches_no_other_file(): void
    {
        mkdir($this->dir, 0755, true);
        foreach (['2020-01-01-000001', '2020-01-02-000001', '2020-01-03-000001', '2020-01-04-000001'] as $stamp) {
            touch("{$this->dir}/study-{$stamp}.sqlite");
        }
        touch("{$this->dir}/notes.txt");
        config(['study.backup.keep' => 3]);

        $this->artisan('study:backup')->assertSuccessful();

        $names = array_map('basename', glob($this->dir.'/*'));
        sort($names);
        $this->assertCount(4, $names); // 3 copies + notes.txt
        $this->assertContains('notes.txt', $names);
        $this->assertNotContains('study-2020-01-01-000001.sqlite', $names);
        $this->assertNotContains('study-2020-01-02-000001.sqlite', $names);
        $this->assertContains('study-2020-01-04-000001.sqlite', $names);
    }

    public function test_the_verifier_rejects_a_garbage_file(): void
    {
        mkdir($this->dir, 0755, true);
        $path = $this->dir.'/study-garbage.sqlite';
        file_put_contents($path, str_repeat('not a database ', 500));

        $this->expectException(BackupFailed::class);

        (new BackupVerifier)->verify($path, ['projects' => 0]);
    }

    public function test_the_verifier_rejects_a_missing_file(): void
    {
        $this->expectException(BackupFailed::class);

        (new BackupVerifier)->verify($this->dir.'/missing.sqlite', []);
    }

    public function test_the_verifier_rejects_a_copy_with_fewer_rows_than_the_source_had(): void
    {
        $path = $this->copyOfCurrentDatabase();

        try {
            (new BackupVerifier)->verify($path, ['projects' => 5]);
            $this->fail('A copy with fewer rows must be rejected.');
        } catch (BackupFailed $e) {
            $this->assertStringContainsString('projects', $e->getMessage());
        }
    }

    public function test_the_verifier_accepts_a_copy_with_more_rows_and_returns_the_counts(): void
    {
        $path = $this->copyOfCurrentDatabase();

        $this->assertSame(['projects' => 0], (new BackupVerifier)->verify($path, ['projects' => 0]));
    }

    public function test_a_failed_check_deletes_the_copy_alerts_and_fails(): void
    {
        $this->mock(BackupVerifier::class)->shouldReceive('verify')->andThrow(new BackupFailed('integrity_check: broken'));

        $this->artisan('study:backup')->assertFailed();

        $this->assertSame([], glob($this->dir.'/study-*.sqlite'));
        $event = StudyEvent::where('kind', 'backup_failed')->sole();
        $this->assertSame(AlertLevel::Crit->value, $event->level);
        $this->assertStringContainsString('integrity_check: broken', $event->message);
        $this->assertNull(Cache::get('study.backup.last'));
    }

    public function test_a_failed_backup_leaves_older_copies_alone(): void
    {
        mkdir($this->dir, 0755, true);
        touch($this->dir.'/study-2020-01-01-000001.sqlite');
        config(['study.backup.keep' => 1]);
        $this->mock(BackupVerifier::class)->shouldReceive('verify')->andThrow(new BackupFailed('broken'));

        $this->artisan('study:backup')->assertFailed();

        $this->assertFileExists($this->dir.'/study-2020-01-01-000001.sqlite');
    }

    public function test_a_connection_that_is_neither_sqlite_nor_mysql_is_refused(): void
    {
        config(['database.default' => 'pgsql']);

        try {
            $this->artisan('study:backup')->assertFailed();
        } finally {
            config(['database.default' => 'sqlite']);
        }

        // No event assertion: the default connection is switched, so the event write goes there too.
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_mysql_runs_mysqldump_with_the_password_only_in_the_environment(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP)]);

        $this->assertSame(0, Artisan::call('study:backup'));

        Process::assertRan(function ($process) {
            $line = implode(' ', (array) $process->command);
            foreach (['--single-transaction', '--quick', '--routines', '--no-tablespaces', '--hex-blob', '--host=db.example', '--port=3307', '--user=study_user', $this->database] as $part) {
                if (! str_contains($line, $part)) {
                    return false;
                }
            }

            return ! str_contains($line, 's3cret-pw') && ($process->environment['MYSQL_PWD'] ?? null) === 's3cret-pw';
        });
    }

    public function test_mysql_writes_a_gzip_that_holds_the_dump_and_reports_the_tables(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP)]);

        $this->assertSame(0, Artisan::call('study:backup'));
        $output = Artisan::output();
        $this->assertStringContainsString('tables=projects,messages,job_logs', $output);

        $files = glob($this->dir.'/study-*.sql.gz');
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/study-\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$/', $files[0]);
        $this->assertSame(self::DUMP, gzdecode(file_get_contents($files[0])));
        $this->assertSame([], glob($this->dir.'/study-*.sqlite'));
        $this->assertSame($files[0], Cache::get('study.backup.last')['path']);
        $this->assertSame(0, StudyEvent::where('kind', 'backup_failed')->count());
    }

    public function test_mysql_without_the_completion_line_fails_deletes_the_file_and_alerts(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: str_replace('-- Dump completed on 2026-01-01', '', self::DUMP))]);

        $this->artisan('study:backup')->assertFailed();

        $this->assertSame([], glob($this->dir.'/study-*'));
        $event = StudyEvent::where('kind', 'backup_failed')->sole();
        $this->assertStringContainsString('Dump completed', $event->message);
        $this->assertNull(Cache::get('study.backup.last'));
    }

    public function test_mysql_with_a_non_zero_exit_fails_without_leaking_the_password(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: 'partial', errorOutput: 'mysqldump: Got error: 1045 using s3cret-pw', exitCode: 2)]);

        $this->artisan('study:backup')->assertFailed();

        $this->assertSame([], glob($this->dir.'/study-*'));
        $event = StudyEvent::where('kind', 'backup_failed')->sole();
        $this->assertStringContainsString('1045', $event->message);
        $this->assertStringNotContainsString('s3cret-pw', $event->message);
    }

    public function test_mysql_with_error_on_stderr_fails_even_with_exit_zero(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP, errorOutput: 'mysqldump: Error 2013: Lost connection')]);

        $this->artisan('study:backup')->assertFailed();

        $this->assertSame([], glob($this->dir.'/study-*'));
    }

    public function test_rotation_counts_sqlite_and_gz_files_together(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP)]);
        mkdir($this->dir, 0755, true);
        touch("{$this->dir}/study-2020-01-01-000001.sqlite");
        touch("{$this->dir}/study-2020-01-02-000001.sql.gz");
        touch("{$this->dir}/study-2020-01-03-000001.sql.gz");
        touch("{$this->dir}/notes.sql.gz");
        config(['study.backup.keep' => 2]);

        $this->artisan('study:backup')->assertSuccessful();

        $names = array_map('basename', glob($this->dir.'/*'));
        sort($names);
        $this->assertCount(3, $names); // 2 newest + notes.sql.gz
        $this->assertContains('notes.sql.gz', $names);
        $this->assertContains('study-2020-01-03-000001.sql.gz', $names);
        $this->assertNotContains('study-2020-01-01-000001.sqlite', $names);
        $this->assertNotContains('study-2020-01-02-000001.sql.gz', $names);
    }

    public function test_the_dump_verifier_accepts_a_good_file_and_returns_the_tables(): void
    {
        $path = $this->gz(self::DUMP);

        $this->assertSame(['projects', 'messages'], (new BackupVerifier)->verifyDump($path, ['projects', 'messages']));
    }

    public function test_the_dump_verifier_finds_a_marker_split_over_two_chunks(): void
    {
        // Pushes "CREATE TABLE `projects`" across the 1 MiB read boundary.
        $path = $this->gz(str_repeat('x', (1 << 20) - 14 - 5).self::DUMP);

        $this->assertSame(['projects'], (new BackupVerifier)->verifyDump($path, ['projects']));
    }

    public function test_the_dump_verifier_rejects_a_truncated_gzip(): void
    {
        $body = "CREATE TABLE `projects` (id int);\n".bin2hex(random_bytes(100_000))."\n-- Dump completed on 2026-01-01\n";
        $gz = gzencode($body);
        mkdir($this->dir, 0755, true);
        $path = $this->dir.'/study-cut.sql.gz';
        file_put_contents($path, substr($gz, 0, intdiv(strlen($gz), 2)));

        $this->expectException(BackupFailed::class);

        (new BackupVerifier)->verifyDump($path, ['projects']);
    }

    public function test_the_dump_verifier_rejects_a_missing_completion_line(): void
    {
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('Dump completed');

        (new BackupVerifier)->verifyDump($this->gz("CREATE TABLE `projects` (id int);\n"), ['projects']);
    }

    public function test_the_dump_verifier_rejects_a_missing_create_table(): void
    {
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('job_logs');

        (new BackupVerifier)->verifyDump($this->gz(str_replace('CREATE TABLE `job_logs`', 'CREATE TABLE `other`', self::DUMP)), ['projects', 'job_logs']);
    }

    public function test_the_dump_verifier_rejects_an_empty_or_missing_file(): void
    {
        mkdir($this->dir, 0755, true);
        touch($this->dir.'/empty.sql.gz');

        foreach ([$this->dir.'/empty.sql.gz', $this->dir.'/missing.sql.gz'] as $path) {
            try {
                (new BackupVerifier)->verifyDump($path, []);
                $this->fail("{$path} must be rejected.");
            } catch (BackupFailed) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** The test database stays sqlite; only the driver the backup sees and the connection settings change. */
    private function asMysql(): void
    {
        config(['database.connections.'.self::CONNECTION.'.host' => 'db.example', 'database.connections.'.self::CONNECTION.'.port' => '3307',
            'database.connections.'.self::CONNECTION.'.username' => 'study_user', 'database.connections.'.self::CONNECTION.'.password' => 's3cret-pw']);
        DB::purge(self::CONNECTION);
        $this->app->bind(StudyBackup::class, fn ($app) => new class($app->make(BackupVerifier::class)) extends StudyBackup
        {
            protected function driver(): string
            {
                return 'mysql';
            }
        });
    }

    private function gz(string $content): string
    {
        is_dir($this->dir) || mkdir($this->dir, 0755, true);
        $path = $this->dir.'/study-test.sql.gz';
        file_put_contents($path, gzencode($content));

        return $path;
    }

    private function copyOfCurrentDatabase(): string
    {
        mkdir($this->dir, 0755, true);
        $path = $this->dir.'/copy.sqlite';
        DB::connection()->statement("VACUUM INTO '{$path}'");

        return $path;
    }

    private function integrity(string $path): string
    {
        return (new \PDO('sqlite:'.$path))->query('PRAGMA integrity_check')->fetchColumn();
    }
}
