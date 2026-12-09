<?php

namespace Tests\Feature\Study\Progress;

use App\Services\Study\Progress\HostSize;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Mockery;
use PDO;
use Tests\TestCase;

class HostSizeTest extends TestCase
{
    public function test_the_free_disk_space_is_a_positive_number_of_bytes(): void
    {
        $free = (new HostSize)->freeBytes();

        $this->assertIsInt($free);
        $this->assertGreaterThan(0, $free);
    }

    public function test_sizes_read_in_the_largest_fitting_unit(): void
    {
        $this->assertSame('512 B', HostSize::human(512));
        $this->assertSame('3.0 MB', HostSize::human(3 * 1024 * 1024));
        $this->assertSame('1.5 GB', HostSize::human((int) (1.5 * 1024 ** 3)));
    }

    public function test_a_sqlite_database_is_the_size_of_its_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'study-db-');
        file_put_contents($file, str_repeat('x', 4096));

        try {
            $connection = new SQLiteConnection(new PDO('sqlite:'.$file), $file, '', ['driver' => 'sqlite']);

            $this->assertSame(4096, (new HostSize)->dbBytes($connection));
        } finally {
            @unlink($file);
        }
    }

    public function test_an_in_memory_sqlite_database_has_no_size(): void
    {
        $this->assertNull((new HostSize)->dbBytes(new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite'])));
    }

    /** The query itself needs a real MySQL (information_schema), which this suite has not: the connection is mocked, so only the SQL shape and the schema binding are pinned. */
    public function test_a_mysql_database_is_data_plus_index_length_of_the_current_schema(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('getDatabaseName')->andReturn('communicat');
        $connection->shouldReceive('selectOne')
            ->withArgs(fn (string $sql, array $bindings) => str_contains($sql, 'data_length + index_length')
                && str_contains($sql, 'information_schema.tables')
                && $bindings === ['communicat'])
            ->once()
            ->andReturn((object) ['bytes' => '123456']);

        $this->assertSame(123456, (new HostSize)->dbBytes($connection));
    }

    public function test_an_unknown_driver_has_no_size(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('pgsql');

        $this->assertNull((new HostSize)->dbBytes($connection));
    }
}
