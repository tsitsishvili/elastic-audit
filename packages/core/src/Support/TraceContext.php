<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use Throwable;
use Tsitsishvili\ElasticAudit\Contracts\ActiveTraceProvider;

final readonly class TraceContext
{
    public function __construct(
        public ?string $traceId = null,
        public ?string $spanId = null,
        public ?string $traceParent = null,
        public ?bool $sampled = null,
        public ?string $traceState = null,
    ) {}

    /** Resolve and validate W3C trace context from HTTP headers. */
    public static function fromTraceParent(?string $traceParent, ?string $traceState = null): self
    {
        $traceParent = self::normalizeHeader($traceParent);
        $traceState  = self::normalizeTraceState($traceState);

        if ($traceParent === null) {
            return new self(traceState: $traceState);
        }

        $parts = explode('-', $traceParent);

        if (count($parts) < 4) {
            return new self(traceParent: $traceParent, traceState: $traceState);
        }

        [$version, $traceId, $spanId, $flags] = array_slice($parts, 0, 4);

        if ($version === 'ff'
            || preg_match('/^[a-f0-9]{2}$/', $version) !== 1
            || ($version === '00' && count($parts) !== 4)
            || ! self::isTraceId($traceId)
            || ! self::isSpanId($spanId)
            || preg_match('/^[a-f0-9]{2}$/', $flags) !== 1) {
            return new self(traceParent: $traceParent, traceState: $traceState);
        }

        return new self(
            traceId: $traceId,
            spanId: $spanId,
            traceParent: $traceParent,
            sampled: (hexdec($flags) & 1) === 1,
            traceState: $traceState,
        );
    }

    /**
     * Prefer explicit caller-provided fields, falling back to traceparent.
     *
     * Explicit ids are stored as given (trimmed, lowercased), as they were in
     * 4.x: audit documents may correlate on non-W3C ids such as request UUIDs.
     * Propagation still validates through toTraceParent().
     */
    public static function merge(
        ?string $traceId = null,
        ?string $spanId = null,
        ?string $traceParent = null,
        ?string $traceState = null,
        ?self $active = null,
    ): self {
        $parsed = self::fromTraceParent($traceParent, $traceState);

        // The active trace only fills in when nothing explicit or inbound names one.
        // traceParent is never taken from it: an audit document must not invent a header.
        if ($active !== null && self::normalizeHeader($traceId) === null && $parsed->traceId === null) {
            $parsed = new self(
                traceId: $active->traceId,
                spanId: $parsed->spanId ?? $active->spanId,
                traceParent: $parsed->traceParent,
                sampled: $active->sampled,
                traceState: $parsed->traceState ?? $active->traceState,
            );
        }

        return new self(
            traceId: self::normalizeHeader($traceId) ?? $parsed->traceId,
            spanId: self::normalizeHeader($spanId) ?? $parsed->spanId,
            traceParent: self::normalizeHeader($traceParent) ?? $parsed->traceParent,
            sampled: $parsed->sampled,
            traceState: $parsed->traceState,
        );
    }

    /** The trace the metrics recorder has open right now, if any. Never throws. */
    public static function active(): ?self
    {
        try {
            if (! config('elastic_audit_metrics.enabled') || ! app()->bound(ActiveTraceProvider::class)) {
                return null;
            }

            return app(ActiveTraceProvider::class)->propagationContext();
        } catch (Throwable) {
            return null;
        }
    }

    public function toTraceParent(?string $spanId = null, ?bool $sampled = null): ?string
    {
        $spanId ??= $this->spanId;

        if ($this->traceId === null || $spanId === null
            || ! self::isTraceId($this->traceId) || ! self::isSpanId($spanId)) {
            return null;
        }

        return sprintf('00-%s-%s-%s', $this->traceId, $spanId, ($sampled ?? $this->sampled) ? '01' : '00');
    }

    private static function normalizeHeader(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = strtolower(trim($value));

        return $value === '' ? null : $value;
    }

    private static function normalizeTraceState(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > 512 || preg_match('/[\r\n]/', $value) === 1) {
            return null;
        }

        $members = array_map('trim', explode(',', $value));

        if (count($members) > 32) {
            return null;
        }

        foreach ($members as $member) {
            if (preg_match(
                '/^(?:[a-z][a-z0-9_\-*\/]{0,255}|[a-z0-9_\-*\/]{1,241}@[a-z][a-z0-9_\-*\/]{0,13})=([\x20-\x2b\x2d-\x3c\x3e-\x7e]{1,256})$/',
                $member,
                $matches,
            ) !== 1 || trim($matches[1]) !== $matches[1]) {
                return null;
            }
        }

        return implode(',', $members);
    }

    private static function normalizeId(?string $value, int $length): ?string
    {
        $value = self::normalizeHeader($value);

        return $value !== null
            && preg_match('/^[a-f0-9]{'.$length.'}$/', $value) === 1
            && $value !== str_repeat('0', $length)
                ? $value
                : null;
    }

    private static function isTraceId(string $value): bool
    {
        return self::normalizeId($value, 32) !== null;
    }

    private static function isSpanId(string $value): bool
    {
        return self::normalizeId($value, 16) !== null;
    }
}
