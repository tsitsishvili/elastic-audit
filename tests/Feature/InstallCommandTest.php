<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use Illuminate\Testing\PendingCommand;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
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

    private const LOGIN = 'How does the app log in to Elasticsearch?';

    private const LOGIN_CHOICES = ['No login', 'Username and password', 'API key'];

    private string $directory;

    protected function tearDown(): void
    {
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

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])->assertSuccessful();

        $this->assertFileExists(config_path('log_elasticsearch.php'));
        $this->assertFileExists(config_path('http_logs.php'));
        $this->assertFileExists(app_path('Enums/ElasticAudit/Provider.php'));
        $this->assertDirectoryExists(public_path('vendor/elastic-audit'));
        $this->assertFileDoesNotExist(config_path('activity_logs.php'));
        $this->assertFileDoesNotExist(config_path('elastic_audit_metrics.php'));
        $this->assertFileDoesNotExist(config_path('elastic_audit_mcp.php'));

        $env = $this->env('.env');
        $this->assertSame('true', $env['HTTP_LOGS_ENABLED']);
        $this->assertArrayNotHasKey('ACTIVITY_LOGS_ENABLED', $env);
    }

    public function test_fresh_http_config_points_at_the_published_enums(): void
    {
        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])->assertSuccessful();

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
        file_put_contents($this->directory.'/.env', "APP_NAME=\"unterminated\n");

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true])
            ->expectsOutputToContain('could not be parsed')
            ->expectsOutputToContain('HTTP_LOGS_ENABLED=true')
            ->assertSuccessful();

        $this->assertSame("APP_NAME=\"unterminated\n", file_get_contents($this->directory.'/.env'));
    }

    public function test_default_app_name_warns(): void
    {
        config(['app.name' => 'Laravel']);

        $this->artisan('elastic-audit:install', ['--http' => true, '--no-elasticsearch' => true, '--no-interaction' => true])
            ->expectsOutputToContain('grouped by app name')
            ->assertExitCode(0);
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/elastic-audit-install-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\nLOG_ELASTICSEARCH_HOST=localhost\n");

        $app->useConfigPath($this->directory.'/config');
        $app->useAppPath($this->directory.'/app');
        $app->usePublicPath($this->directory.'/public');
        $app->useEnvironmentPath($this->directory);
        $app['config']->set('app.name', 'shop');
    }

    private function answerConnectionQuestions(): PendingCommand
    {
        return $this->artisan('elastic-audit:install', ['--no-elasticsearch' => true])
            ->expectsChoice(self::CHECKLIST, ['activity'], self::FEATURE_CHOICES)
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
