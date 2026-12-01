<?php

declare(strict_types=1);

namespace Gaffer;

/**
 * Gaffer's part of a site report (API.md, "Report"): a report plugin that applies the
 * `village_report` filter gets Gaffer's version, its plugins' versions, the admin bar's health
 * lines and whether the lock is on. Gaffer never answers a report itself.
 *
 * @internal
 */
final class ReportPart
{
    public static function register(): void
    {
        \add_filter('village_report', self::add(...));
    }

    /**
     * @param mixed $report
     * @return mixed
     */
    private static function add(mixed $report): mixed
    {
        if (!is_array($report)) {
            return $report;
        }
        $states = AdminBar::states();
        $report['gaffer'] = ['version' => Gaffer::version()];
        $report['plugins'] = ['gaffer-search' => self::plugin_version('gaffer-search/gaffer-search.php')];
        $report['health'] = ['color' => AdminBar::worst(array_values($states))['color'], 'lines' => $states];
        if (is_array($report['site'] ?? null)) {
            $report['site']['locked'] = Lock::password() !== null;
        }

        return $report;
    }

    /** An active plugin's version (its header), or null when it isn't active. */
    private static function plugin_version(string $file): ?string
    {
        $active = in_array($file, (array) \get_option('active_plugins', []), true)
            || (\is_multisite() && isset(((array) \get_site_option('active_sitewide_plugins', []))[$file]));
        $path = WP_PLUGIN_DIR . '/' . $file;
        if (!$active || !is_file($path)) {
            return null;
        }
        $version = (string) (\get_file_data($path, ['version' => 'Version'])['version'] ?? '');

        return $version !== '' ? $version : null;
    }
}
