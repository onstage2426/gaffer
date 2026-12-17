<?php

declare(strict_types=1);

namespace Gaffer;

use Closure;
use LogicException;
use Twig\Environment;
use Twig\Markup;

/**
 * Renders Twig templates and owns the Twig environment.
 */
final class View
{
    private static ?Environment $env = null;

    /** @var array<string, mixed> */
    private static array $shared = [];

    /** @var array<string, mixed> */
    private static array $resolved = [];

    private static bool $use_shared = true;

    /**
     * Prints a template (views/…, or @block/@gaffer) with $data and the shared data.
     *
     * @param array<string, mixed> $data
     */
    public static function render(string $template, array $data = []): void
    {
        echo self::fetch($template, $data);
    }

    /**
     * Renders a template and returns the HTML (for an e-mail body, a PDF source, an ajax
     * fragment).
     *
     * @param array<string, mixed> $data
     */
    public static function fetch(string $template, array $data = []): string
    {
        return self::env()->render($template, self::$use_shared ? [...self::shared(array_keys($data)), ...$data] : $data);
    }

    /**
     * What a function prints, as markup a template prints as it is: the output of WordPress's
     * and WooCommerce's printing functions in a thin template override
     * (`'notices' => View::capture(wc_print_notices(...))`, `do_action()`, `wp_nonce_field()`, a
     * gateway's `payment_fields()`), gathered in the order WooCommerce's own template ran them
     * (notices are cleared once printed). Trusted as is: it's their output, as their template
     * would have echoed it.
     */
    public static function capture(callable $print): Markup
    {
        ob_start();
        try {
            $print();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return new Markup((string) ob_get_clean(), 'UTF-8');
    }

    /**
     * Data for the page's templates (the ones render()/fetch() get, not their
     * isolated includes). Closures are resolved once, on the first render that
     * doesn't pass that key itself, then cached for the request. To leave a costly
     * one out of some pages, decide in the closure (fn() => is_checkout() ? null :
     * ...): one render's data only covers that render, a page is several. Ajax actions don't get it: they answer with a
     * fragment, so a menu isn't looked up for nothing.
     */
    public static function share(string $key, mixed $value): void
    {
        self::$shared[$key] = $value;
        unset(self::$resolved[$key]);
    }

    /**
     * The keys passed to share(), without resolving them.
     *
     * @return list<string>
     *
     * @internal
     */
    public static function shared_keys(): array
    {
        return array_keys(self::$shared);
    }

    /**
     * Renders from here on get only the data they're given (Ajax::handle()).
     *
     * @internal
     */
    public static function without_shared(): void
    {
        self::$use_shared = false;
    }

    /** @internal */
    public static function env(): Environment
    {
        return self::$env ?? throw new LogicException('Gaffer::boot() has not run yet, so there is no Twig environment.');
    }

    /**
     * @internal Called by Gaffer::twig().
     */
    public static function set_env(Environment $env): void
    {
        self::$env = $env;
    }

    /**
     * @param list<string> $except keys the render passes itself: not resolved
     * @return array<string, mixed>
     */
    private static function shared(array $except): array
    {
        $shared = [];
        foreach (self::$shared as $key => $value) {
            if (in_array($key, $except, true)) {
                continue;
            }
            if (!array_key_exists($key, self::$resolved)) {
                self::$resolved[$key] = $value instanceof Closure ? $value() : $value;
            }
            $shared[$key] = self::$resolved[$key];
        }

        return $shared;
    }
}
