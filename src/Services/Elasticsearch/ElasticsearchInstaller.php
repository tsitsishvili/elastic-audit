<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Elasticsearch;

use InvalidArgumentException;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;
use Tsitsishvili\ElasticAudit\Support\ElasticsearchUrl;
use Tsitsishvili\ElasticAudit\Support\EnvironmentFile;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * The Elasticsearch part of elastic-audit:install: asks for the connection when .env has no host, then creates the
 * lifecycle policy and the missing indexes and reports health.
 */
final class ElasticsearchInstaller implements StorageInstaller
{
    /** Connection .env keys and the config each one sets. */
    private const CONNECTION = [
        'LOG_ELASTICSEARCH_HOST'     => 'log_elasticsearch.hosts.0.host',
        'LOG_ELASTICSEARCH_PORT'     => 'log_elasticsearch.hosts.0.port',
        'LOG_ELASTICSEARCH_SCHEME'   => 'log_elasticsearch.hosts.0.scheme',
        'LOG_ELASTICSEARCH_USERNAME' => 'log_elasticsearch.basicAuthentication.username',
        'LOG_ELASTICSEARCH_PASSWORD' => 'log_elasticsearch.basicAuthentication.password',
        'LOG_ELASTICSEARCH_API_KEY'  => 'log_elasticsearch.api_key',
    ];

    /** Per feature with an index: its create-index command and write-alias config key (aliases are read at run time). */
    private const INDEXES = [
        'activity' => ['command' => 'activity-logs:create-index', 'alias' => 'activity_logs.index_alias_write'],
        'http'     => ['command' => 'http-logs:create-index', 'alias' => 'http_logs.index_alias_write'],
        'metrics'  => ['command' => 'elastic-audit:metrics:create-index', 'alias' => 'elastic_audit_metrics.index_alias_write'],
        'profiles' => ['command' => 'elastic-audit:profiles:create-index', 'alias' => 'elastic_audit_metrics.profiles.index_alias_write'],
    ];

    /**
     * Create the lifecycle policy and the missing indexes, then report health. Steps that are skipped or stopped are
     * left as commands; false only when the policy or an index step failed.
     *
     * @param  list<string>  $features
     */
    public function setUp(InstallCommand $command, array $features): bool
    {
        $this->useWrittenConnection($command);

        $app     = $command->getLaravel();
        $indexes = array_filter(array_map(fn (string $feature): ?string => self::INDEXES[$feature]['command'] ?? null, array_combine($features, $features)));
        $hosts   = implode(', ', array_map(
            fn (array $host): string => ($host['scheme'] ?? 'https').'://'.($host['host'] ?? 'localhost').':'.($host['port'] ?? 9200),
            (array) config('log_elasticsearch.hosts'),
        ));

        $skipped = match (true) {
            (bool) $command->option('no-elasticsearch')                  => 'Skipped the Elasticsearch steps (--no-elasticsearch).',
            $app->configurationIsCached()                                => 'Skipped the Elasticsearch steps: the config is cached, so the new settings do not apply yet. Run php artisan config:clear first.',
            ! $app->make(LogElasticsearchClientInterface::class)->ping() => "Skipped the Elasticsearch steps: Elasticsearch at {$hosts} is not reachable. Check the LOG_ELASTICSEARCH_* settings in .env.",
            default                                                      => null,
        };

        if ($skipped !== null) {
            $command->warn($skipped);
            $command->leaveCommands(['elastic-audit:lifecycle-policy', ...array_values($indexes)]);

            return true;
        }

        $client = $app->make(LogElasticsearchClientInterface::class);

        // create-index rolls an existing write alias over, so an index that is set up is left alone.
        foreach ($indexes as $feature => $index) {
            if ($client->existsAlias((string) config(self::INDEXES[$feature]['alias']))) {
                $command->info($command->featureLabel($feature).' index is already set up. To start a new index anyway, run php artisan '.str_replace(':create-index', ':rollover', $index));
                unset($indexes[$feature]);
            }
        }

        $steps = ['elastic-audit:lifecycle-policy', ...array_values($indexes)];
        $count = count($indexes).(count($indexes) === 1 ? ' index' : ' indexes');

        if ($command->isInteractive() && ! confirm("Create the lifecycle policy and {$count} on {$hosts}?")) {
            $command->leaveCommands($steps);

            return true;
        }

        foreach ($steps as $i => $step) {
            if ($command->call($step) !== InstallCommand::SUCCESS) {
                $command->error('Stopped the Elasticsearch steps. Fix the error above, then run the commands listed below.');
                $command->leaveCommands(array_slice($steps, $i));

                return false;
            }
        }

        $command->runHealth();

        return true;
    }

    public function driver(): string
    {
        return 'elasticsearch';
    }

    public function label(): string
    {
        return 'Elasticsearch';
    }

    /**
     * Asks for the connection when the run is interactive and .env has no host. An unparsable .env counts as having
     * one; the command reports it.
     *
     * @return array<string, string>
     */
    public function environment(InstallCommand $command): array
    {
        $env = new EnvironmentFile($command->getLaravel()->environmentFilePath());

        if (! $command->isInteractive() || ! $env->parsable() || $env->has('LOG_ELASTICSEARCH_HOST')) {
            return [];
        }

        return $this->askConnection();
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

    /** Apply the connection the command wrote to .env to this process's config, so the setup uses it. */
    private function useWrittenConnection(InstallCommand $command): void
    {
        $connection = array_intersect_key($command->writtenEnvironment(), self::CONNECTION);

        foreach ($connection as $key => $value) {
            config([self::CONNECTION[$key] => $value]);
        }

        if ($connection !== []) {
            $command->getLaravel()->forgetInstance(LogElasticsearchClientInterface::class);
        }
    }
}
