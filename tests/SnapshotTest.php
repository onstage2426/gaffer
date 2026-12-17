<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Console\Render\Snapshot;
use Gaffer\Console\Render\Visitor;
use RuntimeException;

final class SnapshotTest extends TestCase
{
    public function test_most_pages_redirecting_to_one_url_is_a_plugin_answering_instead_of_the_site(): void
    {
        $login = static fn(string $path): array => ['http' => 302, 'redirect' => "https://shop.test/?password-protected=login&redirect_to={$path}", 'error' => null, 'html' => ''];
        $page = ['http' => 200, 'redirect' => null, 'error' => null, 'html' => '<p>x</p>'];

        self::assertSame('https://shop.test/', Snapshot::redirected(['/' => $login('/'), '/a/' => $login('/a/'), '/b/' => $login('/b/'), '/c/' => $page]));
        self::assertNull(Snapshot::redirected(['/' => $page, '/a/' => $page, '/page/2/' => ['http' => 301, 'redirect' => 'https://shop.test/?offset=24', 'error' => null, 'html' => '']]), 'a redirect among pages');
        self::assertNull(Snapshot::redirected(['/' => $login('/'), '/a/' => $login('/a/')]), 'too few pages to tell');
        self::assertNull(Snapshot::redirected(['/' => $login('/'), '/a/' => $login('/a/'), '/b/' => $page, '/c/' => $page]), 'half is not most');
    }

    public function test_reads_its_format_and_the_visitor_as_data(): void
    {
        $snapshot = Snapshot::read('t', '{"format":1,"source":"rendered","created":"x","visitor":{"user":3,"cart":["65:2","bad"],"session":null},"pages":{"/":{"http":200,"redirect":null,"error":null,"html":"<p>"}}}');

        self::assertSame(['user' => 3, 'cart' => ['65:2'], 'session' => null], $snapshot->visitor->to_array());
        self::assertSame('--user=3 --cart=65:2', $snapshot->visitor->label());
        self::assertSame(['--user=3', '--cart=65:2'], $snapshot->visitor->arguments());
        self::assertSame(200, $snapshot->pages['/']['http']);
    }

    public function test_refuses_a_snapshot_without_a_format(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('take it again with php gaffer render:snapshot old');

        Snapshot::read('old', '{"source":"rendered","created":"x","visitor":["--user=3"],"pages":{}}');
    }

    public function test_refuses_a_newer_format(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('format 2, from a newer Gaffer');

        Snapshot::read('new', '{"format":2,"pages":{}}');
    }

    public function test_visitor_from_options(): void
    {
        self::assertTrue(Visitor::from(null)->is_anonymous());
        self::assertSame(['user' => 7, 'cart' => ['12', '13:2'], 'session' => null], Visitor::from('7', ['12', '13:2'])->to_array());
        foreach ([['0', []], ['me', []], [null, ['12x']]] as [$user, $cart]) {
            try {
                Visitor::from($user, $cart);
                self::fail('accepted a malformed visitor');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_only_the_noisy_lines_are_kept(): void
    {
        $html = static fn(string $id, string $title): string => "<h1>{$title}</h1><label for=\"q-{$id}\">Aantal</label><footer>f</footer>";
        $pages = ['/' => ['http' => 200, 'redirect' => null, 'error' => null, 'html' => $html('1', 'Tegels')], '/b/' => ['http' => 200, 'redirect' => null, 'error' => null, 'html' => '<p>b</p>']];
        $take = ['/' => [...$pages['/'], 'html' => $html('2', 'Tegels')], '/b/' => $pages['/b/']];
        $first = [];
        $ignore = \Gaffer\Console\Commands\RenderDiff::ignore_list();

        self::assertSame(['/'], Snapshot::mark_noise($pages, $take, $ignore, $first));
        self::assertSame([3], $pages['/']['noisy'], 'the label line, by number; not the html');
        self::assertArrayNotHasKey('noisy', $pages['/b/']);
        Snapshot::mark_noise($pages, ['/' => [...$pages['/'], 'html' => $html('3', 'Tegels')]], $ignore, $first);
        self::assertSame([3], $pages['/']['noisy']);

        $saved = new Snapshot('t', 'rendered', 'x', $pages, null, \Gaffer\Console\Commands\RenderDiff::fingerprint($ignore));
        $json = json_encode(['format' => 1, 'source' => 'rendered', 'created' => 'x', 'visitor' => [], 'noise_ignore' => $saved->noise_ignore, 'pages' => $pages]);
        $read = Snapshot::read('t', (string) $json);
        self::assertSame([3], $read->pages['/']['noisy']);
        self::assertSame($saved->noise_ignore, $read->noise_ignore);
    }

    public function test_a_snapshot_with_the_takes_themselves_is_read_as_noisy_lines(): void
    {
        // As taken by the release of 2026-11-29 (the takes kept as `again`).
        $json = json_encode(['format' => 1, 'source' => 'rendered', 'created' => 'x', 'visitor' => [], 'pages' => ['/' => [
            'http' => 200, 'redirect' => null, 'error' => null,
            'html' => '<h1>T</h1><label for="q-1">A</label>', 'again' => ['<h1>T</h1><label for="q-2">A</label>'],
        ]]]);
        $read = Snapshot::read('t', (string) $json);

        self::assertSame([3], $read->pages['/']['noisy']);
        self::assertSame(\Gaffer\Console\Commands\RenderDiff::fingerprint(\Gaffer\Console\Commands\RenderDiff::ignore_list()), $read->noise_ignore);
    }

    public function test_a_snapshot_of_another_theme_folder_reads_as_this_ones(): void
    {
        self::assertSame('shop-copy', Snapshot::theme_of(['/' => 'not rendered', '/a/' => ['status' => 'ok', 'theme' => 'shop-copy']]));
        self::assertNull(Snapshot::theme_of(['/' => ['status' => 'ok']]));

        $html = "<link href=\"https://s.test/wp-content/themes/shop/public/app.css\">\n<a href=\"/wp-content/themes/shop/ajax.php?action=X\">x</a>\n<p>themes/shop</p>";
        $json = json_encode(['format' => 1, 'source' => 'rendered', 'created' => 'x', 'visitor' => [], 'theme' => 'shop', 'pages' => ['/' => ['http' => 200, 'redirect' => null, 'error' => null, 'html' => $html, 'noisy' => [2]]]]);
        $read = Snapshot::read('t', (string) $json);
        self::assertSame('shop', $read->theme);

        $mapped = $read->with_theme('shop-copy');
        self::assertSame("<link href=\"https://s.test/wp-content/themes/shop-copy/public/app.css\">\n<a href=\"/wp-content/themes/shop-copy/ajax.php?action=X\">x</a>\n<p>themes/shop</p>", $mapped->pages['/']['html']);
        self::assertSame([2], $mapped->pages['/']['noisy'] ?? null);
        self::assertSame($read, $read->with_theme('shop'));
        self::assertNull(Snapshot::read('t', '{"format":1,"pages":{}}')->theme);
    }
}
