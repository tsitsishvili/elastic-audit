<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use Dotenv\Dotenv;
use Illuminate\Support\Env;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Support\EnvironmentFile;

class EnvironmentFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'env');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function test_writes_new_keys_and_overwrites_only_when_asked(): void
    {
        $this->skipWithoutWriter();

        file_put_contents($this->path, "HTTP_LOGS_ENABLED=false\n");
        $file = new EnvironmentFile($this->path, true);

        $file->write(['HTTP_LOGS_ENABLED' => 'true', 'NEW_KEY' => 'x'], false);
        $this->assertSame(['HTTP_LOGS_ENABLED' => 'false', 'NEW_KEY' => 'x'], $this->read());

        $file->write(['HTTP_LOGS_ENABLED' => 'true', 'NEW_KEY' => 'x'], true);
        $this->assertSame('true', $this->read()['HTTP_LOGS_ENABLED']);
    }

    public function test_has_ignores_comments_and_empty_values(): void
    {
        file_put_contents($this->path, "# LOG_ELASTICSEARCH_HOST=a\nLOG_ELASTICSEARCH_PORT=\nAPP_NAME=x\n");
        $file = new EnvironmentFile($this->path, true);

        $this->assertFalse($file->has('LOG_ELASTICSEARCH_HOST'));
        $this->assertFalse($file->has('LOG_ELASTICSEARCH_PORT'));
        $this->assertTrue($file->has('APP_NAME'));
    }

    public function test_password_with_special_characters_round_trips(): void
    {
        $this->skipWithoutWriter();

        file_put_contents($this->path, "APP_NAME=x\n");

        (new EnvironmentFile($this->path, true))->write(['LOG_ELASTICSEARCH_PASSWORD' => 'p@ss w#rd"x'], false);

        $this->assertSame('p@ss w#rd"x', $this->read()['LOG_ELASTICSEARCH_PASSWORD']);
    }

    public function test_parsable_is_false_only_for_a_file_dotenv_rejects(): void
    {
        file_put_contents($this->path, "APP_NAME=x\n");
        $this->assertTrue((new EnvironmentFile($this->path, true))->parsable());
        $this->assertTrue((new EnvironmentFile($this->path.'.missing', true))->parsable());

        // Every phpdotenv version rejects a name with a space.
        file_put_contents($this->path, "APP NAME=x\n");
        $this->assertFalse((new EnvironmentFile($this->path, true))->parsable());
    }

    public function test_not_writable_without_file_or_writer(): void
    {
        $this->assertFalse((new EnvironmentFile($this->path.'.missing', true))->writable());
        $this->assertFalse((new EnvironmentFile($this->path, false))->writable());
        $this->assertTrue((new EnvironmentFile($this->path, true))->writable());
    }

    private function skipWithoutWriter(): void
    {
        if (! method_exists(Env::class, 'writeVariables')) {
            $this->markTestSkipped('Env::writeVariables needs Laravel 12.15+');
        }
    }

    /** @return array<string, string|null> */
    private function read(): array
    {
        return Dotenv::parse((string) file_get_contents($this->path));
    }
}
