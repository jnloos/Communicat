<?php

namespace Tests\Feature\Backup;

use App\Notifications\BackupFailedNotification;
use App\Services\Backup\DatabaseBackup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

/**
 * Its own sqlite file, migrated per test, instead of RefreshDatabase: VACUUM cannot run inside the
 * test transaction, and RefreshDatabase without one leaves the shared in-memory database empty for
 * every later test in the process.
 */
class RunBackupTest extends TestCase
{
    private const CONNECTION = 'backup_test';

    private const WEBHOOK = 'https://discord.com/api/webhooks/1/secret';

    private string $dir;

    private string $database;

    private const DUMP = "-- MySQL dump\nCREATE TABLE `projects` (\n  `id` bigint\n);\nCREATE TABLE `messages` (\n  `id` bigint\n);\nCREATE TABLE `job_logs` (\n  `id` bigint\n);\n-- Dump completed on 2026-01-01\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = tempnam(sys_get_temp_dir(), 'backup-test-db-');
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

        $this->dir = sys_get_temp_dir().'/backup-test-'.uniqid();
        config(['backup.path' => $this->dir, 'backup.keep' => 48, 'services.discord.webhook_url' => null]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->dir));
    }

    public function test_it_writes_a_sound_copy_and_reports_path_and_size(): void
    {
        // One info line: expectsOutputToContain matches each expectation against a separate write.
        $this->assertSame(0, Artisan::call('backup:run'));
        $output = Artisan::output();
        $this->assertStringContainsString('backup-', $output);
        $this->assertStringContainsString('bytes', $output);

        $files = glob($this->dir.'/backup-*.sqlite');
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/backup-\d{4}-\d{2}-\d{2}-\d{6}\.sqlite$/', $files[0]);
        $this->assertSame('ok', $this->integrity($files[0]));
        $this->assertSame([], glob($this->dir.'/*.part'));
    }

    public function test_it_keeps_only_the_newest_copies_and_touches_no_other_file(): void
    {
        mkdir($this->dir, 0755, true);
        foreach (['2020-01-01-000001', '2020-01-02-000001', '2020-01-03-000001', '2020-01-04-000001'] as $stamp) {
            touch("{$this->dir}/backup-{$stamp}.sqlite");
        }
        touch("{$this->dir}/notes.txt");
        config(['backup.keep' => 3]);

        $this->artisan('backup:run')->assertSuccessful();

        $names = array_map('basename', glob($this->dir.'/*'));
        sort($names);
        $this->assertCount(4, $names); // 3 copies + notes.txt
        $this->assertContains('notes.txt', $names);
        $this->assertNotContains('backup-2020-01-01-000001.sqlite', $names);
        $this->assertNotContains('backup-2020-01-02-000001.sqlite', $names);
        $this->assertContains('backup-2020-01-04-000001.sqlite', $names);
    }

    public function test_a_failed_backup_leaves_older_copies_alone(): void
    {
        mkdir($this->dir, 0755, true);
        touch($this->dir.'/backup-2020-01-01-000001.sqlite');
        config(['backup.keep' => 1]);
        $this->asMysql();
        Process::fake(['*' => Process::result(output: 'partial', exitCode: 2)]);

        $this->artisan('backup:run')->assertFailed();

        $this->assertFileExists($this->dir.'/backup-2020-01-01-000001.sqlite');
    }

    public function test_a_connection_that_is_neither_sqlite_nor_mysql_is_refused(): void
    {
        config(['database.default' => 'pgsql']);

        try {
            $this->artisan('backup:run')->assertFailed();
        } finally {
            config(['database.default' => 'sqlite']);
        }

        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_mysql_runs_mysqldump_with_the_password_only_in_the_environment(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP)]);

        $this->assertSame(0, Artisan::call('backup:run'));

        Process::assertRan(function ($process) {
            $line = implode(' ', (array) $process->command);
            foreach (['--single-transaction', '--quick', '--routines', '--no-tablespaces', '--hex-blob', '--host=db.example', '--port=3307', '--user=backup_user', $this->database] as $part) {
                if (! str_contains($line, $part)) {
                    return false;
                }
            }

            return ! str_contains($line, 's3cret-pw') && ($process->environment['MYSQL_PWD'] ?? null) === 's3cret-pw';
        });
    }

    public function test_mysql_writes_a_gzip_that_holds_the_dump(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP)]);

        $this->assertSame(0, Artisan::call('backup:run'));

        $files = glob($this->dir.'/backup-*.sql.gz');
        $this->assertCount(1, $files);
        $this->assertMatchesRegularExpression('/backup-\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$/', $files[0]);
        $this->assertSame(self::DUMP, gzdecode(file_get_contents($files[0])));
        $this->assertSame([], glob($this->dir.'/backup-*.sqlite'));
        $this->assertSame([], glob($this->dir.'/*.part'));
    }

    public function test_mysql_with_a_non_zero_exit_fails_without_leaking_the_password(): void
    {
        $this->asMysql();
        config(['services.discord.webhook_url' => self::WEBHOOK]);
        Notification::fake();
        Process::fake(['*' => Process::result(output: 'partial', errorOutput: 'mysqldump: Got error: 1045 using s3cret-pw', exitCode: 2)]);

        $this->assertSame(1, Artisan::call('backup:run'));

        $this->assertSame([], glob($this->dir.'/*'));
        $this->assertStringContainsString('1045', Artisan::output());
        Notification::assertSentOnDemand(BackupFailedNotification::class, function (BackupFailedNotification $notification, array $channels, object $notifiable) {
            return $notifiable->routes['discord'] === self::WEBHOOK
                && str_contains($notification->reason, '1045')
                && ! str_contains($notification->reason, 's3cret-pw')
                && str_contains($notification->toDiscord($notifiable), 'Backup');
        });
    }

    public function test_a_failure_sends_nothing_without_a_webhook(): void
    {
        $this->asMysql();
        Notification::fake();
        Process::fake(['*' => Process::result(exitCode: 2)]);

        $this->artisan('backup:run')->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_a_failing_discord_is_logged_without_the_url(): void
    {
        $this->asMysql();
        config(['services.discord.webhook_url' => self::WEBHOOK]);
        Http::fake(['discord.com/*' => Http::response([], 500)]);
        Process::fake(['*' => Process::result(exitCode: 2)]);
        Log::spy();

        $this->artisan('backup:run')->assertFailed();

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => ! str_contains($message, 'secret'))->once();
    }

    public function test_a_failed_copy_leaves_no_part_file(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: 'partial', exitCode: 2)]);

        $this->artisan('backup:run')->assertFailed();

        $this->assertSame([], glob($this->dir.'/*'));
    }

    public function test_rotation_leaves_the_old_study_files_alone(): void
    {
        mkdir($this->dir, 0755, true);
        touch("{$this->dir}/study-2020-01-01-000001.sqlite");
        touch("{$this->dir}/backup-2020-01-01-000001.sqlite");
        touch("{$this->dir}/backup-2020-01-02-000001.sqlite");
        config(['backup.keep' => 1]);

        $this->artisan('backup:run')->assertSuccessful();

        $names = array_map('basename', glob($this->dir.'/*'));
        $this->assertContains('study-2020-01-01-000001.sqlite', $names);
        $this->assertNotContains('backup-2020-01-01-000001.sqlite', $names);
        $this->assertNotContains('backup-2020-01-02-000001.sqlite', $names);
        $this->assertCount(2, $names);
    }

    public function test_the_listing_is_newest_first_and_knows_only_backup_files(): void
    {
        mkdir($this->dir, 0755, true);
        file_put_contents("{$this->dir}/backup-2020-01-01-000001.sqlite", 'a');
        file_put_contents("{$this->dir}/backup-2020-01-02-000001.sql.gz", 'bb');
        touch("{$this->dir}/study-2020-01-03-000001.sqlite");
        touch("{$this->dir}/backup-2020-01-04-000001.sqlite.part");
        touch("{$this->dir}/backup-evil.sqlite");

        $list = DatabaseBackup::list();

        $this->assertSame(['backup-2020-01-02-000001.sql.gz', 'backup-2020-01-01-000001.sqlite'], array_column($list, 'name'));
        $this->assertSame([2, 1], array_column($list, 'bytes'));
    }

    public function test_find_serves_only_strict_names_of_existing_files(): void
    {
        mkdir($this->dir, 0755, true);
        touch("{$this->dir}/backup-2020-01-01-000001.sqlite");
        touch("{$this->dir}/study-2020-01-01-000001.sqlite");
        touch("{$this->dir}/other.txt");

        $this->assertSame("{$this->dir}/backup-2020-01-01-000001.sqlite", DatabaseBackup::find('backup-2020-01-01-000001.sqlite'));
        foreach (['backup-2020-01-02-000001.sqlite', 'study-2020-01-01-000001.sqlite', 'other.txt', '../x', 'backup-2020-01-01-000001.sqlite.part', '..'] as $name) {
            $this->assertNull(DatabaseBackup::find($name), $name);
        }
    }

    public function test_a_stale_part_file_of_a_killed_run_is_removed_but_a_fresh_one_stays(): void
    {
        mkdir($this->dir, 0755, true);
        touch("{$this->dir}/backup-2020-01-01-000001.sqlite.part", now()->subHours(3)->timestamp);
        touch("{$this->dir}/backup-2020-01-02-000001.sqlite.part", now()->subMinutes(5)->timestamp);

        $this->artisan('backup:run')->assertSuccessful();

        $this->assertFileDoesNotExist("{$this->dir}/backup-2020-01-01-000001.sqlite.part");
        $this->assertFileExists("{$this->dir}/backup-2020-01-02-000001.sqlite.part");
    }

    public function test_the_existing_file_is_named_when_two_backups_collide(): void
    {
        $this->travelTo('2026-03-04 05:06:07');
        mkdir($this->dir, 0755, true);
        touch("{$this->dir}/backup-2026-03-04-050607.sqlite");

        $this->assertSame(1, Artisan::call('backup:run'));

        $this->assertStringContainsString('backup-2026-03-04-050607.sqlite exists already', Artisan::output());
    }

    public function test_the_scheduler_runs_it_hourly_independent_of_study_mode(): void
    {
        $event = collect(Schedule::events())->first(fn ($event) => str_contains($event->command, 'backup:run'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt);

        config(['study.enabled' => false, 'backup.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));

        config(['backup.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_a_warning_on_stderr_does_not_fail_a_complete_dump(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP, errorOutput: 'mysqldump: [Warning] table error_log skipped nothing')]);

        $this->artisan('backup:run')->assertSuccessful();
    }

    public function test_rotation_counts_sqlite_and_gz_files_together(): void
    {
        $this->asMysql();
        Process::fake(['*' => Process::result(output: self::DUMP)]);
        mkdir($this->dir, 0755, true);
        touch("{$this->dir}/backup-2020-01-01-000001.sqlite");
        touch("{$this->dir}/backup-2020-01-02-000001.sql.gz");
        touch("{$this->dir}/backup-2020-01-03-000001.sql.gz");
        touch("{$this->dir}/notes.sql.gz");
        config(['backup.keep' => 2]);

        $this->artisan('backup:run')->assertSuccessful();

        $names = array_map('basename', glob($this->dir.'/*'));
        sort($names);
        $this->assertCount(3, $names); // 2 newest + notes.sql.gz
        $this->assertContains('notes.sql.gz', $names);
        $this->assertContains('backup-2020-01-03-000001.sql.gz', $names);
        $this->assertNotContains('backup-2020-01-01-000001.sqlite', $names);
        $this->assertNotContains('backup-2020-01-02-000001.sql.gz', $names);
    }

    /** The test database stays sqlite; only the driver the backup sees and the connection settings change. */
    private function asMysql(): void
    {
        config(['database.connections.'.self::CONNECTION.'.host' => 'db.example', 'database.connections.'.self::CONNECTION.'.port' => '3307',
            'database.connections.'.self::CONNECTION.'.username' => 'backup_user', 'database.connections.'.self::CONNECTION.'.password' => 's3cret-pw']);
        DB::purge(self::CONNECTION);
        $this->app->bind(DatabaseBackup::class, fn ($app) => new class extends DatabaseBackup
        {
            protected function driver(): string
            {
                return 'mysql';
            }
        });
    }

    private function integrity(string $path): string
    {
        return (new \PDO('sqlite:'.$path))->query('PRAGMA integrity_check')->fetchColumn();
    }
}
