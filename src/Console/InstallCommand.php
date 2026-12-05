<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Dotenv\Exception\InvalidFileException;
use Illuminate\Console\Command;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tsitsishvili\ElasticAudit\ElasticAuditServiceProvider;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchUrl;
use Tsitsishvili\ElasticAudit\Support\EnvironmentFile;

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

    protected $signature = 'elastic-audit:install
        {--all : Set up every feature}
        {--activity : Set up activity logs}
        {--http : Set up HTTP logs}
        {--metrics : Set up performance monitoring}
        {--profiles : Set up PHP profiles (adds performance monitoring)}
        {--mcp : Set up the MCP server}
        {--no-elasticsearch : Skip the Elasticsearch steps and print them instead}';

    protected $description = 'Set up Elastic Audit features: config files, .env and Elasticsearch.';

    public function handle(): int
    {
        $flagged = array_values(array_filter(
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

        return self::SUCCESS;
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
}
