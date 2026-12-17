<?php

declare(strict_types=1);

namespace Gaffer\Console\Render;

use Gaffer\Console\Commands\RenderDiff;

use Gaffer\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * A saved render of pages (render:snapshot) to compare against later (render:diff):
 * storage/snapshots/{name}.json, never committed (it's site content).
 *
 * @phpstan-type Page array{http: int, redirect: ?string, error: ?string, html: string, noisy?: list<int>}
 */
final class Snapshot
{
    /** The file's format: one without it (before 2026-11-15) or of a newer one is refused. */
    public const int FORMAT = 1;

    public readonly Visitor $visitor;

    /**
     * @param array<string, Page> $pages by URL path
     * @param Visitor|null $visitor who rendered it: render:diff renders the same way
     */
    public function __construct(
        public readonly string $name,
        public readonly string $source,
        public readonly string $created,
        public readonly array $pages,
        ?Visitor $visitor = null,
        /** The ignore list (RenderDiff::fingerprint()) the pages' `noisy` lines were numbered with; '' without them. */
        public readonly string $noise_ignore = '',
        /** The theme folder WordPress rendered with (get_stylesheet()); null when not known (--from, older snapshots). */
        public readonly ?string $theme = null,
    ) {
        $this->visitor = $visitor ?? Visitor::anonymous();
    }

    public static function file(string $name): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            throw new InvalidArgumentException("\"{$name}\" is not a snapshot name (letters, digits, - and _)");
        }

        return Storage::theme_dir('snapshots') . "/{$name}.json";
    }

    public function save(): string
    {
        $file = self::file($this->name);
        $json = json_encode(['format' => self::FORMAT, 'source' => $this->source, 'created' => $this->created, 'visitor' => $this->visitor->to_array(), 'noise_ignore' => $this->noise_ignore, 'theme' => $this->theme, 'pages' => $this->pages], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || file_put_contents($file, $json) === false) {
            throw new RuntimeException("Could not write {$file}");
        }

        return $file;
    }

    public static function load(string $name): self
    {
        $file = self::file($name);
        if (!is_file($file)) {
            throw new RuntimeException("No snapshot \"{$name}\": make one with php gaffer render:snapshot {$name}");
        }
        return self::read($name, (string) file_get_contents($file));
    }

    /**
     * A snapshot from its file's contents.
     *
     * @throws RuntimeException on anything but a snapshot of this format
     */
    public static function read(string $name, string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || !is_array($data['pages'] ?? null)) {
            throw new RuntimeException("Snapshot \"{$name}\" isn't a snapshot Gaffer can read: take it again with php gaffer render:snapshot {$name}");
        }
        $format = $data['format'] ?? null;
        if (!is_int($format)) {
            throw new RuntimeException("Snapshot \"{$name}\" was taken by an older Gaffer (no format): take it again with php gaffer render:snapshot {$name} (before changing the code, or with --from)");
        }
        if ($format > self::FORMAT) {
            throw new RuntimeException("Snapshot \"{$name}\" has format {$format}, from a newer Gaffer (this one reads " . self::FORMAT . "): update Gaffer, or take it again with php gaffer render:snapshot {$name}");
        }

        $pages = [];
        $noise_ignore = is_string($data['noise_ignore'] ?? null) ? $data['noise_ignore'] : '';
        foreach ($data['pages'] as $path => $page) {
            $pages[(string) $path] = [
                'http' => (int) ($page['http'] ?? 0),
                'redirect' => is_string($page['redirect'] ?? null) ? $page['redirect'] : null,
                'error' => is_string($page['error'] ?? null) ? $page['error'] : null,
                'html' => (string) ($page['html'] ?? ''),
                ...(is_array($page['noisy'] ?? null) ? ['noisy' => array_values(array_filter($page['noisy'], is_int(...)))] : []),
            ];
            // A snapshot of 2026-11-29 kept the extra takes themselves (`again`): their noisy lines,
            // numbered with today's ignore list.
            if (is_array($page['again'] ?? null) && $pages[(string) $path]['html'] !== '') {
                $ignore = RenderDiff::ignore_list();
                $first = RenderDiff::lines_of($pages[(string) $path]['html'], null, $ignore);
                $noisy = [];
                foreach (array_filter($page['again'], is_string(...)) as $again) {
                    $noisy += HtmlDiff::noisy($first, RenderDiff::lines_of($again, null, $ignore));
                }
                $pages[(string) $path]['noisy'] = array_keys($noisy);
                $noise_ignore = RenderDiff::fingerprint($ignore);
            }
        }

        $visitor = Visitor::from_array(is_array($data['visitor'] ?? null) ? $data['visitor'] : []);

        return new self($name, (string) ($data['source'] ?? ''), (string) ($data['created'] ?? ''), $pages, $visitor, $noise_ignore, is_string($data['theme'] ?? null) ? $data['theme'] : null);
    }

    /**
     * The theme folder the renders ran with: the first result that says (render:page results).
     *
     * @param array<string, array<string, mixed>|string> $results
     */
    public static function theme_of(array $results): ?string
    {
        foreach ($results as $result) {
            if (is_array($result) && is_string($result['theme'] ?? null) && $result['theme'] !== '') {
                return $result['theme'];
            }
        }

        return null;
    }

    /**
     * This snapshot as if rendered with another theme folder: its pages' `/themes/{old}/` paths
     * (assets, ajax URLs, font preloads) read `/themes/{new}/`, so a copy of the theme next to the
     * one snapshotted (a conversion) isn't one change on every page. Lines stay as many, so the
     * noisy lines' numbers still apply.
     */
    public function with_theme(string $theme): self
    {
        if ($this->theme === null || $this->theme === $theme) {
            return $this;
        }
        $pages = $this->pages;
        foreach ($pages as $path => $page) {
            $pages[$path]['html'] = str_replace("/themes/{$this->theme}/", "/themes/{$theme}/", $page['html']);
        }

        return new self($this->name, $this->source, $this->created, $pages, $this->visitor, $this->noise_ignore, $theme);
    }

    /**
     * A page from a render result (Renderer::render() with html), or from why it has none.
     *
     * @param array{status: string, error: ?string, redirect: ?string, http: int, file?: ?string, line?: ?int, html?: string}|string $result
     * @return Page
     */
    public static function page(array|string $result): array
    {
        if (is_string($result)) {
            return ['http' => 0, 'redirect' => null, 'error' => $result, 'html' => ''];
        }

        // Where it failed belongs to the error: a broken staged template (--views) is named.
        $error = $result['error'];
        $file = $result['file'] ?? null;
        if ($error !== null && $file !== null && $file !== '') {
            $line = $result['line'] ?? null;
            $error .= " ({$file}" . ($line !== null ? ":{$line}" : '') . ')';
        }

        return ['http' => $result['http'], 'redirect' => $result['redirect'], 'error' => $error, 'html' => $result['html'] ?? ''];
    }

    /**
     * Another take of these pages (same code, right after) marks the lines that differ from the
     * first take as noisy (render:diff leaves out changes on them). $first: the first take's lines
     * per path, filled as needed; returns the paths whose take differed.
     *
     * @param array<string, Page> $pages
     * @param array<string, Page> $take
     * @param list<string> $ignore
     * @param array<string, list<string>> $first
     * @param-out array<string, Page> $pages
     * @return list<string>
     */
    public static function mark_noise(array &$pages, array $take, array $ignore, array &$first): array
    {
        $differed = [];
        foreach ($take as $path => $page) {
            $html = $page['html'];
            if (!isset($pages[$path]) || $pages[$path]['error'] !== null || $html === '' || $html === $pages[$path]['html']) {
                continue;
            }
            $first[$path] ??= RenderDiff::lines_of($pages[$path]['html'], null, $ignore);
            $noisy = array_fill_keys($pages[$path]['noisy'] ?? [], true) + HtmlDiff::noisy($first[$path], RenderDiff::lines_of($html, null, $ignore));
            ksort($noisy);
            $pages[$path]['noisy'] = array_keys($noisy);
            $differed[] = $path;
        }

        return $differed;
    }

    /**
     * Where most pages redirect to, when they do (more than half of three or more pages, to one
     * URL apart from its query): a login, maintenance or geo plugin answering instead of the
     * site, which would make every comparison empty. Null when the pages are the site's own.
     *
     * @param array<string, array{http: int, redirect: ?string, error: ?string, html: string}> $pages
     */
    public static function redirected(array $pages): ?string
    {
        $targets = array_count_values(array_map(static fn(array $page): string => (string) strtok((string) $page['redirect'], '?'),
            array_filter($pages, static fn(array $page): bool => is_string($page['redirect']) && $page['redirect'] !== '')));
        arsort($targets);
        $target = array_key_first($targets);

        return $target !== null && count($pages) >= 3 && $targets[$target] * 2 > count($pages) ? $target : null;
    }
}
