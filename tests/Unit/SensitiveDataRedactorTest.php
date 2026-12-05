<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\DataTransferObjects\RedactionRules;
use Tsitsishvili\ElasticAudit\Services\Redactors\SensitiveDataRedactor;

class SensitiveDataRedactorTest extends TestCase
{
    private SensitiveDataRedactor $redactor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redactor = new SensitiveDataRedactor(bodyHashKey: 'test-key');
    }

    // ── Header redaction ────────────────────────────────────────────────────

    public function test_redacts_sensitive_headers(): void
    {
        $headers = [
            'Authorization'       => 'Bearer secret-token',
            'Cookie'              => 'session=abc123',
            'Set-Cookie'          => 'id=xyz',
            'X-Api-Key'           => 'my-key',
            'Api-Key'             => 'another-key',
            'Proxy-Authorization' => 'Basic xyz',
            'Content-Type'        => 'application/json',
            'Accept'              => '*/*',
        ];

        $result = $this->redactor->redactHeaders($headers);

        $this->assertSame('[REDACTED]', $result['Authorization']);
        $this->assertSame('[REDACTED]', $result['Cookie']);
        $this->assertSame('[REDACTED]', $result['Set-Cookie']);
        $this->assertSame('[REDACTED]', $result['X-Api-Key']);
        $this->assertSame('[REDACTED]', $result['Api-Key']);
        $this->assertSame('[REDACTED]', $result['Proxy-Authorization']);
        $this->assertSame('application/json', $result['Content-Type']);
        $this->assertSame('*/*', $result['Accept']);
    }

    public function test_redacts_headers_case_insensitively(): void
    {
        $headers = [
            'authorization' => 'Bearer token',
            'COOKIE'        => 'session=abc',
            'x-api-key'     => 'key',
        ];

        $result = $this->redactor->redactHeaders($headers);

        $this->assertSame('[REDACTED]', $result['authorization']);
        $this->assertSame('[REDACTED]', $result['COOKIE']);
        $this->assertSame('[REDACTED]', $result['x-api-key']);
    }

    public function test_redacts_vendor_prefixed_headers_by_word(): void
    {
        $headers = [
            'X-Asd-Signature' => 'sig-abc',
            'Postman-Token'   => 'tok-xyz',
            'X-Csrf-Token'    => 'csrf-123',
            'X-Hub-Signature' => 'sha256=...',
            'X-Hmac'          => 'mac-1',
            'X-Client-Secret' => 'shhh',
            'X-Api-Key'       => 'ak-1',
            'X-Functions-Key' => 'func-key',
            'Idempotency-Key' => 'idem-1',
            'X-Request-Id'    => 'req-1',
            'Content-Type'    => 'application/json',
        ];

        $result = $this->redactor->redactHeaders($headers);

        $this->assertSame('[REDACTED]', $result['X-Asd-Signature']);
        $this->assertSame('[REDACTED]', $result['Postman-Token']);
        $this->assertSame('[REDACTED]', $result['X-Csrf-Token']);
        $this->assertSame('[REDACTED]', $result['X-Hub-Signature']);
        $this->assertSame('[REDACTED]', $result['X-Hmac']);
        $this->assertSame('[REDACTED]', $result['X-Client-Secret']);
        $this->assertSame('[REDACTED]', $result['X-Api-Key']);
        $this->assertSame('[REDACTED]', $result['X-Functions-Key']);
        // 'key' as a trailing word redacts idempotency keys too.
        $this->assertSame('[REDACTED]', $result['Idempotency-Key']);
        $this->assertSame('req-1', $result['X-Request-Id']);
        $this->assertSame('application/json', $result['Content-Type']);
    }

    public function test_does_not_redact_headers_with_secret_words_embedded_mid_word(): void
    {
        $headers = [
            'X-Monkey-Business' => 'banana', // 'key' embedded in 'monkey'
            'X-Monkey'          => 'banana',
            'X-Keyword'         => 'sale',    // 'key' is a prefix, not a word
            'X-Token-Type'      => 'bearer',  // 'token' is not the final word
            'X-Request-Id'      => 'req-1',
        ];

        $result = $this->redactor->redactHeaders($headers);

        $this->assertSame('banana', $result['X-Monkey-Business']);
        $this->assertSame('banana', $result['X-Monkey']);
        $this->assertSame('sale', $result['X-Keyword']);
        $this->assertSame('bearer', $result['X-Token-Type']);
        $this->assertSame('req-1', $result['X-Request-Id']);
    }

    public function test_preserves_header_key_when_redacting(): void
    {
        $result = $this->redactor->redactHeaders(['Authorization' => 'Bearer token']);

        $this->assertArrayHasKey('Authorization', $result);
        $this->assertSame('[REDACTED]', $result['Authorization']);
    }

    // ── Body redaction ───────────────────────────────────────────────────────

    public function test_redacts_sensitive_body_keys(): void
    {
        $body = [
            'username'      => 'john',
            'password'      => 'secret123',
            'token'         => 'tok_abc',
            'access_token'  => 'at_xyz',
            'refresh_token' => 'rt_xyz',
            'api_key'       => 'ak_xyz',
            'secret'        => 'shhh',
            'card_number'   => '4111111111111111',
            'pan'           => '4111111111111111',
            'cvv'           => '123',
            'cvc'           => '456',
            'personal_id'   => '01234567890',
            'order_id'      => 42,
        ];

        $result = $this->redactor->redactBody($body);

        $this->assertSame('[REDACTED]', $result['username']);
        $this->assertSame('[REDACTED]', $result['password']);
        $this->assertSame('[REDACTED]', $result['token']);
        $this->assertSame('[REDACTED]', $result['access_token']);
        $this->assertSame('[REDACTED]', $result['refresh_token']);
        $this->assertSame('[REDACTED]', $result['api_key']);
        $this->assertSame('[REDACTED]', $result['secret']);
        $this->assertSame('[REDACTED]', $result['card_number']);
        $this->assertSame('[REDACTED]', $result['pan']);
        $this->assertSame('[REDACTED]', $result['cvv']);
        $this->assertSame('[REDACTED]', $result['cvc']);
        $this->assertSame('[REDACTED]', $result['personal_id']);
        $this->assertSame(42, $result['order_id']);
    }

    public function test_redacts_credential_fields(): void
    {
        $body = [
            'username'   => 'john',
            'user_name'  => 'john.doe',
            'login'      => 'jdoe',
            'password'   => 'secret123',
            'pwd'        => 'secret123',
            'passwd'     => 'secret123',
            'passphrase' => 'correct horse battery staple',
            'pin'        => '1234',
            'otp'        => '987654',
            'order_id'   => 7,
        ];

        $result = $this->redactor->redactBody($body);

        foreach (['username', 'user_name', 'login', 'password', 'pwd',
            'passwd', 'passphrase', 'pin', 'otp'] as $key) {
            $this->assertSame('[REDACTED]', $result[$key], "Key '{$key}' was not redacted");
        }

        $this->assertSame(7, $result['order_id']);
    }

    public function test_redacts_compound_body_keys_by_word(): void
    {
        $body = [
            'password_confirmation' => 'secret',
            'new_password'          => 'secret',
            'webhook_secret'        => 'shhh',
            'client_secret'         => 'shhh',
            'csrf_token'            => 'tok',
            'refresh_token'         => 'tok',
            'webhook_signature'     => 'sig',
            'hmac_signature'        => 'mac',
            'authorization_code'    => 'code',
            'credentials'           => ['a' => 'b'],
            'order_id'              => 5,
        ];

        $result = $this->redactor->redactBody($body);

        foreach (['password_confirmation', 'new_password', 'webhook_secret',
            'client_secret', 'csrf_token', 'refresh_token', 'webhook_signature',
            'hmac_signature', 'authorization_code', 'credentials'] as $key) {
            $this->assertSame('[REDACTED]', $result[$key], "Key '{$key}' was not redacted");
        }

        $this->assertSame(5, $result['order_id']);
    }

    public function test_redacts_camel_case_body_keys(): void
    {
        $body = [
            'accessToken'   => 'at',  // word-matched after normalization
            'webhookSecret' => 'sh',
            'cardNumber'    => '4111111111111111', // exact key after normalization
            'apiKey'        => 'ak',
            'orderId'       => 5,
        ];

        $result = $this->redactor->redactBody($body);

        $this->assertSame('[REDACTED]', $result['accessToken']);
        $this->assertSame('[REDACTED]', $result['webhookSecret']);
        $this->assertSame('[REDACTED]', $result['cardNumber']);
        $this->assertSame('[REDACTED]', $result['apiKey']);
        $this->assertSame(5, $result['orderId']);
    }

    public function test_keeps_token_qualifier_prefixes_visible(): void
    {
        // 'token' is a trailing-word match, so OAuth metadata stays readable
        // while the secret-bearing token fields are still redacted.
        $body = [
            'token_type'       => 'Bearer',
            'token_expires_in' => 3600,
            'tokenType'        => 'Bearer',
            'access_token'     => 'at',
            'tokens'           => ['a', 'b'],
        ];

        $result = $this->redactor->redactBody($body);

        $this->assertSame('Bearer', $result['token_type']);
        $this->assertSame(3600, $result['token_expires_in']);
        $this->assertSame('Bearer', $result['tokenType']);
        $this->assertSame('[REDACTED]', $result['access_token']);
        $this->assertSame('[REDACTED]', $result['tokens']);
    }

    public function test_does_not_redact_ambiguous_words_of_short_keys(): void
    {
        // Short exact-match keys (pin, pan, bin, key, cvv) must not leak into
        // ordinary field names via word matching.
        $body = [
            'shipping_address' => '12 Main St', // contains 'pin'
            'company_name'     => 'Acme',       // contains 'pan'
            'keyword'          => 'sale',       // 'key' is a prefix, not a word
            'monkey'           => 'george',     // 'key' embedded mid-word
            'binary_flag'      => true,         // contains 'bin'
            'order_id'         => 7,
        ];

        $result = $this->redactor->redactBody($body);

        $this->assertSame('12 Main St', $result['shipping_address']);
        $this->assertSame('Acme', $result['company_name']);
        $this->assertSame('sale', $result['keyword']);
        $this->assertSame('george', $result['monkey']);
        $this->assertTrue($result['binary_flag']);
        $this->assertSame(7, $result['order_id']);
    }

    public function test_redacts_pii_fields(): void
    {
        $body = [
            'phone'           => '+995555123456',
            'phone_number'    => '+995555654321',
            'mobile'          => '+995599000000',
            'recipient'       => '+995599111111',
            'email'           => 'user@example.com',
            'card_holder'     => 'John Doe',
            'cardholder'      => 'Jane Doe',
            'bin'             => '411111',
            'expiry'          => '12/26',
            'expiry_date'     => '12/2026',
            'exp_month'       => '12',
            'exp_year'        => '2026',
            'exp_date'        => '1226',
            'id_number'       => 'AB123456',
            'passport_number' => 'GE999999',
            'national_id'     => '01234567890',
            'order_id'        => 99,
        ];

        $result = $this->redactor->redactBody($body);

        foreach (['phone', 'phone_number', 'mobile', 'recipient', 'email',
            'card_holder', 'cardholder', 'bin', 'expiry', 'expiry_date',
            'exp_month', 'exp_year', 'exp_date', 'id_number', 'passport_number', 'national_id'] as $key) {
            $this->assertSame('[REDACTED]', $result[$key], "Key '{$key}' was not redacted");
        }

        $this->assertSame(99, $result['order_id']);
    }

    public function test_redacts_body_keys_case_insensitively(): void
    {
        $body = [
            'PASSWORD'    => 'secret',
            'TOKEN'       => 'tok',
            'Card_Number' => '4111111111111111',
            'PHONE'       => '+99500000000',
        ];

        $result = $this->redactor->redactBody($body);

        $this->assertSame('[REDACTED]', $result['PASSWORD']);
        $this->assertSame('[REDACTED]', $result['TOKEN']);
        $this->assertSame('[REDACTED]', $result['Card_Number']);
        $this->assertSame('[REDACTED]', $result['PHONE']);
    }

    public function test_redacts_nested_body_arrays(): void
    {
        $body = [
            'payment' => [
                'card_number' => '4111111111111111',
                'holder'      => 'John Doe',
                'nested'      => [
                    'cvv' => '123',
                ],
            ],
            'order_id' => 99,
        ];

        $result = $this->redactor->redactBody($body);

        $this->assertSame('[REDACTED]', $result['payment']['card_number']);
        $this->assertSame('John Doe', $result['payment']['holder']);
        $this->assertSame('[REDACTED]', $result['payment']['nested']['cvv']);
        $this->assertSame(99, $result['order_id']);
    }

    public function test_returns_non_array_body_unchanged(): void
    {
        $this->assertSame('raw string', $this->redactor->redactBody('raw string'));
        $this->assertNull($this->redactor->redactBody(null));
        $this->assertSame(42, $this->redactor->redactBody(42));
    }

    // ── Allow / block overrides ──────────────────────────────────────────────

    public function test_allow_list_keeps_named_body_keys(): void
    {
        $redactor = new SensitiveDataRedactor(body: new RedactionRules(allow: ['email', 'card_holder']));

        $result = $redactor->redactBody([
            'email'       => 'user@example.com',
            'card_holder' => 'John Doe',
            'password'    => 'secret',
        ]);

        $this->assertSame('user@example.com', $result['email']);
        $this->assertSame('John Doe', $result['card_holder']);
        $this->assertSame('[REDACTED]', $result['password']);
    }

    public function test_allow_list_matches_after_normalization(): void
    {
        $redactor = new SensitiveDataRedactor(body: new RedactionRules(allow: ['access_token']));

        $result = $redactor->redactBody([
            'accessToken' => 'at',  // normalizes to access_token
            'csrf_token'  => 'ct',
        ]);

        $this->assertSame('at', $result['accessToken']);
        $this->assertSame('[REDACTED]', $result['csrf_token']);
    }

    public function test_allow_list_keeps_named_headers(): void
    {
        $redactor = new SensitiveDataRedactor(headers: new RedactionRules(allow: ['x-api-key']));

        $result = $redactor->redactHeaders([
            'X-Api-Key'     => 'ak',
            'Authorization' => 'Bearer t',
        ]);

        $this->assertSame('ak', $result['X-Api-Key']);
        $this->assertSame('[REDACTED]', $result['Authorization']);
    }

    public function test_block_list_redacts_additional_body_keys(): void
    {
        $redactor = new SensitiveDataRedactor(body: new RedactionRules(block: ['reference']));

        $result = $redactor->redactBody([
            'customer_reference' => 'CR-1', // word 'reference'
            'reference'          => 'R-1',
            'order_id'           => 7,
        ]);

        $this->assertSame('[REDACTED]', $result['customer_reference']);
        $this->assertSame('[REDACTED]', $result['reference']);
        $this->assertSame(7, $result['order_id']);
    }

    public function test_block_list_redacts_additional_headers(): void
    {
        $redactor = new SensitiveDataRedactor(headers: new RedactionRules(block: ['x-internal-trace']));

        $result = $redactor->redactHeaders([
            'X-Internal-Trace' => 'trace-1',
            'X-Request-Id'     => 'req-1',
        ]);

        $this->assertSame('[REDACTED]', $result['X-Internal-Trace']);
        $this->assertSame('req-1', $result['X-Request-Id']);
    }

    public function test_allow_takes_precedence_over_block_and_defaults(): void
    {
        $redactor = new SensitiveDataRedactor(body: new RedactionRules(allow: ['email'], block: ['email']));

        $result = $redactor->redactBody(['email' => 'user@example.com']);

        $this->assertSame('user@example.com', $result['email']);
    }

    public function test_header_and_body_rules_are_independent(): void
    {
        // Header allow/block must not affect body keys, and vice versa.
        $redactor = new SensitiveDataRedactor(
            headers: new RedactionRules(allow: ['authorization'], block: ['x-trace']),
            body: new RedactionRules(allow: ['email'], block: ['reference']),
        );

        $headers = $redactor->redactHeaders([
            'Authorization' => 'Bearer t', // allowed for headers → kept
            'X-Trace'       => 'tr',        // blocked for headers → redacted
            'X-Reference'   => 'r',         // body block must not apply → kept
        ]);
        $body = $redactor->redactBody([
            'email'              => 'user@example.com', // allowed for body → kept
            'customer_reference' => 'CR-1',             // blocked for body → redacted
            'authorization'      => 'a',                // header allow must not apply → redacted
        ]);

        $this->assertSame('Bearer t', $headers['Authorization']);
        $this->assertSame('[REDACTED]', $headers['X-Trace']);
        $this->assertSame('r', $headers['X-Reference']);

        $this->assertSame('user@example.com', $body['email']);
        $this->assertSame('[REDACTED]', $body['customer_reference']);
        $this->assertSame('[REDACTED]', $body['authorization']);
    }

    // ── buildPayload — preview and hash derived from redacted content ────────

    public function test_body_preview_does_not_contain_raw_sensitive_values(): void
    {
        $rawBody = json_encode([
            'password' => 'super-secret-password',
            'order_id' => 123,
        ]);

        $payload = $this->redactor->buildPayload([], $rawBody, 32768, 4096);

        $this->assertNotNull($payload->bodyPreview);
        $this->assertStringNotContainsString('super-secret-password', $payload->bodyPreview);
        $this->assertStringContainsString('[REDACTED]', $payload->bodyPreview);
        $this->assertStringContainsString('123', $payload->bodyPreview);
    }

    public function test_body_hash_is_derived_from_redacted_content(): void
    {
        $rawBody = json_encode(['password' => 'secret', 'order_id' => 1]);

        $payload = $this->redactor->buildPayload([], $rawBody, 32768, 4096);

        $redactedBody = json_encode(['password' => '[REDACTED]', 'order_id' => 1]);
        $expectedHash = 'sha256:'.hash('sha256', $redactedBody);

        $this->assertSame($expectedHash, $payload->bodyHash);
    }

    public function test_form_urlencoded_payloads_are_redacted_before_preview_and_hash(): void
    {
        $payload = $this->redactor->buildPayload(
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'password=super-secret-password&order_id=123',
            32768,
            4096,
        );

        $this->assertSame(['password' => '[REDACTED]', 'order_id' => '123'], $payload->body);
        $this->assertStringNotContainsString('super-secret-password', (string) $payload->bodyPreview);
        $this->assertStringContainsString('[REDACTED]', (string) $payload->bodyPreview);
    }

    public function test_build_payload_skips_binary_bodies(): void
    {
        $payload = $this->redactor->buildPayload([], "binary\0data", 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNull($payload->bodyHash);
        $this->assertSame([], $payload->headers);
    }

    public function test_undecodable_xml_body_stores_hash_only_by_default(): void
    {
        $rawBody = '<payment><card_number>4111111111111111</card_number></payment>';

        $payload = $this->redactor->buildPayload(
            ['Content-Type' => 'application/xml'],
            $rawBody,
            32768,
            4096,
        );

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertSame('hmac-sha256:'.hash_hmac('sha256', $rawBody, 'test-key'), $payload->bodyHash);
        $this->assertFalse($payload->bodyTruncated);
    }

    public function test_undecodable_plain_text_body_stores_hash_only_by_default(): void
    {
        $payload = $this->redactor->buildPayload([], 'token=abc but not urlencoded content type', 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNotNull($payload->bodyHash);
    }

    public function test_undecodable_scalar_json_body_stores_hash_only_by_default(): void
    {
        $payload = $this->redactor->buildPayload([], '"a-bare-secret-string"', 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNotNull($payload->bodyHash);
    }

    public function test_undecodable_body_preview_mode_stores_raw_body(): void
    {
        $redactor = new SensitiveDataRedactor(
            undecodableBodyMode: SensitiveDataRedactor::UNDECODABLE_MODE_PREVIEW,
        );
        $rawBody = '<order><id>42</id></order>';

        $payload = $redactor->buildPayload([], $rawBody, 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertSame($rawBody, $payload->bodyPreview);
        $this->assertSame('sha256:'.hash('sha256', $rawBody), $payload->bodyHash);
    }

    public function test_undecodable_mode_does_not_affect_json_bodies(): void
    {
        $rawBody = json_encode(['password' => 'secret', 'order_id' => 1]);

        $payload = $this->redactor->buildPayload([], $rawBody, 32768, 4096);

        $this->assertSame(['password' => '[REDACTED]', 'order_id' => 1], $payload->body);
        $this->assertNotNull($payload->bodyPreview);
    }

    public function test_empty_body_produces_headers_only_payload(): void
    {
        $payload = $this->redactor->buildPayload(['Content-Type' => 'application/json'], '', 32768, 4096);

        $this->assertSame(['Content-Type' => 'application/json'], $payload->headers);
        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNull($payload->bodyHash);
        $this->assertFalse($payload->bodyTruncated);
    }

    public function test_oversized_body_produces_headers_only_payload(): void
    {
        $redactor = new SensitiveDataRedactor(captureMaxBytes: 100);
        $rawBody  = json_encode(['data' => str_repeat('a', 200)]);

        $payload = $redactor->buildPayload(['Content-Type' => 'application/json'], $rawBody, 32768, 4096);

        $this->assertSame(['Content-Type' => 'application/json'], $payload->headers);
        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNull($payload->bodyHash);
    }

    public function test_body_within_capture_cap_is_processed_normally(): void
    {
        $redactor = new SensitiveDataRedactor(captureMaxBytes: 10_000);
        $rawBody  = json_encode(['order_id' => 42]);

        $payload = $redactor->buildPayload([], $rawBody, 32768, 4096);

        $this->assertSame(['order_id' => 42], $payload->body);
    }

    // ── truncateAndHash (utility) ────────────────────────────────────────────

    public function test_skips_binary_bodies_containing_null_bytes(): void
    {
        $payload = $this->redactor->truncateAndHash("some\0binary\0data", 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertNull($payload->bodyHash);
        $this->assertFalse($payload->bodyTruncated);
    }

    public function test_skips_invalid_utf8_bodies(): void
    {
        $payload = $this->redactor->truncateAndHash("\xff\xfe invalid utf8", 32768, 4096);

        $this->assertNull($payload->bodyHash);
    }

    public function test_produces_preview_hash_and_truncation_flag_for_valid_body(): void
    {
        $body    = json_encode(['order_id' => 123, 'status' => 'ok']);
        $payload = $this->redactor->truncateAndHash($body, 32768, 10);

        $this->assertNotNull($payload->bodyHash);
        $this->assertStringStartsWith('sha256:', $payload->bodyHash);
        $this->assertNotNull($payload->bodyPreview);
        $this->assertSame(10, mb_strlen($payload->bodyPreview));
        $this->assertFalse($payload->bodyTruncated);
    }

    public function test_sets_body_truncated_when_body_exceeds_max_bytes(): void
    {
        $payload = $this->redactor->truncateAndHash(str_repeat('a', 100), 50, 10);

        $this->assertTrue($payload->bodyTruncated);
    }

    public function test_preview_is_byte_capped_without_splitting_multibyte_chars(): void
    {
        // Georgian characters are 3 bytes each in UTF-8; a 10-byte cap fits
        // exactly three characters and must not emit a partial fourth.
        $body    = str_repeat('ქ', 20);
        $payload = $this->redactor->truncateAndHash($body, 32768, 10);

        $this->assertSame(str_repeat('ქ', 3), $payload->bodyPreview);
        $this->assertTrue(mb_check_encoding((string) $payload->bodyPreview, 'UTF-8'));
        $this->assertLessThanOrEqual(10, strlen((string) $payload->bodyPreview));
    }

    // ── sanitizeErrorMessage ─────────────────────────────────────────────────

    public function test_sanitize_error_message_strips_query_string_from_url(): void
    {
        $message = 'cURL error: Could not connect to https://api.example.com/pay?api_key=secret123&amount=50';

        $result = $this->redactor->sanitizeErrorMessage($message);

        $this->assertStringNotContainsString('secret123', $result);
        $this->assertStringContainsString('?[REDACTED]', $result);
        $this->assertStringContainsString('https://api.example.com/pay', $result);
    }

    public function test_sanitize_error_message_leaves_clean_messages_unchanged(): void
    {
        $message = 'Connection refused to host api.example.com on port 443';

        $this->assertSame($message, $this->redactor->sanitizeErrorMessage($message));
    }

    public function test_sanitize_error_message_leaves_prose_question_marks_unchanged(): void
    {
        $message = 'Operation failed. Retry? Did you configure the endpoint?';

        $this->assertSame($message, $this->redactor->sanitizeErrorMessage($message));
    }

    public function test_sanitizes_url_valued_headers(): void
    {
        $headers = $this->redactor->redactHeaders([
            'Location' => ['https://user:password@example.com/callback?code=secret#token'],
            'Referer'  => ['/checkout?access_token=secret#payment'],
        ]);

        $this->assertSame(['https://example.com/callback'], $headers['Location']);
        $this->assertSame(['/checkout'], $headers['Referer']);
    }

    public function test_sanitizes_urls_embedded_in_link_and_refresh_headers(): void
    {
        $headers = $this->redactor->redactHeaders([
            'Link'    => ['<https://user:password@example.com/orders?token=secret>; rel="next"'],
            'Refresh' => '5; url=https://user:password@example.com/login?token=secret',
        ]);

        $this->assertSame(
            ['<https://example.com/orders?[REDACTED]>; rel="next"'],
            $headers['Link'],
        );
        $this->assertSame(
            '5; url=https://example.com/login?[REDACTED]',
            $headers['Refresh'],
        );
    }

    public function test_sanitize_url_removes_userinfo_query_and_fragment(): void
    {
        $this->assertSame(
            'https://example.com/pay',
            $this->redactor->sanitizeUrl('https://user:password@example.com/pay?api_key=secret#fragment'),
        );
    }

    public function test_sanitize_error_message_redacts_url_userinfo_and_credentials(): void
    {
        $message = 'Failed https://alice:password@example.com/pay password=secret token=abc Authorization: Bearer abc123';
        $result  = $this->redactor->sanitizeErrorMessage($message);

        $this->assertStringContainsString('https://example.com/pay', $result);
        $this->assertStringNotContainsString('alice:password', $result);
        $this->assertStringNotContainsString('password=secret', $result);
        $this->assertStringNotContainsString('token=abc', $result);
        $this->assertStringNotContainsString('Bearer abc123', $result);
        $this->assertStringContainsString('password=[REDACTED]', $result);
        $this->assertStringContainsString('Authorization: [REDACTED]', $result);
    }

    public function test_sanitize_error_message_redacts_json_shaped_secrets(): void
    {
        $message = 'Provider rejected {"password":"hunter2","token":"abc.def","cvv":123,"amount":100}';
        $result  = $this->redactor->sanitizeErrorMessage($message);

        $this->assertStringNotContainsString('hunter2', $result);
        $this->assertStringNotContainsString('abc.def', $result);
        $this->assertStringContainsString('"password":"[REDACTED]"', $result);
        $this->assertStringContainsString('"token":"[REDACTED]"', $result);
        $this->assertStringContainsString('"cvv":"[REDACTED]"', $result);
        $this->assertStringContainsString('"amount":100', $result);
    }

    public function test_sanitize_error_message_is_byte_capped_without_invalid_utf8(): void
    {
        $result = $this->redactor->sanitizeErrorMessage(str_repeat('ქ', 2000));

        $this->assertLessThanOrEqual(2048, strlen($result));
        $this->assertTrue(mb_check_encoding($result, 'UTF-8'));
    }

    public function test_redacts_symfony_synthetic_basic_auth_headers(): void
    {
        $result = $this->redactor->redactHeaders([
            'php-auth-user'   => ['merchant'],
            'php-auth-pw'     => ['hunter2'],
            'php-auth-digest' => ['Digest username="u", response="abc"'],
            'authenticated'   => 'yes',
        ]);

        $this->assertSame('[REDACTED]', $result['php-auth-user']);
        $this->assertSame('[REDACTED]', $result['php-auth-pw']);
        $this->assertSame('[REDACTED]', $result['php-auth-digest']);
        $this->assertSame('yes', $result['authenticated']);
    }

    public function test_redacts_acronym_and_numbered_key_names(): void
    {
        $result = $this->redactor->redactBody([
            'DBPassword' => 'pw', 'password1' => 'pw', 'cvv2' => '123', 'APISecret' => 's',
            'token_type' => 'bearer', 'secretary' => 'Ann', 'userIDs' => [1],
        ]);

        $this->assertSame('[REDACTED]', $result['DBPassword']);
        $this->assertSame('[REDACTED]', $result['password1']);
        $this->assertSame('[REDACTED]', $result['cvv2']);
        $this->assertSame('[REDACTED]', $result['APISecret']);
        $this->assertSame('bearer', $result['token_type']);
        $this->assertSame('Ann', $result['secretary']);
        $this->assertSame([1], $result['userIDs']);
        $this->assertSame('[REDACTED]', $this->redactor->redactHeaders(['X-CSRFToken' => 'abc'])['X-CSRFToken']);
    }

    public function test_redacts_run_together_token_headers_after_symfony_lowercases_them(): void
    {
        $result = $this->redactor->redactHeaders([
            'x-csrftoken'  => 'abc',
            'x-authtoken'  => 'abc',
            'x-token-type' => 'bearer',
            'x-tokenizer'  => 'bpe',
        ]);

        $this->assertSame('[REDACTED]', $result['x-csrftoken']);
        $this->assertSame('[REDACTED]', $result['x-authtoken']);
        $this->assertSame('bearer', $result['x-token-type']);
        $this->assertSame('bpe', $result['x-tokenizer']);
    }

    public function test_redacts_names_that_end_in_a_secret_word_without_a_separator(): void
    {
        $headers = $this->redactor->redactHeaders([
            'x-clientsecret' => 's',
            'x-hubsignature' => 'sig',
            'x-userpassword' => 'pw',
            'x-secretary'    => 'Ann',
            'x-monkey'       => 'george',
            'x-passwordless' => 'yes',
        ]);

        $this->assertSame('[REDACTED]', $headers['x-clientsecret']);
        $this->assertSame('[REDACTED]', $headers['x-hubsignature']);
        $this->assertSame('[REDACTED]', $headers['x-userpassword']);
        $this->assertSame('Ann', $headers['x-secretary']);
        $this->assertSame('george', $headers['x-monkey']);
        $this->assertSame('yes', $headers['x-passwordless']);

        $body = $this->redactor->redactBody([
            'csrfmiddlewaretoken' => 'tok',
            'clientsecret'        => 's',
            'userpassword'        => 'pw',
            'tokenizer'           => 'bpe',
            'secretary'           => 'Ann',
            'monkey'              => 'george',
        ]);

        $this->assertSame('[REDACTED]', $body['csrfmiddlewaretoken']);
        $this->assertSame('[REDACTED]', $body['clientsecret']);
        $this->assertSame('[REDACTED]', $body['userpassword']);
        $this->assertSame('bpe', $body['tokenizer']);
        $this->assertSame('Ann', $body['secretary']);
        $this->assertSame('george', $body['monkey']);
    }

    public function test_redacts_run_together_names_with_a_secret_word_in_any_position(): void
    {
        $headers = $this->redactor->redactHeaders([
            'x-secretkey'         => 's',
            'x-clientsecretvalue' => 's',
            'x-passwordhash'      => 'h',
            'x-accesskey'         => 'k',
            'x-userauth'          => 'a',
            'x-monkey'            => 'george',
            'x-keyword'           => 'sale',
            'x-author'            => 'Ann',
            'x-secretary'         => 'Ann',
        ]);

        $this->assertSame('[REDACTED]', $headers['x-secretkey']);
        $this->assertSame('[REDACTED]', $headers['x-clientsecretvalue']);
        $this->assertSame('[REDACTED]', $headers['x-passwordhash']);
        $this->assertSame('[REDACTED]', $headers['x-accesskey']);
        $this->assertSame('[REDACTED]', $headers['x-userauth']);
        $this->assertSame('george', $headers['x-monkey']);
        $this->assertSame('sale', $headers['x-keyword']);
        $this->assertSame('Ann', $headers['x-author']);
        $this->assertSame('Ann', $headers['x-secretary']);

        $body = $this->redactor->redactBody([
            'secretkey'         => 's',
            'clientsecretvalue' => 's',
            'userpasswordhash'  => 'h',
            'privatekey'        => 'k',
            'cardnumber'        => '4111',
            'dateofbirth'       => '1990-01-01',
            'secretary'         => 'Ann',
            'passwordless'      => true,
            'monkey'            => 'george',
            'sortkey'           => 'name',
        ]);

        $this->assertSame('[REDACTED]', $body['secretkey']);
        $this->assertSame('[REDACTED]', $body['clientsecretvalue']);
        $this->assertSame('[REDACTED]', $body['userpasswordhash']);
        $this->assertSame('[REDACTED]', $body['privatekey']);
        $this->assertSame('[REDACTED]', $body['cardnumber']);
        $this->assertSame('[REDACTED]', $body['dateofbirth']);
        $this->assertSame('Ann', $body['secretary']);
        $this->assertTrue($body['passwordless']);
        $this->assertSame('george', $body['monkey']);
        $this->assertSame('name', $body['sortkey']);
    }

    public function test_an_allowed_name_is_kept_even_when_it_ends_in_a_secret_word(): void
    {
        $redactor = new SensitiveDataRedactor(
            new RedactionRules(allow: ['x-csrftoken']),
            new RedactionRules(allow: ['csrfmiddlewaretoken']),
        );

        $this->assertSame('abc', $redactor->redactHeaders(['x-csrftoken' => 'abc'])['x-csrftoken']);
        $this->assertSame('tok', $redactor->redactBody(['csrfmiddlewaretoken' => 'tok'])['csrfmiddlewaretoken']);
    }

    public function test_json_sent_with_a_form_content_type_is_still_redacted(): void
    {
        $payload = $this->redactor->buildPayload(
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            '{"password":"hunter2","status":"ok"}',
            32768,
            4096,
        );

        $this->assertSame(['password' => '[REDACTED]', 'status' => 'ok'], $payload->body);
        $this->assertStringNotContainsString('hunter2', (string) $payload->bodyPreview);
    }

    public function test_non_form_body_with_a_form_content_type_is_stored_as_a_hash_only(): void
    {
        $payload = $this->redactor->buildPayload(
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            '<xml a="1"><password>hunter2</password></xml>',
            32768,
            4096,
        );

        $this->assertNull($payload->body);
        $this->assertNull($payload->bodyPreview);
        $this->assertStringStartsWith('hmac-sha256:', (string) $payload->bodyHash);
    }

    public function test_form_body_with_more_fields_than_max_input_vars_is_stored_as_a_hash_only(): void
    {
        $fields = (int) ini_get('max_input_vars') + 1;
        $body   = implode('&', array_map(static fn (int $i): string => "f{$i}=1", range(1, $fields)));

        $payload = $this->redactor->buildPayload(['Content-Type' => 'application/x-www-form-urlencoded'], $body, 32768, 4096);

        $this->assertNull($payload->body);
        $this->assertStringStartsWith('hmac-sha256:', (string) $payload->bodyHash);
    }

    public function test_non_ascii_text_and_big_integers_survive_re_encoding(): void
    {
        $payload = $this->redactor->buildPayload([], '{"name":"თბილისი","url":"https://a.test/x","id":12345678901234567890}', 32768, 4096);

        $this->assertSame('{"name":"თბილისი","url":"https://a.test/x","id":"12345678901234567890"}', $payload->bodyPreview);
    }

    public function test_undecodable_body_hash_is_null_without_a_key(): void
    {
        $this->assertNull((new SensitiveDataRedactor)->buildPayload([], 'plain text', 32768, 4096)->bodyHash);
    }

    public function test_undecodable_body_hash_depends_on_the_key(): void
    {
        $a = (new SensitiveDataRedactor(bodyHashKey: 'a'))->buildPayload([], '123456', 32768, 4096)->bodyHash;
        $b = (new SensitiveDataRedactor(bodyHashKey: 'b'))->buildPayload([], '123456', 32768, 4096)->bodyHash;

        $this->assertNotSame($a, $b);
        $this->assertStringNotContainsString(hash('sha256', '123456'), (string) $a);
    }

    public function test_redacts_pii_and_card_variants_by_word(): void
    {
        $keys = ['customer_email', 'billingEmail', 'user-email', 'contact_phone', 'msisdn', 'cvv2', 'cvc2',
            'security_code', 'card_security_code', 'card_no', 'cardNo', 'credit_card_number', 'creditCard',
            'masked_pan', 'otp_code', 'sms_code', 'verification_code', 'personal_number', 'personalNo', 'iban_number'];

        $result = $this->redactor->redactBody(array_fill_keys($keys, 'value'));

        foreach ($keys as $key) {
            $this->assertSame('[REDACTED]', $result[$key], "Key '{$key}' was not redacted");
        }
    }

    public function test_pii_words_do_not_fire_mid_word_or_on_diagnostic_codes(): void
    {
        $keys = ['company_name', 'panel', 'japan', 'phonetic', 'emailer', 'status_code', 'error_code',
            'currency_code', 'country_code', 'response_code'];

        $this->assertSame(array_fill_keys($keys, 'v'), $this->redactor->redactBody(array_fill_keys($keys, 'v')));
    }

    public function test_redacts_pin_card_and_gateway_signature_keys(): void
    {
        $keys = ['pin', 'pins', 'pin_code', 'card_pin', 'pin_number', 'pin_block', 'pin_hash', 'new_pin', 'confirm_pin',
            'currentPin', 'transaction_pin', 'payment_pin', 'cardholder_name', 'card_holder_name', 'telephone', 'cardnumber',
            'creditcard', 'passport_no', 'mobile_no', 'card_expiry', 'card', 'hash', 'checksum', 'sign'];

        $result = $this->redactor->redactBody(array_fill_keys($keys, 'value'));

        foreach ($keys as $key) {
            $this->assertSame('[REDACTED]', $result[$key], "Key '{$key}' was not redacted");
        }
    }

    public function test_card_and_signature_rules_keep_lookalike_keys_visible(): void
    {
        $keys = ['shipping_address', 'spinner', 'pinned', 'pin_until', 'pin_type', 'is_pin_required', 'is_mobile', 'mobile_app',
            'card_brand', 'card_last4', 'gift_card_id', 'hash_algorithm', 'checksum_type', 'sign_up_source', 'design'];

        $this->assertSame(array_fill_keys($keys, 'v'), $this->redactor->redactBody(array_fill_keys($keys, 'v')));
    }

    public function test_keys_written_without_separators_are_still_redacted(): void
    {
        $keys = ['phonenumber', 'mobilenumber', 'nationalid', 'personalid', 'passportnumber', 'cardholder'];

        $this->assertSame(
            array_fill_keys($keys, '[REDACTED]'),
            $this->redactor->redactBody(array_fill_keys($keys, 'value')),
        );
    }

    public function test_nested_form_card_fields_are_redacted_with_their_parent(): void
    {
        $payload = $this->redactor->buildPayload(
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            'card[number]=4111111111111111&card[cvc]=123&amount=1000',
            32768,
            4096,
        );

        $this->assertSame(['card' => '[REDACTED]', 'amount' => '1000'], $payload->body);
        $this->assertStringNotContainsString('4111111111111111', (string) $payload->bodyPreview);
    }

    public function test_redacts_authentication_session_and_sign_headers(): void
    {
        $result = $this->redactor->redactHeaders([
            'Authentication'   => 'x', 'X-Authentication' => 'x', 'Auth' => 'x', 'X-Auth' => 'x',
            'Sign'             => 'x', 'X-Sign' => 'x', 'X-Session-Id' => 'x', 'X-Request-Id' => 'req-1',
            'X-Sign-Up-Source' => 'web',
        ]);

        foreach (['Authentication', 'X-Authentication', 'Auth', 'X-Auth', 'Sign', 'X-Sign', 'X-Session-Id'] as $name) {
            $this->assertSame('[REDACTED]', $result[$name], "Header '{$name}' was not redacted");
        }
        $this->assertSame('req-1', $result['X-Request-Id']);
        $this->assertSame('web', $result['X-Sign-Up-Source']);
    }

    public function test_allow_list_overrides_the_exact_header_names(): void
    {
        $redactor = new SensitiveDataRedactor(headers: new RedactionRules(allow: ['x-sign']));

        $this->assertSame('v', $redactor->redactHeaders(['X-Sign' => 'v'])['X-Sign']);
    }
}
