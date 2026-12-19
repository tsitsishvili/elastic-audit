<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Dotenv\Exception\InvalidFileException;
use Illuminate\Console\Command;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchUrl;
use Tsitsishvili\ElasticAudit\Support\EnvironmentFile;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

class InstallCommand extends Command
{
    /**
     * Per feature: checklist label and hint, publish tag, .env switch and its config key, index command,
     * write-alias config key and queue config key (aliases and queues are read from config at run time).
     */
    private const FEATURES = [
        'activity' => [
            'label'  => 'Activity logs',
            'hint'   => 'model changes and who made them',
            'tag'    => 'elastic-audit-activity',
            'env'    => 'ACTIVITY_LOGS_ENABLED',
            'switch' => 'activity_logs.enabled',
            'index'  => 'activity-logs:create-index',
            'alias'  => 'activity_logs.index_alias_write',
            'queue'  => 'activity_logs.queue',
        ],
        'http' => [
            'label'  => 'HTTP logs',
            'hint'   => 'outgoing calls and incoming callbacks',
            'tag'    => 'elastic-audit-http',
            'env'    => 'HTTP_LOGS_ENABLED',
            'switch' => 'http_logs.enabled',
            'index'  => 'http-logs:create-index',
            'alias'  => 'http_logs.index_alias_write',
            'queue'  => 'http_logs.queue',
        ],
        'metrics' => [
            'label'  => 'Performance',
            'hint'   => 'requests, queries, jobs (APM)',
            'tag'    => 'elastic-audit-metrics',
            'env'    => 'ELASTIC_AUDIT_METRICS_ENABLED',
            'switch' => 'elastic_audit_metrics.enabled',
            'index'  => 'elastic-audit:metrics:create-index',
            'alias'  => 'elastic_audit_metrics.index_alias_write',
            'queue'  => 'elastic_audit_metrics.queue',
        ],
        'profiles' => [
            'label'  => 'PHP profiles',
            'hint'   => 'part of Performance; needs Excimer or XHProf',
            'tag'    => null,
            'env'    => 'ELASTIC_AUDIT_PROFILES_ENABLED',
            'switch' => 'elastic_audit_metrics.profiles.enabled',
            'index'  => 'elastic-audit:profiles:create-index',
            'alias'  => 'elastic_audit_metrics.profiles.index_alias_write',
            'queue'  => 'elastic_audit_metrics.profiles.queue',
        ],
        'mcp' => [
            'label'  => 'MCP server',
            'hint'   => 'ask Claude/ChatGPT; needs laravel/mcp',
            'tag'    => 'elastic-audit-mcp',
            'env'    => 'ELASTIC_AUDIT_MCP_ENABLED',
            'switch' => 'elastic_audit_mcp.enabled',
            'index'  => null,
            'alias'  => null,
            'queue'  => null,
        ],
    ];

    /** Features with a dashboard (on by default), which needs the published assets. */
    private const DASHBOARD_FEATURES = ['activity', 'http', 'metrics'];

    /** Connection .env keys and the config each one sets. */
    private const CONNECTION = [
        'LOG_ELASTICSEARCH_HOST'     => 'log_elasticsearch.hosts.0.host',
        'LOG_ELASTICSEARCH_PORT'     => 'log_elasticsearch.hosts.0.port',
        'LOG_ELASTICSEARCH_SCHEME'   => 'log_elasticsearch.hosts.0.scheme',
        'LOG_ELASTICSEARCH_USERNAME' => 'log_elasticsearch.basicAuthentication.username',
        'LOG_ELASTICSEARCH_PASSWORD' => 'log_elasticsearch.basicAuthentication.password',
        'LOG_ELASTICSEARCH_API_KEY'  => 'log_elasticsearch.api_key',
    ];

    /** Written empty to .env.example. */
    private const SECRETS = ['LOG_ELASTICSEARCH_PASSWORD' => '', 'LOG_ELASTICSEARCH_API_KEY' => ''];

    /** What is left to do by hand for each feature, with its guide section. Performance needs nothing. */
    private const NEXT_STEPS = [
        'activity' => 'Activity logs: add the ActivityLoggable trait to the models to log. See ACTIVITY_LOGS.md#automatic-model-logging-the-activityloggable-trait',
        'http'     => 'HTTP logs: send outgoing calls through HttpLog::make(...), put IncomingHttpLogMiddleware on callback routes and fill in the enums in app/Enums/ElasticAudit. See AUDIT_LOGS.md#logging-outgoing-requests',
        'profiles' => 'PHP profiles: install the Excimer or XHProf PHP extension. See METRICS.md#php-profiles-excimer-and-xhprof',
    ];

    protected $signature = 'elastic-audit:install
        {--all : Set up every feature}
        {--activity : Set up activity logs}
        {--http : Set up HTTP logs}
        {--metrics : Set up performance monitoring}
        {--profiles : Set up PHP profiles (adds performance monitoring)}
        {--mcp : Set up the MCP server}
        {--no-elasticsearch : Skip the Elasticsearch steps and print them instead}';

    protected $description = 'Set up Elastic Audit features: config files, .env and Elasticsearch.';

    /** @var list<string> Elasticsearch steps not run and health problems, repeated under "What's left". */
    private array $left = [];

    public function handle(): int
    {
        $this->left = [];
        $flagged    = array_values(array_filter(
            array_keys(self::FEATURES),
            fn (string $feature): bool => (bool) $this->option('all') || (bool) $this->option($feature),
        ));

        if ($flagged === [] && ! $this->input->isInteractive()) {
            $this->error('Pick features with --all or --activity/--http/--metrics/--profiles/--mcp.');

            return self::FAILURE;
        }

        $features = $this->withPerformanceForProfiles($flagged === [] ? $this->askFeatures() : $flagged);

        $this->publishFiles($features);
        $this->writeEnvironment($features, checklist: $flagged === []);
        $succeeded = $this->setUpElasticsearch($features);
        $this->printWhatsLeft($features);

        return $succeeded ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The features whose switch is on now; PHP profiles count only while Performance is on.
     *
     * @internal
     *
     * @return list<string>
     */
    public function enabledFeatures(): array
    {
        return array_values(array_filter(
            array_keys(self::FEATURES),
            fn (string $feature): bool => (bool) config(self::FEATURES[$feature]['switch'])
                && ($feature !== 'profiles' || (bool) config('elastic_audit_metrics.enabled')),
        ));
    }

    /** @return array<int|string> */
    private function askFeatures(): array
    {
        return multiselect(
            label: 'Which features do you want to set up?',
            options: array_map(fn (array $feature): string => str_pad($feature['label'], 16).$feature['hint'], self::FEATURES),
            default: $this->enabledFeatures(),
            required: 'Pick at least one feature.',
        );
    }

    /**
     * @param  array<int|string>  $features
     * @return list<string> in table order
     */
    private function withPerformanceForProfiles(array $features): array
    {
        if (in_array('profiles', $features, true) && ! in_array('metrics', $features, true)) {
            $features[] = 'metrics';
            $this->info('PHP profiles are part of Performance, so Performance was added.');
        }

        return array_values(array_intersect(array_keys(self::FEATURES), $features));
    }

    /** @param  list<string>  $features */
    private function publishFiles(array $features): void
    {
        $tags = array_values(array_filter([
            'elastic-audit-elasticsearch',
            ...array_map(fn (string $feature): ?string => self::FEATURES[$feature]['tag'], $features),
            array_intersect($features, self::DASHBOARD_FEATURES) !== [] ? 'elastic-audit-assets' : null,
        ]));

        $targets = array_merge(...array_map(
            fn (string $tag): array => array_values(ServiceProvider::pathsToPublish(ElasticAuditServiceProvider::class, $tag)),
            $tags,
        ));
        $existed = array_values(array_filter($targets, 'file_exists'));

        $this->callSilently('vendor:publish', ['--tag' => $tags]);

        foreach ($targets as $target) {
            $this->line((in_array($target, $existed, true) ? 'Kept ' : 'Published ').Str::after($target, base_path().DIRECTORY_SEPARATOR));
        }

        // A config file the developer already had is never edited.
        if (in_array('http', $features, true) && ! in_array(config_path('http_logs.php'), $existed, true)) {
            $this->pointHttpConfigAtPublishedEnums(config_path('http_logs.php'));
        }
    }

    private function pointHttpConfigAtPublishedEnums(string $path): void
    {
        $contents = (string) file_get_contents($path);

        foreach (['provider' => 'Provider', 'event_type' => 'EventType', 'entity_type' => 'EntityType'] as $key => $enum) {
            if (is_file(app_path("Enums/ElasticAudit/{$enum}.php"))) {
                $contents = (string) preg_replace_callback(
                    "/('{$key}'\s*=>\s*)null\b/",
                    fn (array $match): string => $match[1]."\\App\\Enums\\ElasticAudit\\{$enum}::class",
                    $contents,
                    1,
                );
            }
        }

        file_put_contents($path, $contents);
    }

    /** @param  list<string>  $features */
    private function writeEnvironment(array $features, bool $checklist): void
    {
        $switches = [];

        // The checklist shows every feature, so it writes every switch; flags only switch features on.
        foreach (self::FEATURES as $key => $feature) {
            if ($checklist || in_array($key, $features, true)) {
                $switches[$feature['env']] = in_array($key, $features, true) ? 'true' : 'false';
            }
        }

        $env      = new EnvironmentFile($this->laravel->environmentFilePath());
        $parsable = true;

        try {
            $hostSet = $env->has('LOG_ELASTICSEARCH_HOST');
        } catch (InvalidFileException) {
            $this->warn('.env could not be parsed, so it was left unchanged.');
            [$parsable, $hostSet] = [false, true];
        }

        $connection = $hostSet || ! $this->input->isInteractive() ? [] : $this->askConnection();
        // Connection keys .env already sets keep their values; empty ones (KEY="" too) are filled by overwriting.
        $newConnection = array_filter($connection, fn (string $key): bool => ! $env->has($key), ARRAY_FILTER_USE_KEY);

        if (! $parsable || ! $env->writable()) {
            $this->info('Add these lines to .env:');

            foreach ([...$switches, ...$newConnection] as $key => $value) {
                $this->line("{$key}=".(preg_match('/^[\w.:\/-]*$/', $value) === 1 ? $value : '"'.addcslashes($value, '"\\$').'"'));
            }
        } else {
            $env->write($switches, overwrite: true);
            $env->write($newConnection, overwrite: true);

            $example = new EnvironmentFile($this->laravel->environmentPath().DIRECTORY_SEPARATOR.'.env.example');

            if ($example->writable()) {
                $example->write(array_merge($switches, $connection, array_intersect_key(self::SECRETS, $connection)), overwrite: false);
            }

            $this->useWrittenValues($switches, $newConnection);
        }

        if (in_array((string) config('app.name'), ['', 'Laravel'], true)) {
            $this->warn('APP_NAME is "'.config('app.name').'". Logs are grouped by app name, so give this app its own APP_NAME.');
        }
    }

    /** @return array<string, string> */
    private function askConnection(): array
    {
        $url = ElasticsearchUrl::parse(text(
            label: 'Elasticsearch URL',
            default: 'https://localhost:9200',
            validate: function (string $value): ?string {
                try {
                    ElasticsearchUrl::parse($value);

                    return null;
                } catch (InvalidArgumentException $e) {
                    return $e->getMessage();
                }
            },
        ));

        $connection = [
            'LOG_ELASTICSEARCH_HOST'   => $url['host'],
            'LOG_ELASTICSEARCH_PORT'   => (string) $url['port'],
            'LOG_ELASTICSEARCH_SCHEME' => $url['scheme'],
        ];

        return match (select('How does the app log in to Elasticsearch?', ['No login', 'Username and password', 'API key'], 'Username and password')) {
            'Username and password' => $connection + [
                'LOG_ELASTICSEARCH_USERNAME' => text('Elasticsearch username', required: true),
                'LOG_ELASTICSEARCH_PASSWORD' => password('Elasticsearch password', required: true),
            ],
            'API key' => $connection + ['LOG_ELASTICSEARCH_API_KEY' => password('Elasticsearch API key', required: true)],
            default   => $connection,
        };
    }

    /**
     * Apply what was written to this process's config, so later steps use it.
     *
     * @param  array<string, string>  $switches
     * @param  array<string, string>  $connection
     */
    private function useWrittenValues(array $switches, array $connection): void
    {
        foreach (self::FEATURES as $feature) {
            if (isset($switches[$feature['env']])) {
                config([$feature['switch'] => $switches[$feature['env']] === 'true']);
            }
        }

        foreach ($connection as $key => $value) {
            config([self::CONNECTION[$key] => $value]);
        }

        if ($connection !== []) {
            $this->laravel->forgetInstance(LogElasticsearchClientInterface::class);
        }
    }

    /**
     * Create the lifecycle policy and the missing indexes, then report health. Steps that are skipped or stopped are
     * left as commands; false only when the policy or an index step failed.
     *
     * @param  list<string>  $features
     */
    private function setUpElasticsearch(array $features): bool
    {
        $indexes = array_filter(array_map(fn (string $feature): ?string => self::FEATURES[$feature]['index'], array_combine($features, $features)));
        $hosts   = implode(', ', array_map(
            fn (array $host): string => ($host['scheme'] ?? 'https').'://'.($host['host'] ?? 'localhost').':'.($host['port'] ?? 9200),
            (array) config('log_elasticsearch.hosts'),
        ));

        $skipped = match (true) {
            (bool) $this->option('no-elasticsearch')                               => 'Skipped the Elasticsearch steps (--no-elasticsearch).',
            $this->laravel->configurationIsCached()                                => 'Skipped the Elasticsearch steps: the config is cached, so the new settings do not apply yet. Run php artisan config:clear first.',
            ! $this->laravel->make(LogElasticsearchClientInterface::class)->ping() => "Skipped the Elasticsearch steps: Elasticsearch at {$hosts} is not reachable. Check the LOG_ELASTICSEARCH_* settings in .env.",
            default                                                                => null,
        };

        if ($skipped !== null) {
            $this->warn($skipped);
            $this->leaveCommands(['elastic-audit:lifecycle-policy', ...array_values($indexes)]);

            return true;
        }

        $client = $this->laravel->make(LogElasticsearchClientInterface::class);

        // create-index rolls an existing write alias over, so an index that is set up is left alone.
        foreach ($indexes as $feature => $command) {
            if ($client->existsAlias((string) config(self::FEATURES[$feature]['alias']))) {
                $this->info(self::FEATURES[$feature]['label'].' index is already set up. To start a new index anyway, run php artisan '.str_replace(':create-index', ':rollover', $command));
                unset($indexes[$feature]);
            }
        }

        $steps = ['elastic-audit:lifecycle-policy', ...array_values($indexes)];
        $count = count($indexes).(count($indexes) === 1 ? ' index' : ' indexes');

        if ($this->input->isInteractive() && ! confirm("Create the lifecycle policy and {$count} on {$hosts}?")) {
            $this->leaveCommands($steps);

            return true;
        }

        foreach ($steps as $i => $step) {
            if ($this->call($step) !== self::SUCCESS) {
                $this->error('Stopped the Elasticsearch steps. Fix the error above, then run the commands listed below.');
                $this->leaveCommands(array_slice($steps, $i));

                return false;
            }
        }

        $this->runHealth();

        return true;
    }

    /**
     * Show the health report and keep its problems for "What's left". It never changes the exit code.
     */
    private function runHealth(): void
    {
        $output = new BufferedOutput;
        $this->runCommand('elastic-audit:health', ['--json' => true], $output);

        foreach (json_decode($output->fetch(), true)['checks'] ?? [] as ['status' => $status, 'message' => $message]) {
            $this->line($message, ['ok' => 'info', 'error' => 'error'][$status] ?? null);

            if ($status === 'error') {
                $this->left[] = "Health: {$message}";
            }
        }
    }

    /** @param  list<string>  $commands  Elasticsearch steps not run; health always follows them. */
    private function leaveCommands(array $commands): void
    {
        foreach ([...$commands, 'elastic-audit:health'] as $command) {
            $this->left[] = "php artisan {$command}";
        }
    }

    /** @param  list<string>  $features */
    private function printWhatsLeft(array $features): void
    {
        $queues = array_unique(array_map(
            fn (string $feature): string => (string) config(self::FEATURES[$feature]['queue']),
            array_filter($features, fn (string $feature): bool => self::FEATURES[$feature]['queue'] !== null),
        ));

        $lines = [
            ...$this->left,
            ...($queues === [] ? [] : ['Start a queue worker: php artisan queue:work --queue='.implode(',', $queues).'. See AUDIT_LOGS.md#queues']),
            ...array_values(array_intersect_key(self::NEXT_STEPS, array_flip($features))),
        ];

        if (array_intersect($features, self::DASHBOARD_FEATURES) !== []) {
            $lines[] = 'Dashboards open only in the local environment until you set Dashboard::auth(). See AUDIT_LOGS.md#access-control';
        }

        if (in_array('mcp', $features, true)) {
            if (! ElasticAuditMcp::laravelMcpSupported()) {
                $lines[] = 'MCP server: run composer require laravel/mcp:^1.3. See MCP.md#install';
            }

            $lines[] = 'MCP server: it answers only in the local environment until you set ElasticAuditMcp::auth(). See MCP.md#who-can-use-it';
            $auth    = ElasticAuditMcp::routeAuth();

            foreach ($auth['problems'] as $problem) {
                // The health report may already have put it under "What's left".
                if (! in_array("Health: MCP: {$problem}", $this->left, true)) {
                    $lines[] = "MCP server: {$problem} See MCP.md#login-oauth-for-claude-and-chatgpt";
                }
            }

            if ($auth['problems'] === [] && $auth['guards'] !== []) {
                $lines[] = 'MCP server: people log in through the '.implode(' or ', $auth['guards']).' auth guard. Claude and ChatGPT log in over OAuth, which needs Passport. See MCP.md#login-oauth-for-claude-and-chatgpt';
            }
        }

        $this->newLine();
        $this->info("What's left:");

        foreach ($lines as $line) {
            $this->line("  - {$line}");
        }
    }
}
