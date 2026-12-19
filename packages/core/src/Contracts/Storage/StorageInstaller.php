<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Contracts\Storage;

use Tsitsishvili\ElasticAudit\Console\InstallCommand;

/**
 * The storage part of elastic-audit:install. Implementations are tagged elastic-audit.installers.
 */
interface StorageInstaller
{
    /**
     * Runs the storage setup; false makes the installer exit with 1.
     *
     * @param  list<string>  $features  the chosen features this storage holds
     */
    public function setUp(InstallCommand $command, array $features): bool;

    /** The driver name, as the *_DRIVER settings use it. */
    public function driver(): string;

    /** The storage name shown to the developer. */
    public function label(): string;

    /**
     * Env values this storage needs; asks for them when the run is interactive.
     *
     * @return array<string, string>
     */
    public function environment(InstallCommand $command): array;
}
