<?php

declare(strict_types=1);

namespace Gaffer;

/**
 * The site's state for a monitor that watches many sites (API.md, "Report"): with
 * `define('GAFFER_REPORT_KEY', '<key>')` in wp-config.php, a signed GET of `/?gaffer_report=1` on
 * the site (per site on a multisite) answers JSON: versions, the health lines of the admin bar,
 * OPcache, and the pages worth watching. Read-only: it answers, it never acts on what it's sent.
 * Without the key, or without a valid signature, the request is an ordinary page request.
 *
 * Signature: `X-Gaffer-Time` (Unix time) and `X-Gaffer-Signature` = hex HMAC-SHA256 of
 * "gaffer-report\n{time}" with the key, within five minutes of the site's clock.
 *
 * @internal
 */
final class SiteReport
{
    public const string KEY = 'GAFFER_REPORT_KEY';

    public const string PARAM = 'gaffer_report';

    /** The answer's shape: keys are only added, a reader ignores keys it doesn't know. */
    public const int FORMAT = 1;

    /** Seconds a signature stays valid either side of the site's clock. */
    public const int WINDOW = 300;

    public static function key(): ?string
    {
        $key = defined(self::KEY) ? constant(self::KEY) : null;

        return is_string($key) && strlen($key) >= 32 ? $key : null;
    }

    public static function register(): void
    {
        if (self::key() === null || !isset($_GET[self::PARAM])) {
            return;
        }
        // After every plugin and the theme have loaded (their health lines), before the lock,
        // canonical redirects and the template.
        \add_action('wp_loaded', self::answer(...), 0);
    }

    /** Whether a request with this time and signature comes from the holder of the key. */
    public static function verify(string $key, string $time, string $signature, int $now): bool
    {
        if (!ctype_digit($time) || abs($now - (int) $time) > self::WINDOW) {
            return false;
        }

        return hash_equals(self::sign($key, (int) $time), strtolower($signature));
    }

    public static function sign(string $key, int $time): string
    {
        return hash_hmac('sha256', "gaffer-report\n{$time}", $key);
    }

    private static function answer(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        \nocache_headers();
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex');
        $time = (string) ($_SERVER['HTTP_X_GAFFER_TIME'] ?? '');
        $signature = (string) ($_SERVER['HTTP_X_GAFFER_SIGNATURE'] ?? '');
        if (!self::verify((string) self::key(), $time, $signature, time())) {
            \status_header(403);
            // The site's clock, so the monitor can tell a wrong key from a clock that's off.
            echo json_encode(['format' => self::FORMAT, 'error' => 'signature', 'time' => time()]);
            exit;
        }
        \status_header(200);
        echo json_encode(self::report(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /** @return array<string, mixed> */
    public static function report(): array
    {
        global $wp_version;
        $states = AdminBar::states();

        return [
            'format' => self::FORMAT,
            'time' => time(),
            'site' => [
                'url' => \home_url('/'),
                'name' => \get_bloginfo('name'),
                'environment' => \wp_get_environment_type(),
                'multisite' => \is_multisite(),
                'locked' => Lock::password() !== null,
                'theme' => \get_stylesheet(),
            ],
            'gaffer' => ['version' => Gaffer::version()],
            'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'memory_limit' => (string) ini_get('memory_limit')],
            // Which server answered: sites on one server share its PHP-FPM and OPcache.
            'server' => ['hostname' => (string) gethostname(), 'address' => isset($_SERVER['SERVER_ADDR']) ? (string) $_SERVER['SERVER_ADDR'] : null, 'software' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : null],
            'wordpress' => ['version' => (string) $wp_version, 'plugins' => self::active_plugins()],
            'woocommerce' => defined('WC_VERSION') ? ['version' => (string) constant('WC_VERSION')] : null,
            'plugins' => ['gaffer-search' => self::plugin_version('gaffer-search/gaffer-search.php')],
            'health' => ['color' => AdminBar::worst(array_values($states))['color'], 'lines' => $states],
            'opcache' => self::opcache(),
            'watch' => self::watch(),
        ];
    }

    /**
     * Every active plugin (network-activated ones too) by its slug (its folder, or its file for a
     * single-file plugin), with its version: what a vulnerability database is matched against.
     *
     * @return array<string, string>
     */
    private static function active_plugins(): array
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active = [...(array) \get_option('active_plugins', []), ...(\is_multisite() ? array_keys((array) \get_site_option('active_sitewide_plugins', [])) : [])];
        $all = \get_plugins();
        $plugins = [];
        foreach (array_unique(array_filter($active, is_string(...))) as $file) {
            $slug = str_contains($file, '/') ? dirname($file) : basename($file, '.php');
            $plugins[$slug] = (string) ($all[$file]['Version'] ?? '');
        }
        ksort($plugins);

        return $plugins;
    }

    /** An active plugin's version (its header), or null when it isn't active. */
    private static function plugin_version(string $file): ?string
    {
        $active = in_array($file, (array) \get_option('active_plugins', []), true)
            || (\is_multisite() && isset(((array) \get_site_option('active_sitewide_plugins', []))[$file]));
        $path = WP_PLUGIN_DIR . '/' . $file;
        if (!$active || !is_file($path)) {
            return null;
        }
        $version = (string) (\get_file_data($path, ['version' => 'Version'])['version'] ?? '');

        return $version !== '' ? $version : null;
    }

    /**
     * OPcache of the web server's PHP (the CLI usually has none): null when it's off or its status
     * is restricted (opcache.restrict_api).
     *
     * @return array<string, mixed>|null
     */
    public static function opcache(): ?array
    {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $config = function_exists('opcache_get_configuration') ? @opcache_get_configuration() : false;
        if (!is_array($status) || !is_array($config)) {
            return null;
        }
        $memory = (array) ($status['memory_usage'] ?? []);
        $strings = (array) ($status['interned_strings_usage'] ?? []);
        $stats = (array) ($status['opcache_statistics'] ?? []);
        $directives = $config['directives'];

        return [
            'enabled' => (bool) ($status['opcache_enabled'] ?? false),
            'full' => (bool) ($status['cache_full'] ?? false),
            'memory_used' => (int) ($memory['used_memory'] ?? 0),
            'memory_free' => (int) ($memory['free_memory'] ?? 0),
            'memory_wasted_percent' => round((float) ($memory['current_wasted_percentage'] ?? 0), 2),
            'keys_used' => (int) ($stats['num_cached_keys'] ?? 0),
            'keys_max' => (int) ($stats['max_cached_keys'] ?? 0),
            'strings_used' => (int) ($strings['used_memory'] ?? 0),
            'strings_size' => (int) ($strings['buffer_size'] ?? 0),
            'oom_restarts' => (int) ($stats['oom_restarts'] ?? 0),
            'hash_restarts' => (int) ($stats['hash_restarts'] ?? 0),
            'hit_rate' => round((float) ($stats['opcache_hit_rate'] ?? 0), 2),
            'started' => (int) ($stats['start_time'] ?? 0),
            'last_restart' => (int) ($stats['last_restart_time'] ?? 0),
            'validate_timestamps' => $directives['opcache.validate_timestamps'],
            'revalidate_freq' => (int) $directives['opcache.revalidate_freq'],
        ];
    }

    /**
     * Pages worth fetching as a visitor: the front page, and the newest of what the site sells
     * and publishes, with the shop. What a visitor gets, page cache included.
     *
     * @return list<string>
     */
    public static function watch(): array
    {
        $urls = [\home_url('/')];
        if (function_exists('wc_get_page_permalink')) {
            $urls[] = \wc_get_page_permalink('shop');
        }
        foreach (['product', 'post'] as $type) {
            $newest = \post_type_exists($type) ? \get_posts(['post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'has_password' => false]) : [];
            if ($newest !== []) {
                $urls[] = (string) \get_permalink($newest[0]);
            }
        }

        return array_values(array_unique(array_filter($urls, static fn(string $url): bool => str_starts_with($url, 'http'))));
    }
}
