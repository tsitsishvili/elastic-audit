<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Services\EndpointNormalizer;
use Tsitsishvili\ElasticAudit\Services\SqlStatementNormalizer;

class MetricNormalizersTest extends TestCase
{
    public function test_sql_normalizer_removes_comments_and_literals_without_bindings(): void
    {
        $normalizer = new SqlStatementNormalizer;
        $statement  = $normalizer->normalize(
            "/* actor=secret */ SELECT * FROM users WHERE email = 'private--comment@example.test' AND id = 123 -- tail",
        );

        $this->assertSame('SELECT * FROM users WHERE email = ? AND id = ?', $statement);
        $this->assertSame('select', $normalizer->operation($statement));
        $this->assertSame(64, strlen($normalizer->fingerprint($statement)));
        $this->assertStringNotContainsString('private--comment@example.test', $statement);
    }

    public function test_sql_normalizer_removes_double_quoted_data_for_ambiguous_drivers(): void
    {
        $normalizer = new SqlStatementNormalizer;

        $mysql = $normalizer->normalize(
            'SELECT * FROM users WHERE email = "private@example.test"',
            driver: 'mysql',
        );
        $sqlite = $normalizer->normalize(
            'SELECT "private@example.test" AS email',
            driver: 'sqlite',
        );

        $this->assertSame('SELECT * FROM users WHERE email = ?', $mysql);
        $this->assertSame('SELECT ? AS email', $sqlite);
        $this->assertStringNotContainsString('private@example.test', $mysql.$sqlite);
    }

    public function test_postgresql_hash_operators_and_quoted_identifiers_are_preserved(): void
    {
        $normalizer = new SqlStatementNormalizer;
        $statement  = $normalizer->normalize(
            'SELECT data #>> \'{user,email}\' FROM "events--archive" WHERE id = 42',
            driver: 'pgsql',
        );
        $dollarQuoted = $normalizer->normalize(
            'SELECT $private$private@example.test$private$ AS email',
            driver: 'pgsql',
        );

        $this->assertSame('SELECT data #>> ? FROM "events--archive" WHERE id = ?', $statement);
        $this->assertSame('SELECT ? AS email', $dollarQuoted);
    }

    public function test_endpoint_normalizer_discards_credentials_query_fragment_and_ids(): void
    {
        $endpoint = (new EndpointNormalizer)->normalize(
            'https://user:secret@Api.Example.test/orders/123/550e8400-e29b-41d4-a716-446655440000?token=secret#part',
        );

        $this->assertSame('api.example.test', $endpoint['host']);
        $this->assertSame('/orders/{id}/{id}', $endpoint['path']);
    }

    public function test_a_trailing_backslash_cannot_leak_the_next_literal_where_backslash_is_not_an_escape(): void
    {
        $normalizer = new SqlStatementNormalizer;
        $sql        = "UPDATE files SET path = 'C:\\' WHERE token = 'sk_live_secret'";

        foreach (['sqlite', 'sqlsrv'] as $driver) {
            $this->assertSame(
                'UPDATE files SET path = ? WHERE token = ?',
                $normalizer->normalize($sql, driver: $driver),
                $driver,
            );
        }

        // PostgreSQL's standard_conforming_strings decides, and read with backslash escapes the
        // statement differs, so it keeps only its operation.
        $this->assertSame('UPDATE', $normalizer->normalize($sql, driver: 'pgsql'));

        // MySQL escapes with backslashes unless its sql_mode has NO_BACKSLASH_ESCAPES, and
        // PostgreSQL E'' strings always do.
        $this->assertSame(
            'SELECT ? AS note, ? AS token',
            $normalizer->normalize("SELECT 'it\\'s' AS note, 'sk_live_secret' AS token", driver: 'mysql', backslashEscapes: true),
        );
        $this->assertSame(
            'SELECT ? AS note, ? AS token',
            $normalizer->normalize("SELECT 'it\\'s' AS note, 'sk_live_secret' AS token", driver: 'singlestore', backslashEscapes: true),
        );
        // Oracle alternative quoting holds unescaped single quotes.
        $this->assertSame(
            'select q? as note, ? as token from dual',
            $normalizer->normalize("select q'[it's a sec]' as note, 'sk_live_secret' as token from dual", driver: 'oracle'),
        );
        $this->assertSame(
            'SELECT E? AS note, ? AS token',
            $normalizer->normalize("SELECT E'it\\'s' AS note, 'sk_live_secret' AS token", driver: 'pgsql'),
        );
    }

    public function test_a_mysql_connection_without_backslash_escapes_ends_a_literal_at_its_trailing_backslash(): void
    {
        $normalizer = new SqlStatementNormalizer;
        $sql        = "UPDATE files SET path = 'C:\\', alias = \"D:\\\" WHERE token = 'sk_live_secret'";

        foreach (['mysql', 'mariadb', 'singlestore'] as $driver) {
            $this->assertSame(
                'UPDATE files SET path = ?, alias = ? WHERE token = ?',
                $normalizer->normalize($sql, driver: $driver, backslashEscapes: false),
                $driver,
            );
        }
    }

    public function test_a_statement_whose_quotes_do_not_balance_keeps_only_its_operation(): void
    {
        // A session whose sql_mode was changed to NO_BACKSLASH_ESCAPES after Laravel set it. Read
        // with backslash escapes, the quotes do not balance and the token would show.
        $this->assertSame(
            'SELECT',
            (new SqlStatementNormalizer)->normalize("SELECT 'C:\\', 'sk_live_secret' AS token", driver: 'mysql', backslashEscapes: true),
        );
    }

    public function test_a_postgresql_statement_the_two_escaping_rules_read_differently_keeps_only_its_operation(): void
    {
        // With standard_conforming_strings off every literal takes backslash escapes. Read without
        // them, the quotes still balance, but the second literal's contents show.
        $this->assertSame(
            'SELECT',
            (new SqlStatementNormalizer)->normalize("SELECT 'it\\'s', 'sk_live_secret', '--'", driver: 'pgsql'),
        );
    }

    public function test_without_a_known_sql_mode_a_statement_the_two_escaping_rules_read_differently_keeps_only_its_operation(): void
    {
        // Read with backslash escapes, the quotes still balance, but the second literal's
        // contents show and the comment opener in the third swallows the rest.
        $sql        = "SELECT 'C:\\', 'sk_live_secret', '#'";
        $normalizer = new SqlStatementNormalizer;

        $this->assertSame('SELECT', $normalizer->normalize($sql, driver: 'mysql'));
        $this->assertSame('SELECT', $normalizer->normalize($sql));
        $this->assertSame('SELECT ?, ?, ?', $normalizer->normalize($sql, driver: 'mysql', backslashEscapes: false));
        // Without a backslash before a quote, both rules agree and nothing is withheld.
        $this->assertSame(
            'SELECT ? AS path WHERE id = ?',
            $normalizer->normalize("SELECT 'C:\\\\temp' AS path WHERE id = 7", driver: 'mysql'),
        );
    }

    public function test_a_backslash_does_not_escape_the_closing_backtick_of_an_identifier(): void
    {
        $this->assertSame(
            'SELECT `dir\\`, ? AS `#`',
            (new SqlStatementNormalizer)->normalize("SELECT `dir\\`, 'sk_live_secret' AS `#`", driver: 'mysql'),
        );
    }

    public function test_endpoint_normalizer_masks_tokens_prefixed_ids_and_emails_in_paths(): void
    {
        $normalizer = new EndpointNormalizer;

        $this->assertSame(
            '/{id}/sendMessage',
            $normalizer->normalize('https://api.telegram.org/bot123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw/sendMessage')['path'],
        );
        $this->assertSame(
            '/v1/customers/{id}',
            $normalizer->normalize('https://api.stripe.com/v1/customers/cus_N8x9aBcDeF')['path'],
        );
        $this->assertSame(
            '/users/{id}/orders',
            $normalizer->normalize('https://crm.example.test/users/jane@example.test/orders')['path'],
        );
    }

    public function test_endpoint_normalizer_masks_tokens_with_or_without_digits_however_short(): void
    {
        $normalizer = new EndpointNormalizer;
        $paths      = [
            // Letters only: mixed case that is not camelCase, and a run of consonants no word has.
            '/reset/VjlceNaSrIVR'     => '/reset/{id}',
            '/invite/kpFTkUvekbfl'    => '/invite/{id}',
            '/share/kxqzvbnmwrtplkjh' => '/share/{id}',
            // Shorter than eight characters.
            '/s/x9Kq2'                 => '/s/{id}',
            '/codes/aB3x'              => '/codes/{id}',
            '/commits/7f3a9c2'         => '/commits/{id}',
            '/days/2026-12-19/summary' => '/days/{id}/summary',
            // A name with one number in it, once it is eight characters long.
            '/users/jdoe1987/orders' => '/users/{id}/orders',
            // An email is no less an email for being percent-encoded.
            '/users/jane%40example.test/orders' => '/users/{id}/orders',
        ];

        foreach ($paths as $path => $expected) {
            $this->assertSame($expected, $normalizer->normalize('https://api.example.test'.$path)['path'], $path);
        }
    }

    public function test_endpoint_normalizer_drops_matrix_parameters(): void
    {
        $this->assertSame(
            '/files/download',
            (new EndpointNormalizer)->normalize('https://api.example.test/files;jsessionid=sessionvalue/download')['path'],
        );
    }

    public function test_endpoint_normalizer_keeps_route_words(): void
    {
        $normalizer = new EndpointNormalizer;
        $paths      = [
            '/v1/oauth2/token',
            '/api/v2/i18n/k8s/2fa/x509/sha256',
            '/bot/getChatAdministrators/answerCallbackQuery/getChatId',
            '/.well-known/openid-configuration',
            '/docs/internationalization/strengths/rhythms',
            '/static/index.html/robots.txt',
            '/macOS/iOS/GraphQL/YouTube/OAuth/URLs/https',
            '/payment_intents/how-to-reset-your-password',
        ];

        foreach ($paths as $path) {
            $this->assertSame($path, $normalizer->normalize('https://api.example.test'.$path)['path']);
        }
    }
}
