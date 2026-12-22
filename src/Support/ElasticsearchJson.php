<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Support;

use JsonException;

/**
 * The JSON this driver sends documents as and reads search responses from.
 *
 * The Elasticsearch PHP client encodes and decodes at JSON's default depth of 512 levels, and a record goes past it:
 * the core decodes an HTTP body up to 511 levels deep and a record holds it two levels down. The client sends a body
 * that is text already as it is and gives a response as text, so both are done here with this driver's own depth.
 */
final class ElasticsearchJson
{
    /**
     * The most levels of arrays a document may nest and still be sent whole. Elasticsearch refuses a document that
     * nests deeper with a document_parsing_exception: 1,000 levels is the default limit of its JSON parser (seen on
     * 9.5.2).
     */
    public const MAX_DEPTH = 1000;

    /**
     * A search response holds a document four levels down, in `hits.hits[]._source`, and json_decode() needs a depth
     * one more than json_encode()'s to take the same value.
     */
    private const RESPONSE_DEPTH = self::MAX_DEPTH + 4 + 1;

    /** The levels kept of a document that could not be sent whole. */
    private const KEPT_DEPTH = 64;

    private const TOO_DEEP = '[removed by elastic-audit: nested more than 64 levels deep]';

    /** The same encoding the Elasticsearch client sends documents with. */
    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /**
     * A document as the JSON text sent for it. One that can't be sent as it is, because it nests deeper than MAX_DEPTH
     * or holds INF or NAN, loses only those parts: what lies past KEPT_DEPTH levels becomes a note, and the numbers
     * become their names. So such a document keeps neither itself nor the documents sent with it out of the index.
     *
     * @param  array<array-key, mixed>  $document
     */
    public static function document(array $document): string
    {
        // As the client sends an empty document.
        if ($document === []) {
            return '{}';
        }

        try {
            return json_encode($document, self::JSON_FLAGS, self::MAX_DEPTH);
        } catch (JsonException) {
            // PARTIAL_OUTPUT wins over THROW: anything else JSON has no form for is sent as null.
            return json_encode(self::reduced($document, self::KEPT_DEPTH), self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR, self::MAX_DEPTH);
        }
    }

    /**
     * The rows of a bulk request as its body: a line for each row, and a newline after every line as the bulk API
     * requires. Each row is encoded by itself, so one that can't be sent as it is changes no other row. A row that is
     * text already is sent as it is.
     *
     * @param  array<array-key, mixed>  $rows
     *
     * @throws JsonException when a row that is neither an array nor text can't be encoded
     */
    public static function lines(array $rows): string
    {
        $lines = '';

        foreach ($rows as $row) {
            $lines .= match (true) {
                is_array($row)  => self::document($row),
                is_string($row) => $row,
                default         => json_encode($row, self::JSON_FLAGS, self::MAX_DEPTH),
            }."\n";
        }

        return $lines;
    }

    /**
     * A response's JSON text as an array, with every document MAX_DEPTH levels deep or less whole.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException when the text is not JSON
     */
    public static function response(string $json): array
    {
        /** @var array<string, mixed> $response */
        $response = json_decode($json, true, self::RESPONSE_DEPTH, JSON_THROW_ON_ERROR);

        return $response;
    }

    /**
     * A value that is $levels levels deep at most and holds no INF or NAN.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function reduced(array $value, int $levels): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $levels > 1 ? self::reduced($item, $levels - 1) : self::TOO_DEEP;
            } elseif (is_object($item)) {
                $value[$key] = self::plain($item, $levels - 1);
            } elseif (is_float($item) && ! is_finite($item)) {
                // Named here, not by a cast: PHP 8.5 warns when NAN is cast to a string, and Laravel makes that an exception.
                $value[$key] = is_nan($item) ? 'NAN' : ($item > 0 ? 'INF' : '-INF');
            }
        }

        return $value;
    }

    /**
     * An object as json_encode() writes it, or the note when that is more than $levels levels deep. It writes an
     * object by the object's own rules, so nothing can be taken out of one, and INF or NAN inside one is sent as 0.
     */
    private static function plain(object $item, int $levels): mixed
    {
        // PARTIAL_OUTPUT writes the object however deep it goes, and json_decode() takes one level less than its depth.
        $plain = json_decode(json_encode($item, self::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR), false, $levels + 1);

        return json_last_error() === JSON_ERROR_NONE ? $plain : self::TOO_DEEP;
    }
}
