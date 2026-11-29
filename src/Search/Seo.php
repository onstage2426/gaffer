<?php

declare(strict_types=1);

namespace Gaffer\Search;

use LogicException;

/**
 * What an archive page tells search engines, decided once per request: Gaffer's defaults
 * (config/search.php `seo`, ArchiveUrl), then the theme's `gaffer_search_seo` filter (API.md,
 * "Hooks"). Every output reads the result: Yoast's canonical and robots, WordPress's robots,
 * rel prev/next, the title's page number and the page crumb (Integration, YoastPaging), so a
 * change applies everywhere at once. Not filtered when the search couldn't run (503, noindex).
 *
 * The decision's keys only grow: `url` (the canonical), `indexable`, `page` (1 is the first),
 * `pages`, `prev` and `next` (URLs, null for none).
 *
 * @internal
 */
final class Seo
{
    public const string FILTER = 'gaffer_search_seo';

    /**
     * @param array{term: ?\Gaffer\Types\Term, shop: bool, query: array<mixed>, archive: Archive} $context
     * @return array{url: string, indexable: bool, page: int, pages: int, prev: ?string, next: ?string}
     */
    public static function decide(Archive $archive, string $canonical, bool $indexable, bool $ran, array $context): array
    {
        $decision = self::defaults($archive, $canonical, $indexable);

        return $ran ? self::checked(\apply_filters(self::FILTER, $decision, $context), $decision) : $decision;
    }

    /**
     * Gaffer's own decision, before the filter.
     *
     * @return array{url: string, indexable: bool, page: int, pages: int, prev: ?string, next: ?string}
     */
    public static function defaults(Archive $archive, string $canonical, bool $indexable): array
    {
        [$page, $pages] = self::page_of((int) ($archive->results['offset'] ?? 0), (int) ($archive->results['limit'] ?? 0), $archive->total);

        return [
            'url' => $canonical,
            'indexable' => $indexable,
            'page' => $page,
            'pages' => $pages,
            'prev' => $page > 1 && $page <= $pages ? $archive->page_url($page - 1) : null,
            'next' => $page < $pages ? $archive->page_url($page + 1) : null,
        ];
    }

    /**
     * Without the plugin: empty for now, not for good. No canonical of its own, kept out of search
     * engines, not filtered.
     *
     * @return array{url: string, indexable: bool, page: int, pages: int, prev: ?string, next: ?string}
     */
    public static function unavailable(string $base): array
    {
        return ['url' => $base, 'indexable' => false, 'page' => 1, 'pages' => 1, 'prev' => null, 'next' => null];
    }

    /** @return array{0: int, 1: int} the page (1 is the first) and the number of pages */
    public static function page_of(int $offset, int $limit, int $total): array
    {
        $limit = max(1, $limit);

        return [intdiv(max(0, $offset), $limit) + 1, max(1, (int) ceil($total / $limit))];
    }

    /**
     * The filter's answer, refused when it isn't a decision: a theme's mistake shows on the first
     * render (doctor --wp renders the archives), not as wrong tags nobody sees.
     *
     * @param array{url: string, indexable: bool, page: int, pages: int, prev: ?string, next: ?string} $before
     * @return array{url: string, indexable: bool, page: int, pages: int, prev: ?string, next: ?string}
     */
    public static function checked(mixed $after, array $before): array
    {
        $types = ['url' => 'string', 'indexable' => 'boolean', 'page' => 'integer', 'pages' => 'integer', 'prev' => '?string', 'next' => '?string'];
        if (!is_array($after)) {
            throw new LogicException(self::FILTER . ' must return the decision array it was given (changed), not ' . get_debug_type($after) . '.');
        }
        foreach ($types as $key => $type) {
            $actual = gettype($after[$key] ?? null);
            $ok = !array_key_exists($key, $after) ? false
                : ($type === '?string' ? in_array($actual, ['string', 'NULL'], true) : $actual === $type);
            if (!$ok) {
                throw new LogicException(self::FILTER . ": `{$key}` must be {$type}, got " . get_debug_type($after[$key] ?? null) . ' (keep every key of the decision; add to it, don\'t rebuild it).');
            }
        }

        return [...$before, ...array_intersect_key($after, $types)];
    }
}
