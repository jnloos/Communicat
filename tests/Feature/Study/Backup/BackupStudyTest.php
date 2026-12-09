<?php

namespace Tests\Feature\Study\Backup;

use App\Models\StudyEvent;
use App\Services\Study\Backup\BackupFailed;
use App\Services\Study\Backup\BackupVerifier;
use App\Services\Study\Watch\AlertLevel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

    public function test_a_connection_that_is_not_sqlite_is_refused(): void
    {
        config(['database.default' => 'mysql']);

        try {
            $this->artisan('study:backup')->assertFailed();
        } finally {
            config(['database.default' => 'sqlite']);
        }

        // No event assertion: the default connection is switched, so the event write goes there too.
        $this->assertDirectoryDoesNotExist($this->dir);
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
