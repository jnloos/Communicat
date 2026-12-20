<?php

namespace Tests\Unit\Discussion;

use App\Discussion\TransientFailure;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TransientFailureTest extends TestCase
{
    private static function queryException(string $message, array $errorInfo): QueryException
    {
        $pdo = new PDOException($message);
        $pdo->errorInfo = $errorInfo;

        return new QueryException('mysql', 'update x', [], $pdo);
    }

    public static function lockContention(): array
    {
        return [
            'mysql deadlock' => ['SQLSTATE[40001]: Serialization failure: 1213 Deadlock found', ['40001', 1213, 'Deadlock found']],
            'mysql lock wait timeout' => ['SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded', ['HY000', 1205, 'Lock wait timeout exceeded']],
            'sqlite file lock' => ['SQLSTATE[HY000]: General error: 5 database is locked', ['HY000', 5, 'database is locked']],
        ];
    }

    #[DataProvider('lockContention')]
    public function test_lock_contention_is_transient(string $message, array $errorInfo): void
    {
        $this->assertTrue(TransientFailure::is(self::queryException($message, $errorInfo)));
    }

    public function test_other_query_errors_are_not_transient(): void
    {
        $e = self::queryException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', ['23000', 1062, 'Duplicate entry']);

        $this->assertFalse(TransientFailure::is($e));
    }
}
