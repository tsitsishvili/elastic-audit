<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

final class SqlStatementNormalizer
{
    /**
     * Remove comments and literal values without ever substituting bindings.
     *
     * For the MySQL family, $backslashEscapes says whether the connection's sql_mode lets a
     * backslash escape inside a literal (false under NO_BACKSLASH_ESCAPES), or null when that
     * is unknown. Other drivers ignore it. A statement whose literals cannot be told apart
     * from its SQL keeps only its leading keyword.
     */
    public function normalize(
        string $sql,
        int $maxBytes = 4096,
        ?string $driver = null,
        ?bool $backslashEscapes = null,
    ): string {
        $driver = strtolower($driver ?? 'unknown');
        // Standard SQL has no backslash escapes, and MySQL drops them under NO_BACKSLASH_ESCAPES.
        // Honouring one where the database does not would end a literal like 'C:\' late and
        // leak the next literal.
        $modeDependent        = in_array($driver, ['mysql', 'mariadb', 'singlestore', 'unknown'], true);
        $escapes              = $modeDependent && ($backslashEscapes ?? true);
        [$sanitized, $closed] = $this->sanitize($sql, $driver, $escapes);
        $trusted              = $closed;
        // A server setting decides: MySQL's sql_mode, when the caller does not know it, and
        // PostgreSQL's standard_conforming_strings, which a connection's config never states.
        $settingUnknown = ($modeDependent && $backslashEscapes === null) || $driver === 'pgsql';

        if ($trusted && $settingUnknown && str_contains($sql, '\\')) {
            // A reading counts only if the other one agrees.
            $trusted = $this->sanitize($sql, $driver, ! $escapes) === [$sanitized, true];
        }

        // Every literal of a statement the database accepted is closed. A reading that leaves
        // one open, or that the other reading contradicts, took some literal's contents for SQL.
        $sql = $trusted ? $sanitized : $this->leadingKeyword($sanitized);
        $sql = preg_replace('/\s+/', ' ', trim($sql)) ?? trim($sql);

        return mb_strcut($sql, 0, max(1, $maxBytes), 'UTF-8');
    }

    public function fingerprint(string $normalizedSql): string
    {
        return hash('sha256', strtolower($normalizedSql));
    }

    public function operation(string $normalizedSql): string
    {
        if (preg_match('/^\s*([a-z]+)/i', $normalizedSql, $matches) !== 1) {
            return 'query';
        }

        return strtolower($matches[1]);
    }

    /**
     * @return array{string, bool} the statement without literals and comments, and whether
     *                             every quote and block comment in it was closed
     */
    private function sanitize(string $sql, string $driver, bool $backslashEscapes): array
    {
        $length              = strlen($sql);
        $normalized          = '';
        $closed              = true;
        $doubleQuotesAreData = ! in_array($driver, ['pgsql', 'oci', 'oracle'], true);
        $hashStartsComment   = in_array($driver, ['mysql', 'mariadb', 'singlestore', 'unknown'], true);
        // Oracle q'[...]' literals may hold unescaped single quotes.
        $alternativeQuoting = in_array($driver, ['oci', 'oracle'], true);

        for ($offset = 0; $offset < $length;) {
            $character = $sql[$offset];

            if ($character === "'" && $alternativeQuoting && $this->isAlternativeQuote($sql, $offset)) {
                $end = $this->alternativeQuoteEnd($sql, $offset);
                $normalized .= '?';
                $closed = $closed && $end !== null;
                $offset = $end ?? $length;

                continue;
            }

            if ($character === "'") {
                $end = $this->quotedEnd(
                    $sql,
                    $offset,
                    "'",
                    $backslashEscapes || ($driver === 'pgsql' && $this->isEscapeStringPrefix($sql, $offset)),
                );
                $normalized .= '?';
                $closed = $closed && $end !== null;
                $offset = $end ?? $length;

                continue;
            }

            if ($character === '"') {
                $end = $this->quotedEnd($sql, $offset, '"', $doubleQuotesAreData && $backslashEscapes);
                $normalized .= $doubleQuotesAreData
                    ? '?'
                    : substr($sql, $offset, ($end ?? $length) - $offset);
                $closed = $closed && $end !== null;
                $offset = $end ?? $length;

                continue;
            }

            if ($character === '`') {
                // No database escapes a backtick with a backslash, whatever its sql_mode.
                $end = $this->quotedEnd($sql, $offset, '`', false);
                $normalized .= substr($sql, $offset, ($end ?? $length) - $offset);
                $closed = $closed && $end !== null;
                $offset = $end ?? $length;

                continue;
            }

            if ($character === '[' && in_array($driver, ['sqlsrv', 'dblib'], true)) {
                $end = $this->bracketedIdentifierEnd($sql, $offset);
                $normalized .= substr($sql, $offset, ($end ?? $length) - $offset);
                $closed = $closed && $end !== null;
                $offset = $end ?? $length;

                continue;
            }

            $dollarQuoteTag = $character === '$' ? $this->dollarQuoteTag($sql, $offset) : null;

            if ($dollarQuoteTag !== null) {
                $closing = strpos($sql, $dollarQuoteTag, $offset + strlen($dollarQuoteTag));
                $normalized .= '?';
                $closed = $closed && $closing !== false;
                $offset = $closing === false ? $length : $closing + strlen($dollarQuoteTag);

                continue;
            }

            if (substr($sql, $offset, 2) === '/*') {
                $end = $this->blockCommentEnd($sql, $offset);
                $normalized .= ' ';
                $closed = $closed && $end !== null;
                $offset = $end ?? $length;

                continue;
            }

            if (substr($sql, $offset, 2) === '--' || ($character === '#' && $hashStartsComment)) {
                $normalized .= ' ';
                $lineEnd = strcspn($sql, "\r\n", $offset);
                $offset += $lineEnd;

                continue;
            }

            $number = $this->numberAt($sql, $offset);

            if ($number !== null) {
                $normalized .= '?';
                $offset += strlen($number);

                continue;
            }

            $normalized .= $character;
            $offset++;
        }

        return [$normalized, $closed];
    }

    /** The statement's first word, which comes before every literal however they are read. */
    private function leadingKeyword(string $sanitized): string
    {
        return preg_match('/^\s*([a-z]+)/i', $sanitized, $matches) === 1 ? $matches[1] : '?';
    }

    /** The offset just past the closing quote, or null when the quote never closes. */
    private function quotedEnd(string $sql, int $offset, string $quote, bool $backslashEscapes): ?int
    {
        $length = strlen($sql);

        for ($cursor = $offset + 1; $cursor < $length; $cursor++) {
            if ($backslashEscapes && $sql[$cursor] === '\\') {
                $cursor++;

                continue;
            }

            if ($sql[$cursor] !== $quote) {
                continue;
            }

            if (($sql[$cursor + 1] ?? null) === $quote) {
                $cursor++;

                continue;
            }

            return $cursor + 1;
        }

        return null;
    }

    /** PostgreSQL E'...' strings are the one place it honours backslash escapes. */
    private function isEscapeStringPrefix(string $sql, int $quoteOffset): bool
    {
        // Explicit bounds: a negative string offset reads from the end in PHP.
        $prefix = $quoteOffset > 0 ? $sql[$quoteOffset - 1] : '';
        $before = $quoteOffset > 1 ? $sql[$quoteOffset - 2] : '';

        return ($prefix === 'E' || $prefix === 'e')
            && ! ctype_alnum($before)
            && $before !== '_';
    }

    private function bracketedIdentifierEnd(string $sql, int $offset): ?int
    {
        $length = strlen($sql);

        for ($cursor = $offset + 1; $cursor < $length; $cursor++) {
            if ($sql[$cursor] !== ']') {
                continue;
            }

            if (($sql[$cursor + 1] ?? null) === ']') {
                $cursor++;

                continue;
            }

            return $cursor + 1;
        }

        return null;
    }

    /** Whether the quote at $offset opens an Oracle q'[...]' (or nq'...') literal. */
    private function isAlternativeQuote(string $sql, int $offset): bool
    {
        return preg_match('/(?:^|[^a-z0-9_$#])n?q$/i', substr($sql, max(0, $offset - 3), min(3, $offset))) === 1;
    }

    private function alternativeQuoteEnd(string $sql, int $offset): ?int
    {
        $delimiter = $sql[$offset + 1] ?? '';
        $closing   = ['[' => ']', '{' => '}', '(' => ')', '<' => '>'][$delimiter] ?? $delimiter;
        $end       = $delimiter === '' ? false : strpos($sql, $closing."'", $offset + 2);

        return $end === false ? null : $end + 2;
    }

    private function dollarQuoteTag(string $sql, int $offset): ?string
    {
        if (preg_match('/\G\$(?:[a-z_][a-z0-9_]*)?\$/i', $sql, $matches, 0, $offset) !== 1) {
            return null;
        }

        return $matches[0];
    }

    private function blockCommentEnd(string $sql, int $offset): ?int
    {
        $length = strlen($sql);
        $depth  = 1;

        for ($cursor = $offset + 2; $cursor < $length;) {
            $pair = substr($sql, $cursor, 2);

            if ($pair === '/*') {
                $depth++;
                $cursor += 2;

                continue;
            }

            if ($pair === '*/') {
                $depth--;
                $cursor += 2;

                if ($depth === 0) {
                    return $cursor;
                }

                continue;
            }

            $cursor++;
        }

        return null;
    }

    private function numberAt(string $sql, int $offset): ?string
    {
        $character = $sql[$offset];
        $previous  = $sql[$offset - 1] ?? null;

        if (! ctype_digit($character)
            && ! ($character === '.' && ctype_digit($sql[$offset + 1] ?? ''))) {
            return null;
        }

        if (is_string($previous) && (ctype_alnum($previous) || $previous === '_')) {
            return null;
        }

        // \G with an offset, not substr(): copying the tail per number made a 100k-id IN list take ~1 s.
        if (preg_match(
            '/\G(?:0x[0-9a-f]+|0b[01]+|(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)/i',
            $sql,
            $matches,
            0,
            $offset,
        ) !== 1) {
            return null;
        }

        return $matches[0];
    }
}
