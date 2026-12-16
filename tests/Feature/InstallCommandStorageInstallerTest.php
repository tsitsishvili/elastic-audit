<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Env;
use ReflectionProperty;
use Tsitsishvili\ElasticAudit\Console\InstallCommand;
use Tsitsishvili\ElasticAudit\Contracts\Storage\StorageInstaller;
use Tsitsishvili\ElasticAudit\Services\Elasticsearch\LogElasticsearchClientInterface;
use Tsitsishvili\ElasticAudit\Tests\TestCase;

/** The command's side of the storage installer seam, driven by a stand-in installer. */
class InstallCommandStorageInstallerTest extends TestCase
{
    private string $directory;

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_installer_values_reach_env_and_secrets_stay_out_of_the_example(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }

        file_put_contents($this->directory.'/.env', "APP_NAME=shop\nSTORE_PORT=1\n");
        file_put_contents($this->directory.'/.env.example', "APP_NAME=Example\n");
        $installer = $this->recordingInstaller([
            'STORE_HOST'     => 'store.internal',
            'STORE_PORT'     => '2',
            'STORE_PASSWORD' => 'pw',
            'STORE_API_KEY'  => 'key',
            'STORE_SECRET'   => 'sec',
            'STORE_TOKEN'    => 'tok',
        ]);
        $this->useInstaller($installer);

        $this->artisan('elastic-audit:install', ['--activity' => true, '--profiles' => true, '--no-interaction' => true])
            ->assertSuccessful();

        $this->assertSame(['activity', 'metrics', 'profiles'], $installer->features);
        // STORE_PORT is already set in .env, so it keeps its value and is not reported as written.
        $this->assertSame(
            ['STORE_HOST' => 'store.internal', 'STORE_PASSWORD' => 'pw', 'STORE_API_KEY' => 'key', 'STORE_SECRET' => 'sec', 'STORE_TOKEN' => 'tok'],
            $installer->written,
        );

        $env = $this->env('.env');
        $this->assertSame('1', $env['STORE_PORT']);
        $this->assertSame('tok', $env['STORE_TOKEN']);

        $example = $this->env('.env.example');
        $this->assertSame('store.internal', $example['STORE_HOST']);
        $this->assertSame('2', $example['STORE_PORT']);
        $this->assertSame('true', $example['ACTIVITY_LOGS_ENABLED']);

        foreach (['STORE_PASSWORD', 'STORE_API_KEY', 'STORE_SECRET', 'STORE_TOKEN'] as $secret) {
            $this->assertSame('', $example[$secret], $secret);
        }
    }

    public function test_failed_setup_exits_with_one(): void
    {
        $this->useInstaller($this->recordingInstaller([], succeeds: false));

        $this->artisan('elastic-audit:install', ['--activity' => true, '--no-interaction' => true])
            ->expectsOutputToContain("What's left:")
            ->assertExitCode(1);
    }

    public function test_without_an_installer_the_storage_steps_are_skipped(): void
    {
        $client = $this->createMock(LogElasticsearchClientInterface::class);
        $client->expects($this->never())->method($this->anything());
        $this->app->instance(LogElasticsearchClientInterface::class, $client);
        $this->useInstaller(null);

        $this->artisan('elastic-audit:install', ['--activity' => true, '--no-interaction' => true])
            ->doesntExpectOutputToContain('php artisan elastic-audit:health')
            ->expectsOutputToContain("What's left:")
            ->assertSuccessful();

        $this->assertSame('true', $this->env('.env')['ACTIVITY_LOGS_ENABLED']);
    }

    protected function defineEnvironment($app): void
    {
        $this->directory = sys_get_temp_dir().'/elastic-audit-install-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/.env', "APP_NAME=shop\n");

        $app->useConfigPath($this->directory.'/config');
        $app->useAppPath($this->directory.'/app');
        $app->usePublicPath($this->directory.'/public');
        $app->useEnvironmentPath($this->directory);
        $app['config']->set('app.name', 'shop');
    }

    /** @param  array<string, string>  $values */
    private function recordingInstaller(array $values, bool $succeeds = true): StorageInstaller
    {
        return new class($values, $succeeds) implements StorageInstaller
        {
            /** @var list<string> */
            public array $features = [];

            /** @var array<string, string> What the command reported as written to .env, seen from setUp(). */
            public array $written = [];

            /** @param  array<string, string>  $values */
            public function __construct(private readonly array $values, private readonly bool $succeeds) {}

            public function setUp(InstallCommand $command, array $features): bool
            {
                $this->features = $features;
                $this->written  = $command->writtenEnvironment();

                return $this->succeeds;
            }

            public function driver(): string
            {
                return 'recording';
            }

            public function label(): string
            {
                return 'Recording';
            }

            public function environment(InstallCommand $command): array
            {
                return $this->values;
            }
        };
    }

    /** Replace the tagged storage installers with the given one, or with none. */
    private function useInstaller(?StorageInstaller $installer): void
    {
        $tags = new ReflectionProperty(Container::class, 'tags');
        $all  = $tags->getValue($this->app);

        $all['elastic-audit.installers'] = [];

        if ($installer !== null) {
            $this->app->instance('test.storage-installer', $installer);
            $all['elastic-audit.installers'][] = 'test.storage-installer';
        }

        $tags->setValue($this->app, $all);
    }

    /** @return array<string, string|null> */
    private function env(string $file): array
    {
        return Dotenv::parse((string) file_get_contents($this->directory.'/'.$file));
    }
}
