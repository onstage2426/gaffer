<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Search\Archive;
use Gaffer\Search\Seo;
use LogicException;
use PHPUnit\Framework\TestCase;

final class SeoTest extends TestCase
{
    private static function archive(int $offset, int $total): Archive
    {
        return new Archive(true, '/search.php', 'T', '', $total, [], ['offset' => $offset, 'limit' => 24], [], '', 'card', base: 'https://example.com/shop/', url_query: ['filter' => ['color' => ['red']]]);
    }

    public function test_the_defaults_page_and_link(): void
    {
        $archive = self::archive(0, 60);
        self::assertSame(
            ['url' => 'https://example.com/shop/', 'indexable' => true, 'page' => 1, 'pages' => 3, 'prev' => null, 'next' => $archive->page_url(2)],
            Seo::defaults($archive, 'https://example.com/shop/', true),
        );
        self::assertStringContainsString('offset=24', (string) $archive->page_url(2));
        $middle = Seo::defaults(self::archive(24, 60), 'https://example.com/shop/?offset=24', false);
        self::assertSame([2, 3], [$middle['page'], $middle['pages']]);
        self::assertSame(self::archive(24, 60)->page_url(1), $middle['prev']);
        $past = Seo::defaults(self::archive(96, 60), 'x', false);
        self::assertSame([5, 3, null, null], [$past['page'], $past['pages'], $past['prev'], $past['next']], 'past the last page: no links');
    }

    public function test_a_theme_changes_the_decision(): void
    {
        $before = Seo::defaults(self::archive(24, 60), 'https://example.com/shop/?offset=24', false);
        // A site that indexes later pages with page 1 as their canonical.
        $after = Seo::checked([...$before, 'url' => 'https://example.com/shop/', 'indexable' => true, 'extra' => 1], $before);
        self::assertSame([...$before, 'url' => 'https://example.com/shop/', 'indexable' => true], $after, 'only known keys are taken');
    }

    public function test_a_wrong_answer_is_refused(): void
    {
        $before = Seo::defaults(self::archive(0, 60), 'u', true);
        foreach ([null, ['url' => 'u'], [...$before, 'indexable' => 'yes'], [...$before, 'next' => false]] as $wrong) {
            try {
                Seo::checked($wrong, $before);
                self::fail('accepted ' . json_encode($wrong));
            } catch (LogicException $e) {
                self::assertStringContainsString('gaffer_search_seo', $e->getMessage());
            }
        }
    }
}
