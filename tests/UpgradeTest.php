<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Config;
use Gaffer\Console\Upgrade\Change;
use Gaffer\Console\Upgrade\Rule;
use Gaffer\Console\Upgrade\Theme;
use Gaffer\Console\Upgrade\Upgrader;
use Gaffer\Paths;
use PHPUnit\Framework\TestCase as BaseTestCase;

final class UpgradeTest extends BaseTestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/gaffer-upgrade-' . bin2hex(random_bytes(4));
        mkdir("{$this->root}/config", 0755, true);
        Paths::set_base($this->root);
        Config::load("{$this->root}/config");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function write(string $path, string $content): void
    {
        if (!is_dir(dirname("{$this->root}/{$path}"))) {
            mkdir(dirname("{$this->root}/{$path}"), 0755, true);
        }
        file_put_contents("{$this->root}/{$path}", $content);
    }

    private function read(string $path): ?string
    {
        return is_file("{$this->root}/{$path}") ? (string) file_get_contents("{$this->root}/{$path}") : null;
    }

    /** A rule like the real ones: item.has_children → item.children in views/. */
    private static function rule(): Rule
    {
        return new class extends Rule {
            public function id(): string
            {
                return '2026-01-01-children';
            }

            public function describe(): string
            {
                return 'item.has_children → item.children';
            }

            public function changes(Theme $theme): array
            {
                $changes = [];
                foreach ($theme->files(['views'], ['twig']) as $path) {
                    $before = (string) $theme->read($path);
                    $after = str_replace('item.has_children', 'item.children', $before);
                    if ($after !== $before) {
                        $changes[] = new Change($path, $before, $after);
                    }
                }

                return $changes;
            }
        };
    }

    public function test_no_rules_until_1x_needs_one(): void
    {
        self::assertSame([], Upgrader::rules());
        $this->write('views/header.twig', "{% if item.has_children %}a{% endif %}\n");
        self::assertSame([], Upgrader::plan(new Theme($this->root)));
    }

    public function test_a_plan_round_trips_and_refuses_a_changed_theme(): void
    {
        $this->write('views/header.twig', "{% if item.has_children %}a{% endif %}\n");
        $theme = new Theme($this->root);
        Upgrader::write_plan("{$this->root}/plan.json", Upgrader::plan($theme, rules: [self::rule()]));

        $changes = Upgrader::read_plan($theme, "{$this->root}/plan.json");
        self::assertNotNull($changes);
        self::assertSame(['views/header.twig'], array_map(static fn(Change $c): string => $c->path, $changes));
        Upgrader::apply($theme, $changes, "{$this->root}/backup");
        self::assertSame("{% if item.children %}a{% endif %}\n", $this->read('views/header.twig'));

        // Applied once: the file no longer is what the plan started from, so it can't be applied again.
        self::assertNull(Upgrader::read_plan($theme, "{$this->root}/plan.json"));
        Upgrader::restore($theme, "{$this->root}/backup");
        self::assertNotNull(Upgrader::read_plan($theme, "{$this->root}/plan.json"));

        // Someone edited the file after the plan was made: refused.
        $this->write('views/header.twig', "{% if item.has_children %}edited{% endif %}\n");
        self::assertNull(Upgrader::read_plan($theme, "{$this->root}/plan.json"));
    }

    public function test_a_plan_with_nothing_to_do_and_unsafe_paths(): void
    {
        $theme = new Theme($this->root);
        Upgrader::write_plan("{$this->root}/plan.json", Upgrader::plan($theme));
        self::assertSame([], Upgrader::read_plan($theme, "{$this->root}/plan.json"));

        file_put_contents("{$this->root}/bad.json", json_encode(['format' => 1, 'changes' => [['path' => '../outside.php', 'before' => null, 'after' => base64_encode('x')]]]));
        self::assertNull(Upgrader::read_plan($theme, "{$this->root}/bad.json"));
        file_put_contents("{$this->root}/bad.json", json_encode(['format' => 2, 'changes' => []]));
        self::assertNull(Upgrader::read_plan($theme, "{$this->root}/bad.json"));
        self::assertNull(Upgrader::read_plan($theme, "{$this->root}/missing.json"));
    }

    public function test_restore_puts_everything_back(): void
    {
        $this->write('views/a.twig', 'before');
        $this->write('storage/acf-json/x.json', '{}');
        $theme = new Theme($this->root);
        $changes = [new Change('views/a.twig', 'before', 'after'), new Change('acf-json/x.json', null, '{}'), new Change('storage/acf-json/x.json', '{}', null)];

        Upgrader::apply($theme, $changes, "{$this->root}/backup");
        self::assertSame('after', $this->read('views/a.twig'));
        Upgrader::restore($theme, "{$this->root}/backup");

        self::assertSame('before', $this->read('views/a.twig'));
        self::assertNull($this->read('acf-json/x.json'));
        self::assertSame('{}', $this->read('storage/acf-json/x.json'));
    }
}
