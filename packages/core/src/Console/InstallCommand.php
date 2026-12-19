<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Console;

use Illuminate\Console\Command;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;
use Tsitsishvili\ElasticAudit\Mcp\ElasticAuditMcp;
use Tsitsishvili\ElasticAudit\Support\EnvironmentFile;

use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\select;

class InstallCommand extends Command
{
    /**
     * Per feature: checklist label and hint, publish tag, .env switch and its config key, and queue config key (queues
     * are read from config at run time).
     */
    private const FEATURES = [
        'activity' => [
            'label'  => 'Activity logs',
            'hint'   => 'model changes and who made them',
            'tag'    => 'elastic-audit-activity',
            'env'    => 'ACTIVITY_LOGS_ENABLED',
            'switch' => 'activity_logs.enabled',
            'queue'  => 'activity_logs.queue',
        ],
        'http' => [
            'label'  => 'HTTP logs',
            'hint'   => 'outgoing calls and incoming callbacks',
            'tag'    => 'elastic-audit-http',
            'env'    => 'HTTP_LOGS_ENABLED',
            'switch' => 'http_logs.enabled',
            'queue'  => 'http_logs.queue',
        ],
        'metrics' => [
            'label'  => 'Performance',
            'hint'   => 'requests, queries, jobs (APM)',
            'tag'    => 'elastic-audit-metrics',
            'env'    => 'ELASTIC_AUDIT_METRICS_ENABLED',
            'switch' => 'elastic_audit_metrics.enabled',
            'queue'  => 'elastic_audit_metrics.queue',
        ],
        'profiles' => [
            'label'  => 'PHP profiles',
            'hint'   => 'part of Performance; needs Excimer or XHProf',
            'tag'    => null,
            'env'    => 'ELASTIC_AUDIT_PROFILES_ENABLED',
            'switch' => 'elastic_audit_metrics.profiles.enabled',
            'queue'  => 'elastic_audit_metrics.profiles.queue',
        ],
        'mcp' => [
            'label'  => 'MCP server',
            'hint'   => 'ask Claude/ChatGPT; needs laravel/mcp',
            'tag'    => 'elastic-audit-mcp',
            'env'    => 'ELASTIC_AUDIT_MCP_ENABLED',
            'switch' => 'elastic_audit_mcp.enabled',
            'queue'  => null,
        ],
    ];

    /**
     * Features whose storage is chosen: the option naming the driver, the question asking for it, and the driver's
     * .env key and config key.
     */
    private const CHOSEN_STORAGE = [
        'activity' => [
            'option'   => 'activity-driver',
            'question' => 'Where should activity logs be stored?',
            'env'      => 'ACTIVITY_LOGS_DRIVER',
            'config'   => 'activity_logs.driver',
        ],
        'http' => [
            'option'   => 'http-driver',
            'question' => 'Where should HTTP logs be stored?',
            'env'      => 'HTTP_LOGS_DRIVER',
            'config'   => 'http_logs.driver',
        ],
    ];

    /** The driver of the Elasticsearch storage, the default for logs and the only storage for these features. */
    private const ELASTICSEARCH = 'elasticsearch';

    /** Features stored only in Elasticsearch, so offered only when its installer is registered. */
    private const ELASTICSEARCH_FEATURES = ['metrics', 'profiles'];

    /** The "What's left" line for the health check, listed once after every storage's steps. */
    private const HEALTH = 'php artisan elastic-audit:health';

    /** Features with a dashboard (on by default), which needs the published assets. */
    private const DASHBOARD_FEATURES = ['activity', 'http', 'metrics'];

    /** Storage .env keys with these endings are written empty to .env.example. */
    private const SECRET_SUFFIXES = ['_PASSWORD', '_API_KEY', '_SECRET', '_TOKEN'];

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
        {--http-driver= : Storage for HTTP logs}
        {--activity-driver= : Storage for activity logs}
        {--no-elasticsearch : Skip the Elasticsearch steps and print them instead}';

    protected $description = 'Set up Elastic Audit features: config files, .env and storage.';

    /** @var list<string> Storage steps not run and health problems, repeated under "What's left". */
    private array $left = [];

    /** @var array<string, string> Storage values written to .env this run. */
    private array $written = [];

    /** Whether a storage installer asked for the health report this run. */
    private bool $healthWanted = false;

    public function handle(): int
    {
        $this->left         = [];
        $this->written      = [];
        $this->healthWanted = false;
        $installers         = $this->storageInstallers();
        $offered            = $this->offeredFeatures($installers);

        if (array_filter(self::ELASTICSEARCH_FEATURES, fn (string $feature): bool => (bool) $this->option($feature) && ! in_array($feature, $offered, true)) !== []) {
            $this->error('Performance and PHP profiles are stored only in Elasticsearch. Install it with composer require tsitsishvili/audit-elasticsearch, or leave out --metrics and --profiles.');

            return self::FAILURE;
        }

        $flagged = array_values(array_filter(
            $offered,
            fn (string $feature): bool => (bool) $this->option('all') || (bool) $this->option($feature),
        ));

        if ($flagged === [] && ! $this->input->isInteractive()) {
            $this->error('Pick features with --all or '.implode('/', array_map(fn (string $feature): string => "--{$feature}", $offered)).'.');

            return self::FAILURE;
        }

        if (($unknown = $this->unknownDriver($installers)) !== null) {
            $this->error($unknown);

            return self::FAILURE;
        }

        $features  = $this->withPerformanceForProfiles($flagged === [] ? $this->askFeatures($offered) : $flagged);
        $drivers   = $this->chooseDrivers($features, $installers);
        $perDriver = $this->featuresPerDriver($drivers, $installers);
        $values    = [];

        foreach (array_keys($perDriver) as $driver) {
            $values += $installers[$driver]->environment($this);
        }

        $this->publishFiles($features, array_keys($perDriver));
        $this->writeEnvironment($features, checklist: $flagged === [], offered: $offered, drivers: $drivers, values: $values);

        $succeeded = true;

        foreach ($perDriver as $driver => $driverFeatures) {
            $succeeded = $installers[$driver]->setUp($this, $driverFeatures) && $succeeded;
        }

        if ($this->healthWanted && ! in_array(self::HEALTH, $this->left, true)) {
            $this->showHealth();
        }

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

    /**
     * The feature's name as the checklist shows it.
     *
     * @internal
     */
    public function featureLabel(string $feature): string
    {
        return self::FEATURES[$feature]['label'];
    }

    /**
     * The storage values written to .env this run; empty when .env could not be written.
     *
     * @internal
     *
     * @return array<string, string>
     */
    public function writtenEnvironment(): array
    {
        return $this->written;
    }

    /** @internal */
    public function isInteractive(): bool
    {
        return $this->input->isInteractive();
    }

    /**
     * Ask for the health report. It is shown once, after every storage setup has run, and its problems are kept for
     * "What's left"; it never changes the exit code. When a storage left steps, health is listed with them instead.
     * For storage installers.
     */
    public function runHealth(): void
    {
        $this->healthWanted = true;
    }

    /**
     * List storage steps under "What's left". For storage installers.
     *
     * @param  list<string>  $commands  Storage steps not run; health follows them, listed once after every storage's.
     */
    public function leaveCommands(array $commands): void
    {
        $this->left = [
            ...array_diff($this->left, [self::HEALTH]),
            ...array_map(fn (string $command): string => "php artisan {$command}", $commands),
            self::HEALTH,
        ];
    }

    private function showHealth(): void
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

    /**
     * The tagged storage installers by driver, in tag order; with none, the storage steps are skipped.
     *
     * @return array<string, StorageInstaller>
     */
    private function storageInstallers(): array
    {
        $installers = [];

        /** @var StorageInstaller $installer */
        foreach ($this->laravel->tagged('elastic-audit.installers') as $installer) {
            $installers[$installer->driver()] ??= $installer;
        }

        return $installers;
    }

    /**
     * @param  array<string, StorageInstaller>  $installers
     * @return list<string> the features that can be set up, in table order
     */
    private function offeredFeatures(array $installers): array
    {
        return array_values(array_filter(
            array_keys(self::FEATURES),
            fn (string $feature): bool => isset($installers[self::ELASTICSEARCH]) || ! in_array($feature, self::ELASTICSEARCH_FEATURES, true),
        ));
    }

    /**
     * The error for a --*-driver option that names no registered storage, or null.
     *
     * @param  array<string, StorageInstaller>  $installers
     */
    private function unknownDriver(array $installers): ?string
    {
        foreach (self::CHOSEN_STORAGE as $feature => $storage) {
            $driver = $this->option($storage['option']);

            if ($driver !== null && ! isset($installers[$driver])) {
                return "Unknown storage driver [{$driver}] for {$this->featureLabel($feature)}. Available: ".implode(', ', array_keys($installers)).'.';
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $offered
     * @return array<int|string>
     */
    private function askFeatures(array $offered): array
    {
        return multiselect(
            label: 'Which features do you want to set up?',
            options: array_map(
                fn (array $feature): string => str_pad($feature['label'], 16).$feature['hint'],
                array_intersect_key(self::FEATURES, array_flip($offered)),
            ),
            default: array_values(array_intersect($this->enabledFeatures(), $offered)),
            required: 'Pick at least one feature.',
        );
    }

    /**
     * The driver of each chosen feature that stores data, in table order. Metrics and profiles use Elasticsearch; the
     * logs use their --*-driver option, else the answer to the storage question, else the default.
     *
     * @param  list<string>  $features
     * @param  array<string, StorageInstaller>  $installers
     * @return array<string, string>
     */
    private function chooseDrivers(array $features, array $installers): array
    {
        $drivers = [];

        foreach ($features as $feature) {
            if (in_array($feature, self::ELASTICSEARCH_FEATURES, true)) {
                $drivers[$feature] = self::ELASTICSEARCH;
            } elseif (isset(self::CHOSEN_STORAGE[$feature]) && $installers !== []) {
                $drivers[$feature] = $this->chooseDriver(self::CHOSEN_STORAGE[$feature], $installers);
            }
        }

        return $drivers;
    }

    /**
     * The option, else the answer to the question (asked only when the run is interactive and more than one storage is
     * registered), else the default: the configured driver when it is registered (so a re-run keeps the storage), else
     * Elasticsearch, else the first storage.
     *
     * @param  array{option: string, question: string, env: string, config: string}  $storage
     * @param  array<string, StorageInstaller>  $installers
     */
    private function chooseDriver(array $storage, array $installers): string
    {
        if ($this->option($storage['option']) !== null) {
            return (string) $this->option($storage['option']);
        }

        $configured = (string) config($storage['config']);
        $default    = match (true) {
            isset($installers[$configured])         => $configured,
            isset($installers[self::ELASTICSEARCH]) => self::ELASTICSEARCH,
            default                                 => (string) array_key_first($installers),
        };

        if (! $this->input->isInteractive() || count($installers) === 1) {
            return $default;
        }

        return (string) select(
            label: $storage['question'],
            options: array_map(fn (StorageInstaller $installer): string => $installer->label(), $installers),
            default: $default,
        );
    }

    /**
     * The chosen features per storage that at least one of them uses, in tag order.
     *
     * @param  array<string, string>  $drivers
     * @param  array<string, StorageInstaller>  $installers
     * @return array<string, list<string>>
     */
    private function featuresPerDriver(array $drivers, array $installers): array
    {
        $perDriver = [];

        foreach (array_keys($installers) as $driver) {
            $features = array_keys($drivers, $driver, true);

            if ($features !== []) {
                $perDriver[$driver] = $features;
            }
        }

        return $perDriver;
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

    /**
     * Publish each storage's files (tag elastic-audit-{driver}), each feature's files and the dashboard assets.
     *
     * @param  list<string>  $features
     * @param  list<string>  $drivers  the storages the features use
     */
    private function publishFiles(array $features, array $drivers): void
    {
        $tags = array_values(array_filter([
            ...array_map(fn (string $driver): string => 'elastic-audit-'.$driver, $drivers),
            ...array_map(fn (string $feature): ?string => self::FEATURES[$feature]['tag'], $features),
            array_intersect($features, self::DASHBOARD_FEATURES) !== [] ? 'elastic-audit-assets' : null,
        ]));

        $targets = array_merge(...array_map(
            fn (string $tag): array => array_values(ServiceProvider::pathsToPublish(null, $tag)),
            $tags,
        ));
        $existed    = array_values(array_filter($targets, 'file_exists'));
        $migrations = database_path('migrations');
        $before     = in_array($migrations, $targets, true) ? $this->migrationFiles($migrations) : null;

        $this->callSilently('vendor:publish', ['--tag' => $tags]);

        foreach (array_diff($targets, [$migrations]) as $target) {
            $this->line((in_array($target, $existed, true) ? 'Kept ' : 'Published ').Str::after($target, base_path().DIRECTORY_SEPARATOR));
        }

        if ($before !== null) {
            $this->keepOneCopyOfEachMigration($migrations, $before);
        }

        // A config file the developer already had is never edited.
        if (in_array('http', $features, true) && ! in_array(config_path('http_logs.php'), $existed, true)) {
            $this->pointHttpConfigAtPublishedEnums(config_path('http_logs.php'));
        }
    }

    /**
     * vendor:publish dates each migration it copies, so a migration the app already has, under any date, arrives again
     * under a new name. Remove those new copies, so a re-run never adds a migration twice, and list each one once.
     *
     * @param  list<string>  $before  the directory's migration files before publishing
     */
    private function keepOneCopyOfEachMigration(string $directory, array $before): void
    {
        $had = [];

        foreach ($before as $file) {
            $had[$this->withoutDate($file)] = $file;
        }

        foreach (array_diff($this->migrationFiles($directory), $before) as $file) {
            $kept = $had[$this->withoutDate($file)] ?? null;

            if ($kept !== null) {
                unlink($directory.DIRECTORY_SEPARATOR.$file);
            }

            $this->line(($kept === null ? 'Published ' : 'Kept ').Str::after($directory.DIRECTORY_SEPARATOR.($kept ?? $file), base_path().DIRECTORY_SEPARATOR));
        }
    }

    /** @return list<string> */
    private function migrationFiles(string $directory): array
    {
        return array_map('basename', glob($directory.DIRECTORY_SEPARATOR.'*.php') ?: []);
    }

    private function withoutDate(string $migration): string
    {
        return (string) preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $migration);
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

    /**
     * @param  list<string>  $features
     * @param  list<string>  $offered
     * @param  array<string, string>  $drivers  per feature, its storage driver
     * @param  array<string, string>  $values  the storages' env values
     */
    private function writeEnvironment(array $features, bool $checklist, array $offered, array $drivers, array $values): void
    {
        $switches = [];

        // The checklist shows every offered feature, so it writes their switches; flags only switch features on. A
        // chosen storage driver is a choice just made too, so like a switch it replaces the value .env has.
        foreach (self::FEATURES as $key => $feature) {
            if (($checklist && in_array($key, $offered, true)) || in_array($key, $features, true)) {
                $switches[$feature['env']] = in_array($key, $features, true) ? 'true' : 'false';
            }

            if (isset(self::CHOSEN_STORAGE[$key], $drivers[$key])) {
                $switches[self::CHOSEN_STORAGE[$key]['env']] = $drivers[$key];
            }
        }

        $env      = new EnvironmentFile($this->laravel->environmentFilePath());
        $parsable = $env->parsable();

        if (! $parsable) {
            $this->warn('.env could not be parsed, so it was left unchanged.');
        }

        // Keys .env already sets keep their values; empty ones (KEY="" too) are filled by overwriting. An unparsable
        // .env cannot say which keys it sets, so all of them are printed.
        $newValues = $parsable ? array_filter($values, fn (string $key): bool => ! $env->has($key), ARRAY_FILTER_USE_KEY) : $values;

        if (! $parsable || ! $env->writable()) {
            $this->info('Add these lines to .env:');

            foreach ([...$switches, ...$newValues] as $key => $value) {
                $this->line("{$key}=".(preg_match('/^[\w.:\/-]*$/', $value) === 1 ? $value : '"'.addcslashes($value, '"\\$').'"'));
            }
        } else {
            $env->write($switches, overwrite: true);
            $env->write($newValues, overwrite: true);

            $example = new EnvironmentFile($this->laravel->environmentPath().DIRECTORY_SEPARATOR.'.env.example');

            if ($example->writable()) {
                $example->write(array_merge($switches, $this->withoutSecrets($values)), overwrite: false);
            }

            $this->written = $newValues;
            $this->useWrittenSwitches($switches);
        }

        if (in_array((string) config('app.name'), ['', 'Laravel'], true)) {
            $this->warn('APP_NAME is "'.config('app.name').'". Logs are grouped by app name, so give this app its own APP_NAME.');
        }
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string> the values with secrets emptied, for .env.example
     */
    private function withoutSecrets(array $values): array
    {
        foreach (array_keys($values) as $key) {
            if (Str::endsWith($key, self::SECRET_SUFFIXES)) {
                $values[$key] = '';
            }
        }

        return $values;
    }

    /**
     * Apply the written switches and drivers to this process's config, so later steps use them.
     *
     * @param  array<string, string>  $switches
     */
    private function useWrittenSwitches(array $switches): void
    {
        foreach (self::FEATURES as $feature) {
            if (isset($switches[$feature['env']])) {
                config([$feature['switch'] => $switches[$feature['env']] === 'true']);
            }
        }

        foreach (self::CHOSEN_STORAGE as $storage) {
            if (isset($switches[$storage['env']])) {
                config([$storage['config'] => $switches[$storage['env']]]);
            }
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
