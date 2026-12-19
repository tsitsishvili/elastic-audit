<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tsitsishvili\ElasticAudit\Database\Support\EpochExpression;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * Runs on in-memory SQLite, or on the server that AUDIT_TEST_DB names (see UsesAuditDatabase).
 */
final class EpochExpressionTest extends TestCase
{
    use UsesAuditDatabase;

    public function test_whole_utc_seconds_whatever_the_session_time_zone(): void
    {
        $times = [
            '1970-01-01 00:00:00.000' => 0,
            '2026-12-16 10:59:59.700' => 1_797_418_799,
            '2026-03-29 01:30:00.000' => 1_774_747_800,
            '2038-01-19 03:14:08.000' => 2_147_483_648,
        ];

        foreach (array_keys($times) as $i => $time) {
            $this->audit()->table('audit_http_logs')->insert(['event_id' => "epoch-{$i}", 'occurred_at' => $time, 'document' => '{}']);
        }

        // The column holds UTC wall time, so a session in another zone must not shift it.
        match ($this->audit()->getDriverName()) {
            'mysql', 'mariadb' => $this->audit()->statement("SET time_zone = '+05:00'"),
            'pgsql'            => $this->audit()->statement("SET TIME ZONE 'Asia/Tbilisi'"),
            default            => null,
        };

        $epochs = $this->audit()->table('audit_http_logs')
            ->selectRaw(EpochExpression::for($this->audit(), 'occurred_at').' as epoch')
            ->orderBy('id')
            ->pluck('epoch')
            ->map(static fn (mixed $epoch): int => (int) $epoch)
            ->all();

        $this->assertSame(array_values($times), $epochs);
    }

    public function test_an_unsupported_database_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        EpochExpression::for(new SqlServerConnection(static fn () => null, 'audit', '', ['driver' => 'sqlsrv']), 'occurred_at');
    }

    private function audit(): Connection
    {
        /** @var Connection */
        return DB::connection($this->auditConnection);
    }
}
