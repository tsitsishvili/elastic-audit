<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

/**
 * Fits values to the column that holds them, so a long string or an out-of-range number never fails a write.
 *
 * A store keeps a copy of each filterable value in its own column and the full value in `document`, which is what
 * reads return. The copy is cut to the column's width in characters, as MySQL, MariaDB and PostgreSQL count a
 * varchar's length, so multibyte text is never split. NUL bytes are dropped from it first: PostgreSQL text can't hold
 * them, and PHP's driver ends the value at the first one. A filter value is cut the same way before it is compared, so
 * the full value still finds its row. Invalid UTF-8 comes out with `?` in place of the bad bytes, on both sides.
 *
 * Integer copies are clamped to the range their column holds on every supported database, so a negative or huge
 * number from the application never fails a write on MySQL's unsigned columns or PostgreSQL's signed ones.
 */
final class ColumnWidth
{
    /** The largest value a small integer column holds on every supported database (PostgreSQL's smallint). */
    public const SMALL_INTEGER_MAX = 32767;

    /** The largest value an integer column holds on every supported database (PostgreSQL's integer). */
    public const INTEGER_MAX = 2147483647;

    public static function cut(string $value, int $width): string
    {
        return mb_substr(str_replace("\0", '', $value), 0, $width, 'UTF-8');
    }

    /**
     * Cuts every string value in the row whose column has a width.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $widths  column => width in characters
     * @return array<string, mixed>
     */
    public static function fit(array $row, array $widths): array
    {
        foreach ($widths as $column => $width) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $row[$column] = self::cut($row[$column], $width);
            }
        }

        return $row;
    }

    /**
     * A number clamped to the range of an unsigned column: from 0 to $max.
     */
    public static function clamp(?int $value, int $max): ?int
    {
        return $value === null ? null : max(0, min($max, $value));
    }
}
