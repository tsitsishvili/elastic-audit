<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Server\McpServiceProvider;
use Tsitsishvili\ElasticAudit\Dashboard\Dashboard;
use Tsitsishvili\ElasticAudit\Database\DatabaseServiceProvider;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditServer;
use Tsitsishvili\ElasticAudit\Mcp\Tools\ExplainTraceTool;
use Tsitsishvili\ElasticAudit\Storage\AuditStores;
use Tsitsishvili\ElasticAudit\Tests\Support\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\TestCase;
use Tsitsishvili\ElasticAudit\Tests\Unit\Database\Concerns\UsesAuditDatabase;

/**
 * An application that installed only `tsitsishvili/audit-database`: the core and database providers, no Elasticsearch
 * package. One subsystem is switched to the database and the other keeps its default driver, which nothing provides.
 */
final class CoreAndDatabaseInstallTest extends TestCase
{
    use UsesAuditDatabase;

    private const GENERIC_ERROR = 'Failed to query the audit log store. Check the application log for details.';

    private const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Dashboard::auth(fn () => true);
        ElasticAuditMcp::auth(fn () => true);
    }

    protected function tearDown(): void
    {
        Dashboard::auth(null);
        ElasticAuditMcp::auth(null);

        parent::tearDown();
    }

    public function test_activity_on_the_database_and_http_on_its_default_driver(): void
    {
        config(['activity_logs.driver' => 'database']);
        $this->assertSame('elasticsearch', app(AuditStores::class)->driver(AuditStores::HTTP));
        app(AuditStores::class)->activity()->write(LogDataFactory::activity(['eventId' => 'act-db-1', 'action' => 'order.shipped']));
        Log::spy();

        foreach (['activity-logs.overview', 'activity-logs.logs.index'] as $route) {
            $this->get(route($route, [], false))->assertOk()->assertDontSee(self::GENERIC_ERROR);
        }

        $this->get(route('activity-logs.logs.index', [], false))->assertSee('order.shipped')->assertSee('act-db-1');
        $this->get(route('activity-logs.logs.show', 'act-db-1', false))->assertOk()->assertSee('order.shipped');

        foreach ([route('http-logs.overview', [], false), route('http-logs.logs.index', [], false), route('http-logs.logs.show', 'evt-1', false)] as $url) {
            $this->get($url)->assertOk()->assertSee('Storage error:')->assertSee(self::GENERIC_ERROR);
        }

        $this->assertUnknownDriverLogged('HTTP logs use the [elasticsearch] storage driver, which no installed package provides.');
    }

    public function test_http_on_the_database_and_activity_on_its_default_driver(): void
    {
        config(['http_logs.driver' => 'database']);
        $this->assertSame('elasticsearch', app(AuditStores::class)->driver(AuditStores::ACTIVITY));
        app(AuditStores::class)->http()->write(LogDataFactory::http(['eventId' => 'http-db-1', 'httpPath' => '/shipments']));
        Log::spy();

        foreach (['http-logs.overview', 'http-logs.logs.index'] as $route) {
            $this->get(route($route, [], false))->assertOk()->assertDontSee(self::GENERIC_ERROR);
        }

        $this->get(route('http-logs.logs.index', [], false))->assertSee('/shipments')->assertSee('http-db-1');
        $this->get(route('http-logs.logs.show', 'http-db-1', false))->assertOk()->assertSee('/shipments');

        foreach ([route('activity-logs.overview', [], false), route('activity-logs.logs.index', [], false), route('activity-logs.logs.show', 'evt-1', false)] as $url) {
            $this->get($url)->assertOk()->assertSee('Storage error:')->assertSee(self::GENERIC_ERROR);
        }

        $this->assertUnknownDriverLogged('Activity logs use the [elasticsearch] storage driver, which no installed package provides.');
    }

    public function test_explain_trace_reports_the_source_whose_driver_is_missing(): void
    {
        config(['activity_logs.driver' => 'database']);
        app(AuditStores::class)->activity()->write(LogDataFactory::activity(['eventId' => 'act-db-1', 'traceId' => self::TRACE_ID]));

        $this->explainTrace(self::TRACE_ID)
            ->assertOk()
            ->assertStructuredContentPaths(['found' => true, 'trace_id' => self::TRACE_ID, 'failed' => ['http']])
            ->assertSee('act-db-1');
    }

    public function test_explain_trace_by_request_id_reports_the_source_whose_driver_is_missing(): void
    {
        config(['http_logs.driver' => 'database']);
        app(AuditStores::class)->http()->write(LogDataFactory::http(['eventId' => 'http-db-1', 'requestId' => 'req-db', 'traceId' => null]));

        $this->explainTrace('req-db')
            ->assertOk()
            ->assertStructuredContentPaths(['found' => true, 'trace_id' => null, 'incomplete' => true, 'failed' => ['activity']])
            ->assertSee('http-db-1');
    }

    protected function getPackageProviders($app): array
    {
        return [ElasticAuditServiceProvider::class, DatabaseServiceProvider::class, McpServiceProvider::class];
    }

    private function explainTrace(string $id)
    {
        return ElasticAuditServer::actingAs((new User)->forceFill(['id' => 7]))->tool(ExplainTraceTool::class, ['id' => $id]);
    }

    private function assertUnknownDriverLogged(string $message): void
    {
        Log::shouldHaveReceived('error')
            ->withArgs(static fn (string $line, array $context): bool => ($context['error'] ?? null) === $message)
            ->atLeast()->once();
    }
}
