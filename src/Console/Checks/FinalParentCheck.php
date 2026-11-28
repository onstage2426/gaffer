<?php

declare(strict_types=1);

namespace Gaffer\Console\Checks;

use Gaffer\Console\FinalParents;
use Gaffer\Console\Report;
use Gaffer\Console\ThemeFiles;

/**
 * Theme classes that extend a final Gaffer class or override a final Gaffer method: PHP stops
 * with a fatal error wherever one loads (an ajax request, a page). Read from the source, so the
 * other checks still run (a check that would load one reports that it stopped there).
 */
final class FinalParentCheck implements Check
{
    #[\Override]
    public function run(Report $report): void
    {
        foreach (ThemeFiles::find(['php']) as $file) {
            foreach (FinalParents::in((string) file_get_contents($file)) as $found) {
                $report->error('final', FinalParents::describe($found) . ': PHP stops with a fatal error wherever it loads', $file, $found['line'],
                    'Run `php gaffer upgrade` (a rule may rewrite it), else read vendor/onstage2426/gaffer/CHANGELOG.md for what replaces it: use the class instead of extending it.');
            }
        }
    }
}
