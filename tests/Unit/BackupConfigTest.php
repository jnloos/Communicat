<?php

namespace Tests\Unit;

use Tests\TestCase;

/** config/backup.php is plain PHP: load it under controlled env values. */
class BackupConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['BACKUP_PATH', 'BACKUP_SCHEDULE', 'BACKUP_KEEP'] as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }

        parent::tearDown();
    }

    private function load(array $env): array
    {
        foreach ($env as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        return require base_path('config/backup.php');
    }

    public function test_a_relative_path_is_resolved_against_the_project_root(): void
    {
        $this->assertSame(base_path('var/backups'), $this->load(['BACKUP_PATH' => 'var/backups'])['path']);
    }

    public function test_an_absolute_path_stays_as_it_is(): void
    {
        $this->assertSame('/mnt/backups', $this->load(['BACKUP_PATH' => '/mnt/backups'])['path']);
    }

    public function test_the_default_path_is_under_storage(): void
    {
        $this->assertSame(storage_path('app/backups'), $this->load([])['path']);
    }

    public function test_keep_falls_back_to_48_when_empty(): void
    {
        $this->assertSame(48, $this->load(['BACKUP_KEEP' => ''])['keep']);
        $this->assertSame(5, $this->load(['BACKUP_KEEP' => '5'])['keep']);
    }

    public function test_the_schedule_override_is_honored(): void
    {
        $this->assertSame('*/15 * * * *', $this->load(['BACKUP_SCHEDULE' => '*/15 * * * *'])['schedule']);
    }

    public function test_an_empty_or_invalid_schedule_falls_back_to_hourly(): void
    {
        $this->assertSame('0 * * * *', $this->load(['BACKUP_SCHEDULE' => ''])['schedule']);
        $this->assertSame('0 * * * *', $this->load(['BACKUP_SCHEDULE' => 'not a cron'])['schedule']);
    }
}
