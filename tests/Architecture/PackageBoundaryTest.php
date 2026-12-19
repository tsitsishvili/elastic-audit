<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Architecture;

use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The core package must not depend on a storage driver, and the drivers must not depend on each other.
 * The scan is token based, so a class name in a string or a plain comment never counts, while a type that
 * phpstan reads from a docblock tag does.
 */
class PackageBoundaryTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    private const NAMESPACE_PREFIX = 'Tsitsishvili\\ElasticAudit\\';

    private const DOC_TAGS = [
        'param', 'return', 'var', 'throws', 'property', 'property-read', 'property-write', 'method',
        'template', 'extends', 'implements', 'use', 'mixin', 'phpstan-param', 'phpstan-return', 'phpstan-var',
    ];

    public function test_core_uses_no_class_from_the_driver_packages(): void
    {
        $driverClasses = $this->classesIn('elasticsearch') + $this->classesIn('database');

        $this->assertNotEmpty($driverClasses, 'The Elasticsearch package should hold classes to guard against.');
        $this->assertSame([], $this->offendersIn('core', $driverClasses));
    }

    public function test_driver_packages_do_not_use_each_other(): void
    {
        $elasticsearch = $this->classesIn('elasticsearch');
        $database      = $this->classesIn('database');

        $this->assertNotEmpty($elasticsearch, 'The Elasticsearch package should hold classes.');
        // The database package may be empty for now: the loop below then has nothing to scan, and
        // starts checking as soon as classes are added.
        $this->assertSame([], $this->offendersIn('elasticsearch', $database));
        $this->assertSame([], $this->offendersIn('database', $elasticsearch));
    }

    public function test_core_and_database_do_not_require_the_elasticsearch_client(): void
    {
        foreach (['core', 'database'] as $package) {
            $composer = json_decode((string) file_get_contents(self::ROOT."/packages/{$package}/composer.json"), true, flags: JSON_THROW_ON_ERROR);

            $this->assertArrayNotHasKey('elasticsearch/elasticsearch', $composer['require'] ?? [], "packages/{$package}/composer.json");
        }
    }

    /** tsitsishvili/elastic-audit 7.x contains the split packages, which have their own 1.x version line. */
    public function test_the_split_packages_have_their_own_1x_version_line(): void
    {
        $root = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['tsitsishvili/audit-core' => '^1.0', 'tsitsishvili/audit-elasticsearch' => '^1.0', 'tsitsishvili/audit-database' => '^1.0'],
            $root['replace'] ?? null,
        );

        foreach (['elasticsearch', 'database'] as $package) {
            $composer = json_decode((string) file_get_contents(self::ROOT."/packages/{$package}/composer.json"), true, flags: JSON_THROW_ON_ERROR);

            $this->assertMatchesRegularExpression('/^\^1\.\d+$/', $composer['require']['tsitsishvili/audit-core'] ?? '', "packages/{$package}/composer.json");
        }
    }

    public function test_the_scanner_finds_imports_of_watched_classes(): void
    {
        $watched = ['Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client' => true];

        $cases = [
            'use import'         => 'use Tsitsishvili\ElasticAudit\Services\Elasticsearch\Client;',
            'aliased import'     => 'use Tsitsishvili\ElasticAudit\Services\Elasticsearch\Client as C;',
            'grouped use import' => 'use Tsitsishvili\ElasticAudit\Services\Elasticsearch\{Client, Other};',
        ];

        foreach ($cases as $label => $code) {
            $this->assertNotSame([], $this->scan("<?php\n{$code}", $watched), "Should catch: {$label}");
        }
    }

    /**
     * Each case refers to the watched class only in the body, through a same-namespace short name, a fully
     * qualified name or an alias of a namespace that is not itself watched, so no import line can satisfy it.
     */
    public function test_the_scanner_finds_each_kind_of_reference_in_the_body(): void
    {
        $watched = ['Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Sibling' => true];
        $ns      = "namespace Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch;\n";
        $fqn     = '\\Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Sibling';
        $alias   = "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch as Es;\n";

        $cases = [
            'new by fqn'                                => "class A { function f() { return new {$fqn}(); } }",
            'static call by fqn'                        => "class A { function f() { return {$fqn}::make(); } }",
            'new through a namespace alias'             => $alias.'class A { function f() { return new Es\Sibling(); } }',
            'static call through an alias'              => $alias.'class A { function f() { return Es\Sibling::make(); } }',
            'static call'                               => $ns.'class A { function f() { return Sibling::make(); } }',
            'class constant'                            => $ns.'class A { function f() { return Sibling::class; } }',
            'new'                                       => $ns.'class A { function f() { return new Sibling(); } }',
            'parameter type'                            => $ns.'class A { function f(Sibling $s) {} }',
            'nullable parameter type'                   => $ns.'class A { function f(?Sibling $s) {} }',
            'variadic parameter type'                   => $ns.'class A { function f(Sibling ...$s) {} }',
            'property type'                             => $ns.'class A { private Sibling $s; }',
            'return type'                               => $ns.'class A { function f(): Sibling {} }',
            'nullable return type'                      => $ns.'class A { function f(): ?Sibling {} }',
            'instanceof'                                => $ns.'class A { function f($x) { return $x instanceof Sibling; } }',
            'catch'                                     => $ns.'class A { function f() { try {} catch (Sibling $e) {} } }',
            'extends'                                   => $ns.'class A extends Sibling {}',
            'implements'                                => $ns.'class A implements Sibling {}',
            'trait use'                                 => $ns.'class A { use Sibling; }',
            'docblock param'                            => $ns.'class A { /** @param array<string, Sibling> $c */ function f(array $c) {} }',
            'docblock return'                           => $ns.'class A { /** @return Sibling|null */ function f() {} }',
            'docblock var'                              => $ns.'class A { /** @var list<Sibling> */ private array $c = []; }',
            'docblock fqn'                              => "class A { /** @return {$fqn} */ function f() {} }",
            'docblock through an alias'                 => $alias.'class A { /** @return Es\Sibling */ function f() {} }',
            'first member of a parameter union'         => $ns.'class A { function f(Sibling|int $s) {} }',
            'first member of a parameter intersection'  => $ns.'class A { function f(Sibling&Countable $s) {} }',
            'first member of a property union'          => $ns.'class A { private Sibling|null $s; }',
            'first member of a readonly property union' => $ns.'class A { public readonly Sibling|int $s; }',
            'first member of a static property union'   => $ns.'class A { public static Sibling|int $s; }',
            'first member of a promoted property union' => $ns.'class A { function __construct(private Sibling|int $s) {} }',
            'first member of a promoted readonly union' => $ns.'class A { function __construct(public readonly Sibling|int $s) {} }',
            'catch without a variable'                  => $ns.'class A { function f() { try {} catch (Sibling) {} } }',
            'later member of a union'                   => $ns.'class A { function f(int|Sibling $s) {} }',
            'first member of a return union'            => $ns.'class A { function f(): Sibling|int {} }',
            'first member of a catch union'             => $ns.'class A { function f() { try {} catch (Sibling|RuntimeException $e) {} } }',
            'last member of a catch union'              => $ns.'class A { function f() { try {} catch (RuntimeException|Sibling $e) {} } }',
        ];

        foreach ($cases as $label => $code) {
            $this->assertSame(array_keys($watched), $this->scan("<?php\n{$code}", $watched), "Should catch: {$label}");
        }
    }

    public function test_the_scanner_ignores_names_that_are_not_class_references(): void
    {
        $watched = ['Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client' => true];

        $cases = [
            'string'                   => "use Tsitsishvili\\ElasticAudit\\Support\\Other;\nclass A { function f(Other \$o) { return 'Client'; } }",
            'plain comment'            => "class A { // the Client does this\n function f() {} }",
            'docblock description'     => "use Tsitsishvili\\ElasticAudit\\Support\\Other;\nclass A { /**\n * Wraps the Client.\n * @param Other \$o The Client to use\n */ function f(Other \$o) {} }",
            'method of the same name'  => 'class A { function f($x) { return $x->Client(); } function Client() {} }',
            'other namespace'          => "namespace Other;\nuse Vendor\\Client;\nclass A { function f(Client \$c) {} }",
            'bitwise or of constants'  => "namespace Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch;\nclass A { const X = Client | Other; function f() { return Client | Other; } }",
            'bitwise and of constants' => "namespace Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch;\nclass A { function f() { return Client & Other; } }",
            'bitwise or of variables'  => 'class A { function f($a, $b) { return $a | $b; } }',
        ];

        foreach ($cases as $label => $code) {
            $this->assertSame([], $this->scan("<?php\n{$code}", $watched), "Should ignore: {$label}");
        }
    }

    /**
     * @return array<string, true> fully qualified class name => true, derived from the PSR-4 layout
     */
    private function classesIn(string $package): array
    {
        $classes = [];

        foreach ($this->phpFilesIn($package) as $file) {
            $relative                                                          = substr($file, strlen(self::ROOT."/packages/{$package}/src/"), -4);
            $classes[self::NAMESPACE_PREFIX.str_replace('/', '\\', $relative)] = true;
        }

        return $classes;
    }

    /**
     * @param  array<string, true>  $forbidden
     * @return list<string> "file: Class" pairs
     */
    private function offendersIn(string $package, array $forbidden): array
    {
        $offenders = [];

        foreach ($this->phpFilesIn($package) as $file) {
            foreach ($this->scan((string) file_get_contents($file), $forbidden) as $class) {
                $offenders[] = substr($file, strlen(self::ROOT.'/')).': '.$class;
            }
        }

        return array_values(array_unique($offenders));
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $package): array
    {
        $directory = self::ROOT."/packages/{$package}/src";

        if (! is_dir($directory)) {
            return [];
        }

        $files    = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $file->getPathname());
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every class from $forbidden that the source refers to in code or in a docblock type.
     *
     * @param  array<string, true>  $forbidden
     * @return list<string>
     */
    private function scan(string $source, array $forbidden): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => ! $token->isIgnorable() || $token->id === T_DOC_COMMENT,
        ));

        $namespace = '';
        $imports   = [];
        $found     = [];
        $depth     = 0;
        $count     = count($tokens);

        $resolve = static function (string $name) use (&$namespace, &$imports): string {
            if (str_starts_with($name, '\\')) {
                return ltrim($name, '\\');
            }

            $first = strstr($name, '\\', true);
            $head  = $first === false ? $name : $first;

            if (isset($imports[strtolower($head)])) {
                return $imports[strtolower($head)].($first === false ? '' : substr($name, strlen($head)));
            }

            return ($namespace === '' ? '' : $namespace.'\\').$name;
        };

        $record = static function (string $class) use ($forbidden, &$found): void {
            if (isset($forbidden[$class])) {
                $found[$class] = true;
            }
        };

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            }

            if ($token->id === T_NAMESPACE && isset($tokens[$i + 1]) && in_array($tokens[$i + 1]->id, [T_STRING, T_NAME_QUALIFIED], true)) {
                $namespace = $tokens[$i + 1]->text;
                $imports   = [];
                $i++;

                continue;
            }

            if ($token->id === T_USE && $depth === 0) {
                // use A\B; use A\B as C; use A\B\{C, D as E}; (function and const imports are not classes)
                $i++;

                while ($i < $count && ! in_array($tokens[$i]->text, [';'], true)) {
                    if (in_array($tokens[$i]->id, [T_FUNCTION, T_CONST], true)) {
                        while ($i < $count && $tokens[$i]->text !== ';') {
                            $i++;
                        }

                        break;
                    }

                    if (in_array($tokens[$i]->id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING], true)) {
                        $base = ltrim($tokens[$i]->text, '\\');
                        $next = $tokens[$i + 1] ?? null;

                        if ($next !== null && $next->id === T_NS_SEPARATOR && ($tokens[$i + 2]->text ?? '') === '{') {
                            // grouped: A\B\{ ... }
                            $i += 3;

                            while ($i < $count && $tokens[$i]->text !== '}') {
                                if (in_array($tokens[$i]->id, [T_STRING, T_NAME_QUALIFIED], true)) {
                                    $full  = $base.'\\'.$tokens[$i]->text;
                                    $alias = $tokens[$i]->text;

                                    if (($tokens[$i + 1]->id ?? null) === T_AS) {
                                        $alias = $tokens[$i + 2]->text;
                                        $i += 2;
                                    }

                                    $imports[strtolower(substr(strrchr('\\'.$alias, '\\'), 1))] = $full;
                                    $record($full);
                                }
                                $i++;
                            }

                            continue;
                        }

                        $alias = substr(strrchr('\\'.$base, '\\'), 1);

                        if (($next->id ?? null) === T_AS) {
                            $alias = $tokens[$i + 2]->text;
                            $i += 2;
                        }

                        $imports[strtolower($alias)] = $base;
                        $record($base);
                    }

                    $i++;
                }

                continue;
            }

            if ($token->id === T_DOC_COMMENT) {
                foreach ($this->docblockTypeNames($token->text) as $name) {
                    $record($resolve($name));
                }

                continue;
            }

            if (in_array($token->id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $record($resolve($token->text));

                continue;
            }

            if ($token->id === T_STRING && $this->isTypeContext($tokens, $i)) {
                $record($resolve($token->text));
            }
        }

        return array_keys($found);
    }

    /**
     * Whether a plain identifier is used as a class name, not as a method, property, constant or function name.
     *
     * @param  list<PhpToken>  $tokens
     */
    private function isTypeContext(array $tokens, int $i): bool
    {
        $previous = $tokens[$i - 1] ?? null;
        $next     = $tokens[$i + 1] ?? null;

        if ($previous !== null && in_array($previous->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_NAMESPACE, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            return false;
        }

        // After one of these keywords the name is always a class.
        if ($previous !== null && in_array($previous->id, [T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS, T_USE], true)) {
            return true;
        }

        // `catch (Foo)` without a variable, and the first name of `catch (Foo|Bar)`.
        if ($previous !== null && $previous->text === '(' && ($tokens[$i - 2]->id ?? null) === T_CATCH) {
            return true;
        }

        // Before ::, a parameter, a property or a variadic the name is a class or a type.
        if ($next !== null && in_array($next->id, [T_DOUBLE_COLON, T_VARIABLE, T_ELLIPSIS], true)) {
            return true;
        }

        // The first member of a union or intersection: `Foo|Bar $x`, `private Foo&Bar $x`, `catch (Foo|Bar $e)`.
        // Walk to the end of the list; a type is followed by a variable or a variadic, an operand is not.
        if ($next !== null && in_array($next->text, ['|', '&'], true)) {
            $j = $i + 1;

            while (isset($tokens[$j]) && (in_array($tokens[$j]->text, ['|', '&', '?'], true) || in_array($tokens[$j]->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true))) {
                $j++;
            }

            if (isset($tokens[$j]) && in_array($tokens[$j]->id, [T_VARIABLE, T_ELLIPSIS], true)) {
                return true;
            }
        }

        // The rest of a type list: `A|B $x`, `implements A, B`, and a return type `): ?Foo`.
        $before = $previous !== null && $previous->text === '?' ? ($tokens[$i - 2] ?? null) : $previous;

        return $before !== null && in_array($before->text, ['|', '&', ',', ':'], true)
            && $next !== null && in_array($next->text, ['|', '&', ',', '{', ';', '=>', ')'], true);
    }

    /**
     * The class-like names in the type of each tag phpstan reads (@param, @return, @var, ...).
     *
     * @return list<string>
     */
    private function docblockTypeNames(string $docblock): array
    {
        $names = [];
        $tags  = implode('|', array_map('preg_quote', self::DOC_TAGS));

        preg_match_all('/@(?:'.$tags.')\s+([^\r\n]*)/', $docblock, $matches);

        foreach ($matches[1] as $line) {
            $type  = '';
            $depth = 0;

            // The type ends at the first whitespace outside <>, (), {} and [].
            foreach (str_split($line) as $char) {
                if (str_contains('<({[', $char)) {
                    $depth++;
                } elseif (str_contains('>)}]', $char)) {
                    $depth--;
                } elseif (ctype_space($char) && $depth <= 0) {
                    break;
                }

                $type .= $char;
            }

            preg_match_all('/\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*/', $type, $found);

            foreach ($found[0] as $name) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
