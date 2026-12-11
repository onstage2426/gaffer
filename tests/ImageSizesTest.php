<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\ImageSizes;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ImageSizesTest extends TestCase
{
    #[RunInSeparateProcess]
    public function test_a_stored_card_keeps_the_sizes_its_template_gave(): void
    {
        eval('function add_filter(string $hook, callable $callback, int $priority = 10): bool { return true; }');

        ImageSizes::keep_in('<li><img class="a" src="x.jpg" sizes="(min-width: 1200px) 320px, 62vw" loading="lazy">'
            . '<img src="y.jpg" sizes="auto, (min-width: 768px) 50vw, 100vw"><img data-sizes="1px" src="z.jpg"></li>');

        $given = (new \ReflectionProperty(ImageSizes::class, 'given'))->getValue();
        self::assertSame(['(min-width: 1200px) 320px, 62vw' => true], $given);
    }
}
