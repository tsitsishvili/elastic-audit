<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

use Closure;
use Illuminate\Contracts\Container\Container;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;

final class AuditStores
{
    public const HTTP = 'http_logs';

    public const ACTIVITY = 'activity_logs';

    /** @var array<string, array<string, Closure(Container): (HttpLogStore|ActivityLogStore)>> */
    private array $factories = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(Container): (HttpLogStore|ActivityLogStore)  $factory
     */
    public function extend(string $subsystem, string $driver, Closure $factory): void
    {
        $this->factories[$subsystem][$driver] = $factory;
    }

    public function driver(string $subsystem): string
    {
        return (string) ($this->container->make('config')->get("{$subsystem}.driver") ?: 'elasticsearch');
    }

    public function has(string $subsystem, string $driver): bool
    {
        return isset($this->factories[$subsystem][$driver]);
    }

    /**
     * @return list<string>
     */
    public function drivers(string $subsystem): array
    {
        return array_keys($this->factories[$subsystem] ?? []);
    }

    public function http(): HttpLogStore
    {
        /** @var HttpLogStore */
        return $this->resolve(self::HTTP);
    }

    public function activity(): ActivityLogStore
    {
        /** @var ActivityLogStore */
        return $this->resolve(self::ACTIVITY);
    }

    private function resolve(string $subsystem): HttpLogStore|ActivityLogStore
    {
        $driver = $this->driver($subsystem);

        if (! $this->has($subsystem, $driver)) {
            throw UnknownStoreDriver::for($subsystem, $driver);
        }

        return $this->factories[$subsystem][$driver]($this->container);
    }
}
