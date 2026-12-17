<?php

declare(strict_types=1);

namespace Gaffer\Console\Commands;

use Gaffer\Config;
use Gaffer\Console\Ajax\Session;
use Gaffer\Console\Command;
use Gaffer\Console\Render\HtmlDiff;
use Gaffer\Console\Render\Renderer;
use Gaffer\Console\Render\Snapshot;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renders a snapshot's pages with the code as it is now and shows what changed,
 * after normalizing (entities decoded, whitespace collapsed, one tag per line). Exit code:
 * 0 the same, 1 different, 2 trouble (no such snapshot, a page that couldn't be rendered).
 */
#[AsCommand('render:diff', 'Render the pages of a render:snapshot again and show what changed')]
final class RenderDiff extends Command
{
    protected bool $wordpress = true;

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'Snapshot name', 'snapshot');
        $this->addOption('select', null, InputOption::VALUE_REQUIRED, 'Compare only the elements matching this CSS selector, e.g. main or ".faq"');
        $this->addOption('ignore', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Remove matches of this regular expression first (repeatable), e.g. \'/data-delay="\d+"/\'. It matches the page as rendered (before --select and normalizing): mind single and double quotes');
        $this->addOption('lines', null, InputOption::VALUE_REQUIRED, 'Lines shown per change', '40');
        $this->addOption('hide-reorders', null, InputOption::VALUE_NONE, 'Hide changes that only reorder lines (random suggestions, equal counts); a page with nothing else counts as the same');
        $this->addOption('show-noise', null, InputOption::VALUE_NONE, 'Also show changes on lines that changed by themselves when the snapshot took each page twice (random ids, timers, random lists); left out by default');
        $this->addOption('views', null, InputOption::VALUE_REQUIRED, 'Render with the templates in this folder before the theme\'s views/ (same names): what staged templates would change, before copying them in');
        $this->addOption('blocks', null, InputOption::VALUE_REQUIRED, 'Render with the block templates in this folder before the theme\'s blocks/ (same names: staged-blocks/hero/hero.twig stands for @block/hero/hero.twig)');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON: the counts and each change with its pages and lines (all of them)');
    }

    /**
     * What changes on every request or build on any site, removed before the theme's own
     * (console.render_ignore) and this run's: Gravity Forms' state tokens and honeypot label,
     * WPML's cookie expiry, asset `ver=` cache busters, the signed search token Gaffer writes, and
     * the content hash in the build's file names (`app-B1x_9aQz.js` → `app-.js`: a new build, a
     * Gaffer JS change, would otherwise change every page; the update's build step says so).
     */
    public const array IGNORE = [
        '/([?&;]ver=)[\w.\-]+/',
        '/data-gaffer-search-token="[^"]*"/',
        '/name=\x27(?:gform_currency|state_\d+)\x27[^>]*value=\x27[^\x27]*\x27|gfield--type-honeypot.*?<\/label>/s',
        '/"expires":"[^"]*"/',
        '~/public/assets/[\w.-]+?-\K[\w-]{8}(?=\.\w+\b)~',
    ];

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $select = $input->getOption('select');
        $ignore = self::ignore_list(array_values(array_map('strval', (array) $input->getOption('ignore'))));
        $json = (bool) $input->getOption('json');
        $max = max(1, (int) $input->getOption('lines'));
        // Trouble (exit 2) is said as JSON too with --json: stdout is always one object.
        $trouble = static function (string $error) use ($output, $json): int {
            $output->writeln($json ? (string) json_encode(['error' => $error], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : "<error>{$error}</error>");
            return self::INVALID;
        };

        try {
            $snapshot = Snapshot::load((string) $input->getArgument('name'));
            HtmlDiff::without('', $ignore); // invalid expressions fail before rendering
            $views = Renderer::views_dir($input->getOption('views'));
            $blocks = Renderer::views_dir($input->getOption('blocks'), '--blocks');
            if ($snapshot->visitor->session !== null && !Session::exists($snapshot->visitor->session)) {
                throw new RuntimeException("The snapshot was rendered as the visitor of session {$snapshot->visitor->session}, which no longer exists: take the snapshot again");
            }
        } catch (RuntimeException | InvalidArgumentException $e) {
            return $trouble($e->getMessage());
        }
        if (!$json) {
            $output->writeln("Comparing with {$snapshot->name} ({$snapshot->source}, {$snapshot->created}): " . count($snapshot->pages) . ' pages...');
        }

        $progress = static function (string $path) use ($output, $json): void {
            if ($output->isVerbose() && !$json) {
                $output->writeln("<comment>rendering</comment> {$path}");
            }
        };
        $renderer = new Renderer(is_string($url = $input->getOption('url')) ? $url : null, $progress, $snapshot->visitor, $views, $blocks);
        $now = $renderer->render(array_keys($snapshot->pages), true);
        self::warn_without_engine($now, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output);
        $theme = Snapshot::theme_of($now);
        if ($theme !== null && $snapshot->theme !== null && $snapshot->theme !== $theme) {
            if (!$json) {
                $output->writeln("<comment>The snapshot was rendered with the theme folder {$snapshot->theme}, this render with {$theme}:</comment> its /themes/{$snapshot->theme}/ paths count as /themes/{$theme}/.");
            }
            $snapshot = $snapshot->with_theme($theme);
        }
        foreach (['the snapshot' => $snapshot->pages, 'this render' => array_map(Snapshot::page(...), $now)] as $side => $pages) {
            $redirected = Snapshot::redirected($pages);
            if ($redirected !== null) {
                ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln("<error>In {$side} most pages redirect to {$redirected}</error> (a login, maintenance or geo plugin?): the comparison says little.");
            }
        }

        // The same change on many pages (a header, a footer) is shown once, with its pages.
        $hide = (bool) $input->getOption('hide-reorders');
        $same = 0;
        $differ = 0;
        $hidden = 0;
        $quiet = 0;
        // The snapshot's noisy lines are numbered in pages normalized as this run does only without
        // --select and with the same ignore list (an older snapshot's extra takes are compared here).
        // With extra --ignore patterns, a page whose lines stay as many (each match within a line)
        // keeps its numbering, so its noise still applies; the pages where it can't are counted.
        $noise = !$input->getOption('show-noise') && $select === null && $snapshot->noise_ignore !== '';
        $numbered = $snapshot->noise_ignore === self::fingerprint($ignore) ? null : self::ignore_list();
        if ($numbered !== null && $snapshot->noise_ignore !== self::fingerprint($numbered)) {
            $noise = false; // numbered with another ignore list (console.render_ignore changed since)
        }
        $unnumbered = 0;
        // A snapshot taken once (--once, as update takes it) has no noise: learn it here instead,
        // only for the pages that differ, from more takes with this code (most pages are the same
        // and cost nothing more).
        $after_noise = !$input->getOption('show-noise') && $select === null && $snapshot->noise_ignore === ''
            ? self::noise_after($snapshot, $now, $ignore, $renderer)
            : [];
        $groups = [];
        foreach ($snapshot->pages as $path => $before) {
            $after = Snapshot::page($now[$path]);
            try {
                $page_noise = $noise && ($numbered === null || self::same_numbering($before['html'], $numbered, $ignore));
                if ($noise && !$page_noise && ($before['noisy'] ?? []) !== []) {
                    $unnumbered++;
                }
                $changes = self::compare($before, $after, is_string($select) ? $select : null, $ignore, $page_noise, $page_quiet, array_fill_keys($after_noise[$path] ?? [], true));
                $quiet += $page_quiet;
            } catch (InvalidArgumentException $e) {
                return $trouble($e->getMessage());
            }
            $shown = 0;
            foreach (HtmlDiff::hunks($changes) as $hunk) {
                $reorder = HtmlDiff::reorder_only($hunk);
                if ($reorder && $hide) {
                    $hidden++;
                    continue;
                }
                $key = implode("\n", array_filter($hunk, static fn(string $line): bool => !str_starts_with($line, '  ')));
                $groups[$key] ??= ['hunk' => $hunk, 'paths' => [], 'reorder' => $reorder];
                $groups[$key]['paths'][$path] = true;
                $shown++;
            }
            $shown > 0 ? $differ++ : $same++;
        }

        uasort($groups, static fn(array $a, array $b): int => count($b['paths']) <=> count($a['paths']));
        // Pages with no render result at all (the process died or hung): the comparison can't say.
        $unrendered = array_filter($now, 'is_string');
        $code = $unrendered !== [] ? self::INVALID : ($differ === 0 ? self::SUCCESS : self::FAILURE);
        if ($json) {
            $output->writeln((string) json_encode([
                'snapshot' => $snapshot->name,
                'same' => $same,
                'different' => $differ,
                'hidden_reorders' => $hidden,
                'quiet' => $quiet,
                'unrendered' => (object) $unrendered,
                'changes' => array_values(array_map(static fn(array $group): array => ['pages' => array_keys($group['paths']), 'reorder_only' => $group['reorder'], 'lines' => $group['hunk']], $groups)),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            return $code;
        }
        foreach ($groups as ['hunk' => $hunk, 'paths' => $paths, 'reorder' => $reorder]) {
            $paths = array_keys($paths);
            $shown = array_slice($paths, 0, 3);
            $more = count($paths) - count($shown);
            $output->writeln('<info>' . implode(', ', $shown) . ($more > 0 ? " and {$more} more" : '') . '</info>' . (count($paths) > 1 ? ' (' . count($paths) . ' pages)' : '')
                . ($reorder ? ' <comment>(reorder only)</comment>' : ''));
            $hunk = HtmlDiff::shorten($hunk);
            if (count($hunk) > $max) {
                $hunk = [...array_slice($hunk, 0, $max), '… ' . (count($hunk) - $max) . ' more lines'];
            }
            foreach ($hunk as $line) {
                $style = match ($line[0] ?? '') {
                    '-' => 'fg=red',
                    '+' => 'fg=green',
                    '!' => 'fg=yellow',
                    default => null,
                };
                $line = OutputFormatter::escape($line);
                $output->writeln($style !== null ? "<{$style}>{$line}</>" : "  {$line}");
            }
        }

        $reorders = count(array_filter($groups, static fn(array $group): bool => $group['reorder']));
        $output->writeln("{$same} the same, {$differ} different" . ($groups !== [] ? ', ' . count($groups) . ' distinct changes' : '')
            . ($reorders > 0 ? " ({$reorders} only reorder lines: --hide-reorders)" : '') . ($hidden > 0 ? ", {$hidden} reorders hidden" : '')
            . ($quiet > 0 ? ", {$quiet} left out where the page changes by itself (--show-noise)" : '') . '.');
        if ($unnumbered > 0) {
            $output->writeln("<comment>On {$unnumbered} page(s) the changes by themselves are shown:</comment> an --ignore pattern there takes whole lines (or spans them), so the snapshot's noisy lines can't be found again. Patterns within one line keep them.");
        }
        if ($unrendered !== []) {
            $output->writeln('<error>' . count($unrendered) . ' page(s) could not be rendered:</error> ' . implode(', ', array_keys($unrendered)) . ' (the reasons are in the changes above)');
        }

        return $code;
    }

    /**
     * Whether a page has as many lines with these ignore patterns as with the ones its noisy
     * lines were numbered with: then line N is the same line in both.
     *
     * @param list<string> $numbered
     * @param list<string> $ignore
     */
    public static function same_numbering(string $html, array $numbered, array $ignore): bool
    {
        return count(self::lines_of($html, null, $numbered)) === count(self::lines_of($html, null, $ignore));
    }

    /**
     * Gaffer's patterns, the theme's (console.render_ignore) and these.
     *
     * @param list<string> $extra
     * @return list<string>
     */
    public static function ignore_list(array $extra = []): array
    {
        return [...self::IGNORE, ...array_values(array_map('strval', (array) (Config::get('console.render_ignore') ?? []))), ...$extra];
    }

    /** @param list<string> $ignore */
    public static function fingerprint(array $ignore): string
    {
        return sha1(implode("\n", $ignore));
    }

    /**
     * A page as the lines render:diff compares: without the ignored matches, only the selected
     * elements, normalized.
     *
     * @param list<string> $ignore
     * @return list<string>
     */
    public static function lines_of(string $html, ?string $select, array $ignore): array
    {
        $html = HtmlDiff::without($html, $ignore);

        return HtmlDiff::lines($select !== null ? implode("\n", HtmlDiff::select_all($html, $select)) : $html);
    }

    /**
     * @param array{http: int, redirect: ?string, error: ?string, html: string, noisy?: list<int>} $before
     * @param array{http: int, redirect: ?string, error: ?string, html: string} $after
     * @param list<string> $ignore
     * @param-out int $quiet changes left out on lines the snapshot's second take changed by itself
     * @param array<int, true> $noisy_new lines of $after that changed by themselves in more takes
     * @return list<string>
     */
    private static function compare(array $before, array $after, ?string $select, array $ignore, bool $noise = true, ?int &$quiet = null, array $noisy_new = []): array
    {
        $quiet = 0;
        $changes = [];
        if ($after['error'] !== null && $after['error'] !== $before['error']) { // the same error as before is no change
            $changes[] = "! now: {$after['error']}";
            $changes[] = '…';
        }
        if ($before['http'] !== $after['http'] || $before['redirect'] !== $after['redirect']) {
            $changes[] = "- HTTP {$before['http']}" . ($before['redirect'] !== null ? " → {$before['redirect']}" : '');
            $changes[] = "+ HTTP {$after['http']}" . ($after['redirect'] !== null ? " → {$after['redirect']}" : '');
            $changes[] = '…';
        }

        $old = self::lines_of($before['html'], $select, $ignore);
        $noisy = $noise ? array_fill_keys($before['noisy'] ?? [], true) : [];
        array_push($changes, ...HtmlDiff::diff($old, self::lines_of($after['html'], $select, $ignore), 2, PHP_INT_MAX, $noisy, $quiet, $noisy_new));

        return $changes;
    }

    /**
     * The lines that change by themselves in this render of the pages that differ from the
     * snapshot: up to three more takes of those pages (the third and fourth only of pages whose
     * takes differed, as render:snapshot does), numbered in this render's lines.
     *
     * @param array<string, array<string, mixed>|string> $now
     * @param list<string> $ignore
     * @return array<string, list<int>>
     */
    private static function noise_after(Snapshot $snapshot, array $now, array $ignore, Renderer $renderer): array
    {
        $pages = [];
        foreach ($snapshot->pages as $path => $before) {
            $after = Snapshot::page($now[$path]);
            if ($after['error'] === null && $after['html'] !== '' && self::lines_of($before['html'], null, $ignore) !== self::lines_of($after['html'], null, $ignore)) {
                $pages[$path] = $after;
            }
        }
        if ($pages === []) {
            return [];
        }
        $take = static fn(array $paths): array => array_map(Snapshot::page(...), $renderer->render($paths, true));
        $first = [];
        $noisy = Snapshot::mark_noise($pages, $take(array_keys($pages)), $ignore, $first);
        for ($i = 0; $i < 2 && $noisy !== []; $i++) {
            Snapshot::mark_noise($pages, $take($noisy), $ignore, $first);
        }

        return array_map(static fn(array $page): array => $page['noisy'] ?? [], $pages);
    }

    /**
     * Pages rendered without the search engine this process has (Renderer::without_engine()):
     * said before the diff, which would otherwise show them as "products can't be shown".
     *
     * @param array<string, array<string, mixed>|string> $results
     */
    public static function warn_without_engine(array $results, OutputInterface $output): void
    {
        $blind = Renderer::without_engine($results);
        if ($blind !== []) {
            $output->writeln('<error>' . count($blind) . ' pages rendered without the gaffer-search plugin this process sees (it is active only here, not for the site): activate it for the site; it does nothing for a theme without config/search.php.</error>');
        }
    }
}
