<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use PHPUnit\Framework\TestCase;

final class YoastPagingTest extends TestCase
{
    public function test_yoast_paging(): void
    {
        self::assertSame([1, 1], \Gaffer\Search\YoastPaging::page_of(0, 24, 0));
        self::assertSame([2, 3], \Gaffer\Search\YoastPaging::page_of(24, 24, 49));
        self::assertSame([1, 2], \Gaffer\Search\YoastPaging::page_of(0, 0, 2), 'a limit of 0 counts as 1');

        $links = [['url' => '/', 'text' => 'Home'], ['url' => '/shop/', 'text' => 'Shop']];
        self::assertSame($links, \Gaffer\Search\YoastPaging::crumbs($links, [1, 3], '/shop/'));
        self::assertSame($links, \Gaffer\Search\YoastPaging::crumbs($links, null, '/shop/'));
        self::assertSame([...$links, ['url' => '/shop/?offset=24', 'text' => 'wordpress-seo:Page 2']], \Gaffer\Search\YoastPaging::crumbs($links, [2, 3], '/shop/?offset=24'), 'Yoast\'s own string');

        $piece = ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Shop', 'item' => '/shop/'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => 'Page 2'],
        ]];
        self::assertSame(['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => 'Shop'],
        ]], \Gaffer\Search\YoastPaging::schema_crumbs($piece, [2, 3]));
        self::assertSame($piece, \Gaffer\Search\YoastPaging::schema_crumbs($piece, [1, 3]));
    }
}
