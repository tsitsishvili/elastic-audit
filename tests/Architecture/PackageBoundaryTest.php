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

    public function test_the_scanner_finds_every_kind_of_class_reference(): void
    {
        $watched = [
            'Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client'  => true,
            'Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Sibling' => true,
        ];

        $cases = [
            'use import'                => 'use Tsitsishvili\ElasticAudit\Services\Elasticsearch\Client;',
            'grouped use import'        => 'use Tsitsishvili\ElasticAudit\Services\Elasticsearch\{Client, Other};',
            'aliased import'            => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client as C;\nclass A { function f() { return new C(); } }",
            'new by fqn'                => 'class A { function f() { return new \Tsitsishvili\ElasticAudit\Services\Elasticsearch\Client(); } }',
            'static call'               => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { function f() { return Client::make(); } }",
            'type hint'                 => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { function f(?Client \$c): void {} }",
            'instanceof'                => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { function f(\$x) { return \$x instanceof Client; } }",
            'catch'                     => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { function f() { try {} catch (Client \$e) {} } }",
            'class constant'            => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { function f() { return Client::class; } }",
            'docblock param'            => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { /** @param array<string, Client> \$c */ function f(array \$c) {} }",
            'docblock return'           => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { /** @return Client|null */ function f() {} }",
            'docblock var'              => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { /** @var list<Client> */ private array \$c = []; }",
            'docblock fqn'              => 'class A { /** @return \\Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client */ function f() {} }',
            'same namespace, no import' => "namespace Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch;\nclass A { function f(Sibling \$s) {} }",
            'trait use'                 => "use Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client;\nclass A { use Client; }",
        ];

        foreach ($cases as $label => $code) {
            $this->assertNotSame([], $this->scan("<?php\n{$code}", $watched), "Should catch: {$label}");
        }
    }

    public function test_the_scanner_ignores_names_that_are_not_class_references(): void
    {
        $watched = ['Tsitsishvili\\ElasticAudit\\Services\\Elasticsearch\\Client' => true];

        $cases = [
            'string'                  => "use Tsitsishvili\\ElasticAudit\\Support\\Other;\nclass A { function f(Other \$o) { return 'Client'; } }",
            'plain comment'           => "class A { // the Client does this\n function f() {} }",
            'docblock description'    => "use Tsitsishvili\\ElasticAudit\\Support\\Other;\nclass A { /**\n * Wraps the Client.\n * @param Other \$o The Client to use\n */ function f(Other \$o) {} }",
            'method of the same name' => 'class A { function f($x) { return $x->Client(); } function Client() {} }',
            'other namespace'         => "namespace Other;\nuse Vendor\\Client;\nclass A { function f(Client \$c) {} }",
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
        if ($previous !== null && in_array($previous->id, [T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS, T_USE, T_CATCH], true)) {
            return true;
        }

        // Before ::, a parameter, a property or a variadic the name is a class or a type.
        if ($next !== null && in_array($next->id, [T_DOUBLE_COLON, T_VARIABLE, T_ELLIPSIS], true)) {
            return true;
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
