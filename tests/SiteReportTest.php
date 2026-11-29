<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\SiteReport;
use PHPUnit\Framework\TestCase;

final class SiteReportTest extends TestCase
{
    public function test_only_the_key_holder_within_five_minutes(): void
    {
        $key = str_repeat('k', 40);
        $now = 1_800_000_000;
        $signature = SiteReport::sign($key, $now - 60);

        self::assertTrue(SiteReport::verify($key, (string) ($now - 60), $signature, $now));
        self::assertTrue(SiteReport::verify($key, (string) ($now - 60), strtoupper($signature), $now), 'hex in either case');
        self::assertFalse(SiteReport::verify(str_repeat('x', 40), (string) ($now - 60), $signature, $now), 'another key');
        self::assertFalse(SiteReport::verify($key, (string) ($now - 59), $signature, $now), 'another time');
        self::assertFalse(SiteReport::verify($key, (string) ($now - 400), SiteReport::sign($key, $now - 400), $now), 'too old');
        self::assertFalse(SiteReport::verify($key, (string) ($now + 400), SiteReport::sign($key, $now + 400), $now), 'too far ahead');
        self::assertFalse(SiteReport::verify($key, '', $signature, $now));
        self::assertFalse(SiteReport::verify($key, '-1', $signature, $now));
    }
}
