<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Search\Archive;

final class ArchiveInitialTest extends TestCase
{
    public function test_the_initial_results_leave_the_cards_out_and_survive_bad_utf8(): void
    {
        $results = ['query' => "bad \xB1", 'total' => 1, 'results' => [['id' => 7, 'card' => '<li>card</li>']], 'facets' => []];
        $archive = new Archive(true, '/search.php', 'T', '', 1, [new \Twig\Markup('<li>card</li>', 'UTF-8')], $results, [], '', 'card');

        $json = (string) $archive->initial();
        $data = json_decode($json, true);

        self::assertSame([['id' => 7]], $data['results']);
        self::assertSame("bad \u{FFFD}", $data['query']);
        self::assertStringNotContainsString('<', $json);
    }

    public function test_pages_lists_the_search_s_pages_as_pagination_does(): void
    {
        $archive = new Archive(true, '/search.php', 'T', '', 200, [], ['offset' => 40, 'limit' => 10], [], '', 'card', base: 'https://example.com/shop/');

        $pages = $archive->pages();
        self::assertSame([1, null, 3, 4, 5, 6, 7, null, 20], array_map(static fn($p) => $p->number, $pages));
        self::assertTrue($pages[4]->current);
        self::assertTrue($pages[1]->gap);
        self::assertSame($archive->page_url(20), $pages[8]->link);
        self::assertSame([1, 2, 3, 4], array_map(static fn($p) => $p->number, (new Archive(true, '', 'T', '', 31, [], ['offset' => 0, 'limit' => 10], [], '', 'card'))->pages()));
        self::assertSame([], (new Archive(true, '', 'T', '', 0, [], ['offset' => 0, 'limit' => 10], [], '', 'card'))->pages());
        self::assertSame([], Archive::unavailable()->pages());
    }
}
