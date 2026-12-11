<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Console\Commands\RenderDiff;
use Gaffer\Console\Render\HtmlDiff;
use InvalidArgumentException;

final class HtmlDiffTest extends TestCase
{
    public function test_markup_that_means_the_same_is_equal(): void
    {
        $a = HtmlDiff::lines("<p>Caf&eacute;  &amp; bar</p>\n\n<div>\n  <span>x</span></div>");
        $b = HtmlDiff::lines('<p>Café &amp; bar</p><div><span>x</span>  </div>');

        self::assertSame(['<p>', 'Café & bar', '</p>', '<div>', '<span>', 'x', '</span>', '</div>'], $a);
        self::assertSame([], HtmlDiff::diff($a, $b));
    }

    public function test_a_new_build_is_not_a_changed_page(): void
    {
        $page = static fn(string $js, string $font): string => '<script type="module" src="https://x.test/wp-content/themes/t/public/assets/app-' . $js . '.js?ver=3"></script>'
            . '<link rel="preload" href="/wp-content/themes/t/public/assets/hind-normal-latin-300-' . $font . '.woff2">'
            . '<img src="/wp-content/themes/t/images/logo-original.svg">';

        self::assertSame(
            HtmlDiff::without($page('B1x_9aQz', 'DjFbXvyd'), RenderDiff::IGNORE),
            HtmlDiff::without($page('C-7hT2pL', 'Zz0_aa-1'), RenderDiff::IGNORE),
        );
        self::assertStringContainsString('/public/assets/app-.js"', HtmlDiff::without($page('B1x_9aQz', 'DjFbXvyd'), RenderDiff::IGNORE));
        self::assertStringContainsString('logo-original.svg', HtmlDiff::without($page('B1x_9aQz', 'DjFbXvyd'), RenderDiff::IGNORE));
    }

    public function test_shows_changes_with_context(): void
    {
        $old = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i'];
        $new = ['a', 'b', 'c', 'D', 'e', 'f', 'g', 'h', 'i', 'j'];

        self::assertSame(['  b', '  c', '- d', '+ D', '  e', '  f', '…', '  h', '  i', '+ j'], HtmlDiff::diff($old, $new));
    }

    public function test_long_diffs_are_cut(): void
    {
        $diff = HtmlDiff::diff(['x'], array_map('strval', range(1, 50)), 2, 10);

        self::assertCount(11, $diff);
        self::assertSame('… 41 more lines', $diff[10]);
    }

    public function test_ignore_and_select(): void
    {
        self::assertSame("<div data-delay=''></div>", HtmlDiff::without("<div data-delay='300'></div>", ["/(?<=data-delay=')\\d+/"]));
        self::assertSame(['<p class="faq">Hi</p>'], HtmlDiff::select_all('<main><p class="faq">Hi</p><p>No</p></main>', '.faq'));

        $this->expectException(InvalidArgumentException::class);
        HtmlDiff::without('', ['no delimiters']);
    }

    public function test_a_long_page_still_lines_up(): void
    {
        $menu = static function (array $changes): array {
            $lines = [];
            for ($i = 0; $i < 3000; $i++) {
                array_push($lines, '<li>', "<a href=\"/c/{$i}/\">", $changes[$i] ?? "Item {$i}", '</a>', '</li>');
            }
            return $lines;
        };
        $old = $menu([]);
        $new = $menu([1500 => 'Renamed']);
        array_splice($new, 2500 * 5, 0, ['<li>', '<a href="/new/">', 'New', '</a>', '</li>']);

        $start = microtime(true);
        $diff = HtmlDiff::diff($old, $new, 1, 100);

        self::assertLessThan(2.0, microtime(true) - $start);
        self::assertContains('- Item 1500', $diff);
        self::assertContains('+ Renamed', $diff);
        self::assertContains('+ <a href="/new/">', $diff);
        self::assertLessThan(20, count($diff));
    }

    public function test_reorder_only(): void
    {
        self::assertTrue(HtmlDiff::reorder_only(['  <ul>', '- <li>b', '- <li>a', '+ <li>a', '+ <li>b', '  </ul>']));
        self::assertFalse(HtmlDiff::reorder_only(['- <li>b', '+ <li>a']));
        self::assertFalse(HtmlDiff::reorder_only(['- <li>a', '- <li>a', '+ <li>a'])); // a line gone, not moved
        self::assertFalse(HtmlDiff::reorder_only(['  x']));
    }

    public function test_a_changed_long_line_shows_the_part_that_differs(): void
    {
        $config = str_repeat('x', 300);
        $hunk = HtmlDiff::shorten(['  <div>', "- <div data-config='{$config}\"ms\":32,{$config}'>", "+ <div data-config='{$config}\"ms\":41,{$config}'>"], 200, 5);

        self::assertSame(['  <div>', '- …"ms":32,xxxx…', '+ …"ms":41,xxxx…'], $hunk);
        self::assertSame(['- short', '+ other'], HtmlDiff::shorten(['- short', '+ other']));
    }

    public function test_hunks_split_at_gaps(): void
    {
        self::assertSame([['  b', '- c', '+ C'], ['+ j']], HtmlDiff::hunks(['  b', '- c', '+ C', '…', '+ j', '…']));
    }

    public function test_what_changes_by_itself_is_left_out(): void
    {
        $page = static fn(string $id, string $ms, string $title, string $pick): array => HtmlDiff::lines(
            '<h1>' . $title . '</h1><label for="quantity-7-' . $id . '">Aantal</label><script>{"ms":' . $ms . '}</script><ul><li>' . $pick . '</li></ul><footer>f</footer>',
        );
        $before = $page('111', '12', 'Tegels', 'Anna');
        $again = $page('222', '13', 'Tegels', 'Bea');
        $noisy = HtmlDiff::noisy($before, $again);
        self::assertCount(3, $noisy, 'the id, the timer and the random pick');

        // The same code once more: only noise.
        self::assertSame([], HtmlDiff::diff($before, $page('333', '9', 'Tegels', 'Cor'), 2, 40, $noisy, $quiet));
        self::assertSame(3, $quiet);

        // A real change next to the noise still shows; the noise around it doesn't.
        $diff = HtmlDiff::diff($before, $page('444', '10', 'Bestrating', 'Dirk'), 0, 40, $noisy, $quiet);
        self::assertSame(['- Tegels', '+ Bestrating'], $diff);
        self::assertSame(3, $quiet);

        // A line that never changed by itself, removed: shown.
        $gone = HtmlDiff::diff($before, array_values(array_filter($page('555', '11', 'Tegels', 'Eva'), static fn(string $l): bool => $l !== '<footer>')), 0, 40, $noisy);
        self::assertContains('- <footer>', $gone);

        // Without the second take nothing is left out.
        self::assertNotSame([], HtmlDiff::diff($before, $page('333', '9', 'Tegels', 'Cor')));
    }

    public function test_noise_learned_after_the_change(): void
    {
        $page = static fn(string $id, string $title, string $pick): array => HtmlDiff::lines(
            '<h1>' . $title . '</h1><label for="quantity-7-' . $id . '">Aantal</label><ul><li>' . $pick . '</li></ul><footer>f</footer>',
        );
        // A snapshot taken once (no noise), then the page after the change and another take of it.
        $before = $page('111', 'Tegels', 'Anna');
        $after = $page('222', 'Tegels', 'Bea');
        $noisy_new = HtmlDiff::noisy($after, $page('333', 'Tegels', 'Cor'));
        self::assertSame([], HtmlDiff::diff($before, $after, 2, 40, [], $quiet, $noisy_new));
        self::assertSame(2, $quiet);

        // A real change still shows next to it.
        $changed = $page('444', 'Bestrating', 'Dirk');
        $noisy_new = HtmlDiff::noisy($changed, $page('555', 'Bestrating', 'Eva'));
        self::assertSame(['- Tegels', '+ Bestrating'], HtmlDiff::diff($before, $changed, 0, 40, [], $quiet, $noisy_new));

        // A removed line next to a noisy one isn't hidden: the swap must be one for one.
        $gone = array_values(array_filter($page('666', 'Tegels', 'Fay'), static fn(string $l): bool => $l !== '<footer>'));
        $noisy_new = HtmlDiff::noisy($gone, array_values(array_filter($page('777', 'Tegels', 'Gus'), static fn(string $l): bool => $l !== '<footer>')));
        self::assertContains('- <footer>', HtmlDiff::diff($before, $gone, 0, 40, [], $quiet, $noisy_new));
    }

    public function test_extra_ignores_within_a_line_keep_the_noisy_lines_numbering(): void
    {
        $html = "<div>\n<input id=\"quantity-1-123\" name=\"q\">\n<p>x</p>\n<span class='label'>Name</span>\n</div>";

        self::assertTrue(RenderDiff::same_numbering($html, [], ['/id="quantity-\\d+-\\d+"/']));
        self::assertFalse(RenderDiff::same_numbering($html, [], ["/<span class='label'>[^<]*<\\/span>/"]));
    }
}
