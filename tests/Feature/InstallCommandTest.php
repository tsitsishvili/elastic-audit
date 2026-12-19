<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use ReflectionProperty;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Database\DatabaseInstaller;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\ElasticsearchInstaller;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\Fixtures\FakeLogElasticsearchClient;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

class InstallCommandTest extends TestCase
{
    private const CHECKLIST = 'Which features do you want to set up?';

    private const FEATURE_CHOICES = [
        'activity' => 'Activity logs   model changes and who made them',
        'http'     => 'HTTP logs       outgoing calls and incoming callbacks',
        'metrics'  => 'Performance     requests, queries, jobs (APM)',
        'profiles' => 'PHP profiles    part of Performance; needs Excimer or XHProf',
        'mcp'      => 'MCP server      ask Claude/ChatGPT; needs laravel/mcp',
    ];

    private const ACTIVITY_STORAGE = 'Where should activity logs be stored?';

    private const HTTP_STORAGE = 'Where should HTTP logs be stored?';

    private const STORAGE_CHOICES = ['elasticsearch' => 'Elasticsearch', 'database' => 'Database'];

    private const MIGRATE = 'Run php artisan migrate now?';

    private const LOGIN = 'How does the app log in to Elasticsearch?';

    private const LOGIN_CHOICES = ['No login', 'Username and password', 'API key'];

    private const CONFIRM = 'Create the lifecycle policy and %s on https://es.test:9201?';

    private string $directory;

    /** @var array{0: ?string, 1: ?string}|null The server and env APP_CONFIG_CACHE from before a test changed it. */
    private ?array $configCacheEnv = null;

    protected function tearDown(): void
    {
        if ($this->configCacheEnv !== null) {
            [$server, $env] = $this->configCacheEnv;
            unset($_SERVER['APP_CONFIG_CACHE'], $_ENV['APP_CONFIG_CACHE']);

            if ($server !== null) {
                $_SERVER['APP_CONFIG_CACHE'] = $server;
            }

            if ($env !== null) {
                $_ENV['APP_CONFIG_CACHE'] = $env;
            }
        }

        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_non_interactive_run_without_flags_fails(): void
    {
        $this->assertStringStartsWith($this->directory.'/', config_path());

        $this->artisan('elastic-audit:install', ['--no-interaction' => true])
            ->expectsOutput('Pick features with --all or --activity/--http/--metrics/--profiles/--mcp.')
            ->assertExitCode(1);

        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
    }

    public function test_flags_publish_only_the_chosen_features(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->assertSuccessful();

        $this->assertFileExists(config_path('log_elasticsearch.php'));
        $this->assertFileExists(config_path('http_logs.php'));
        $this->assertFileExists(app_path('Enums/ElasticAudit/Provider.php'));
        $this->assertDirectoryExists(public_path('vendor/elastic-audit'));
        $this->assertFileDoesNotExist(config_path('activity_logs.php'));
        $this->assertFileDoesNotExist(config_path('elastic_audit_metrics.php'));
        $this->assertFileDoesNotExist(config_path('elastic_audit_mcp.php'));
        $this->assertFileDoesNotExist(config_path('audit_database.php'));
        $this->assertDirectoryDoesNotExist(database_path('migrations'));

        $env = $this->env('.env');
        $this->assertSame('true', $env['HTTP_LOGS_ENABLED']);
        $this->assertSame('elasticsearch', $env['HTTP_LOGS_DRIVER']);
        $this->assertArrayNotHasKey('ACTIVITY_LOGS_ENABLED', $env);
        $this->assertArrayNotHasKey('ACTIVITY_LOGS_DRIVER', $env);
    }

    public function test_fresh_http_config_points_at_the_published_enums(): void
    {
        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->assertSuccessful();

        $config = require config_path('http_logs.php');

        $this->assertSame('App\Enums\ElasticAudit\Provider', $config['enums']['provider']);
        $this->assertSame('App\Enums\ElasticAudit\EventType', $config['enums']['event_type']);
        $this->assertSame('App\Enums\ElasticAudit\EntityType', $config['enums']['entity_type']);
        $this->assertSame('none', $config['enums']['entity_type_default']);
    }

    public function test_rerun_keeps_existing_config_files(): void
    {
        mkdir(config_path());
        $custom = "<?php return ['custom' => true, 'enums' => ['provider' => null]];";
        file_put_contents(config_path('http_logs.php'), $custom);

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('Kept '.config_path('http_logs.php'))
            ->expectsOutputToContain('Published '.config_path('log_elasticsearch.php'))
            ->assertSuccessful();

        $this->assertSame($custom, file_get_contents(config_path('http_logs.php')));
    }

    public function test_checklist_writes_every_switch(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--no-elasticsearch' => true])
            ->expectsChoice(self::CHECKLIST, ['http', 'mcp'], self::FEATURE_CHOICES)
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('false', $env['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('true', $env['HTTP_LOGS_ENABLED']);
        $this->assertSame('false', $env['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertSame('false', $env['ELASTIC_AUDIT_PROFILES_ENABLED']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_MCP_ENABLED']);
    }

    public function test_enabled_features_reflect_current_switches(): void
    {
        config([
            'activity_logs.enabled'                  => true,
            'http_logs.enabled'                      => true,
            'elastic_audit_metrics.enabled'          => false,
            'elastic_audit_metrics.profiles.enabled' => true,
            'elastic_audit_mcp.enabled'              => false,
        ]);
        $command = $this->app->make(InstallCommand::class);

        $this->assertSame(['activity', 'http'], $command->enabledFeatures());

        config(['elastic_audit_metrics.enabled' => true]);

        $this->assertSame(['activity', 'http', 'metrics', 'profiles'], $command->enabledFeatures());
    }

    public function test_profiles_flag_adds_performance(): void
    {
        $this->skipWithoutEnvWriter();

        $this->artisan('elastic-audit:install', ['--profiles' => true, '--no-elasticsearch' => true])
            ->expectsOutputToContain('Performance was added')
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('true', $env['ELASTIC_AUDIT_METRICS_ENABLED']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_PROFILES_ENABLED']);
        $this->assertFileExists(config_path('elastic_audit_metrics.php'));
    }

    public function test_connection_is_asked_when_host_is_empty(): void
    {
        $this->skipWithoutEnvWriter();
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\nLOG_ELASTICSEARCH_HOST=\n");
        $fake = new FakeLogElasticsearchClient;
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->answerConnectionQuestions()->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('es.internal', $env['LOG_ELASTICSEARCH_HOST']);
        $this->assertSame('9201', $env['LOG_ELASTICSEARCH_PORT']);
        $this->assertSame('https', $env['LOG_ELASTICSEARCH_SCHEME']);
        $this->assertSame('elastic', $env['LOG_ELASTICSEARCH_USERNAME']);
        $this->assertSame('p@ss w#rd', $env['LOG_ELASTICSEARCH_PASSWORD']);
        $this->assertSame('es.internal', config('log_elasticsearch.hosts.0.host'));
        $this->assertNotSame($fake, $this->app->make(LogElasticsearchClientInterface::class));
    }

    public function test_connection_fills_empty_quoted_keys_and_keeps_set_ones(): void
    {
        $this->skipWithoutEnvWriter();
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\nLOG_ELASTICSEARCH_HOST=\"\"\nLOG_ELASTICSEARCH_PORT=9200\n");

        $this->answerConnectionQuestions()->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('es.internal', $env['LOG_ELASTICSEARCH_HOST']);
        $this->assertSame('9200', $env['LOG_ELASTICSEARCH_PORT']);
    }

    public function test_connection_is_not_asked_when_host_is_set(): void
    {
        $fake = new FakeLogElasticsearchClient;
        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        $this->artisan('elastic-audit:install', ['--no-elasticsearch' => true])
            ->expectsChoice(self::CHECKLIST, ['activity'], self::FEATURE_CHOICES)
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->assertSuccessful();

        $this->assertSame($fake, $this->app->make(LogElasticsearchClientInterface::class));
    }

    public function test_env_example_gets_keys_without_secrets(): void
    {
        $this->skipWithoutEnvWriter();
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\nLOG_ELASTICSEARCH_HOST=\n");
        file_put_contents($this->directory.'/.env.example', "APP_NAME=Example\nLOG_ELASTICSEARCH_PORT=9200\n");

        $this->answerConnectionQuestions()->assertSuccessful();

        $example = $this->env('.env.example');
        $this->assertSame('es.internal', $example['LOG_ELASTICSEARCH_HOST']);
        $this->assertSame('', $example['LOG_ELASTICSEARCH_PASSWORD']);
        $this->assertSame('true', $example['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('Example', $example['APP_NAME']);
        $this->assertSame('9200', $example['LOG_ELASTICSEARCH_PORT']);
        $this->assertStringNotContainsString('p@ss', (string) file_get_contents($this->directory.'/.env.example'));
    }

    public function test_missing_env_prints_the_lines(): void
    {
        unlink($this->directory.'/.env');

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true, '--no-interaction' => true])
            ->expectsOutputToContain('HTTP_LOGS_ENABLED=true')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($this->directory.'/.env');
    }

    public function test_malformed_env_is_left_alone_and_the_lines_are_printed(): void
    {
        // phpdotenv below 5.8 skips an unterminated quote, but every version rejects a name with a space.
        file_put_contents($this->directory.'/.env', "APP NAME=x\n");

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('could not be parsed')
            ->expectsOutputToContain('HTTP_LOGS_ENABLED=true')
            ->assertSuccessful();

        $this->assertSame("APP NAME=x\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_default_app_name_warns(): void
    {
        config(['app.name' => 'Laravel']);

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true, '--no-interaction' => true])
            ->expectsOutputToContain('grouped by app name')
            ->assertExitCode(0);
    }

    public function test_creates_policy_and_missing_indexes_then_runs_health(): void
    {
        $fake = $this->fakeCluster();

        $this->artisan('elastic-audit:install', ['--activity' => true, '--http' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Elasticsearch cluster reachable.')
            ->assertExitCode(0);

        $this->assertSame(1, $fake->policies);
        $this->assertSame([
            config('activity_logs.index_alias').'-000001',
            config('http_logs.index_alias').'-000001',
        ], $fake->created);
        $this->assertSame(2, $fake->pings);
    }

    public function test_existing_write_alias_is_not_rolled_over(): void
    {
        $fake          = $this->fakeCluster();
        $fake->aliases = [config('activity_logs.index_alias_write')];

        $this->artisan('elastic-audit:install', ['--activity' => true, '--http' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsChoice(self::HTTP_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsConfirmation(sprintf(self::CONFIRM, '1 index'), 'yes')
            ->expectsOutputToContain('php artisan activity-logs:rollover')
            ->assertExitCode(0);

        $this->assertSame([config('http_logs.index_alias').'-000001'], $fake->created);
        $this->assertSame([], $fake->rolledOver);
    }

    public function test_declining_the_confirmation_skips_with_commands_printed(): void
    {
        $fake = $this->fakeCluster();

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsConfirmation(sprintf(self::CONFIRM, '1 index'), 'no')
            ->expectsOutputToContain('php artisan elastic-audit:lifecycle-policy')
            ->expectsOutputToContain('php artisan activity-logs:create-index')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->assertExitCode(0);

        $this->assertSame(0, $fake->policies);
        $this->assertSame([], $fake->created);
    }

    public function test_unreachable_cluster_skips_with_commands_printed(): void
    {
        $fake            = $this->fakeCluster();
        $fake->reachable = false;

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('https://es.test:9201')
            ->expectsOutputToContain('php artisan activity-logs:create-index')
            ->assertExitCode(0);

        $this->assertSame(1, $fake->pings);
        $this->assertSame(0, $fake->policies);
        $this->assertSame([], $fake->created);
    }

    public function test_no_elasticsearch_flag_skips(): void
    {
        $this->bindUntouchableClient();

        $this->artisan('elastic-audit:install', ['--activity' => true, '--metrics' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('php artisan elastic-audit:lifecycle-policy')
            ->expectsOutputToContain('php artisan activity-logs:create-index')
            ->expectsOutputToContain('php artisan elastic-audit:metrics:create-index')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->doesntExpectOutputToContain('http-logs:create-index')
            ->assertExitCode(0);
    }

    public function test_cached_config_skips(): void
    {
        $this->configCacheEnv = [$_SERVER['APP_CONFIG_CACHE'] ?? null, $_ENV['APP_CONFIG_CACHE'] ?? null];
        file_put_contents($this->directory.'/config-cache.php', '<?php return [];');
        $_SERVER['APP_CONFIG_CACHE'] = $_ENV['APP_CONFIG_CACHE'] = $this->directory.'/config-cache.php';
        // Newer Laravel memoises the check at boot; forgetting it makes the next call look for the file.
        $this->app->forgetInstance('config_loaded_from_cache');
        $this->assertTrue($this->app->configurationIsCached());
        $this->bindUntouchableClient();

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('config:clear')
            ->expectsOutputToContain('php artisan activity-logs:create-index')
            ->assertExitCode(0);
    }

    public function test_failed_index_step_stops_the_rest(): void
    {
        $fake          = $this->fakeCluster();
        $fake->failing = config('activity_logs.index_alias');

        $this->artisan('elastic-audit:install', ['--activity' => true, '--http' => true, '--no-interaction' => true])
            ->expectsOutputToContain('php artisan http-logs:create-index')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->assertExitCode(1);

        $this->assertSame(1, $fake->policies);
        $this->assertSame([], $fake->created);
        $this->assertSame(1, $fake->pings, 'health must not run');
    }

    public function test_health_failure_keeps_exit_zero(): void
    {
        $this->fakeCluster();
        config(['http_logs.enums.provider' => null]);
        $error = 'HTTP logs: enums.provider must be a string-backed enum';

        $exitCode = $this->withoutMockingConsoleOutput()
            ->artisan('elastic-audit:install', ['--http' => true, '--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertSame(2, substr_count($output, $error), $output);
        $this->assertStringContainsString($error, Str::after($output, "What's left"));
    }

    public function test_profiles_index_is_created_after_metrics(): void
    {
        $fake = $this->fakeCluster();

        $this->artisan('elastic-audit:install', ['--profiles' => true, '--no-interaction' => true])->assertExitCode(0);

        $this->assertSame([
            config('elastic_audit_metrics.index_alias').'-000001',
            config('elastic_audit_metrics.profiles.index_alias').'-000001',
        ], $fake->created);
    }

    public function test_next_steps_list_queues_once(): void
    {
        config([
            'activity_logs.queue'                  => 'default',
            'elastic_audit_metrics.queue'          => 'elastic-audit-metrics',
            'elastic_audit_metrics.profiles.queue' => 'elastic-audit-metrics',
        ]);

        $this->artisan('elastic-audit:install', ['--activity' => true, '--profiles' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('php artisan queue:work --queue=default,elastic-audit-metrics')
            ->assertExitCode(0);
    }

    public function test_next_steps_mention_dashboard_and_mcp_auth(): void
    {
        $this->artisan('elastic-audit:install', ['--activity' => true, '--mcp' => true, '--no-elasticsearch' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsOutputToContain('Dashboard::auth')
            ->expectsOutputToContain('ElasticAuditMcp::auth')
            ->assertExitCode(0);
    }

    public function test_next_steps_name_the_mcp_auth_guard(): void
    {
        config(['auth.guards.sanctum' => ['driver' => 'session', 'provider' => 'users']]);

        $this->artisan('elastic-audit:install', ['--mcp' => true, '--no-elasticsearch' => true])
            ->expectsOutputToContain('MCP server: people log in through the sanctum auth guard. Claude and ChatGPT log in over OAuth, which needs Passport. See MCP.md#login-oauth-for-claude-and-chatgpt')
            ->doesntExpectOutputToContain('ELASTIC_AUDIT_MCP_GUARD')
            ->assertExitCode(0);
    }

    public function test_next_steps_say_when_no_mcp_auth_guard_can_be_chosen(): void
    {
        $this->artisan('elastic-audit:install', ['--mcp' => true, '--no-elasticsearch' => true])
            ->expectsOutputToContain('MCP server: no auth guard for the route: config/auth.php defines neither an api nor a sanctum guard. Set ELASTIC_AUDIT_MCP_GUARD to one of its guards. See MCP.md#login-oauth-for-claude-and-chatgpt')
            ->doesntExpectOutputToContain('people log in through')
            ->assertExitCode(0);
    }

    public function test_next_steps_list_an_mcp_guard_problem_once_when_health_already_reported_it(): void
    {
        $this->fakeCluster();
        // A faked console would also swallow the JSON health report the installer reads, so use a real one.
        $this->withoutMockingConsoleOutput();

        // --mcp alone sets up no storage, so it reports no health; activity logs on Elasticsearch do.
        $this->assertSame(0, Artisan::call('elastic-audit:install', ['--activity' => true, '--mcp' => true, '--no-interaction' => true]));
        $output = Artisan::output();

        $this->assertStringContainsString('  - Health: MCP: no auth guard for the route', $output);
        $this->assertStringNotContainsString('MCP server: no auth guard for the route', $output);
    }

    public function test_http_logs_on_the_database_without_interaction(): void
    {
        $this->skipWithoutEnvWriter();
        $fake = $this->fakeCluster();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'database', '--no-interaction' => true])
            ->expectsOutputToContain('php artisan migrate')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('database', $env['HTTP_LOGS_DRIVER']);
        $this->assertArrayNotHasKey('ACTIVITY_LOGS_DRIVER', $env);
        $this->assertFileExists(config_path('audit_database.php'));
        $this->assertFileDoesNotExist(config_path('log_elasticsearch.php'));
        $this->assertSame(
            ['create_audit_activity_logs_table.php', 'create_audit_http_logs_table.php'],
            collect($this->migrations())->map(fn (string $file): string => substr($file, 18))->sort()->values()->all(),
        );
        $this->assertSame(0, $fake->pings);
    }

    public function test_rerun_does_not_duplicate_migrations(): void
    {
        $install = ['--http' => true, '--http-driver' => 'database', '--no-interaction' => true];

        $this->artisan('elastic-audit:install', $install)->assertSuccessful();
        $published = $this->migrations();
        $this->assertCount(2, $published);
        // vendor:publish dates each migration it copies, so a later run gives the copies other names.
        $this->travel(1)->hours();

        $this->artisan('elastic-audit:install', $install)
            ->expectsOutputToContain('Kept '.database_path('migrations/'.$published[0]))
            ->expectsOutputToContain('Kept '.database_path('migrations/'.$published[1]))
            ->assertSuccessful();

        $this->assertSame($published, $this->migrations());
    }

    public function test_unknown_driver_option_fails(): void
    {
        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'redis', '--no-interaction' => true])
            ->expectsOutput('Unknown storage driver [redis] for HTTP logs. Available: elasticsearch, database.')
            ->assertExitCode(1);

        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
        $this->assertSame("APP_NAME=shop\nLOG_ELASTICSEARCH_HOST=localhost\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_metrics_not_offered_without_the_elasticsearch_installer(): void
    {
        $this->skipWithoutEnvWriter();
        $this->bindUntouchableClient();
        $this->useInstallers(DatabaseInstaller::class);

        // One installer, so no storage question; an unexpected question fails the test.
        $this->artisan('elastic-audit:install')
            ->expectsChoice(self::CHECKLIST, ['activity'], array_diff_key(self::FEATURE_CHOICES, array_flip(['metrics', 'profiles'])))
            ->expectsConfirmation(self::MIGRATE, 'no')
            ->expectsOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('true', $env['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('database', $env['ACTIVITY_LOGS_DRIVER']);
        $this->assertSame('false', $env['HTTP_LOGS_ENABLED']);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_ENABLED', $env);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_PROFILES_ENABLED', $env);
    }

    public function test_metrics_flags_fail_without_the_elasticsearch_installer(): void
    {
        $this->useInstallers(DatabaseInstaller::class);

        $this->artisan('elastic-audit:install', ['--activity' => true, '--profiles' => true, '--no-interaction' => true])
            ->expectsOutput('Performance and PHP profiles are stored only in Elasticsearch. Install it with composer require tsitsishvili/audit-elasticsearch, or leave out --metrics and --profiles.')
            ->assertExitCode(1);

        $this->assertSame(['.env'], array_values(array_diff(scandir($this->directory), ['.', '..'])));
    }

    public function test_all_sets_up_the_offered_features_without_the_elasticsearch_installer(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(DatabaseInstaller::class);

        $this->artisan('elastic-audit:install', ['--all' => true, '--no-interaction' => true])->assertSuccessful();

        $env = $this->env('.env');
        $this->assertSame('true', $env['ACTIVITY_LOGS_ENABLED']);
        $this->assertSame('true', $env['HTTP_LOGS_ENABLED']);
        $this->assertSame('true', $env['ELASTIC_AUDIT_MCP_ENABLED']);
        $this->assertSame('database', $env['ACTIVITY_LOGS_DRIVER']);
        $this->assertSame('database', $env['HTTP_LOGS_DRIVER']);
        $this->assertArrayNotHasKey('ELASTIC_AUDIT_METRICS_ENABLED', $env);
        $this->assertFileDoesNotExist(config_path('elastic_audit_metrics.php'));
    }

    public function test_storage_is_not_asked_with_one_installer(): void
    {
        $this->skipWithoutEnvWriter();
        $this->useInstallers(ElasticsearchInstaller::class);

        // An unexpected question fails the test.
        $this->artisan('elastic-audit:install', ['--activity' => true, '--no-elasticsearch' => true])->assertSuccessful();

        $this->assertSame('elasticsearch', $this->env('.env')['ACTIVITY_LOGS_DRIVER']);
    }

    public function test_activity_logs_on_the_database_interactively(): void
    {
        $this->skipWithoutEnvWriter();
        $this->bindUntouchableClient();
        $this->useMemoryDatabase();
        config(['http_logs.enabled' => false]);

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'database', self::STORAGE_CHOICES)
            ->expectsConfirmation(self::MIGRATE, 'yes')
            ->expectsOutputToContain('Activity logs table [audit_activity_logs] has the expected columns.')
            ->doesntExpectOutputToContain('php artisan migrate')
            ->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['ACTIVITY_LOGS_DRIVER']);
        $this->assertTrue(Schema::hasTable('audit_activity_logs'));
    }

    public function test_failed_migrate_exits_with_one_and_lists_what_is_left(): void
    {
        $this->skipWithoutEnvWriter();
        $this->bindUntouchableClient();
        $this->useMemoryDatabase();
        config(['http_logs.enabled' => false, 'audit_database.connection' => 'missing']);

        $this->artisan('elastic-audit:install', ['--activity' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'database', self::STORAGE_CHOICES)
            ->expectsConfirmation(self::MIGRATE, 'yes')
            ->expectsOutputToContain('Database connection [missing] not configured.')
            ->expectsOutputToContain('Stopped the database steps.')
            ->expectsOutputToContain("What's left:")
            ->expectsOutputToContain('php artisan migrate')
            ->expectsOutputToContain('php artisan elastic-audit:health')
            ->expectsOutputToContain('ActivityLoggable')
            ->assertExitCode(1);

        $this->assertSame('database', $this->env('.env')['ACTIVITY_LOGS_DRIVER']);
    }

    public function test_elasticsearch_sets_up_only_its_features(): void
    {
        $this->skipWithoutEnvWriter();
        $fake = $this->fakeCluster();

        $this->artisan('elastic-audit:install', ['--http' => true, '--http-driver' => 'database', '--metrics' => true, '--no-interaction' => true])
            ->expectsOutputToContain('php artisan migrate')
            ->doesntExpectOutputToContain('http-logs:create-index')
            ->assertSuccessful();

        $this->assertSame('database', $this->env('.env')['HTTP_LOGS_DRIVER']);
        $this->assertSame(1, $fake->policies);
        $this->assertSame([config('elastic_audit_metrics.index_alias').'-000001'], $fake->created);
        $this->assertSame(1, $fake->pings, 'health waits until the migration has run');
    }

    public function test_health_runs_once_after_every_storage_is_set_up(): void
    {
        $this->skipWithoutEnvWriter();
        $fake = $this->fakeCluster();
        $this->useMemoryDatabase();

        $this->artisan('elastic-audit:install', ['--activity' => true, '--metrics' => true])
            ->expectsChoice(self::ACTIVITY_STORAGE, 'database', self::STORAGE_CHOICES)
            ->expectsConfirmation(sprintf(self::CONFIRM, '1 index'), 'yes')
            ->expectsConfirmation(self::MIGRATE, 'yes')
            ->expectsOutputToContain('Activity logs table [audit_activity_logs] has the expected columns.')
            ->doesntExpectOutputToContain('is missing')
            ->assertSuccessful();

        $this->assertSame([config('elastic_audit_metrics.index_alias').'-000001'], $fake->created);
        $this->assertSame(2, $fake->pings, 'one ping for the setup, one for the health report');
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/elastic-audit-install-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\nLOG_ELASTICSEARCH_HOST=localhost\n");

        $app->useConfigPath($this->directory.'/config');
        $app->useAppPath($this->directory.'/app');
        $app->usePublicPath($this->directory.'/public');
        $app->useDatabasePath($this->directory.'/database');
        $app->useEnvironmentPath($this->directory);
        $app['config']->set('app.name', 'shop');
        $app['config']->set('log_elasticsearch.hosts.0', ['host' => 'es.test', 'port' => 9201, 'scheme' => 'https']);
    }

    /** Replace the tagged storage installers with the given ones, in this order. */
    private function useInstallers(string ...$installers): void
    {
        $tags = new ReflectionProperty(Container::class, 'tags');
        $all  = $tags->getValue($this->app);

        $all['elastic-audit.installers'] = $installers;

        $tags->setValue($this->app, $all);
    }

    /** An empty in-memory database as the default connection, for runs that migrate. */
    private function useMemoryDatabase(): void
    {
        config([
            'database.connections.install' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default'             => 'install',
        ]);
    }

    /** @return list<string> the published migration files, in the order they run */
    private function migrations(): array
    {
        return array_map('basename', glob(database_path('migrations/*.php')) ?: []);
    }

    /** A cluster double that records the setup calls; aliases put during the run count as existing. */
    private function fakeCluster(): FakeLogElasticsearchClient
    {
        $fake = new class extends FakeLogElasticsearchClient
        {
            public bool $reachable = true;

            /** @var list<string> */
            public array $aliases = [];

            /** Read alias whose index creation fails. */
            public ?string $failing = null;

            public int $pings = 0;

            public int $policies = 0;

            /** @var list<string> */
            public array $created = [];

            /** @var list<string> */
            public array $rolledOver = [];

            public function ping(): bool
            {
                $this->pings++;

                return $this->reachable;
            }

            public function existsIndex(string $index): bool
            {
                return false;
            }

            public function existsAlias(string $name): bool
            {
                return in_array($name, $this->aliases, true);
            }

            public function putAlias(string $index, string $name, array $params = []): void
            {
                $this->aliases[] = $name;
            }

            public function putLifecyclePolicy(string $name, array $policy): void
            {
                $this->policies++;
            }

            public function createIndex(array $params): array
            {
                if ($this->failing !== null && str_starts_with($params['index'], $this->failing.'-')) {
                    throw new RuntimeException('index refused');
                }

                $this->created[] = $params['index'];

                return [];
            }

            public function rollover(string $alias, array $conditions, ?string $newIndex = null): array
            {
                $this->rolledOver[] = $alias;

                return ['rolled_over' => true];
            }
        };

        $this->app->instance(LogElasticsearchClientInterface::class, $fake);

        return $fake;
    }

    private function bindUntouchableClient(): void
    {
        $client = $this->createMock(LogElasticsearchClientInterface::class);
        $client->expects($this->never())->method($this->anything());
        $this->app->instance(LogElasticsearchClientInterface::class, $client);
    }

    private function answerConnectionQuestions(): PendingCommand
    {
        return $this->artisan('elastic-audit:install', ['--no-elasticsearch' => true])
            ->expectsChoice(self::CHECKLIST, ['activity'], self::FEATURE_CHOICES)
            ->expectsChoice(self::ACTIVITY_STORAGE, 'elasticsearch', self::STORAGE_CHOICES)
            ->expectsQuestion('Elasticsearch URL', 'https://es.internal:9201')
            ->expectsChoice(self::LOGIN, 'Username and password', self::LOGIN_CHOICES)
            ->expectsQuestion('Elasticsearch username', 'elastic')
            ->expectsQuestion('Elasticsearch password', 'p@ss w#rd');
    }

    /** @return array<string, string|null> */
    private function env(string $file): array
    {
        return Dotenv::parse((string) file_get_contents($this->directory.'/'.$file));
    }

    private function skipWithoutEnvWriter(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }
    }
}
