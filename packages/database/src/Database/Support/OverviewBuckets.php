<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * The time buckets of a database overview, folded from rows the database groups by 15-minute UTC slot.
 *
 * A store groups its filtered rows by slotExpression(), passes each slot's start to bucketOf() and adds the slot's
 * counts to the totals of the bucket it names. fill() then lists the buckets as Elasticsearch fills a date histogram
 * with `extended_bounds`: across the whole from–to window when both are set, widened to every bucket with rows, and
 * without both, from the first bucket with rows to the last.
 *
 * The window comes from the `interval` (`1h` or `1d`; `1h` otherwise), `timezone` (UTC when empty), `from` and `to`
 * filters, with `to` read as FilterRange::histogramBounds() reads it.
 */
final class OverviewBuckets
{
    /**
     * Seconds of UTC time a slot spans. Every zone offset in use is a whole number of quarter hours, so each slot lies
     * inside one local hour and one local day, and slots fold into buckets exactly.
     */
    public const SLOT_SECONDS = 900;

    private const HOUR = 3600;

    private const DAY = 86400;

    private readonly DateTimeZone $zone;

    /** Unix timestamp of the first slot with rows. */
    private ?int $firstSlot = null;

    /** Unix timestamp of the last slot with rows. */
    private ?int $lastSlot = null;

    /**
     * Hourly bucket starts already looked up, by offset and then by local hour. Every slot of a local hour on one
     * offset is in the same bucket (an hour around a change of the clocks may hold more than one such hour).
     *
     * @var array<int, array<int, string>>
     */
    private array $hourStarts = [];

    /**
     * Daily bucket starts already looked up, by local date. A local date is one bucket.
     *
     * @var array<int, string>
     */
    private array $dayStarts = [];

    private function __construct(
        private readonly ?CarbonImmutable $from,
        private readonly ?CarbonImmutable $to,
        private readonly string $interval,
        private readonly string $timezone,
    ) {
        $this->zone = new DateTimeZone($timezone);
    }

    /**
     * The buckets the overview filters ask for. A window with both ends is checked before any row is read.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws RuntimeException when the from–to window holds more than TimeBuckets::MAX_BUCKETS buckets
     */
    public static function fromFilters(array $filters): self
    {
        $interval = in_array($filters['interval'] ?? null, ['1h', '1d'], true) ? (string) $filters['interval'] : '1h';
        $timezone = empty($filters['timezone']) ? 'UTC' : (string) $filters['timezone'];

        [$from, $to] = FilterRange::histogramBounds($filters);

        // A window too wide to chart is refused before its rows are scanned; one that rows widen is refused by fill().
        if ($from !== null && $to !== null) {
            TimeBuckets::ensureWithinLimit($from, $to, $interval, $timezone);
        }

        return new self($from, $to, $interval, $timezone);
    }

    /**
     * SQL for the start of the slot that holds a datetime column's value, in seconds since the Unix epoch.
     */
    public static function slotExpression(ConnectionInterface $connection, string $column): string
    {
        $epoch = EpochExpression::for($connection, $column);

        return "{$epoch} - {$epoch} % ".self::SLOT_SECONDS;
    }

    /**
     * The start of the bucket that holds a slot with rows. The window then covers that bucket.
     *
     * Only the first slot of each local hour or day is looked up in TimeBuckets; the rest reuse its answer, whatever
     * order the database returns the slots in.
     */
    public function bucketOf(int $slot): string
    {
        $this->firstSlot = $this->firstSlot === null ? $slot : min($this->firstSlot, $slot);
        $this->lastSlot  = $this->lastSlot === null ? $slot : max($this->lastSlot, $slot);

        $offset = $this->zone->getOffset(new DateTimeImmutable('@'.$slot));

        if ($this->interval === '1d') {
            return $this->dayStarts[self::floor($slot + $offset, self::DAY)]
                ??= TimeBuckets::startForTimestamp($slot, $this->interval, $this->zone);
        }

        return $this->hourStarts[$offset][self::floor($slot + $offset, self::HOUR)]
            ??= TimeBuckets::startForTimestamp($slot, $this->interval, $this->zone);
    }

    /**
     * Every bucket of the window in order, each with its totals, or $empty for a bucket without rows.
     *
     * @template T
     *
     * @param  array<string, T>  $totals  by bucket start, as bucketOf() names them
     * @param  T  $empty
     * @return array<string, T>
     *
     * @throws RuntimeException when the window holds more than TimeBuckets::MAX_BUCKETS buckets
     */
    public function fill(array $totals, mixed $empty): array
    {
        $times = $this->firstSlot === null || $this->lastSlot === null ? [] : [$this->firstSlot, $this->lastSlot];

        if ($this->from !== null && $this->to !== null && $this->from <= $this->to) {
            array_push($times, $this->from->getTimestamp(), $this->to->getTimestamp());
        }

        if ($times === []) {
            return [];
        }

        $first   = CarbonImmutable::createFromTimestampUTC(min($times));
        $last    = CarbonImmutable::createFromTimestampUTC(max($times));
        $buckets = [];

        foreach (TimeBuckets::range($first, $last, $this->interval, $this->timezone) as $start) {
            $buckets[$start] = $totals[$start] ?? $empty;
        }

        return $buckets;
    }

    /**
     * $value divided by $unit, rounded down, so times before 1970 count down as later ones count up.
     */
    private static function floor(int $value, int $unit): int
    {
        return intdiv($value - (($value % $unit) + $unit) % $unit, $unit);
    }
}
