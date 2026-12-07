<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Mcp;

use RuntimeException;

/** Thrown by a tool's answer() to refuse the call; the AI gets the generic access message. */
final class AccessDenied extends RuntimeException {}
