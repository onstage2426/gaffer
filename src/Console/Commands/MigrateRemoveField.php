<?php

declare(strict_types=1);

namespace Gaffer\Console\Commands;

use Gaffer\BlockFields;
use Gaffer\Console\Migrate\BlockData;
use Gaffer\Console\Migrate\ContentStore;
use Gaffer\Console\Migrate\FieldReferences;
use Gaffer\Console\Migrate\FieldTarget;
use Gaffer\Console\Migrate\Migration;
use Gaffer\FieldGroups;
use Gaffer\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand('migrate:remove-field', "Delete a removed field's values from stored content (after removing it from fields.php or fields/)")]
final class MigrateRemoveField extends MigrateCommand
{
    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('target', InputArgument::REQUIRED, 'A block (acf/content-faq), several blocks with the same field (acf/a,acf/b), or a fields/ target (post_type/product)');
        $this->addArgument('field', InputArgument::REQUIRED, 'Field name; a sub field as parent.child, e.g. vragen.bron');
    }

    #[\Override]
    protected function plan(Migration $migration, InputInterface $input): void
    {
        $block = (string) $input->getArgument('target');
        $path = explode('.', (string) $input->getArgument('field'));

        foreach ($path as $name) {
            if (!preg_match('/^[A-Za-z0-9-][A-Za-z0-9_-]*$/', $name) || str_contains($name, '__')) {
                $migration->problem("\"{$name}\" is not a field name");
                return;
            }
        }
        if (!str_starts_with($block, 'acf/')) {
            self::plan_target($migration, $block, $path);
            return;
        }

        // Several blocks at once (a field every block spreads in from one helper): one run, one backup, one rollback.
        $names = array_unique(array_map(trim(...), explode(',', $block)));
        $prefixes = [];
        foreach ($names as $name) {
            $dir = array_search($name, BlockFields::names(), true);
            if (!str_starts_with($name, 'acf/') || $dir === false || !is_file(Paths::blocks() . "/{$dir}/fields.php")) {
                $migration->problem("{$name} is not a block with a fields.php");
                continue;
            }
            $prefix = BlockFields::prefix($name);
            if (MigrateRenameField::has_key(BlockFields::group($dir)['fields'], $prefix . '__' . implode('__', $path))) {
                $migration->problem("blocks/{$dir}/fields.php still has " . implode('.', $path) . ': remove it there first');
                continue;
            }
            $prefixes[$name] = $prefix;
        }
        if (count($prefixes) !== count($names)) {
            return;
        }

        // Each stored post once, however many of the blocks it has: a location is rewritten once per run.
        $locations = [];
        foreach (array_keys($prefixes) as $name) {
            foreach (ContentStore::find("<!-- wp:{$name} ") as $location) {
                $locations["{$location->kind}:{$location->id}"] ??= $location;
            }
        }
        foreach ($locations as $location) {
            $migration->rewrite($location, static function (array $found) use ($prefixes, $path): array {
                $name = $found['blockName'] ?? null;
                if (!is_string($name) || !isset($prefixes[$name]) || !is_array($found['attrs']['data'] ?? null)) {
                    return [$found, 0, []];
                }
                $prefix = $prefixes[$name];
                if ($problems = BlockData::problems($found['attrs']['data'], $prefix)) {
                    $problems = array_map(static fn(string $p): string => "{$name}: {$p}", $problems);
                    if (array_any($problems, static fn(string $p): bool => str_contains($p, 'not to a field of this block'))) {
                        $problems[] = "{$name}: values that point elsewhere are moved by php gaffer migrate:adopt-fields {$name} or, when fields.php has no such field, deleted by php gaffer migrate:remove-leftovers {$name}";
                    }
                    return [$found, 0, $problems];
                }
                $result = BlockData::remove_field($found['attrs']['data'], $prefix, $path);
                $found['attrs']['data'] = $result['data'];

                return [$found, $result['changes'], []];
            });
        }
    }

    /**
     * Deletes every row stored under the field's name in a fields/ target (values and
     * references; posts and their revisions, terms, options in every language), by row ID,
     * with everything below it (a repeater's rows, a group's sub fields). The field must be
     * gone from the file and from the target's UI groups; the file itself may be gone.
     *
     * @param list<string> $path
     */
    private static function plan_target(Migration $migration, string $target, array $path): void
    {
        $migration->summarize();
        try {
            $sorter = FieldTarget::sorter($target, file_required: false);
        } catch (\RuntimeException $e) {
            $migration->problem($e->getMessage());
            return;
        }
        $joined = implode('.', $path);
        if ($sorter->has($joined)) {
            $migration->problem("fields/{$target}.php still has {$joined}: remove it there first");
            return;
        }
        if (($group = FieldTarget::ui_group_with($target, $joined)) !== null) {
            $migration->problem("The ACF UI group \"{$group}\" still has {$joined}: move the group with php gaffer migrate:adopt-fields {$target} and delete it first");
            return;
        }
        $pattern = $sorter->child_pattern($path);
        if ($pattern === null) {
            $migration->problem(implode('.', array_slice($path, 0, -1)) . " isn't a repeater or group in fields/{$target}.php"
                . (count($path) > 1 && !$sorter->has($path[0]) ? ": remove {$path[0]} itself, its sub fields go with it" : ''));
            return;
        }

        [$param, $value] = explode('/', $target, 2);
        $key = FieldGroups::prefix($target) . '__' . implode('__', $path);
        $migration->progress("{$target}: finding the rows of {$joined}…");
        $rows = ContentStore::target_rows($param, $value, $sorter->name_regex("{$pattern}(_.+)?"));
        [$acf, $other] = FieldReferences::acf_rows($sorter->removal($rows, $pattern, $key));
        foreach ($acf as $row) {
            $migration->change($row->location, $row->key, null, "remove \"{$joined}\"");
        }
        if ($other !== []) {
            $migration->note(count($other) . " rows named like {$joined} aren't ACF's (no field key next to them, e.g. {$other[0]->label()}): left alone");
        }
    }
}
