<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services;

final class EndpointNormalizer
{
    private const MAX_PATH_BYTES = 2048;

    /**
     * @return array{host: ?string, path: ?string}
     */
    public function normalize(string $url, bool $includePath = true): array
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return ['host' => null, 'path' => null];
        }

        $host = isset($parts['host'])
            ? mb_strcut(strtolower((string) $parts['host']), 0, 253, 'UTF-8')
            : null;
        $path = null;

        if ($includePath) {
            $segments = array_map(
                fn (string $segment): string => $this->normalizeSegment($segment),
                explode('/', (string) ($parts['path'] ?? '/')),
            );
            $path = mb_strcut(implode('/', $segments), 0, self::MAX_PATH_BYTES, 'UTF-8');
        }

        return ['host' => $host, 'path' => $path];
    }

    private function normalizeSegment(string $segment): string
    {
        // Matrix parameters (;jsessionid=...) carry values, never route words.
        $segment = explode(';', $segment, 2)[0];

        return $this->isOpaque($segment) ? '{id}' : $segment;
    }

    /**
     * Whether a path segment is an identifier or a token rather than a route word. Ids and
     * tokens embedded in a path (/bot123:AAH.../sendMessage, /reset/{token}) must not be indexed.
     */
    private function isOpaque(string $segment): bool
    {
        if ($segment === '') {
            return false;
        }

        // Numeric ids, emails, UUIDs and long hex.
        if (preg_match('/^\d+$|@|^[0-9a-f]{8}-[0-9a-f-]{27,}$|^[0-9a-f]{16,}$/i', $segment) === 1) {
            return true;
        }

        // Digits among other characters make an id or a token (cus_N8x9aBcDeF, x9Kq2, 2026-12-19),
        // unless one number sits in a short name of one case (v2, oauth2, x509, i18n, 2fa).
        if (preg_match('/\d/', $segment) === 1) {
            return strlen($segment) >= 8
                || preg_match('/^(?:[a-z]*\d{1,4}[a-z]*|[A-Z]*\d{1,4}[A-Z]*)$/', $segment) !== 1;
        }

        // Letters alone: random ones read unlike words, camelCased ones (getChatId) included.
        // Two lowercase letters each boxed in by capitals (NaSr) are random.
        if (preg_match_all('/(?<=[A-Z])[a-z](?=[A-Z])/', $segment) >= 2) {
            return true;
        }

        // Split into words at punctuation and camelCase humps (getHTTPStatus: get, HTTP, Status).
        $words = preg_split('/[^A-Za-z]+|(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $segment, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $short = 0;

        foreach ($words as $word) {
            // No word has six consonants in a row (y counts as a vowel).
            if (preg_match('/[b-df-hj-np-tv-xz]{6,}/i', $word) === 1) {
                return true;
            }

            $short += strlen($word) <= 2 ? 1 : 0;
        }

        // Nor is a name mostly one- and two-letter words (kp, FT, k, Uvekbfl).
        return count($words) >= 3 && $short * 2 > count($words);
    }
}
