<?php

declare(strict_types=1);

namespace Gaffer;

/**
 * A password in front of the site's pages while it isn't launched: `define('GAFFER_LOCK',
 * '<password>')` in wp-config.php. Visitors get a password form (once: a cookie for 30 days),
 * logged-in users and the CLI (Gaffer's renders) pass, and nothing is indexed or page-cached
 * while it's on. The form is WordPress's login page (its stylesheet, markup and the `login_head`,
 * `login_headerurl` and `login_headertext` hooks), so a site's own login styling applies to it too. Only pages: wp-admin, wp-login.php, the REST API, ajax.php and the search
 * endpoint answer as always. The form answers 403 with `X-Gaffer-Lock: 1`. Remove the constant at launch.
 *
 * @internal
 */
final class Lock
{
    public const string COOKIE = 'gaffer_lock';

    private const string FIELD = 'gaffer_lock_password';

    /** The password, or null when the site isn't locked. */
    public static function password(): ?string
    {
        $password = defined('GAFFER_LOCK') ? constant('GAFFER_LOCK') : null;

        return is_string($password) && $password !== '' ? $password : null;
    }

    /** The cookie's value: changes with the password and the site's salts. */
    public static function token(): string
    {
        return hash_hmac('sha256', (string) self::password(), \wp_salt('auth'));
    }

    public static function register(): void
    {
        if (self::password() === null) {
            return;
        }
        add_filter('wp_robots', 'wp_robots_no_robots');
        add_filter('wp_headers', static fn(array $headers): array => [...$headers, 'X-Robots-Tag' => 'noindex, nofollow']);
        add_action('template_redirect', self::guard(...), 0);
    }

    /** Whether this request may see the site ($token: the cookie that unlocks it). */
    public static function passes(bool $logged_in, string $sapi, ?string $cookie, string $token): bool
    {
        return $logged_in || $sapi === 'cli' || ($cookie !== null && hash_equals($token, $cookie));
    }

    private static function guard(): void
    {
        // Pages for whoever passes must not end up in a page cache that serves them to anyone.
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        $cookie = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? $_COOKIE[self::COOKIE] : null;
        if (self::passes(\is_user_logged_in(), PHP_SAPI, $cookie, self::token())) {
            return;
        }
        \nocache_headers();
        $sent = isset($_POST[self::FIELD]) && is_string($_POST[self::FIELD]) ? \wp_unslash($_POST[self::FIELD]) : null;
        if ($sent !== null && hash_equals((string) self::password(), $sent)) {
            setcookie(self::COOKIE, self::token(), ['expires' => time() + 30 * DAY_IN_SECONDS, 'path' => '/', 'secure' => \is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
            \wp_safe_redirect(\wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/')), 303); // the same page, now with the cookie
            exit;
        }
        \status_header(403);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Gaffer-Lock: 1'); // a script or an agent can tell this 403 from others
        \wp_enqueue_style('login');
        ob_start();
        \do_action('login_head'); // WordPress's stylesheet, robots, site icon, and a site's own login styling
        $head = (string) ob_get_clean();
        echo View::fetch('@gaffer/lock.twig', [
            'site' => \get_bloginfo('name'),
            'lang' => \get_bloginfo('language'),
            'head' => $head,
            'logo' => ['url' => (string) \apply_filters('login_headerurl', \home_url('/')), 'text' => (string) \apply_filters('login_headertext', \get_bloginfo('name'))],
            'field' => self::FIELD,
            'invalid' => $sent !== null,
            'labels' => ['password' => \__('Password'), 'enter' => \_x('Enter', 'post password form'), 'invalid' => \__('Invalid password.')],
        ]);
        exit;
    }
}
