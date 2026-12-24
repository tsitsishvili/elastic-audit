<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Http\Middleware\AuthenticateMcp;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class ElasticAuditOperationsCommandTest extends TestCase
{
    public function test_health_command_succeeds_when_cluster_and_aliases_are_available(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => true]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('is_write_index')
            ->doesntExpectOutputToContain('previous indexes')
            ->assertSuccessful();
    }

    public function test_health_reports_mcp_server_path(): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'auth.guards.sanctum' => ['driver' => 'session', 'provider' => 'users']]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit (auth guard: sanctum).')
            ->assertSuccessful();
    }

    /** @return array<string, array{string, string}> */
    public static function undefinedMcpGuardMiddleware(): array
    {
        return [
            'alias'                 => ['auth:api', 'api'],
            'second of two guards'  => ['auth:web,api', 'api'],
            'class with parameters' => [Authenticate::using('api'), 'api'],
            'package authenticator' => [AuthenticateMcp::class.':api', 'api'],
        ];
    }

    public function test_health_accepts_mcp_auth_middleware_with_the_default_guard(): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'elastic_audit_mcp.middleware' => ['auth', 'throttle:60,1']]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit (auth guard: web).')
            ->assertSuccessful();
    }

    public function test_health_notes_an_mcp_route_without_auth_middleware(): void
    {
        config(['elastic_audit_mcp.enabled' => true, 'elastic_audit_mcp.middleware' => ['throttle:60,1']]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('MCP: elastic_audit_mcp.middleware has no auth middleware, so only ElasticAuditMcp::auth() decides who gets in.')
            ->expectsOutputToContain('MCP: server registered at /mcp/elastic-audit.')
            ->assertSuccessful();
    }

    public function test_health_command_warns_when_credentials_use_plain_http(): void
    {
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);
        config([
            'log_elasticsearch.hosts'               => [['host' => 'es.internal', 'port' => 9200, 'scheme' => 'http']],
            'log_elasticsearch.basicAuthentication' => ['username' => 'logger', 'password' => 'x'],
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('plain HTTP')
            ->assertSuccessful();
    }

    public function test_health_command_warns_when_an_api_key_uses_plain_http(): void
    {
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);
        config([
            'log_elasticsearch.hosts'   => [['host' => 'es.internal', 'port' => 9200, 'scheme' => 'http']],
            'log_elasticsearch.api_key' => 'key-123',
        ]);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('plain HTTP')
            ->assertSuccessful();
    }

    public function test_health_command_treats_hosts_without_a_scheme_as_https(): void
    {
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);
        config([
            'log_elasticsearch.hosts'               => [['host' => 'es.internal', 'port' => 9200]],
            'log_elasticsearch.basicAuthentication' => ['username' => 'logger', 'password' => 'x'],
        ]);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('plain HTTP')
            ->assertSuccessful();
    }

    public function test_health_command_does_not_warn_about_plain_http_without_credentials(): void
    {
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);
        config(['log_elasticsearch.hosts' => [['host' => 'localhost', 'port' => 9200, 'scheme' => 'http']]]);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('plain HTTP')
            ->assertSuccessful();
    }

    public function test_health_command_fails_when_ca_bundle_is_unreadable(): void
    {
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);
        config(['log_elasticsearch.ssl.ca_bundle' => '/nonexistent/ca.pem']);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('ssl.ca_bundle')
            ->assertFailed();
    }

    public function test_health_command_notes_when_the_write_alias_still_lists_previous_indexes(): void
    {
        config(['http_logs.enabled' => false, 'activity_logs.enabled' => true]);

        $this->app->instance(LogElasticsearchClientInterface::class, $this->flaggedRolloverStateClient());

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain(
                'still lists previous indexes: '.config('activity_logs.index_alias').'-000001. '
                .'Run php artisan activity-logs:rollover to detach them.'
            )
            ->assertSuccessful();
    }

    public function test_health_command_notes_when_the_write_index_carries_an_explicit_write_flag(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => false]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getAlias(string $name): array
            {
                $baseName = str_ends_with($name, '_write') ? substr($name, 0, -6) : $name;

                return [
                    "{$baseName}-000001" => ['aliases' => [$name => ['is_write_index' => true]]],
                ];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('explicit is_write_index flag; the next rollover would leave the alias on it. Run php artisan http-logs:rollover to clear it.')
            ->assertSuccessful();
    }

    public function test_health_warns_but_passes_on_the_default_service_name(): void
    {
        config(['app.name' => 'Laravel']);
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('still the framework default')
            ->assertSuccessful();
    }

    public function test_health_does_not_warn_on_a_configured_service_name(): void
    {
        config(['app.name' => 'billing-api']);
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->doesntExpectOutputToContain('still the framework default')
            ->assertSuccessful();
    }

    public function test_health_json_emits_one_machine_readable_success_result(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => true]);
        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $status = Artisan::call('elastic-audit:health', ['--json' => true]);
        $result = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $status);
        $this->assertTrue($result['ok']);
        $this->assertNotEmpty($result['checks']);
        $this->assertContains('ok', array_column($result['checks'], 'status'));
    }

    public function test_health_json_preserves_failure_exit_code_and_error_check(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public function ping(): bool
            {
                return false;
            }
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $status = Artisan::call('elastic-audit:health', ['--json' => true]);
        $result = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $status);
        $this->assertFalse($result['ok']);
        // The core checks run first; the unreachable cluster ends the Elasticsearch checks.
        $this->assertSame('error', $result['checks'][array_key_last($result['checks'])]['status']);
    }

    public function test_health_fails_when_write_index_mapping_is_incompatible(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => false]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getMapping(string $index): array
            {
                $mapping                                                      = parent::getMapping($index);
                $mapping[$index]['mappings']['properties']['user_id']['type'] = 'long';

                return $mapping;
            }
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('properties.user_id.type expected "keyword"')
            ->assertFailed();
    }

    public function test_health_fails_when_index_template_mapping_is_incompatible(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => false]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getIndexTemplate(string $name): array
            {
                $template                                                                                                   = parent::getIndexTemplate($name);
                $template['index_templates'][0]['index_template']['template']['mappings']['properties']['event_id']['type'] = 'text';

                return $template;
            }
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('properties.event_id.type expected "keyword"')
            ->assertFailed();
    }

    public function test_health_accepts_structurally_compatible_mapping_without_schema_metadata(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => false]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getMapping(string $index): array
            {
                $mapping = parent::getMapping($index);
                unset($mapping[$index]['mappings']['_meta']);

                return $mapping;
            }

            public function getIndexTemplate(string $name): array
            {
                $template = parent::getIndexTemplate($name);
                unset($template['index_templates'][0]['index_template']['template']['mappings']['_meta']);

                return $template;
            }
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('has no Elastic Audit schema metadata; structural mapping is compatible')
            ->assertSuccessful();
    }

    public function test_health_fails_when_schema_metadata_is_incompatible(): void
    {
        config(['http_logs.enabled' => true, 'activity_logs.enabled' => false]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getMapping(string $index): array
            {
                $mapping                                                                 = parent::getMapping($index);
                $mapping[$index]['mappings']['_meta']['elastic_audit']['schema_version'] = 99;

                return $mapping;
            }
        };
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('schema metadata is incompatible')
            ->assertFailed();
    }

    /** @return array<string, array{string, string, int, string}> */
    public static function writeIndexesFromBeforeTheSource(): array
    {
        return [
            'HTTP logs'     => ['http_logs', 'HTTP logs', 5, 'http-logs:create-index'],
            'activity logs' => ['activity_logs', 'Activity logs', 4, 'activity-logs:create-index'],
        ];
    }

    #[DataProvider('writeIndexesFromBeforeTheSource')]
    public function test_health_names_the_create_index_command_when_the_write_index_predates_the_source(
        string $subsystem,
        string $label,
        int $previousVersion,
        string $command,
    ): void {
        $this->useWriteIndexSchema($subsystem, $previousVersion, withSource: false);

        $exitCode = Artisan::call('elastic-audit:health');
        $output   = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertMatchesRegularExpression(
            "/{$label}: write index \\S+ mapping is incompatible: mappings\.properties\.source missing\. Run php artisan {$command} /",
            $output,
        );
    }

    #[DataProvider('writeIndexesFromBeforeTheSource')]
    public function test_health_names_the_create_index_command_when_only_the_schema_version_is_behind(
        string $subsystem,
        string $label,
        int $previousVersion,
        string $command,
    ): void {
        $this->useWriteIndexSchema($subsystem, $previousVersion, withSource: true);

        $exitCode = Artisan::call('elastic-audit:health');
        $output   = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertMatchesRegularExpression(
            "/{$label}: write index \\S+ schema metadata is incompatible .+ Run php artisan {$command} /",
            $output,
        );
    }

    public function test_health_does_not_suggest_create_index_when_the_write_index_is_ahead_of_the_package(): void
    {
        // Creating an index from here would put the older mapping back under the newer processes.
        $this->useWriteIndexSchema('http_logs', 99, withSource: true);

        $exitCode = Artisan::call('elastic-audit:health');
        $output   = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('schema metadata is incompatible', $output);
        $this->assertStringNotContainsString('create-index', $output);
    }

    public function test_health_does_not_suggest_create_index_when_a_newer_write_index_also_differs_in_structure(): void
    {
        $this->useWriteIndexSchema('http_logs', 99, withSource: false);

        $exitCode = Artisan::call('elastic-audit:health');
        $output   = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mapping is incompatible: mappings.properties.source missing.', $output);
        $this->assertStringNotContainsString('create-index', $output);
    }

    #[DataProvider('writeIndexesFromBeforeTheSource')]
    public function test_health_names_the_create_index_command_when_the_index_template_predates_the_source(
        string $subsystem,
        string $label,
        int $previousVersion,
        string $command,
    ): void {
        config([
            'http_logs.enabled'     => $subsystem === 'http_logs',
            'activity_logs.enabled' => $subsystem === 'activity_logs',
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new class($previousVersion) extends FakeLogElasticsearchClient
        {
            public function __construct(private readonly int $version) {}

            public function getIndexTemplate(string $name): array
            {
                $template = parent::getIndexTemplate($name);
                $mappings = &$template['index_templates'][0]['index_template']['template']['mappings'];

                $mappings['_meta']['elastic_audit']['schema_version'] = $this->version;
                unset($mappings['properties']['source']);

                return $template;
            }
        });

        $exitCode = Artisan::call('elastic-audit:health');
        $output   = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertMatchesRegularExpression(
            "/{$label}: index template \\S+ mapping is incompatible: mappings\.properties\.source missing\. Run php artisan {$command} /",
            $output,
        );
    }

    /** @return array<string, array{string, string}> */
    public static function performanceCreateIndexCommands(): array
    {
        return [
            'metrics'  => ['Metrics', 'elastic-audit:metrics:create-index'],
            'profiles' => ['Profiles', 'elastic-audit:profiles:create-index'],
        ];
    }

    #[DataProvider('performanceCreateIndexCommands')]
    public function test_health_names_the_create_index_command_of_a_stale_performance_write_index(string $label, string $command): void
    {
        config([
            'http_logs.enabled'                      => false,
            'activity_logs.enabled'                  => false,
            'elastic_audit_metrics.enabled'          => true,
            'elastic_audit_metrics.profiles.enabled' => true,
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new class extends FakeLogElasticsearchClient
        {
            public function getMapping(string $index): array
            {
                $mapping = parent::getMapping($index);
                unset($mapping[$index]['mappings']['properties']['service']);

                return $mapping;
            }
        });

        $exitCode = Artisan::call('elastic-audit:health');
        $output   = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertMatchesRegularExpression(
            "/{$label}: write index \\S+ mapping is incompatible: mappings\.properties\.service missing\. Run php artisan {$command} /",
            $output,
        );
    }

    public function test_health_remains_compatible_with_custom_clients_that_do_not_support_schema_inspection(): void
    {
        config(['http_logs.enabled' => false, 'activity_logs.enabled' => true]);

        $client = $this->createStub(LogElasticsearchClientInterface::class);
        $client->method('ping')->willReturn(true);
        $client->method('existsAlias')->willReturn(true);
        $client->method('getAlias')->willReturnCallback(static function (string $name): array {
            $baseName = str_ends_with($name, '_write') ? substr($name, 0, -6) : $name;

            return [
                "{$baseName}-000001" => [
                    'aliases' => [$name => ['is_write_index' => true]],
                ],
            ];
        });

        $this->app->instance(LogElasticsearchClientInterface::class, $client);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('schema inspection unavailable for the custom Elasticsearch client')
            ->assertSuccessful();
    }

    public function test_health_command_fails_when_cluster_is_unreachable(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public function ping(): bool
            {
                return false;
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')->assertFailed();
    }

    public function test_health_all_checks_disabled_http_aliases_without_validating_unused_http_options(): void
    {
        config([
            'http_logs.enabled'                => false,
            'http_logs.enums.provider'         => null,
            'http_logs.enums.event_type'       => null,
            'http_logs.enums.entity_type'      => null,
            'http_logs.queue'                  => '',
            'http_logs.job.tries'              => 0,
            'http_logs.retention_days'         => 0,
            'http_logs.sample_rate'            => 2,
            'http_logs.body_preview_bytes'     => 200,
            'http_logs.body_max_bytes'         => 100,
            'http_logs.body_capture_max_bytes' => 50,
        ]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            /** @var list<string> */
            public array $checkedAliases = [];

            public function existsAlias(string $name): bool
            {
                $this->checkedAliases[] = $name;

                return parent::existsAlias($name);
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health --all')
            ->expectsOutputToContain('HTTP logs: disabled; checking aliases because --all was supplied.')
            ->assertSuccessful();

        $this->assertContains(config('http_logs.index_alias'), $fake->checkedAliases);
        $this->assertContains(config('http_logs.index_alias_write'), $fake->checkedAliases);
    }

    public function test_health_command_fails_when_retention_is_outside_mapping_range(): void
    {
        config([
            'activity_logs.enabled'        => true,
            'activity_logs.retention_days' => 0,
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Activity logs: retention_days must be an integer between 1 and 32767.')
            ->assertFailed();
    }

    public function test_health_command_fails_when_alias_config_is_invalid(): void
    {
        config([
            'activity_logs.enabled'           => true,
            'activity_logs.index_alias'       => 'same_alias',
            'activity_logs.index_alias_write' => 'same_alias',
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Activity logs: read and write aliases must be different.')
            ->assertFailed();
    }

    public function test_health_command_fails_when_alias_contains_invalid_index_characters(): void
    {
        config([
            'activity_logs.enabled'     => true,
            'activity_logs.index_alias' => 'Example App activity',
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('Activity logs: read alias [Example App activity] is invalid')
            ->assertFailed();
    }

    public function test_health_command_fails_when_sole_write_alias_index_is_explicitly_non_writable(): void
    {
        config(['activity_logs.enabled' => true]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getAlias(string $name): array
            {
                $baseName = str_ends_with($name, '_write') ? substr($name, 0, -6) : $name;

                return [
                    "{$baseName}-000001" => [
                        'aliases' => [$name => ['is_write_index' => false]],
                    ],
                ];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('must resolve to exactly one writable index')
            ->assertFailed();
    }

    public function test_health_command_accepts_an_implicit_single_write_index(): void
    {
        config(['http_logs.enabled' => false, 'activity_logs.enabled' => true]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getAlias(string $name): array
            {
                $baseName = str_ends_with($name, '_write') ? substr($name, 0, -6) : $name;

                return [
                    "{$baseName}-000001" => [
                        'aliases' => [$name => []],
                    ],
                ];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')->assertSuccessful();
    }

    public function test_health_command_fails_when_current_write_index_is_absent_from_read_alias(): void
    {
        config([
            'http_logs.enabled'     => false,
            'activity_logs.enabled' => true,
        ]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getAlias(string $name): array
            {
                $index = str_ends_with($name, '_write') ? 'activity-000002' : 'activity-000001';

                return [
                    $index => [
                        'aliases' => [$name => ['is_write_index' => true]],
                    ],
                ];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('is missing from read alias')
            ->assertFailed();
    }

    public function test_health_command_fails_when_lifecycle_delete_phase_is_missing(): void
    {
        config([
            'log_elasticsearch.lifecycle.enabled'      => true,
            'log_elasticsearch.lifecycle.delete_after' => null,
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('lifecycle.delete_after is empty')
            ->assertFailed();
    }

    public function test_health_command_accepts_permanent_retention_when_index_deletion_is_disabled(): void
    {
        config([
            'activity_logs.retain_forever'               => true,
            'log_elasticsearch.lifecycle.enabled'        => true,
            'log_elasticsearch.lifecycle.delete_enabled' => false,
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('default document retention is forever')
            ->expectsOutputToContain('rolled-over indexes are retained forever')
            ->assertSuccessful();
    }

    public function test_health_command_rejects_permanent_default_while_index_deletion_is_enabled(): void
    {
        config([
            'activity_logs.retain_forever'               => true,
            'log_elasticsearch.lifecycle.enabled'        => true,
            'log_elasticsearch.lifecycle.delete_enabled' => true,
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:health')
            ->expectsOutputToContain('cannot guarantee permanent storage')
            ->assertFailed();
    }

    public function test_lifecycle_policy_command_puts_configured_policy(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public ?string $policyName = null;

            public array $policy = [];

            public function putLifecyclePolicy(string $name, array $policy): void
            {
                $this->policyName = $name;
                $this->policy     = $policy;
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:lifecycle-policy')->assertSuccessful();

        $this->assertSame(config('log_elasticsearch.lifecycle.policy_name'), $fake->policyName);
        $this->assertArrayHasKey('phases', $fake->policy);
        $this->assertArrayHasKey('delete', $fake->policy['phases']);
    }

    public function test_lifecycle_policy_command_fails_when_enabled_delete_phase_has_no_age(): void
    {
        config([
            'log_elasticsearch.lifecycle.delete_enabled' => true,
            'log_elasticsearch.lifecycle.delete_after'   => null,
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new FakeLogElasticsearchClient);

        $this->artisan('elastic-audit:lifecycle-policy')
            ->expectsOutputToContain('delete_after must be a non-empty string')
            ->assertFailed();
    }

    public function test_lifecycle_policy_omits_delete_phase_when_index_deletion_is_disabled(): void
    {
        config(['log_elasticsearch.lifecycle.delete_enabled' => false]);

        $fake = new class extends FakeLogElasticsearchClient
        {
            public array $policy = [];

            public function putLifecyclePolicy(string $name, array $policy): void
            {
                $this->policy = $policy;
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:lifecycle-policy')->assertSuccessful();

        $this->assertArrayHasKey('hot', $fake->policy['phases']);
        $this->assertArrayNotHasKey('delete', $fake->policy['phases']);
    }

    public function test_http_rollover_command_uses_write_alias_and_conditions(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public ?string $alias = null;

            public array $conditions = [];

            public ?string $newIndex = 'unset';

            public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
            {
                $this->alias      = $alias;
                $this->conditions = $conditions;
                $this->newIndex   = $newIndex;

                return ['rolled_over' => true];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('http-logs:rollover')->assertSuccessful();

        $this->assertSame(config('http_logs.index_alias_write'), $fake->alias);
        $this->assertArrayHasKey('max_age', $fake->conditions);
        $this->assertNull($fake->newIndex);
    }

    public function test_http_rollover_command_explicitly_names_next_index_for_legacy_write_index(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public ?string $newIndex = null;

            public function getAlias(string $name): array
            {
                return [
                    'app_http_logs_20260627_084222' => [
                        'aliases' => [
                            $name => ['is_write_index' => true],
                        ],
                    ],
                ];
            }

            public function existsIndex(string $index): bool
            {
                return false;
            }

            public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
            {
                $this->newIndex = $newIndex;

                return ['rolled_over' => true];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('http-logs:rollover')->assertSuccessful();

        $this->assertSame(config('http_logs.index_alias').'-000001', $fake->newIndex);
    }

    #[DataProvider('rolloverCommands')]
    public function test_rollover_command_detaches_the_write_alias_from_previous_indexes(string $command, string $configKey): void
    {
        $readAlias  = config("{$configKey}.index_alias");
        $writeAlias = config("{$configKey}.index_alias_write");

        $fake = $this->flaggedRolloverStateClient();

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan($command)
            ->expectsOutputToContain("{$readAlias}-000001")
            ->assertSuccessful();

        $this->assertSame([[
            ['remove' => ['index' => "{$readAlias}-000001", 'alias' => $writeAlias]],
            ['add' => ['index' => "{$readAlias}-000002", 'alias' => $writeAlias]],
        ]], $fake->aliasActions);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function rolloverCommands(): array
    {
        return [
            'http logs'     => ['http-logs:rollover', 'http_logs'],
            'activity logs' => ['activity-logs:rollover', 'activity_logs'],
            'metrics'       => ['elastic-audit:metrics:rollover', 'elastic_audit_metrics'],
            'profiles'      => ['elastic-audit:profiles:rollover', 'elastic_audit_metrics.profiles'],
        ];
    }

    public function test_rollover_command_cleans_up_even_when_rollover_conditions_are_not_met(): void
    {
        $fake = $this->flaggedRolloverStateClient(rolledOver: false);

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('http-logs:rollover')
            ->expectsOutputToContain('Rollover conditions were not met')
            ->assertSuccessful();

        $this->assertCount(1, $fake->aliasActions);
    }

    public function test_rollover_command_leaves_a_normalized_write_alias_alone(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public array $aliasActions = [];

            public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
            {
                return ['rolled_over' => true];
            }

            public function updateAliases(array $actions): void
            {
                $this->aliasActions[] = $actions;
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('http-logs:rollover')->assertSuccessful();

        $this->assertSame([], $fake->aliasActions);
    }

    public function test_rollover_command_fails_when_the_alias_cleanup_fails(): void
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public function getAlias(string $name): array
            {
                $baseName = str_ends_with($name, '_write') ? substr($name, 0, -6) : $name;

                return [
                    "{$baseName}-000001" => ['aliases' => [$name => ['is_write_index' => true]]],
                ];
            }

            public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
            {
                return ['rolled_over' => false];
            }

            public function updateAliases(array $actions): void
            {
                throw new RuntimeException('cluster busy');
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('http-logs:rollover')
            ->expectsOutputToContain('cluster busy')
            ->assertFailed();
    }

    /**
     * A client whose write alias is in the state Elasticsearch leaves behind
     * after rolling over an alias that carried an explicit is_write_index flag.
     */
    private function flaggedRolloverStateClient(bool $rolledOver = true): FakeLogElasticsearchClient
    {
        return new class($rolledOver) extends FakeLogElasticsearchClient
        {
            public array $aliasActions = [];

            public function __construct(private readonly bool $rolledOver) {}

            public function getAlias(string $name): array
            {
                $isWrite  = str_ends_with($name, '_write');
                $baseName = $isWrite ? substr($name, 0, -6) : $name;

                return [
                    "{$baseName}-000001" => ['aliases' => [$name => $isWrite ? ['is_write_index' => false] : []]],
                    "{$baseName}-000002" => ['aliases' => [$name => $isWrite ? ['is_write_index' => true] : []]],
                ];
            }

            public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
            {
                return ['rolled_over' => $this->rolledOver];
            }

            public function updateAliases(array $actions): void
            {
                $this->aliasActions[] = $actions;
            }
        };
    }

    /**
     * Enables only $subsystem, on a write index of the given schema version. Its template is current.
     */
    private function useWriteIndexSchema(string $subsystem, int $version, bool $withSource): void
    {
        config([
            'http_logs.enabled'     => $subsystem === 'http_logs',
            'activity_logs.enabled' => $subsystem === 'activity_logs',
        ]);

        $this->app->instance(LogElasticsearchClientInterface::class, new class($version, $withSource) extends FakeLogElasticsearchClient
        {
            public function __construct(private readonly int $version, private readonly bool $withSource) {}

            public function getMapping(string $index): array
            {
                $mapping = parent::getMapping($index);

                $mapping[$index]['mappings']['_meta']['elastic_audit']['schema_version'] = $this->version;

                if (! $this->withSource) {
                    unset($mapping[$index]['mappings']['properties']['source']);
                }

                return $mapping;
            }
        });
    }
}
