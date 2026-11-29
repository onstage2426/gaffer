<?php

declare(strict_types=1);

namespace Gaffer\Search;

/**
 * Yoast SEO's paging details on a later page of an archive: what it does for WordPress's /page/N/,
 * which the archive replaced with ?offset= (ArchiveUrl). The title's %%page%% ("- Page 2 of 25"),
 * rel prev/next to the archive's own page links (Yoast's point to /page/N/, which only redirects),
 * and "Page 2" as the breadcrumbs' last item (in the HTML; Yoast's BreadcrumbList ends at the
 * archive, as on /page/N/). Yoast's own strings and translations.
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
     * This archive page's number and the number of pages, or null off an archive (or without the
     * plugin, or past its last page).
     *
     * @return ?array{0: int, 1: int}
     */
    private static function page(): ?array
    {
        $archive = Search::on_archive() ? Search::archive() : null;
        if ($archive === null || !$archive->available) {
            return null;
        }

        $page = self::page_of((int) ($archive->results['offset'] ?? 0), (int) ($archive->results['limit'] ?? 0), $archive->total);

        return $page[0] <= $page[1] ? $page : null; // past the last page: nothing to number
    }

    /** @return array{0: int, 1: int} the page (1 is the first) and the number of pages */
    public static function page_of(int $offset, int $limit, int $total): array
    {
        $limit = max(1, $limit);

        return [intdiv(max(0, $offset), $limit) + 1, max(1, (int) ceil($total / $limit))];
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
        $page = self::page();
        $archive = Search::archive();
        if ($page === null || $archive === null || !in_array($rel, ['prev', 'next'], true)) {
            return $url;
        }
        $to = $rel === 'prev' ? $page[0] - 1 : $page[0] + 1;

        return $to >= 1 && $to <= $page[1] ? $archive->page_url($to) : '';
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
