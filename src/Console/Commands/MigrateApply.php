<?php

declare(strict_types=1);

namespace Gaffer\Console\Commands;

use Gaffer\Console\Migrate\ContentStore;
use Gaffer\Console\Migrate\FieldReferences;
use Gaffer\Console\Migrate\Migration;
use Gaffer\Console\Migrate\Reference;
use Gaffer\FieldGroups;
use JsonException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Writes values a theme computed per post or term (a correction: "1,06" → "1.06") from a plan
 * file, the way every migrate:* command writes: dry run first, a backup, the rows read back,
 * migrate:rollback. The plan names a fields/ target and rows of {id, field, old, new}; a row
 * whose stored value isn't `old` refuses the whole run (someone changed it since the plan was
 * made), so a plan is only ever applied to the values it was computed from. Only values ACF
 * stores (a top-level field of the target with its reference next to it); a post or term with
 * no stored value is refused: fill that one in the admin.
 */
#[AsCommand('migrate:apply', 'Write per-post values a theme computed (a JSON plan of id, field, old, new) to a fields/ target')]
final class MigrateApply extends MigrateCommand
{
    /** Refused rows listed in the problem line; the rest is counted. */
    private const int LISTED = 10;

    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->addArgument('plan', InputArgument::REQUIRED, 'JSON file: {"target": "post_type/product", "rows": [{"id": 12, "field": "stuks_per_pak", "old": "288 stuks", "new": "288"}]}');
    }

    #[\Override]
    protected function plan(Migration $migration, InputInterface $input): void
    {
        $file = (string) $input->getArgument('plan');
        try {
            [$target, $rows] = self::read($file);
        } catch (RuntimeException $e) {
            $migration->problem($e->getMessage());
            return;
        }
        if (!isset(FieldGroups::targets()[$target]) || str_starts_with($target, 'options_page/')) {
            $migration->problem("{$target} is not a post_type/ or taxonomy/ target with a file in fields/ (options pages: edit them in the admin)");
            return;
        }

        $keys = [];
        foreach (FieldGroups::group($target)['fields'] as $field) {
            if (is_string($field['name'] ?? null) && $field['name'] !== '' && !in_array($field['type'] ?? null, ['repeater', 'group', 'flexible_content'], true)) {
                $keys[$field['name']] = (string) $field['key'];
            }
        }
        [$param, $value] = explode('/', $target, 2);
        $migration->summarize();

        // The stored rows of every field the plan names, once per field: owner => value and reference.
        $stored = [];
        $refused = [];
        foreach (array_unique(array_column($rows, 'field')) as $name) {
            if (!isset($keys[$name])) {
                $migration->problem("fields/{$target}.php has no field \"{$name}\" that holds one value");
                return;
            }
            $migration->progress("{$target}: reading the stored values of {$name}…");
            [$acf] = FieldReferences::acf_rows(ContentStore::target_rows($param, $value, '^_?' . preg_quote($name) . '$'));
            foreach ($acf as $row) {
                $stored[$name][$row->owner][str_starts_with($row->name, '_') ? 'reference' : 'value'] = $row;
            }
        }

        foreach ($rows as $i => $row) {
            $at = "row {$i} ({$row['field']} of {$row['id']})";
            $found = $stored[$row['field']][$row['id']] ?? [];
            $current = $found['value'] ?? null;
            $reference = $found['reference'] ?? null;
            if (!$current instanceof Reference || !$reference instanceof Reference) {
                $refused[] = "{$at}: nothing stored";
            } elseif ($reference->key !== $keys[$row['field']]) {
                $refused[] = "{$at}: stored for another field ({$reference->key})";
            } elseif ($current->key !== $row['old']) {
                $refused[] = "{$at}: stored is \"{$current->key}\", not \"{$row['old']}\"";
            } elseif ($row['new'] !== $row['old']) {
                $migration->change($current->location, $current->key, $row['new'], "\"{$row['old']}\" → \"{$row['new']}\"");
            }
        }
        if ($refused !== []) {
            $migration->problem(count($refused) . ' row(s) of the plan don\'t match what is stored (make the plan again from the stored values; fill in a missing one in the admin): '
                . implode('; ', array_slice($refused, 0, self::LISTED)) . (count($refused) > self::LISTED ? '; and ' . (count($refused) - self::LISTED) . ' more' : ''));
        }
    }

    /**
     * The plan's target and rows, values as strings (null: empty). Throws on anything else: a
     * plan is checked whole before anything is read from the database.
     *
     * @return array{string, list<array{id: int, field: string, old: string, new: string}>}
     * @throws RuntimeException
     */
    public static function read(string $file): array
    {
        if (!is_file($file)) {
            throw new RuntimeException("No plan file {$file}");
        }
        try {
            $plan = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("{$file} is not JSON: {$e->getMessage()}");
        }
        if (!is_array($plan) || !is_string($plan['target'] ?? null) || !is_array($plan['rows'] ?? null) || !array_is_list($plan['rows']) || $plan['rows'] === []) {
            throw new RuntimeException("{$file}: expected {\"target\": \"post_type/…\", \"rows\": [{\"id\": …, \"field\": …, \"old\": …, \"new\": …}, …]}");
        }

        $rows = [];
        $seen = [];
        foreach ($plan['rows'] as $i => $row) {
            $id = is_array($row) ? ($row['id'] ?? null) : null;
            $field = is_array($row) ? ($row['field'] ?? null) : null;
            if (!is_int($id) || $id <= 0 || !is_string($field) || !array_key_exists('old', $row) || !array_key_exists('new', $row)
                || array_diff(array_keys($row), ['id', 'field', 'old', 'new']) !== []) {
                throw new RuntimeException("{$file}, row {$i}: expected {\"id\": <post or term ID>, \"field\": <name>, \"old\": <stored value>, \"new\": <value>}");
            }
            if (isset($seen["{$field}:{$id}"])) {
                throw new RuntimeException("{$file}, row {$i}: {$field} of {$id} is in the plan twice");
            }
            $seen["{$field}:{$id}"] = true;
            $rows[] = ['id' => $id, 'field' => $field, 'old' => self::text($row['old'], "{$file}, row {$i}, old"), 'new' => self::text($row['new'], "{$file}, row {$i}, new")];
        }

        return [$plan['target'], $rows];
    }

    /** A value as WordPress stores it: a string; numbers as written in PHP, null as empty. */
    private static function text(mixed $value, string $at): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            $value === null => '',
            default => throw new RuntimeException("{$at}: give a string, a number or null"),
        };
    }
}
