<?php

declare(strict_types=1);

namespace Gaffer\Console;

use Composer\Autoload\ClassLoader;
use Gaffer\Paths;
use PhpToken;

/**
 * Theme classes PHP can't load with this Gaffer: they extend a Gaffer class that is final, or
 * override a Gaffer method that is final. Found from the source, without loading the class (that
 * is a fatal error no command can catch). `guard()` turns loading one in the CLI into an
 * exception, so `doctor` can report it and go on instead of dying (and with it `upgrade --write`'s
 * check, which would stop the very rule that fixes the class).
 *
 * @internal
 */
final class FinalParents
{
    private static bool $guarded = false;

    /**
     * @return list<array{class: string, parent: string, method: ?string, line: int}> $method set for
     *     a final method overridden, null for a final class extended
     */
    public static function in(string $code): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($code), static fn(PhpToken $t): bool => !$t->isIgnorable()));
        [$namespace, $imports] = GafferReferences::scope($tokens);
        $found = [];
        foreach ($tokens as $i => $token) {
            // class Name extends Parent (not `new class extends`: anonymous, nothing loads it by name)
            if (!$token->is(T_CLASS) || !($tokens[$i + 1] ?? null)?->is(T_STRING) || !($tokens[$i + 2] ?? null)?->is(T_EXTENDS)) {
                continue;
            }
            $name = $tokens[$i + 3] ?? null;
            $parent = $name !== null && $name->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) ? GafferReferences::resolve($name, $namespace, $imports) : null;
            if ($parent === null || !str_starts_with($parent, 'Gaffer\\') || !class_exists($parent)) {
                continue;
            }
            $class = ltrim("{$namespace}\\{$tokens[$i + 1]->text}", '\\');
            $reflection = new \ReflectionClass($parent);
            if ($reflection->isFinal()) {
                $found[] = ['class' => $class, 'parent' => $parent, 'method' => null, 'line' => $name->line];
                continue;
            }
            foreach (self::methods($tokens, $i + 4) as [$method, $line]) {
                if ($reflection->hasMethod($method) && $reflection->getMethod($method)->isFinal()) {
                    $found[] = ['class' => $class, 'parent' => $reflection->getMethod($method)->getDeclaringClass()->getName(), 'method' => $method, 'line' => $line];
                }
            }
        }

        return $found;
    }

    /**
     * What a finding means, for a message.
     *
     * @param array{class: string, parent: string, method: ?string, line: int} $found
     */
    public static function describe(array $found): string
    {
        return $found['method'] === null
            ? "{$found['class']} extends {$found['parent']}, which Gaffer made final"
            : "{$found['class']}::{$found['method']}() overrides {$found['parent']}::{$found['method']}(), which Gaffer made final";
    }

    /**
     * From now on, loading such a theme class in this process throws instead of a fatal error.
     * Only the theme's own files are read (one each, when PHP first asks for its `Theme\` class).
     */
    public static function guard(): void
    {
        if (self::$guarded) {
            return;
        }
        self::$guarded = true;
        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, 'Theme\\')) {
                return; // a theme's classes are Theme\ (ConfigCheck)
            }
            $file = self::theme_file($class);
            if ($file === null) {
                return;
            }
            foreach (self::in((string) file_get_contents($file)) as $found) {
                if (strcasecmp($found['class'], $class) === 0) {
                    throw new FinalParentLoaded(self::describe($found), $file, $found['line']);
                }
            }
        }, true, true);
    }

    /** The theme's own file Composer would load for a class (null: not the theme's, or none). */
    private static function theme_file(string $class): ?string
    {
        $theme = rtrim(Paths::base(), '/') . '/';
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);
            if (!is_string($file)) {
                continue;
            }
            $file = (string) realpath($file);
            $relative = str_starts_with($file, $theme) ? substr($file, strlen($theme)) : null;
            if ($relative === null || ThemeFiles::skipped(explode('/', $relative)[0])) {
                return null;
            }

            return $file;
        }

        return null;
    }

    /**
     * The methods a class body declares (name, line), from the token after its parent's name.
     *
     * @param list<PhpToken> $tokens
     * @return list<array{string, int}>
     */
    private static function methods(array $tokens, int $from): array
    {
        $methods = [];
        $depth = 0;
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($text === '{' || $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($depth === 1 && $tokens[$i]->is(T_FUNCTION)) {
                $name = $tokens[$i + 1] ?? null;
                if ($name !== null && $name->text === '&') {
                    $name = $tokens[$i + 2] ?? null;
                }
                if ($name !== null && preg_match('/^[A-Za-z_]\w*$/', $name->text) === 1) {
                    $methods[] = [$name->text, $name->line];
                }
            }
        }

        return $methods;
    }
}
