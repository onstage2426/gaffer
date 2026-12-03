<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Console\Commands\MigrateApply;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class MigrateApplyTest extends TestCase
{
    private string $file;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/gaffer-plan-' . bin2hex(random_bytes(4)) . '.json';
    }

    #[\Override]
    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function test_a_plan_reads_as_its_target_and_rows_with_values_as_stored(): void
    {
        file_put_contents($this->file, (string) json_encode(['target' => 'post_type/product', 'rows' => [
            ['id' => 12, 'field' => 'oppervlakte', 'old' => '1,06', 'new' => 1.06],
            ['id' => 13, 'field' => 'stuks_per_pak', 'old' => '288 stuks', 'new' => 288],
            ['id' => 14, 'field' => 'stuks_per_pak', 'old' => 'x', 'new' => null],
        ]]));

        self::assertSame(['post_type/product', [
            ['id' => 12, 'field' => 'oppervlakte', 'old' => '1,06', 'new' => '1.06'],
            ['id' => 13, 'field' => 'stuks_per_pak', 'old' => '288 stuks', 'new' => '288'],
            ['id' => 14, 'field' => 'stuks_per_pak', 'old' => 'x', 'new' => ''],
        ]], MigrateApply::read($this->file));
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function refused(): iterable
    {
        yield 'no rows' => [['target' => 'post_type/product', 'rows' => []], 'expected {"target"'];
        yield 'no old' => [['target' => 'post_type/product', 'rows' => [['id' => 1, 'field' => 'a', 'new' => '1']]], 'row 0: expected'];
        yield 'an unknown key' => [['target' => 'post_type/product', 'rows' => [['id' => 1, 'field' => 'a', 'old' => '', 'new' => '1', 'meta' => 'x']]], 'row 0: expected'];
        yield 'an ID that is no ID' => [['target' => 'post_type/product', 'rows' => [['id' => '1', 'field' => 'a', 'old' => '', 'new' => '1']]], 'row 0: expected'];
        yield 'twice' => [['target' => 'post_type/product', 'rows' => [['id' => 1, 'field' => 'a', 'old' => '', 'new' => '1'], ['id' => 1, 'field' => 'a', 'old' => '1', 'new' => '2']]], 'a of 1 is in the plan twice'];
        yield 'an array value' => [['target' => 'post_type/product', 'rows' => [['id' => 1, 'field' => 'a', 'old' => '', 'new' => [1]]]], 'row 0, new: give a string, a number or null'];
    }

    #[DataProvider('refused')]
    public function test_a_plan_that_isnt_one_is_refused_whole(mixed $plan, string $message): void
    {
        file_put_contents($this->file, (string) json_encode($plan));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        MigrateApply::read($this->file);
    }
}
