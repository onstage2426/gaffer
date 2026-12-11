<?php

declare(strict_types=1);

namespace Gaffer\Console\Render;

use Gaffer\Console\Commands\RenderPage;
use Gaffer\Paths;
use RuntimeException;
use WP_Post_Type;
use WP_Taxonomy;
use WP_Term;

/**
 * Renders URL paths of this site the way doctor does: each in its own child process
 * (`render:page`, a fresh WordPress with strict variables), several in parallel, each
 * stopped after TIMEOUT seconds.
 * Used by doctor's render check and render:snapshot/render:diff.
 *
 * @phpstan-type Result array{v: int, path: string, status: string, error: ?string, file: ?string, line: ?int, redirect: ?string, http: int, notices: list<string>, bytes: int, search?: ?bool, html?: string}
 */
final class Renderer
{
    private const int PARALLEL = 4;
    private const int MAX_PAGES = 40;

    /** Seconds one render may take: render:page stops its render then; this process waits a little longer. */
    public const int TIMEOUT = 120;

    /**
     * @param \Closure(string): void $progress called with each path as it starts
     * @param Visitor|null $visitor who renders (none: an anonymous visitor)
     * @param string|null $views a folder of templates in front of the theme's views/ (views_dir())
     * @param string|null $blocks a folder of block templates in front of the theme's blocks/ (`@block`)
     */
    public function __construct(
        private readonly ?string $url,
        private readonly \Closure $progress,
        private readonly ?Visitor $visitor = null,
        private readonly ?string $views = null,
        private readonly ?string $blocks = null,
    ) {}

    /**
     * A --views (or --blocks) folder as an absolute path (null without one): templates there are
     * used before the theme's views/ (blocks/) with the same name, for one run (staged templates
     * on a live site).
     *
     * @throws \InvalidArgumentException when it isn't a folder
     */
    public static function views_dir(mixed $option, string $flag = '--views'): ?string
    {
        if ($option === null) {
            return null;
        }
        $dir = is_string($option) ? realpath($option) : false;
        if ($dir === false || !is_dir($dir)) {
            throw new \InvalidArgumentException($flag . ': ' . (is_string($option) ? $option : '?') . ' is not a folder');
        }

        return $dir;
    }

    /**
     * doctor's sample (and render:snapshot's, so `update` compares the same): the front page, a
     * search, a 404, up to MAX_PAGES pages, one of each public post type, archive and taxonomy,
     * and with WooCommerce one product of each kind the shop has (products()).
     *
     * @return list<string>
     */
    public static function sample(): array
    {
        $urls = [home_url('/'), home_url('/?s=gaffer'), home_url('/gaffer-doctor-404/')];

        foreach (get_posts(['post_type' => 'page', 'post_status' => 'publish', 'numberposts' => self::MAX_PAGES, 'orderby' => 'menu_order']) as $page) {
            $urls[] = get_permalink($page);
        }

        foreach (get_post_types(['public' => true], 'objects') as $type) {
            /** @var WP_Post_Type $type */
            if (in_array($type->name, ['page', 'attachment'], true)) {
                continue;
            }
            $first = get_posts(['post_type' => $type->name, 'post_status' => 'publish', 'numberposts' => 1]);
            if ($first) {
                $urls[] = get_permalink($first[0]);
            }
            if ($type->has_archive || $type->name === 'post') {
                $urls[] = $type->name === 'post'
                    ? (get_option('page_for_posts') ? get_permalink((int) get_option('page_for_posts')) : null)
                    : get_post_type_archive_link($type->name);
            }
        }

        foreach (get_taxonomies(['public' => true], 'objects') as $taxonomy) {
            /** @var WP_Taxonomy $taxonomy */
            // Not $terms[0]: WooCommerce's term ordering keeps other keys.
            $terms = get_terms(['taxonomy' => $taxonomy->name, 'number' => 1, 'hide_empty' => true]);
            $term = is_array($terms) ? reset($terms) : null;
            if ($term instanceof WP_Term) {
                $link = get_term_link($term);
                $urls[] = is_string($link) ? $link : null;
            }
        }

        return self::paths([...$urls, ...self::products()]);
    }

    /**
     * One published product of each kind the shop has: each kind takes another branch of the
     * product template (a variation form, a sale price, the stock message, the password form, the
     * placeholder image). A kind the shop doesn't have is skipped. The newest of each, so the
     * sample follows the shop; one update compares the same paths (the snapshot keeps them).
     *
     * @return list<string>
     */
    private static function products(): array
    {
        if (!post_type_exists('product')) {
            return [];
        }
        $type = static fn(string $slug): array => ['tax_query' => [['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => $slug]]];
        $stock = static fn(string $status): array => ['meta_query' => [['key' => '_stock_status', 'value' => $status]]];
        $on_sale = function_exists('wc_get_product_ids_on_sale') ? wc_get_product_ids_on_sale() : [];
        $kinds = [
            $type('simple'),
            $type('variable'),
            $type('grouped'),
            $type('external'),
            ...($on_sale !== [] ? [['post__in' => $on_sale]] : []),
            $stock('outofstock'),
            $stock('onbackorder'),
            ['meta_query' => [['key' => '_thumbnail_id', 'compare' => 'NOT EXISTS']]],
            ['has_password' => true],
        ];
        $urls = [];
        foreach ($kinds as $kind) {
            $found = get_posts(['post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 1, 'has_password' => false, ...$kind]);
            $urls[] = $found ? get_permalink($found[0]) : null;
        }

        return array_values(array_filter($urls, is_string(...)));
    }

    /**
     * Every published post of a public type whose content has one of these blocks (an ACF block when none given).
     *
     * @param list<string> $blocks
     * @return list<string>
     */
    public static function using_blocks(array $blocks): array
    {
        global $wpdb;

        // "<!-- wp:acf/x " (with the space: not acf/x-other), or any "<!-- wp:acf/".
        $needles = $blocks === [] ? ['<!-- wp:acf/'] : array_map(static fn(string $b): string => "<!-- wp:{$b} ", $blocks);
        $likes = array_map(static fn(string $needle): string => $wpdb->prepare('post_content LIKE %s', '%' . $wpdb->esc_like($needle) . '%'), $needles);
        $types = array_values(get_post_types(['public' => true]));
        $ids = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('" . implode("','", array_map('esc_sql', $types)) . "')"
            . ' AND (' . implode(' OR ', $likes) . ') ORDER BY ID',
        );

        return self::paths(array_map(static fn(string $id): string|false => get_permalink((int) $id), $ids));
    }

    /**
     * The pages that rendered without the search engine while this process has it: the plugin is
     * active only here (a prepend, `wp --require`), not for the site, so their archives showed
     * the unavailable state. Activate it for the site instead (inert for a theme without
     * config/search.php).
     *
     * @param array<string, array<string, mixed>|string> $results
     * @return list<string>
     */
    public static function without_engine(array $results): array
    {
        if (\Gaffer\Search\Engine::find() === null) {
            return [];
        }

        return array_keys(array_filter($results, static fn(array|string $result): bool => is_array($result) && ($result['search'] ?? null) === false));
    }

    /**
     * @param list<string> $paths
     * @return array<string, Result|string> by path: the result, or why there is none
     */
    public function render(array $paths, bool $html = false): array
    {
        $entry = (string) realpath((string) $_SERVER['SCRIPT_FILENAME']);
        // One render per path: results are keyed by it (a second one would overwrite the first's process).
        $paths = array_values(array_unique($paths));
        $queue = $paths;
        $visitor = ($this->visitor ?? Visitor::anonymous())->arguments();
        $running = [];
        $results = [];

        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < self::PARALLEL) {
                $path = array_shift($queue);
                ($this->progress)($path);
                $command = [PHP_BINARY, '-d', 'memory_limit=' . ini_get('memory_limit'), $entry, 'render:page', $path, '--no-ansi', '--timeout=' . self::TIMEOUT, ...($html ? ['--html'] : []), ...$visitor];
                if ($this->url !== null) {
                    $command[] = "--url={$this->url}";
                }
                if ($this->views !== null) {
                    $command[] = "--views={$this->views}";
                }
                if ($this->blocks !== null) {
                    $command[] = "--blocks={$this->blocks}";
                }
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                if ($process === false) {
                    $results[$path] = 'could not start the render process';
                    continue;
                }
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $running[$path] = [$process, $pipes, '', '', microtime(true) + self::TIMEOUT + 30];
            }

            foreach ($running as $path => [$process, $pipes, $stdout, $stderr, $deadline]) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr = mb_substr($stderr . stream_get_contents($pipes[2]), -2000);
                $running[$path][2] = $stdout;
                $running[$path][3] = $stderr;

                if (microtime(true) > $deadline && proc_get_status($process)['running']) {
                    // render:page stops its render at TIMEOUT: this one hangs itself.
                    proc_terminate($process, 9);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($process);
                    unset($running[$path]);
                    $results[$path] = 'the render process did not finish in ' . (self::TIMEOUT + 30) . ' s and was stopped';
                    continue;
                }
                if (!proc_get_status($process)['running']) {
                    $stdout .= (string) stream_get_contents($pipes[1]);
                    $stderr .= (string) stream_get_contents($pipes[2]);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($process);
                    unset($running[$path]);
                    try {
                        $results[$path] = RenderPage::parse($stdout);
                    } catch (RuntimeException $e) {
                        // A process that died before its result line (a fatal error) says why on stderr.
                        $results[$path] = $e->getMessage() . (trim($stderr) !== '' ? '; stderr: ' . trim(mb_substr($stderr, -500)) : '');
                    }
                }
            }

            usleep(20_000);
        }

        return array_replace(array_fill_keys($paths, 'not rendered'), $results);
    }

    /**
     * @param array<mixed> $urls
     * @return list<string>
     */
    private static function paths(array $urls): array
    {
        $paths = [];
        foreach (array_filter($urls, 'is_string') as $url) {
            $parts = parse_url($url);
            $paths[] = ($parts['path'] ?? '/') . (isset($parts['query']) ? "?{$parts['query']}" : '');
        }

        return array_values(array_unique($paths));
    }
}
