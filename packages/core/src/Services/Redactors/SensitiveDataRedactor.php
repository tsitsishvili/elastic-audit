<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Services\Redactors;

use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactedHttpPayload;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactionRules;

class SensitiveDataRedactor
{
    /**
     * How to store bodies that cannot be key-redacted because they do not
     * decode to a key/value structure (XML, plain text, scalar JSON):
     * 'metadata' keeps headers plus a hash of the raw body; 'preview' stores
     * the raw body untouched — every value in it is stored in clear text.
     */
    public const UNDECODABLE_MODE_METADATA = 'metadata';

    public const UNDECODABLE_MODE_PREVIEW = 'preview';

    /** Bodies larger than this are captured as headers-only (no decode/redact/hash). */
    public const DEFAULT_CAPTURE_MAX_BYTES = 1_048_576;

    /**
     * Secret words matched as whole words (in any position) inside a header
     * name. Matching is word-aware after normalization, so these never fire
     * mid-word — 'secret' does not match 'secretary'. Catches vendor variants
     * like 'x-asd-signature' and 'x-client-secret'.
     */
    private const REDACTED_HEADER_WORDS = [
        'authorization',
        // Symfony copies Basic/Digest credentials into php-auth-user / php-auth-pw / php-auth-digest.
        'auth',
        'cookie',
        'signature',
        'hmac',
        'secret',
        'password',
        'passcode',
        'credential',
        'apikey',
        'authentication',
        'session',
    ];

    /** Exact (normalized) header names too short to word-match: 'sign' would catch 'x-sign-up-source'. */
    private const REDACTED_HEADER_KEYS = [
        'sign',
        'x_sign',
    ];

    /**
     * Words redacted only when they are the final word of a header name, so a
     * qualifier prefix stays visible: 'x-api-key' is redacted but a header
     * containing 'monkey' is not.
     */
    private const REDACTED_HEADER_TRAILING_WORDS = [
        'key',
    ];

    /**
     * Secret words matched without a word boundary, in headers and body keys.
     * Symfony and HTTP/2 send header names lowercased, so 'X-CSRFToken' arrives as
     * 'x-csrftoken' with no capital left to split on, and some body keys are
     * written that way ('csrfmiddlewaretoken'). 'token' matches only at the
     * end, so 'token_type' stays visible; the rest match in any position
     * ('x-secretkey', 'userpasswordhash'), except in 'secretary' and
     * 'passwordless'.
     */
    private const REDACTED_RUN_TOGETHER = '/tokens?\\d*$|password(?!less)|passwd|passphrase|passcode|signature|hmac|credential|authorization|secret(?!ar)/';

    /**
     * A lowercased header ending in 'auth' or 'key' ('x-userauth',
     * 'x-accesskey') is redacted too. The lookbehind keeps monkey, donkey,
     * turkey, hockey and jockey visible. Body keys are not matched this way:
     * 'sortkey' and 'oauth' are ordinary field names there.
     */
    private const REDACTED_HEADER_SUFFIX = '/(?:auth|(?<!mon|don|tur|hoc|joc)key)s?\\d*$/';

    /** Header values that are URLs and therefore need value-level sanitizing. */
    private const URL_VALUE_HEADERS = [
        'location',
        'content_location',
        'referer',
        'referrer',
    ];

    /** Headers that can contain a URL alongside directives or link metadata. */
    private const EMBEDDED_URL_HEADERS = [
        'link',
        'refresh',
    ];

    private const ERROR_MESSAGE_MAX_BYTES = 2048;

    /**
     * Secret words matched as whole words (in any position) inside a body key.
     * Word-aware matching catches compound keys — 'password_confirmation',
     * 'webhook_secret', 'webhook_signature' — without firing mid-word.
     */
    private const REDACTED_BODY_WORDS = [
        'password',
        'passwd',
        'passphrase',
        'passcode',
        'secret',
        'signature',
        'hmac',
        'authorization',
        'credential',
    ];

    /**
     * Redacted only as the final word: 'access_token'/'csrf_token' and
     * 'new_pin'/'payment_pin' are redacted, while the non-secret 'token_type'
     * and pinned-listing fields such as 'pin_until'/'pin_type' stay visible.
     */
    private const REDACTED_BODY_TRAILING_WORDS = [
        'token',
        'pin',
    ];

    /**
     * Personal-data and card-data words and phrases matched as whole words in
     * any position, so 'customer_email', 'cvv2', 'credit_card_number' and
     * 'otp_code' are redacted while 'company_name', 'phonetic' and 'japan' are
     * not. Card data under a generic parent (payment_method[number]) is not
     * covered: the inner 'number' key alone carries no signal. A whole 'card'
     * object is caught by the exact keys below.
     */
    private const REDACTED_BODY_PII_WORDS = [
        'email',
        'phone',
        'msisdn',
        'iban',
        'pan',
        'cvv',
        'cvc',
        'otp',
        'card_number',
        'card_no',
        'card_num',
        'cc_number',
        'credit_card',
        'security_code',
        'card_code',
        'sms_code',
        'verification_code',
        'personal_number',
        'personal_no',
        'personal_id',
        'national_id',
        'passport_number',
        'passport_no',
        'pin_code',
        'pin_number',
        'pin_block',
        'pin_hash',
        'cardholder',
        'card_holder',
        'cardnumber',
        'creditcard',
        'card_expiry',
        'telephone',
        'mobile_no',
        'mobile_number',
    ];

    /**
     * Exact (normalized) body keys for names too ambiguous to match as a word:
     * 'key' would catch 'key_id', 'card' would catch 'card_brand', 'hash' would
     * catch 'hash_algorithm'. Compared after normalization so camelCase and
     * hyphenated variants ('apiKey', 'api-key') match too. The phrases repeated
     * from the words above are kept for their spelling without separators
     * ('phonenumber', 'nationalid'), which only exact matching covers.
     */
    private const REDACTED_BODY_KEYS = [
        'username',
        'user_name',
        'login',
        'pwd',

        'api_key',
        'apikey',
        'private_key',
        'public_key',
        'key',

        // A whole card object (Stripe-style, or the form field card[number]),
        // whose inner keys such as 'number' carry no signal on their own.
        'card',
        'card_number',
        'card_holder',
        'bin',
        'expiry',
        'expiry_date',
        'exp_date',
        'exp_month',
        'exp_year',

        'personal_id',
        'national_id',
        'id_number',
        'passport_number',
        'tax_id',

        'phone_number',
        'mobile',
        'mobile_number',

        'recipient',

        'account_number',
        'bank_account',

        'birth_date',
        'date_of_birth',

        'session_id',
        'cookie',

        // Payment-gateway request signatures.
        'hash',
        'checksum',
        'sign',
    ];

    /** @var string[] */
    private array $headerAllow;

    /** @var string[] */
    private array $headerBlock;

    /** @var string[] */
    private array $bodyAllow;

    /** @var string[] */
    private array $bodyBlock;

    /** @var array{string, string} [anywhere, trailing] regexes, built once: rebuilding them per key cost ~0.5 s per MB of JSON. */
    private array $headerPatterns;

    /** @var array{string, string} */
    private array $bodyPatterns;

    /** @var string[] REDACTED_BODY_KEYS plus each key written without separators ('cardnumber'). */
    private array $bodyKeys;

    public function __construct(
        RedactionRules $headers = new RedactionRules,
        RedactionRules $body = new RedactionRules,
        private readonly string $undecodableBodyMode = self::UNDECODABLE_MODE_METADATA,
        private readonly int $captureMaxBytes = self::DEFAULT_CAPTURE_MAX_BYTES,
        private readonly ?string $bodyHashKey = null,
    ) {
        $this->headerAllow = array_map($this->normalizeName(...), $headers->allow);
        $this->headerBlock = array_map($this->normalizeName(...), $headers->block);
        $this->bodyAllow   = array_map($this->normalizeName(...), $body->allow);
        $this->bodyBlock   = array_map($this->normalizeName(...), $body->block);

        $this->headerPatterns = [
            $this->wordPattern([...self::REDACTED_HEADER_WORDS, ...$this->headerBlock], '(?:_|$)'),
            $this->wordPattern(self::REDACTED_HEADER_TRAILING_WORDS, '$'),
        ];
        $this->bodyPatterns = [
            $this->wordPattern([...self::REDACTED_BODY_WORDS, ...self::REDACTED_BODY_PII_WORDS, ...$this->bodyBlock], '(?:_|$)'),
            $this->wordPattern(self::REDACTED_BODY_TRAILING_WORDS, '$'),
        ];
        $this->bodyKeys = array_unique([...self::REDACTED_BODY_KEYS, ...str_replace('_', '', self::REDACTED_BODY_KEYS)]);
    }

    public function redactHeaders(array $headers): array
    {
        $result = [];

        foreach ($headers as $name => $value) {
            if ($this->isSensitiveHeader((string) $name)) {
                $result[$name] = '[REDACTED]';

                continue;
            }

            $normalizedName = $this->normalizeName((string) $name);

            $result[$name] = match (true) {
                in_array($normalizedName, self::URL_VALUE_HEADERS, true)    => $this->sanitizeUrlHeaderValue($value),
                in_array($normalizedName, self::EMBEDDED_URL_HEADERS, true) => $this->sanitizeEmbeddedUrlHeaderValue($value),
                default                                                     => $value,
            };
        }

        return $result;
    }

    public function redactBody(mixed $body): mixed
    {
        if (! is_array($body)) {
            return $body;
        }

        $result = [];

        foreach ($body as $key => $value) {
            if (is_string($key) && $this->isSensitiveBodyKey($key)) {
                $result[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $result[$key] = $this->redactBody($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Truncate, hash, and decode a string that has already been redacted.
     * Binary detection is included for direct callers (e.g. test utilities).
     */
    public function truncateAndHash(string $body, int $maxBytes, int $previewBytes): RedactedHttpPayload
    {
        if (str_contains($body, "\0") || ! mb_check_encoding($body, 'UTF-8')) {
            return new RedactedHttpPayload(
                headers: [],
                body: null,
                bodyPreview: null,
                bodyHash: null,
                bodyTruncated: false,
            );
        }

        $byteLength = strlen($body);
        $truncated  = $byteLength > $maxBytes;
        // mb_strcut caps by bytes without splitting a multibyte sequence.
        $storedStr = $truncated ? mb_strcut($body, 0, $maxBytes, 'UTF-8') : $body;
        $preview   = mb_strcut($body, 0, $previewBytes, 'UTF-8');
        $hash      = 'sha256:'.hash('sha256', $body);
        $decoded   = json_decode($storedStr, true);

        return new RedactedHttpPayload(
            headers: [],
            body: is_array($decoded) ? $decoded : null,
            bodyPreview: $preview,
            bodyHash: $hash,
            bodyTruncated: $truncated,
        );
    }

    public function buildPayload(array $headers, string $rawBody, int $maxBytes, int $previewBytes): RedactedHttpPayload
    {
        $redactedHeaders = $this->redactHeaders($headers);

        if ($rawBody === '') {
            return RedactedHttpPayload::empty($redactedHeaders);
        }

        // Oversized bodies are stored headers-only: decoding, redacting, and
        // hashing them would cost unbounded memory/CPU on the request path.
        if (strlen($rawBody) > $this->captureMaxBytes) {
            return RedactedHttpPayload::empty($redactedHeaders);
        }

        // Binary bodies expose no redactable structure; keep headers only.
        if (str_contains($rawBody, "\0") || ! mb_check_encoding($rawBody, 'UTF-8')) {
            return RedactedHttpPayload::empty($redactedHeaders);
        }

        // Decode → redact → re-encode so preview and hash are derived from redacted content,
        // ensuring no raw PII/secrets appear in bodyPreview or bodyHash.
        $decoded       = $this->decodeBody($headers, $rawBody);
        $redactedArray = is_array($decoded) ? $this->redactBody($decoded) : null;

        if ($redactedArray === null && $this->undecodableBodyMode !== self::UNDECODABLE_MODE_PREVIEW) {
            // The body cannot be key-redacted, so storing it would leak any
            // secret it carries. Keep only a raw-body hash for correlation.
            return new RedactedHttpPayload(
                headers: $redactedHeaders,
                body: null,
                bodyPreview: null,
                bodyHash: $this->rawBodyHash($rawBody),
                bodyTruncated: false,
            );
        }

        // Unescaped so non-ASCII text is not inflated sixfold before the size cap and stays readable in the preview.
        $redactedString = $redactedArray !== null
            ? (string) json_encode($redactedArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            : $rawBody;

        $payload = $this->truncateAndHash($redactedString, $maxBytes, $previewBytes);

        return new RedactedHttpPayload(
            headers: $redactedHeaders,
            body: $payload->body,
            bodyPreview: $payload->bodyPreview,
            bodyHash: $payload->bodyHash,
            bodyTruncated: $payload->bodyTruncated,
        );
    }

    /** Remove URI userinfo, query, and fragment components before storage. */
    public function sanitizeUrl(string $url): string
    {
        $url = explode('#', $url, 2)[0];
        $url = explode('?', $url, 2)[0];

        return (string) preg_replace(
            '~^((?:[a-z][a-z0-9+.-]*:)?//)[^/@\s]+@~i',
            '$1',
            $url,
        );
    }

    /**
     * Sanitize URLs and conservative credential-shaped values embedded in an
     * exception message without changing ordinary prose.
     */
    public function sanitizeErrorMessage(string $message): string
    {
        $message = (string) preg_replace_callback(
            '~(?:[a-z][a-z0-9+.-]*:)?//[^\s\'"<>]+~i',
            function (array $matches): string {
                $matched = $matches[0];
                $url     = rtrim($matched, '.,;!)]}');
                $suffix  = substr($matched, strlen($url));
                $marker  = str_contains($url, '?')
                    ? '?[REDACTED]'
                    : (str_contains($url, '#') ? '#[REDACTED]' : '');

                return $this->sanitizeUrl($url).$marker.$suffix;
            },
            $message,
        );

        // Also catch relative URL/path queries while leaving prose such as
        // "Retry?" untouched.
        $message = (string) preg_replace(
            '/(?<=[\w\/])\?[^\s\'"<>]+/',
            '?[REDACTED]',
            $message,
        );

        $message = (string) preg_replace(
            '~\b(authorization|proxy[-_ ]authorization)(\s*[:=]\s*)(?:(?:bearer|basic)\s+)?[^\s,;]+~i',
            '$1$2[REDACTED]',
            $message,
        );

        $message = (string) preg_replace(
            '~\b(password|passwd|passphrase|passcode|secret|api[_-]?key|token|access[_-]?token|refresh[_-]?token|credential|cookie|signature|hmac)(\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)~i',
            '$1$2[REDACTED]',
            $message,
        );

        // JSON-style "key": value pairs, where the quote before the colon
        // defeats the key[:=]value pass above (e.g. a provider error body
        // echoed verbatim into the exception message).
        $message = (string) preg_replace(
            '~("(?:password|passwd|passphrase|passcode|secret|api[_-]?key|token|access[_-]?token|refresh[_-]?token|credential|cookie|signature|hmac|pan|cvv|cvc|card[_-]?number|card[_-]?holder|iban)"\s*:\s*)(?:"[^"]*"|-?\d+(?:\.\d+)?|true|false|null)~i',
            '$1"[REDACTED]"',
            $message,
        );

        $message = (string) preg_replace(
            '~\b(Bearer)(\s+)[A-Za-z0-9._\~+\/=:-]+~i',
            '$1$2[REDACTED]',
            $message,
        );

        return mb_strcut($message, 0, self::ERROR_MESSAGE_MAX_BYTES, 'UTF-8');
    }

    /**
     * Keyed, because a plain hash of a short unredacted body (an OTP, a PIN)
     * can be brute-forced by anyone who reads the logs. No key, no hash.
     */
    private function rawBodyHash(string $rawBody): ?string
    {
        if ($this->bodyHashKey === null || $this->bodyHashKey === '') {
            return null;
        }

        return 'hmac-sha256:'.hash_hmac('sha256', $rawBody, $this->bodyHashKey);
    }

    private function isSensitiveHeader(string $name): bool
    {
        $normalized = $this->normalizeName($name);

        return ! in_array($normalized, $this->headerAllow, true)
            && (in_array($normalized, self::REDACTED_HEADER_KEYS, true)
                || $this->matchesSecretWord($normalized, $this->headerPatterns)
                || preg_match(self::REDACTED_HEADER_SUFFIX, $normalized) === 1);
    }

    private function isSensitiveBodyKey(string $key): bool
    {
        $normalized = $this->normalizeName($key);

        if (in_array($normalized, $this->bodyAllow, true)) {
            return false;
        }

        // Digit suffixes ('cvv2', 'phone1') name the same secret.
        if (in_array(rtrim($normalized, '0123456789'), $this->bodyKeys, true)) {
            return true;
        }

        return $this->matchesSecretWord($normalized, $this->bodyPatterns);
    }

    /**
     * Normalize a header or key name to lower snake_case so camelCase,
     * kebab-case, dotted and spaced variants compare equal: 'accessToken',
     * 'access-token', 'access.token' and 'access_token' all become
     * 'access_token'. An acronym is split from the word after it, so
     * 'DBPassword' and 'X-CSRFToken' become 'db_password' and 'x_csrf_token'.
     */
    private function normalizeName(string $name): string
    {
        $name = (string) preg_replace('/([A-Z])([A-Z][a-z]{2})/', '$1_$2', $name);
        $name = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name);

        return strtolower((string) preg_replace('/[-.\s]+/', '_', $name));
    }

    /**
     * Word-aware match of a normalized name against secret words, on '_' word
     * boundaries (with an optional plural 's' or digit suffix), so they never
     * fire mid-word. The first pattern matches in any position; the second only
     * as the final word, keeping qualifier prefixes like 'token_type' visible.
     *
     * @param  array{string, string}  $patterns
     */
    private function matchesSecretWord(string $normalized, array $patterns): bool
    {
        return preg_match($patterns[0], $normalized) === 1
            || preg_match($patterns[1], $normalized) === 1
            || preg_match(self::REDACTED_RUN_TOGETHER, $normalized) === 1;
    }

    /**
     * Build a regex matching any of $words as a whole word (optionally plural
     * or numbered, e.g. 'password2') starting on a '_' boundary and ending with $suffix.
     *
     * @param  string[]  $words
     */
    private function wordPattern(array $words, string $suffix): string
    {
        $group = implode('|', array_map(static fn (string $w): string => preg_quote($w, '/'), $words));

        return '/(?:^|_)(?:'.$group.')s?\\d*'.$suffix.'/';
    }

    private function decodeBody(array $headers, string $rawBody): mixed
    {
        if ($this->isFormUrlEncoded($headers)) {
            // The Content-Type is only a claim (curl -d sends JSON as a form): parse_str() would
            // turn a non-form body into one giant key that key redaction never looks inside.
            $json = json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING);

            if (is_array($json)) {
                return $json;
            }

            $pairs = explode('&', $rawBody);

            // parse_str() warns past max_input_vars, which would drop the whole log entry.
            if (count($pairs) > (int) ini_get('max_input_vars')) {
                return null;
            }

            foreach ($pairs as $pair) {
                if ($pair !== '' && preg_match('/^[\\w.\\-\\[\\]%+]+=/', $pair) !== 1) {
                    return null;
                }
            }

            parse_str($rawBody, $parsed);

            return $parsed;
        }

        // Without the flag a 20-digit id is stored as a rounded float.
        return json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING);
    }

    private function isFormUrlEncoded(array $headers): bool
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Content-Type') !== 0) {
                continue;
            }

            $line = is_array($value) ? implode(';', array_map('strval', $value)) : (string) $value;

            return str_contains(strtolower($line), 'application/x-www-form-urlencoded');
        }

        return false;
    }

    private function sanitizeUrlHeaderValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $sanitized = [];

            foreach ($value as $key => $item) {
                $sanitized[$key] = $this->sanitizeUrlHeaderValue($item);
            }

            return $sanitized;
        }

        return is_string($value) ? $this->sanitizeUrl($value) : $value;
    }

    private function sanitizeEmbeddedUrlHeaderValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $sanitized = [];

            foreach ($value as $key => $item) {
                $sanitized[$key] = $this->sanitizeEmbeddedUrlHeaderValue($item);
            }

            return $sanitized;
        }

        return is_string($value) ? $this->sanitizeErrorMessage($value) : $value;
    }
}
