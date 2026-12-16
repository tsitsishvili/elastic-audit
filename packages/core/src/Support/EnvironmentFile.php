<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Support\Env;

final class EnvironmentFile
{
    private readonly bool $writerAvailable;

    /** $writerAvailable null means Env::writeVariables() exists (Laravel 12.15+). */
    public function __construct(private readonly string $path, ?bool $writerAvailable = null)
    {
        $this->writerAvailable = $writerAvailable ?? method_exists(Env::class, 'writeVariables');
    }

    public function writable(): bool
    {
        return $this->writerAvailable && is_file($this->path);
    }

    /** False when the file exists but cannot be parsed; has() would throw then. */
    public function parsable(): bool
    {
        try {
            $this->values();

            return true;
        } catch (InvalidFileException) {
            return false;
        }
    }

    /**
     * True when the file has an uncommented KEY= line with a non-empty value.
     *
     * @throws InvalidFileException
     */
    public function has(string $key): bool
    {
        return ($this->values()[$key] ?? '') !== '';
    }

    /** @param  array<string, string>  $variables */
    public function write(array $variables, bool $overwrite): void
    {
        Env::writeVariables($variables, $this->path, $overwrite);
    }

    /**
     * @return array<string, string|null>
     *
     * @throws InvalidFileException
     */
    private function values(): array
    {
        return is_file($this->path) ? Dotenv::parse((string) file_get_contents($this->path)) : [];
    }
}
