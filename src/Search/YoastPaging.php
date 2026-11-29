<?php

declare(strict_types=1);

namespace Gaffer\Search;

/**
 * Yoast SEO's paging details on a later page of an archive: what it does for WordPress's /page/N/,
 * which the archive replaced with ?offset= (ArchiveUrl). The title's %%page%% ("- Page 2 of 25"),
 * rel prev/next to the archive's own page links (Yoast's point to /page/N/, which only redirects),
 * and "Page 2" as the breadcrumbs' last item (in the HTML; Yoast's BreadcrumbList ends at the
 * archive, as on /page/N/). Yoast's own strings and translations. All from Search::seo(): the
 * decision a theme's `gaffer_search_seo` filter may have changed.
 *
 * @internal
 */
final class YoastPaging
{
    public static function register(): void
    {
        \add_filter('wpseo_replacements', static fn(array $replacements): array => [...$replacements, ...self::title(self::page())]);
        \add_filter('wpseo_adjacent_rel_url', static fn(mixed $url, string $rel): mixed => self::adjacent($url, $rel), 20, 2);
        \add_filter('wpseo_breadcrumb_links', static fn(array $links): array => self::crumbs($links, self::page()), 20);
        \add_filter('wpseo_schema_breadcrumb', static fn(mixed $piece): mixed => is_array($piece) ? self::schema_crumbs($piece, self::page()) : $piece);
    }

    /**
     * This archive page's number and the number of pages (Search::seo(), after the theme's filter),
     * or null off an archive, without the plugin, or past its last page.
     *
     * @return ?array{0: int, 1: int}
     */
    private static function page(): ?array
    {
        $seo = Search::on_archive() && Search::archive()?->available ? Search::seo() : null;

        return $seo !== null && $seo['page'] <= $seo['pages'] ? [$seo['page'], $seo['pages']] : null;
    }

    /**
     * @param ?array{0: int, 1: int} $page
     * @return array<string, string>
     */
    private static function title(?array $page): array
    {
        if ($page === null || $page[0] < 2 || !function_exists('YoastSEO')) {
            return [];
        }
        /* translators: 1: current page number, 2: total number of pages. */
        return ['%%page%%' => \YoastSEO()->helpers->options->get_title_separator() . ' ' . sprintf(\__('Page %1$d of %2$d', 'wordpress-seo'), $page[0], $page[1])];
    }

    private static function adjacent(mixed $url, string $rel): mixed
    {
        $seo = Search::on_archive() && Search::archive()?->available ? Search::seo() : null;
        if ($seo === null || !in_array($rel, ['prev', 'next'], true)) {
            return $url;
        }

        return $seo[$rel] ?? '';
    }

    /**
     * Yoast's breadcrumbs with "Page N" last on a later page. It has the page's URL (the last item
     * isn't linked): Yoast's schema drops a list with an item without one.
     *
     * @param list<array<string, mixed>> $links
     * @param ?array{0: int, 1: int} $page
     * @return list<array<string, mixed>>
     */
    public static function crumbs(array $links, ?array $page, ?string $url = null): array
    {
        if ($page === null || $page[0] < 2) {
            return $links;
        }
        /* translators: %s expands to the current page number */
        return [...$links, ['url' => $url ?? Search::archive()?->page_url($page[0]), 'text' => sprintf(\__('Page %s', 'wordpress-seo'), $page[0])]];
    }

    /**
     * Yoast's BreadcrumbList without that item: the archive is the last one, unlinked, as Yoast
     * has it for /page/N/.
     *
     * @param array<mixed> $piece
     * @param ?array{0: int, 1: int} $page
     * @return array<mixed>
     */
    public static function schema_crumbs(array $piece, ?array $page): array
    {
        $items = $piece['itemListElement'] ?? null;
        if ($page === null || $page[0] < 2 || !is_array($items) || count($items) < 2) {
            return $piece;
        }
        $items = array_slice(array_values($items), 0, -1);
        if (is_array($items[array_key_last($items)])) {
            unset($items[array_key_last($items)]['item']);
        }

        return [...$piece, 'itemListElement' => $items];
    }
}
