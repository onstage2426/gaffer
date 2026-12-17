<?php

declare(strict_types=1);

namespace Gaffer\Console\Checks;

use Gaffer\Console\Report;
use Gaffer\Console\ThemeFiles;
use PhpToken;
use Throwable;

/**
 * A class name written without its namespace in a namespaced theme file (`new WC_Customer`
 * inside `namespace Theme\Cart;`) means `Theme\Cart\WC_Customer`: when only the global class
 * exists, PHP stops with a fatal error the first time that line runs. Needs WordPress and its
 * plugins loaded (doctor --wp) to know which global classes exist.
 */
final class GlobalClassesCheck implements Check
{
    #[\Override]
    public function run(Report $report): void
    {
        $exists = static function (string $class): bool {
            try {
                return class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
            } catch (Throwable) {
                return true; // it exists but fails to load: other checks report that
            }
        };
        foreach (ThemeFiles::find(['php']) as $file) {
            foreach (self::unqualified((string) file_get_contents($file), $exists) as [$name, $resolved, $line]) {
                $report->error('app', "{$name} means {$resolved} here, which doesn't exist: PHP stops with a fatal error on this line", $file, $line,
                    "The global class: write \\{$name}, or add `use {$name};` below the namespace.");
            }
        }
    }

    /**
     * Unqualified class names (after new, instanceof, extends, implements, catch, before ::)
     * that resolve into the file's namespace where no such class exists, while a global one does:
     * [name, resolved name, line].
     *
     * @param callable(string): bool $exists
     * @return list<array{string, string, int}>
     */
    public static function unqualified(string $code, callable $exists): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn(PhpToken $t): bool => !$t->isIgnorable()));
        $namespace = null;
        $imported = [];
        $depth = 0;
        $found = [];
        foreach ($tokens as $i => $token) {
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            }
            if ($token->is(T_NAMESPACE) && ($tokens[$i + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = $tokens[$i + 1]->text;
                continue;
            }
            // use Foo\Bar; use Foo\Bar as Baz; (top level: not closures' or traits' use)
            if ($token->is(T_USE) && $depth === 0 && ($tokens[$i + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $full = ltrim($tokens[$i + 1]->text, '\\');
                $alias = ($tokens[$i + 2] ?? null)?->is(T_AS) ? (string) ($tokens[$i + 3] ?? null)?->text : substr((string) strrchr('\\' . $full, '\\'), 1);
                $imported[strtolower($alias)] = true;
                continue;
            }
            if ($namespace === null || !$token->is(T_STRING)) {
                continue;
            }
            $previous = $tokens[$i - 1] ?? null;
            $next = $tokens[$i + 1] ?? null;
            $is_class = $previous?->is([T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS]) === true
                || ($previous?->text === ',' && self::in_implements($tokens, $i))
                || ($previous?->text === '(' && ($tokens[$i - 2] ?? null)?->is(T_CATCH) === true)
                || ($previous?->text === '|' && self::in_catch($tokens, $i))
                || ($next?->is(T_DOUBLE_COLON) === true && $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST]) !== true);
            $name = $token->text;
            if (!$is_class || in_array(strtolower($name), ['self', 'static', 'parent'], true) || isset($imported[strtolower($name)])) {
                continue;
            }
            $resolved = "{$namespace}\\{$name}";
            if (!$exists($resolved) && $exists($name)) {
                $found[] = [$name, $resolved, $token->line];
            }
        }

        return $found;
    }

    /** @param list<PhpToken> $tokens */
    private static function in_implements(array $tokens, int $i): bool
    {
        for ($j = $i - 1; $j >= 0 && ($tokens[$j]->text === ',' || $tokens[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])); $j--) {
        }

        return ($tokens[$j] ?? null)?->is(T_IMPLEMENTS) === true;
    }

    /** @param list<PhpToken> $tokens */
    private static function in_catch(array $tokens, int $i): bool
    {
        for ($j = $i - 1; $j >= 0 && ($tokens[$j]->text === '|' || $tokens[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])); $j--) {
        }

        return ($tokens[$j] ?? null)?->text === '(' && ($tokens[$j - 1] ?? null)?->is(T_CATCH) === true;
    }
}
