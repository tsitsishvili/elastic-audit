<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Storage;

use InvalidArgumentException;

final class UnknownStoreDriver extends InvalidArgumentException
{
    public static function for(string $subsystem, string $driver): self
    {
        $label = $subsystem === AuditStores::ACTIVITY ? 'Activity logs' : 'HTTP logs';

        return new self("{$label} use the [{$driver}] storage driver, which no installed package provides.");
    }
}
