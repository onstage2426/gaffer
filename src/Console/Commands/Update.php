<?php

declare(strict_types=1);

namespace Gaffer\Console\Commands;

use Gaffer\Console\ChildProcess;
use Gaffer\Console\Env;
use Gaffer\Console\Command;
use Gaffer\Console\Update\Steps;
use Gaffer\Console\Update\Swap;
use Gaffer\Console\Upgrade\Change;
use Gaffer\Console\Upgrade\Theme;
use Gaffer\Console\Upgrade\Upgrader;
use Gaffer\Paths;
use Gaffer\Storage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * One site's whole Gaffer update, with a way back: checks before, composer in a staging copy,
 * the new Gaffer's upgrade rules planned there, the theme's changes written and vendor/ swapped
 * by rename right after each other (a site never runs half an update), then ai:update, the
 * build, doctor --wp and the pages compared with before. New doctor errors put
 * everything back. Each step runs as the theme's own `php gaffer`, so the new code checks itself.
 */
#[AsCommand('update', 'Update Gaffer (and its dependencies) on this site: staged, swapped in at once, checked, rolled back on new errors; --rollback to undo')]
final class Update extends Command
{
    private const int KEEP = 3;

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('rollback', null, InputOption::VALUE_OPTIONAL, 'Undo an update: the latest, or this one (its folder name in storage/updates/)', false)
            ->addOption('force', null, InputOption::VALUE_NONE, 'Update even when doctor --wp has errors before')
            ->addOption('keep', null, InputOption::VALUE_NONE, 'Keep the update when it causes new errors (to look at them), instead of rolling back')
            ->addOption('no-render', null, InputOption::VALUE_NONE, 'Skip comparing the rendered pages before and after')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Move composer.json\'s Gaffer constraint first, e.g. --to=^1.0 (from 0.x-dev to the 1.x releases): composer only updates within the constraint it reads')
            ->addOption('composer', null, InputOption::VALUE_REQUIRED, 'The composer command', 'composer')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print the report as one JSON object (for a monitor or a hub)');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $theme = rtrim(Paths::base(), '/');
        $base = Storage::theme_dir('updates');
        $lock = fopen("{$base}/.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            $output->writeln("<error>Another update is running on this theme ({$base}/.lock is held).</error>");

            return 2;
        }
        $json = (bool) $input->getOption('json');
        $composer = (string) $input->getOption('composer');
        $to = $input->getOption('to');
        if ($to !== null && (!is_string($to) || !self::constraint($to))) {
            $output->writeln('<error>--to takes a version constraint for onstage2426/gaffer, like ^1.0 or 1.x-dev.</error>');

            return 2;
        }

        $rollback = $input->getOption('rollback');
        if ($rollback !== false) {
            $id = is_string($rollback) ? basename($rollback) : self::latest($base);
            if ($id === null || !is_dir("{$base}/{$id}")) {
                $output->writeln("<error>No update to roll back in {$base}.</error>");

                return 2;
            }
            $steps = new Steps($output, $json, "{$base}/{$id}/rollback.log", $theme);
            self::rollback($theme, "{$base}/{$id}", $steps);
            $output->writeln($json ? (string) json_encode(['format' => 1, 'result' => 'rolled back', 'id' => $id, 'reference' => self::reference($theme), 'log' => $steps->log]) : "Rolled back {$id}: Gaffer is at " . self::reference($theme) . ". Log: {$steps->log}");

            return self::SUCCESS;
        }

        $id = date('Ymd-His');
        $dir = "{$base}/{$id}";
        $steps = new Steps($output, $json, "{$dir}/update.log", $theme);
        $report = ['format' => 1, 'result' => null, 'id' => $id, 'log' => $steps->log, 'from' => self::reference($theme), 'to' => null, 'packages' => [], 'errors_before' => null, 'errors_after' => null, 'pages_changed' => null, 'changed_pages' => [], 'upgrade' => null, 'build' => null];
        $finish = static function (string $result, int $code) use (&$report, $output, $json): int {
            $report['result'] = $result;
            if ($json) {
                $output->writeln((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            return $code;
        };

        $steps->step("Preflight: {$theme}");
        $steps->detail("Gaffer now: {$report['from']} (composer.lock); PHP " . PHP_VERSION . ' (' . PHP_BINARY . ')');
        $problem = self::preflight($theme, $base, $composer, $steps);
        if ($problem !== null) {
            $steps->detail("<error>✗ {$problem}</error>");

            return $finish('refused: ' . $problem, 2);
        }

        $steps->step('doctor --wp before the update (an update never starts on a red site)');
        $before = self::doctor($theme, $steps);
        $report['errors_before'] = $before['errors'] ?? null;
        if ($before === null) {
            $steps->detail('<error>✗ doctor --wp gave no report, so the update couldn\'t be checked: run `php gaffer doctor --wp` and fix what stops it.</error>');

            return $finish('refused: doctor --wp could not run', 2);
        }
        if ($before['errors'] > 0 && !$input->getOption('force')) {
            $steps->detail("<error>✗ {$before['errors']} errors: fix them first (php gaffer doctor --wp), or --force.</error>");

            return $finish('refused: errors before', 2);
        }

        $render = !$input->getOption('no-render');
        if ($render) {
            // A login or password plugin answers visitors with its own page: RENDER_USER (.env, per
            // site like the user IDs) renders as a user it lets through; render:diff does the same.
            $user = Env::get('RENDER_USER');
            $as = $user !== null && $user !== '' ? ['--user=' . $user] : [];
            $steps->step("Rendered pages before the update (render:snapshot gaffer-update-{$id}" . ($as !== [] ? " {$as[0]}" : '') . ')');
            // Once: render:diff learns what changes by itself from the pages that come out different.
            $snapshot = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'render:snapshot', "gaffer-update-{$id}", '--once', ...$as], $theme, 1800);
            $steps->detail(self::last_line($snapshot) . ' (' . ($snapshot['seconds'] ?? '?') . ' s)');
            if ($as === [] && str_contains($snapshot['stdout'] ?? '', 'redirect to')) {
                $steps->detail('So no pages are compared: set RENDER_USER=<a user ID> in .env and update renders as that user.');
            }
        }

        $steps->step('Staging copy and composer');
        try {
            $root = Swap::stage($theme, $dir);
            $steps->detail("Staging: {$root} (composer.json, composer.lock, a copy of vendor/, links to the rest)");
            if (is_string($to)) {
                // In the stage only: the theme's composer.json changes with the swap (and back with a rollback).
                $require = $steps->run([$composer, 'require', "onstage2426/gaffer:{$to}", '--no-update', '--no-interaction', '--no-scripts'], $root, 120);
                if ($require === null || $require['code'] !== 0) {
                    $steps->failed("composer require onstage2426/gaffer:{$to} --no-update", $require);
                    Swap::clean_stage($root);
                    $steps->detail('Nothing was changed: the site still runs its vendor/.');

                    return $finish('failed: composer', 2);
                }
                $steps->detail("composer.json: onstage2426/gaffer {$to} (staged; the theme's changes with the switch)");
            }
            $run = $steps->run([$composer, 'update', '-W', 'onstage2426/gaffer', '--no-interaction', '--no-scripts', '--no-progress'], $root, 900);
            if ($run === null || $run['code'] !== 0) {
                $steps->failed('composer update', $run);
                Swap::clean_stage($root);
                $steps->detail('Nothing was changed: the site still runs its vendor/.');

                return $finish('failed: composer', 2);
            }
            $steps->detail("composer: {$run['seconds']} s");
            $report['packages'] = self::package_changes($theme, $root);
            foreach ($report['packages'] as $name => $change) {
                $steps->detail("  {$name}: {$change}");
            }
            $problem = Swap::problem($theme, $root);
            if ($problem !== null) {
                $steps->detail("<error>✗ {$problem}</error> Nothing was changed.");
                Swap::clean_stage($root);

                return $finish('failed: ' . $problem, 2);
            }
            $steps->detail('Autoloader paths: relative (checked vendor/composer/*.php)');
            $report['to'] = self::reference($root);
            if ($report['to'] === $report['from']) {
                Swap::clean_stage($root);
                $steps->detail("Gaffer is already at {$report['from']}: nothing to swap.");
                ChildProcess::run(['rm', '-rf', $dir], null, 120);

                return $finish('up to date', self::SUCCESS);
            }

            // The theme's mechanical changes, computed by the new Gaffer's rules in the staging copy
            // and written right next to the swap: old theme code never runs against the new Gaffer
            // (nor new code against the old) for longer than the two writes take.
            $steps->step('upgrade, planned with the new Gaffer (written together with the swap)');
            $planned = self::plan_upgrade($theme, $root, $dir, $steps);

            $steps->step("Swap: Gaffer {$report['from']} → {$report['to']}");
            Swap::keep_before($theme, $dir);
            $steps->detail("Kept for a rollback: {$dir}/before/ (composer files, the Vite manifest and stamp)");
            $backup = null;
            if ($planned !== null && $planned !== []) {
                $backup = Storage::theme_dir('upgrades') . '/' . date('Ymd-His');
                Upgrader::apply(new Theme($theme), $planned, $backup);
                file_put_contents("{$dir}/upgrade-backup", $backup);
            }
            try {
                $how = Swap::swap($theme, $dir, $root);
                $swapped = $steps->time();
            } catch (Throwable $e) {
                $backup !== null && Upgrader::restore(new Theme($theme), $backup);
                throw $e;
            }
            Swap::clean_stage($root);
            if ($backup !== null) {
                $steps->detail(count($planned) . " theme files written (backup {$backup}), then at once:");
            }
            $steps->detail($how === 'link'
                ? "the staged vendor/ → vendor.{$id}/, vendor → vendor.{$id} (a link, switched in one rename; running requests finish on the old one); composer.lock" . (is_string($to) ? ' and composer.json' : '') . ' copied'
                : "vendor/ → {$dir}/vendor.old; the staged vendor/ → vendor/ (two renames: links don't work here); composer.lock" . (is_string($to) ? ' and composer.json' : '') . ' copied');
            $steps->detail("Switched at {$swapped}");
            if ($how === 'link' && ($ignored = Swap::ignore_link($theme)) !== []) {
                $steps->detail('.gitignore: added ' . implode(' and ', $ignored) . ' (the vendor link and its folders; commit it)');
            }
            if ($planned !== null && array_filter($planned, static fn(Change $c): bool => str_starts_with($c->path, 'app/') && ($c->before === null || $c->after === null)) !== []) {
                // A classmap lists the files: renew it (with the new vendor/ in place).
                $dump = $steps->run([$composer, 'dump-autoload', '-q', '--no-interaction'], $theme, 120);
                $dump !== null && $dump['code'] === 0 ? $steps->detail('composer dump-autoload (a file in app/ was added or removed)') : $steps->failed('composer dump-autoload', $dump);
            }
        } catch (Throwable $e) {
            $steps->detail('<error>✗ ' . $e->getMessage() . '</error>');

            return $finish('failed: ' . $e->getMessage(), 2);
        }
        $report['upgrade'] = $planned === null ? null : ($planned === [] ? 'nothing' : 'written: ' . count($planned) . ' files');

        $steps->step('ai:update (the guidelines and skills of the new Gaffer)');
        $ai = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'ai:update'], $theme, 300);
        $ai !== null && $ai['code'] === 0 ? $steps->detail('ok (' . $ai['seconds'] . ' s)') : $steps->failed('ai:update (not fatal)', $ai);

        if ($planned === null) {
            // No plan (the new Gaffer has no `upgrade --plan`, or the theme changed meanwhile): the
            // rules run after the swap, as before.
            $steps->step('upgrade --write (the mechanical CHANGELOG changes)');
            $upgrade = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'upgrade', '--write'], $theme, 1200);
            $text = $upgrade['stdout'] ?? '';
            $report['upgrade'] = str_contains($text, 'Nothing to upgrade') ? 'nothing' : trim((string) preg_replace('/\s+/', ' ', self::last_line($upgrade)));
            self::upgrade_lines($text, $steps);
            $steps->detail($report['upgrade']);
            if (preg_match('/upgrade --restore=(\S+?)\)?\.?$/m', $text, $m)) {
                file_put_contents("{$dir}/upgrade-backup", $m[1]);
            }
        }

        $steps->step('Build');
        $report['build'] = self::build($theme, $steps);

        $steps->step('doctor --wp after the update');
        $after = self::doctor($theme, $steps);
        $report['errors_after'] = $after['errors'] ?? null;
        if ($render) {
            $steps->step("Rendered pages after (render:diff gaffer-update-{$id} --hide-reorders)");
            $diff = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'render:diff', "gaffer-update-{$id}", '--json', '--hide-reorders'], $theme, 1800);
            $data = json_decode($diff['stdout'] ?? '', true);
            $report['pages_changed'] = is_array($data) && is_int($data['different'] ?? null) ? $data['different'] : null;
            $pages = [];
            foreach (is_array($data) ? (array) ($data['changes'] ?? []) : [] as $change) {
                if (is_array($change) && !($change['reorder_only'] ?? false)) {
                    array_push($pages, ...array_map('strval', (array) ($change['pages'] ?? [])));
                }
            }
            $report['changed_pages'] = array_values(array_unique($pages));
            $quiet = is_array($data) && is_int($data['quiet'] ?? null) ? $data['quiet'] : 0;
            $steps->detail(is_array($data) ? ($data['same'] ?? '?') . ' the same, ' . ($report['pages_changed'] ?? '?') . ' different' . ($report['changed_pages'] !== [] ? ': ' . implode(', ', array_slice($report['changed_pages'], 0, 10)) . (count($report['changed_pages']) > 10 ? ', …' : '') : '')
                . ($quiet > 0 ? " ({$quiet} changes left out where pages change by themselves)" : '') : 'no comparison: ' . self::last_line($diff));
            if ($report['changed_pages'] !== []) {
                // Cached pages still work after any update (old HTML with new code, old builds kept a
                // week); these show something new, which a page cache keeps showing until it expires.
                $steps->detail('A page cache shows the old versions of these until it expires: purge it to show them now.');
            }
        }

        if ($after === null || $after['errors'] > $before['errors']) {
            $why = $after === null ? 'doctor --wp gave no report after the update' : "doctor --wp: {$before['errors']} errors before, {$after['errors']} after";
            if ($input->getOption('keep')) {
                $steps->detail("<error>✗ {$why}.</error> Kept (--keep): look, then undo with php gaffer update --rollback={$id}");

                return $finish('kept with new errors', 1);
            }
            $steps->step("Rollback ({$why})");
            self::rollback($theme, $dir, $steps);
            $steps->detail("<error>✗ The update was rolled back.</error> Run it again with --keep to look at the errors. Log: {$steps->log}");

            return $finish('rolled back: ' . $why, 1);
        }

        foreach (self::prune($theme, $base) as $removed) {
            $steps->detail("Removed {$removed}/ (an older update's vendor/)");
        }
        $steps->step("Done: Gaffer {$report['from']} → {$report['to']} in {$steps->elapsed()} s");
        $steps->detail("Undo: php gaffer update --rollback={$id}  (the rest in {$dir}; the last " . self::KEEP . ' updates are kept)');
        $steps->detail("Log: {$steps->log}");

        return $finish('updated', self::SUCCESS);
    }

    private static function preflight(string $theme, string $base, string $composer, Steps $steps): ?string
    {
        foreach (['composer.json', 'composer.lock', 'vendor'] as $needed) {
            if (!file_exists("{$theme}/{$needed}")) {
                return "The theme has no {$needed}.";
            }
        }
        if (@stat($theme)['dev'] !== @stat($base)['dev']) {
            return "{$base} is on another file system than the theme (GAFFER_STORAGE?): vendor/ can't be swapped by rename.";
        }
        $version = $steps->run([$composer, '--version', '--no-interaction'], $theme, 60);
        if ($version === null || $version['code'] !== 0) {
            $steps->failed('composer --version', $version);

            return "{$composer} doesn't run here (--composer=<path>).";
        }
        $steps->detail(strtok(trim($version['stdout']), "\n") ?: '(no version)');
        $size = ChildProcess::run(['du', '-sk', "{$theme}/vendor/"], null, 120); // through the link
        $kb = (int) ($size['stdout'] ?? 0);
        $free = (int) (disk_free_space($base) ?: 0);
        $steps->detail(sprintf('vendor/ %.1f MB, %.0f MB free in %s', $kb / 1024, $free / 1048576, $base));
        if ($kb > 0 && $free < $kb * 1024 * 3) {
            return 'Not enough disk space for a staging copy of vendor/ (three times its size).';
        }

        return null;
    }

    private static function rollback(string $theme, string $dir, Steps $steps): void
    {
        $backup = is_file("{$dir}/upgrade-backup") ? trim((string) file_get_contents("{$dir}/upgrade-backup")) : '';
        if ($backup !== '' && !str_starts_with($backup, '/')) {
            $backup = "{$theme}/{$backup}"; // older updates wrote it relative to the theme
        }
        // The theme's files and vendor/ go back together, as they came (the backup's format is
        // the same in every version: a manifest and the files).
        $restored = false;
        if ($backup !== '') {
            try {
                Upgrader::restore(new Theme($theme), $backup);
                $restored = true;
            } catch (Throwable $e) {
                $steps->detail('upgrade backup not restored here (' . $e->getMessage() . '): after the swap with upgrade --restore');
            }
        }
        Swap::back($theme, $dir, deferred: true);
        $switched = $steps->time();
        $steps->detail(($restored ? "upgrade's changes put back ({$backup}), then at once: " : '') . "vendor/ back as before the update (" . (is_link("{$theme}/vendor") ? 'vendor → ' . readlink("{$theme}/vendor") . ', one rename' : "{$dir}/vendor.old renamed back") . ") at {$switched}; composer files and the Vite manifest and stamp ← {$dir}/before/");
        if ($backup !== '' && !$restored) {
            $restore = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'upgrade', "--restore={$backup}"], $theme, 300);
            $restore !== null && $restore['code'] === 0 ? $steps->detail('upgrade\'s changes put back') : $steps->failed('upgrade --restore', $restore);
        }
        $ai = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'ai:update'], $theme, 300);
        if ($ai === null || $ai['code'] !== 0) {
            $steps->failed('ai:update (not fatal)', $ai);
        }
    }

    /**
     * The new Gaffer's `upgrade --plan`, run from the staging copy (its vendor/, links to the
     * theme's files): the changes to write at the swap, [] for none, null when there is no usable
     * plan (an older Gaffer without --plan, a failure, the theme changed meanwhile).
     *
     * @return list<Change>|null
     */
    private static function plan_upgrade(string $theme, string $root, string $dir, Steps $steps): ?array
    {
        $file = "{$dir}/upgrade-plan.json";
        $boot = '$root = $argv[1]; array_splice($argv, 1, 1); $_SERVER["argv"] = $argv; $_SERVER["argc"] = count($argv); require "{$root}/vendor/autoload.php"; exit(Gaffer\Console\Console::boot($root));';
        $run = $steps->run([PHP_BINARY, '-r', $boot, '--', $root, 'upgrade', "--plan={$file}"], $root, 1200);
        self::upgrade_lines($run['stdout'] ?? '', $steps);
        if ($run === null || $run['code'] !== 0 || !is_file($file)) {
            $steps->detail('No plan from the new Gaffer (' . self::last_line($run) . '): upgrade --write runs after the swap instead.');

            return null;
        }
        $changes = Upgrader::read_plan(new Theme($theme), $file);
        if ($changes === null) {
            $steps->detail("{$file} doesn't fit the theme any more (a file changed meanwhile?): upgrade --write runs after the swap instead.");

            return null;
        }
        $steps->detail($changes === [] ? 'Nothing to upgrade.' : count($changes) . ' files to write at the swap.');

        return $changes;
    }

    /** The lines of upgrade's output worth logging: rule ids, changed files, by-hand items. */
    private static function upgrade_lines(string $text, Steps $steps): void
    {
        foreach (array_filter(explode("\n", $text), static fn(string $l): bool => (bool) preg_match('/^(\d{4}-\d\d-\d\d-\S+:|\+\+\+ b\/|  (new|delete) |  By hand:)/', $l)) as $line) {
            $steps->detail(trim($line));
        }
    }

    /** @return array{errors: int, warnings: int}|null doctor --wp's counts, its errors named; null without a report */
    private static function doctor(string $theme, Steps $steps): ?array
    {
        $run = $steps->run([PHP_BINARY, "{$theme}/gaffer", 'doctor', '--wp', '--json'], $theme, 1800);
        $json = json_decode($run['stdout'] ?? '', true);
        if (!is_array($json) || !is_int($json['errors'] ?? null)) {
            $steps->failed('doctor --wp', $run);

            return null;
        }
        $steps->detail("{$json['errors']} errors, " . (int) ($json['warnings'] ?? 0) . ' warnings (' . ($run['seconds'] ?? '?') . ' s)');
        foreach ((array) ($json['findings'] ?? []) as $finding) {
            if (is_array($finding) && ($finding['level'] ?? null) === 'error') {
                $steps->detail('  error [' . ($finding['check'] ?? '?') . '] ' . ($finding['file'] ?? '') . (isset($finding['line']) ? ":{$finding['line']}" : '') . '  ' . ($finding['message'] ?? ''));
            }
        }

        return ['errors' => $json['errors'], 'warnings' => (int) ($json['warnings'] ?? 0)];
    }

    /** The theme's own build with its package manager: bun.lock → bun, package-lock.json → npm. */
    private static function build(string $theme, Steps $steps): string
    {
        $command = match (true) {
            is_file("{$theme}/bun.lock") || is_file("{$theme}/bun.lockb") => self::on_path('bun') ? ['bun', 'run', 'build'] : ['npx', '-y', 'bun@1', 'run', 'build'],
            is_file("{$theme}/package-lock.json") => ['npm', 'run', 'build'],
            default => null,
        };
        if ($command === null) {
            $steps->detail('skipped: no bun.lock or package-lock.json');

            return 'skipped';
        }
        $run = $steps->run($command, $theme, 1200);
        if ($run === null || $run['code'] !== 0) {
            $steps->failed(implode(' ', $command), $run);

            return 'failed';
        }
        $steps->detail("ok ({$run['seconds']} s)");

        return 'ok';
    }

    /** Whether a program is on PATH (without starting it: a missing one makes proc_open warn). */
    private static function on_path(string $program): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_executable("{$dir}/{$program}")) {
                return true;
            }
        }

        return false;
    }

    /** @param array{stdout: string, stderr: string}|null $run */
    private static function last_line(?array $run): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", ($run['stdout'] ?? '') . "\n" . ($run['stderr'] ?? '')))));

        return $lines === [] ? '(no output)' : (string) end($lines);
    }

    /**
     * Packages whose version changed between the theme's composer.lock and the staged one.
     *
     * @return array<string, string> name => "old → new"
     */
    private static function package_changes(string $theme, string $root): array
    {
        $versions = static function (string $file): array {
            $lock = json_decode((string) @file_get_contents($file), true);
            $out = [];
            foreach ((array) ($lock['packages'] ?? []) as $p) {
                if (is_array($p) && is_string($p['name'] ?? null)) {
                    $ref = $p['source']['reference'] ?? $p['dist']['reference'] ?? null;
                    $version = (string) ($p['version'] ?? '?');
                    $out[$p['name']] = $version . (is_string($ref) && str_contains($version, 'dev') ? '@' . substr($ref, 0, 7) : '');
                }
            }

            return $out;
        };
        $old = $versions("{$theme}/composer.lock");
        $new = $versions("{$root}/composer.lock");
        $changes = [];
        foreach ($new + $old as $name => $_) {
            if (($old[$name] ?? null) !== ($new[$name] ?? null)) {
                $changes[$name] = ($old[$name] ?? '(new)') . ' → ' . ($new[$name] ?? '(removed)');
            }
        }
        ksort($changes);

        return $changes;
    }

    /** Whether --to looks like a constraint for one package (no spaces, operators or a second package). */
    public static function constraint(string $to): bool
    {
        return (bool) preg_match('/^(?:[\^~]?\d+(?:\.\d+){0,2}|\d+(?:\.\d+)?\.x-dev|dev-[\w.\/-]+)$/', $to);
    }

    /** Gaffer's reference in a composer.lock (7 characters), or its version. */
    private static function reference(string $dir): ?string
    {
        $lock = json_decode((string) @file_get_contents("{$dir}/composer.lock"), true);
        foreach ((array) ($lock['packages'] ?? []) as $package) {
            if (is_array($package) && ($package['name'] ?? null) === 'onstage2426/gaffer') {
                $reference = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;

                return is_string($reference) ? substr($reference, 0, 7) : (is_string($package['version'] ?? null) ? $package['version'] : null);
            }
        }

        return null;
    }

    private static function latest(string $base): ?string
    {
        $dirs = array_map(basename(...), glob("{$base}/2*", GLOB_ONLYDIR) ?: []);
        rsort($dirs);

        return $dirs[0] ?? null;
    }

    /**
     * The last KEEP updates stay (their vendor.old or vendor.{id}/ is the rollback); older update
     * folders and the vendor.{id}/ folders nothing needs any more go.
     *
     * @return list<string> the vendor.{id}/ folders removed
     */
    private static function prune(string $theme, string $base): array
    {
        $dirs = glob("{$base}/2*", GLOB_ONLYDIR) ?: [];
        rsort($dirs);
        foreach (array_slice($dirs, self::KEEP) as $old) {
            ChildProcess::run(['rm', '-rf', $old], null, 300);
        }

        return Swap::prune_targets($theme, array_slice($dirs, 0, self::KEEP));
    }
}
