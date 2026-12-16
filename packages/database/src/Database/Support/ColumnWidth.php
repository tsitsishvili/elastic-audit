<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Database\Support;

/**
 * Fits values to the width of the varchar column that holds them, so a long value never fails a write.
 *
 * A store keeps a copy of each filterable value in its own column and the full value in `document`, which is what
 * reads return. The copy is cut to the column's width in characters, as MySQL, MariaDB and PostgreSQL count a
 * varchar's length, so multibyte text is never split. A filter value is cut the same way before it is compared, so
 * the full value still finds its row. Invalid UTF-8 comes out with `?` in place of the bad bytes, on both sides.
 */
final class ColumnWidth
{
    public static function cut(string $value, int $width): string
    {
        return mb_substr($value, 0, $width, 'UTF-8');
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
}
