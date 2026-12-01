<?php

declare(strict_types=1);

namespace Gaffer;

/**
 * The site's state for a monitor that watches many sites (API.md, "Report"): with
 * `define('GAFFER_REPORT_KEY', '<key>')` in wp-config.php, a signed GET of `/?gaffer_report=1` on
 * the site (per site on a multisite) answers JSON: versions, the health lines of the admin bar,
 * OPcache, the database server's counters, the pages worth watching, waiting updates, the server, WP-cron, the forms' pulse,
 * admin accounts and the theme's Composer packages. Read-only: it answers, it never
 * acts on what it's sent, and it never calls out (updates are what WordPress last found).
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
            'server' => [
                'hostname' => (string) gethostname(),
                'address' => isset($_SERVER['SERVER_ADDR']) ? (string) $_SERVER['SERVER_ADDR'] : null,
                'software' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : null,
                'os' => self::os(),
                'kernel' => php_uname('r'),
                'database' => self::database(),
                'disk' => self::disk(),
                'container' => self::container(),
            ],
            'wordpress' => ['version' => (string) $wp_version, 'plugins' => self::active_plugins()],
            'woocommerce' => defined('WC_VERSION') ? ['version' => (string) constant('WC_VERSION')] : null,
            'plugins' => ['gaffer-search' => self::plugin_version('gaffer-search/gaffer-search.php')],
            'health' => ['color' => AdminBar::worst(array_values($states))['color'], 'lines' => $states],
            'opcache' => self::opcache(),
            'database' => self::database_status(),
            'watch' => self::watch(),
            'updates' => self::updates(),
            'cron' => self::cron(),
            'forms' => self::forms(),
            'security' => self::security(),
            'packages' => self::packages(),
        ];
    }

    /** The server's operating system ("AlmaLinux 9.6"), or null where PHP may not read it. */
    private static function os(): ?string
    {
        $file = '/etc/os-release';
        $text = @is_readable($file) ? (string) @file_get_contents($file) : '';
        if (preg_match('/^PRETTY_NAME="?([^"\n]+)"?$/m', $text, $m) === 1) {
            return trim($m[1]);
        }

        return null;
    }

    /**
     * Whether PHP runs in a container (Docker's /.dockerenv, Podman's /run/.containerenv): its
     * hostname is then the container's, not the machine's.
     */
    private static function container(): bool
    {
        return @file_exists('/.dockerenv') || @file_exists('/run/.containerenv');
    }

    /** The database server ("MariaDB 11.4.5"), or null. */
    private static function database(): ?string
    {
        global $wpdb;
        $info = method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '';
        if ($info === '') {
            return null;
        }
        // "5.5.5-10.11.6-MariaDB-log" (older clients prefix 5.5.5-) or "8.0.36".
        if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $info, $m) === 1) {
            return "MariaDB {$m[1]}";
        }

        return preg_match('/^(\d+\.\d+\.\d+)/', $info, $m) === 1 ? "MySQL {$m[1]}" : $info;
    }

    /**
     * The database server's own counters, since it started (a monitor compares two reports for a
     * rate), its cache and connection settings, and the size of this site's tables (the network's
     * on a multisite): `SHOW GLOBAL STATUS` and `SHOW GLOBAL VARIABLES` need no privilege. Null
     * where the server refuses them.
     *
     * @return array<string, mixed>|null
     */
    private static function database_status(): ?array
    {
        global $wpdb;
        $names = static fn(array $list): string => "'" . implode("','", $list) . "'";
        $suppress = $wpdb->suppress_errors(true);
        $status = (array) $wpdb->get_results('SHOW GLOBAL STATUS WHERE Variable_name IN (' . $names([
            'Uptime', 'Questions', 'Slow_queries', 'Max_used_connections', 'Connection_errors_max_connections',
            'Innodb_buffer_pool_read_requests', 'Innodb_buffer_pool_reads', 'Innodb_buffer_pool_pages_total',
            'Innodb_buffer_pool_pages_free', 'Created_tmp_tables', 'Created_tmp_disk_tables',
            'Qcache_hits', 'Qcache_inserts', 'Qcache_lowmem_prunes',
        ]) . ')', ARRAY_N);
        $variables = (array) $wpdb->get_results('SHOW GLOBAL VARIABLES WHERE Variable_name IN (' . $names([
            'innodb_buffer_pool_size', 'max_connections', 'query_cache_type', 'query_cache_size', 'slow_query_log', 'long_query_time',
        ]) . ')', ARRAY_N);
        $data = $wpdb->get_var($wpdb->prepare(
            'SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            $wpdb->esc_like((string) $wpdb->base_prefix) . '%',
        ));
        $wpdb->suppress_errors($suppress);
        $s = [];
        foreach ([...$status, ...$variables] as $row) {
            if (is_array($row) && isset($row[0], $row[1])) {
                $s[strtolower((string) $row[0])] = (string) $row[1];
            }
        }
        if (!isset($s['uptime'])) {
            return null;
        }
        $int = static fn(string $name): ?int => isset($s[$name]) && is_numeric($s[$name]) ? (int) $s[$name] : null;
        $cache = strtoupper($s['query_cache_type'] ?? 'OFF');

        return [
            'uptime' => $int('uptime'),
            'questions' => $int('questions'),
            'data' => is_numeric($data) ? (int) $data : null,
            'buffer_pool' => [
                'size' => $int('innodb_buffer_pool_size'),
                'pages' => $int('innodb_buffer_pool_pages_total'),
                'free' => $int('innodb_buffer_pool_pages_free'),
                'requests' => $int('innodb_buffer_pool_read_requests'),
                'reads' => $int('innodb_buffer_pool_reads'),
            ],
            'tmp_tables' => ['all' => $int('created_tmp_tables'), 'disk' => $int('created_tmp_disk_tables')],
            'connections' => ['max' => $int('max_connections'), 'max_used' => $int('max_used_connections'), 'refused' => $int('connection_errors_max_connections')],
            'slow' => ['queries' => $int('slow_queries'), 'log' => in_array(strtoupper($s['slow_query_log'] ?? ''), ['ON', '1'], true), 'seconds' => isset($s['long_query_time']) ? (float) $s['long_query_time'] : null],
            // Gone in MySQL 8, off by default in MariaDB.
            'query_cache' => isset($s['query_cache_type']) && $cache !== 'OFF' && $cache !== '0' && $int('query_cache_size') > 0
                ? ['size' => $int('query_cache_size'), 'hits' => $int('qcache_hits'), 'inserts' => $int('qcache_inserts'), 'prunes' => $int('qcache_lowmem_prunes')]
                : null,
        ];
    }

    /**
     * Free and total bytes on the disk that holds uploads (where a full disk hurts first), or
     * null where PHP may not ask.
     *
     * @return array{free: int, total: int}|null
     */
    private static function disk(): ?array
    {
        $dir = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH;
        $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false;
        $total = function_exists('disk_total_space') ? @disk_total_space($dir) : false;

        return is_float($free) && is_float($total) && $total > 0 ? ['free' => (int) $free, 'total' => (int) $total] : null;
    }

    /**
     * What WordPress's own update checks last found (it asks wordpress.org twice a day): a newer
     * WordPress, plugins and themes with a newer version (installed ones, active or not), and
     * translations waiting.
     *
     * @return array{core: ?string, plugins: array<string, string>, themes: array<string, string>, translations: int, checked: ?int}
     */
    private static function updates(): array
    {
        $core = \get_site_transient('update_core');
        $newer = null;
        foreach (is_object($core) ? (array) ($core->updates ?? []) : [] as $offer) {
            if (is_object($offer) && ($offer->response ?? '') === 'upgrade' && is_string($offer->current ?? null)) {
                $newer = $offer->current;
                break;
            }
        }
        $plugins = [];
        $translations = 0;
        $checked = null;
        $found = \get_site_transient('update_plugins');
        if (is_object($found)) {
            foreach ((array) ($found->response ?? []) as $file => $offer) {
                if (is_object($offer) && is_string($offer->new_version ?? null)) {
                    $plugins[str_contains((string) $file, '/') ? dirname((string) $file) : basename((string) $file, '.php')] = $offer->new_version;
                }
            }
            $translations += count((array) ($found->translations ?? []));
            $checked = is_int($found->last_checked ?? null) ? $found->last_checked : null;
        }
        $themes = [];
        $found = \get_site_transient('update_themes');
        if (is_object($found)) {
            foreach ((array) ($found->response ?? []) as $slug => $offer) {
                if (is_array($offer) && is_string($offer['new_version'] ?? null)) {
                    $themes[(string) $slug] = $offer['new_version'];
                }
            }
            $translations += count((array) ($found->translations ?? []));
        }
        $translations += is_object($core) ? count((array) ($core->translations ?? [])) : 0;
        ksort($plugins);
        ksort($themes);

        return ['core' => $newer, 'plugins' => $plugins, 'themes' => $themes, 'translations' => $translations, 'checked' => $checked];
    }

    /**
     * WP-cron: whether it runs on visits (DISABLE_WP_CRON: a server cron must call it), and the
     * events that should have run more than ten minutes ago.
     *
     * @return array{disabled: bool, overdue: int, oldest: ?int}
     */
    private static function cron(): array
    {
        $before = time() - 600;
        $overdue = 0;
        $oldest = null;
        foreach (function_exists('_get_cron_array') ? \_get_cron_array() : [] as $time => $hooks) {
            if ((int) $time < $before) {
                foreach ((array) $hooks as $events) {
                    $overdue += count((array) $events);
                }
                $oldest = min($oldest ?? (int) $time, (int) $time);
            }
        }

        return ['disabled' => defined('DISABLE_WP_CRON') && constant('DISABLE_WP_CRON'), 'overdue' => $overdue, 'oldest' => $oldest];
    }

    /**
     * The forms' pulse: Gravity Forms entries (not spam, not trash) in the last 30 days and when
     * the newest came in. Null without Gravity Forms.
     *
     * @return array{entries_30d: int, last_entry: ?int}|null
     */
    private static function forms(): ?array
    {
        if (!class_exists('GFForms')) {
            return null;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'gf_entry';
        $row = $wpdb->get_row($wpdb->prepare("SELECT SUM(date_created >= %s) AS month, MAX(date_created) AS last FROM {$table} WHERE status = 'active'", gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)), ARRAY_A);

        return [
            'entries_30d' => (int) ($row['month'] ?? 0),
            'last_entry' => is_string($row['last'] ?? null) ? (int) strtotime($row['last'] . ' UTC') : null,
        ];
    }

    /**
     * Who can do everything (administrators, and super admins on a network, by ID with their
     * login), and two settings a production site shouldn't have.
     *
     * @return array{admins: array<int, string>, debug_display: bool, file_edit: bool}
     */
    private static function security(): array
    {
        $admins = [];
        foreach (\get_users(['role' => 'administrator', 'fields' => ['ID', 'user_login']]) as $user) {
            $admins[(int) $user->ID] = (string) $user->user_login;
        }
        if (\is_multisite()) {
            foreach (\get_super_admins() as $login) {
                $user = \get_user_by('login', $login);
                if ($user !== false) {
                    $admins[(int) $user->ID] = (string) $user->user_login;
                }
            }
        }
        ksort($admins);

        return [
            'admins' => $admins,
            'debug_display' => defined('WP_DEBUG') && WP_DEBUG && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY),
            'file_edit' => !(defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) && \wp_is_file_mod_allowed('gaffer_report'),
        ];
    }

    /**
     * The theme's Composer packages as installed (not the dev ones), by name: what an advisory
     * database is matched against.
     *
     * @return array<string, string>
     */
    private static function packages(): array
    {
        $installed = dirname(__DIR__, 3) . '/composer/installed.php';
        $data = is_file($installed) ? require $installed : null;
        if (!is_array($data)) {
            return [];
        }
        $root = (string) ($data['root']['name'] ?? '');
        $packages = [];
        foreach ((array) ($data['versions'] ?? []) as $name => $package) {
            if ($name === $root || !is_array($package) || ($package['dev_requirement'] ?? false) || !is_string($package['pretty_version'] ?? null)) {
                continue;
            }
            $packages[(string) $name] = $package['pretty_version'];
        }
        ksort($packages);

        return $packages;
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
