<?php

declare(strict_types=1);

namespace Gaffer\Console\Checks;

use Closure;
use Gaffer\Acf;
use Gaffer\BlockFields;
use Gaffer\FieldGroups;
use Gaffer\Console\Render\HtmlProblems;
use Gaffer\Console\Report;
use Gaffer\Console\ThemeFiles;
use Gaffer\Console\WordPress;
use Gaffer\Forms\FormTemplates;
use Gaffer\Forms\GravityForm;
use Gaffer\Mcp\Mcp;
use Gaffer\Mcp\Tool;
use Gaffer\Config;
use Gaffer\Lock;
use Gaffer\Paths;
use Gaffer\Search\Cards;
use Gaffer\Search\Engine as SearchEngine;
use Gaffer\Search\Health;
use Gaffer\Search\Indexes;
use Gaffer\View;
use Gaffer\Types\Image;
use RuntimeException;
use WP_Block_Type_Registry;

/**
 * What WordPress actually has: registered blocks, block names and ACF field keys
 * used in content, ACF JSON vs database, ACF field types, WooCommerce template
 * names, form templates vs Gravity Forms, menu locations, the MCP server.
 * Needs WordPress loaded, as the site that runs this theme (WordPress::wrong_site()).
 */
final class WordPressCheck implements Check
{
    #[\Override]
    public function run(Report $report): void
    {
        $this->lock($report);
        $this->blocks($report);
        $this->acf_sync($report);
        $this->acf_orphans($report);
        $this->acf_database_only($report);
        $this->storage_before($report);
        $this->gaffer_before($report);
        $this->field_types($report);
        $this->field_groups($report);
        $this->woocommerce_templates($report);
        $this->forms($report);
        $this->search($report);
        $this->yoast($report);
        $this->menus($report);
        $this->image_sizes($report);
        $this->mcp($report);
    }

    /**
     * A locked site says so (the lock must go at launch), and its front page must be the form for a
     * visitor: a page cache in front (WP Rocket's files, nginx, Cloudflare) can still serve pages it
     * kept from before the lock.
     */
    private function lock(Report $report): void
    {
        if (Lock::password() === null) {
            return;
        }
        $report->info('wp', 'The site is locked (GAFFER_LOCK in wp-config.php): visitors get a password form, nothing is indexed or page-cached', null, null,
            'Remove the constant at launch. Gaffer\'s own renders and HTTP checks get past it.');
        $response = \wp_remote_get(\home_url('/'), ['timeout' => 20, 'redirection' => 0, 'sslverify' => false, 'cookies' => [], 'gaffer_as_visitor' => true]);
        if (!\is_wp_error($response) && \wp_remote_retrieve_response_code($response) === 200 && !str_contains(\wp_remote_retrieve_body($response), 'gaffer_lock_password')) {
            $report->error('wp', 'The site is locked, but a visitor without the password gets the front page', null, null,
                'A page cache serves what it kept from before the lock: purge it (WP Rocket: `wp eval \'rocket_clean_domain();\'`; also a server or CDN cache).');
        }
    }

    /**
     * The front page a logged-out visitor gets over HTTP (a page cache's copy, which doctor's
     * renders skip) loads only assets the build has: a page cached before the last build links
     * stylesheets and scripts that are gone, and shows unstyled. doctor runs it after the renders:
     * a real page request runs the site's WP-cron, which may start an update (maintenance mode).
     */
    public function served_assets(Report $report): void
    {
        $theme = WordPress::staged_from() ?? basename(Paths::base()); // a staged copy: live's page links live's build
        $public = dirname(Paths::base()) . "/{$theme}/public";
        $response = \wp_remote_get(\home_url('/'), ['timeout' => 20, 'redirection' => 3, 'sslverify' => false, 'cookies' => []]);
        if (\is_wp_error($response) || \wp_remote_retrieve_response_code($response) !== 200) {
            $report->info('wp', 'The front page wasn\'t fetched over HTTP (' . (\is_wp_error($response) ? $response->get_error_message() : 'HTTP ' . \wp_remote_retrieve_response_code($response)) . '), so its cached copy\'s assets weren\'t checked');
            return;
        }
        $prefix = \content_url("themes/{$theme}/public");
        $missing = array_values(array_filter(HtmlProblems::assets(\wp_remote_retrieve_body($response), $prefix), static fn(string $asset): bool => !is_file("{$public}/{$asset}")));
        if ($missing !== []) {
            $report->error('wp', 'The front page visitors get loads assets the build no longer has: a page cache serves a copy from before the last build', null, null,
                'public/' . implode(', public/', array_slice($missing, 0, 3)) . '. Clear the page cache (WP Rocket: Clear and preload cache) after every build you deploy.');
        }
    }

    /**
     * A srcset only offers registered sizes up to max_srcset_image_width, plus the original when
     * it fits under that: with WordPress's 1536 and 2048 sizes removed, a large original's widest
     * candidate can be 1024px, blurry on wide or high-density screens (and in cropped boxes).
     */
    private function image_sizes(Report $report): void
    {
        $original = 4000; // a large upload
        $cap = (int) \apply_filters('max_srcset_image_width', 2048, [$original, $original]);
        $widths = array_filter(
            array_map(static fn(array $size): int => (int) ($size['width'] ?? 0), \wp_get_registered_image_subsizes()),
            static fn(int $width): bool => $width > 0 && $width <= $cap,
        );
        $widest = $widths === [] ? 0 : max($widths);
        if ($widest < 1536) {
            $report->warning('wp', "srcset candidates for large uploads stop at {$widest}px wide (registered image sizes up to max_srcset_image_width {$cap}px)", null, null,
                "Keep WordPress's 1536x1536 and 2048x2048 sizes, or register a wide size; raising max_srcset_image_width only helps originals up to that width.");
        }
    }

    /**
     * Gaffer's MCP server answers an agent's start command with every tool (catches
     * MCP Adapter updates that break it, and WP-CLI missing from the PATH).
     */
    private function mcp(Report $report): void
    {
        if (!Mcp::enabled()) {
            return;
        }
        $expected = array_map(static fn(Tool $tool): string => "gaffer-{$tool->name()}", Mcp::tools());
        if (Mcp::wp_on_path() === null) {
            // Not a broken server: this process can't start it (WP-CLI elsewhere, e.g. on the host, not in the container).
            $report->warning('mcp', 'WP-CLI (`wp`) isn\'t on the PATH here, so the MCP server "gaffer" wasn\'t checked', null, null,
                'Agents start it with `wp mcp-adapter serve --server=gaffer`: run doctor --wp where they run (the host), or install WP-CLI here.');
            return;
        }

        try {
            $served = Mcp::served_tools();
        } catch (RuntimeException $e) {
            $memory = (bool) preg_match('/Allowed memory size|critical error|kritieke fout/i', $e->getMessage());
            // Warnings, never errors: MCP is experimental and the server is a third-party plugin's.
            $report->warning('mcp', 'The MCP server "gaffer" doesn\'t start', null, null, $e->getMessage() . "\nAgents get no gaffer tools. " . ($memory
                ? 'A fatal error while WordPress loaded, most often memory: raise memory_limit in the CLI\'s php.ini (or WP_MAX_MEMORY_LIMIT, which `php gaffer ai:update` writes into .mcp.json\'s command), then `php gaffer ai:update`.'
                : 'Check that `wp` runs from the theme directory; after an MCP Adapter update, check its changelog for create_server() changes.'));
            return;
        }

        $missing = array_diff($expected, $served);
        if ($missing !== []) {
            $report->warning('mcp', 'The MCP server "gaffer" lacks some of its tools', null, null,
                'Missing: ' . implode(', ', $missing) . '; served: ' . (implode(', ', $served) ?: 'nothing') . '. Run the start command from .mcp.json by hand and look at stderr; abilities may have failed to register.');
            return;
        }
        $report->info('mcp', 'MCP server "gaffer" serves its ' . count($expected) . ' tools'
            . (\wp_get_environment_type() === 'production' ? ' on production (ai.mcp_production: turn it off after the migration)' : ''));
    }

    /** Post statuses no visitor sees until someone publishes the post. */
    private const array UNPUBLISHED = ['draft', 'pending', 'auto-draft'];

    /** @param list<string> $items "a, b, c and 4 more" */
    private static function listed(array $items, int $shown = 10): string
    {
        $more = count($items) - $shown;

        return implode(', ', array_slice($items, 0, $shown)) . ($more > 0 ? " and {$more} more" : '');
    }

    private function blocks(Report $report): void
    {
        $registry = WP_Block_Type_Registry::get_instance();

        foreach (BlockFields::names() as $dir => $name) {
            if (!$registry->is_registered($name)) {
                $report->error('wp', "Block {$name} is not registered", Paths::blocks() . "/{$dir}/block.json");
            }
        }

        // ACF block names used in content that nothing registers (e.g. after a rename).
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT ID, post_type, post_status, post_content FROM {$wpdb->posts}
             WHERE post_content LIKE '%<!-- wp:acf/%' AND post_type <> 'revision' AND post_status <> 'trash'",
        );

        // Visitors see published, scheduled and private posts (and every post type's own
        // statuses, as WooCommerce's orders): an error there. Drafts and pending posts only once
        // someone publishes them: a warning.
        $orphans = [];
        $visible = [];
        foreach ($rows as $row) {
            preg_match_all('#<!-- wp:(acf/[a-z0-9-]+)#', $row->post_content, $m);
            $unpublished = in_array($row->post_status, self::UNPUBLISHED, true);
            foreach (array_unique($m[1]) as $name) {
                if (!$registry->is_registered($name)) {
                    $orphans[$name][] = "{$row->post_type} {$row->ID}" . ($unpublished ? " ({$row->post_status})" : '');
                    $visible[$name] = ($visible[$name] ?? false) || !$unpublished;
                }
            }
        }
        foreach ($orphans as $name => $posts) {
            $hint = 'In ' . self::listed($posts) . '. Renamed block? php gaffer migrate:rename-block <old> <new>. Removed on purpose? php gaffer migrate:remove-block ' . $name . ' (or delete a draft nobody needs).';
            if ($visible[$name]) {
                $report->error('wp', "Content uses unregistered block {$name}", null, null, $hint);
            } else {
                $report->warning('wp', "Unpublished content uses unregistered block {$name}", null, null, $hint);
            }
        }

        $this->stale_fields($report, $rows);
        $this->empty_blocks($report);
    }

    /**
     * Each theme block on the site as an editor leaves it after inserting it: no field filled
     * in yet, strict variables on. A block that throws there breaks the page it's saved on.
     */
    private function empty_blocks(Report $report): void
    {
        if (!function_exists('acf_prepare_block') || !function_exists('acf_setup_meta')) {
            return;
        }
        $registry = WP_Block_Type_Registry::get_instance();
        View::env()->enableStrictVariables();
        foreach (BlockFields::names() as $dir => $name) {
            if (!$registry->is_registered($name)) {
                continue;
            }
            $id = 'block_gaffer-doctor-' . $dir;
            $block = \acf_prepare_block(['name' => $name, 'id' => $id, 'data' => []]);
            if (!is_array($block) || ($block['render_callback'] ?? null) !== Acf::class . '::render_block') {
                continue; // a block with its own template or callback
            }
            \acf_setup_meta([], $id, true);
            $level = ob_get_level();
            ob_start();
            try {
                Acf::render_block($block, '', false, 0);
            } catch (\Throwable $e) {
                $where = $e instanceof \Twig\Error\Error
                    ? basename((string) $e->getSourceContext()?->getPath()) . ':' . $e->getTemplateLine()
                    : basename($e->getFile()) . ':' . $e->getLine();
                $report->error('wp', "Block {$name} fails with no fields filled in: " . ($e instanceof \Twig\Error\Error ? $e->getRawMessage() : $e->getMessage()) . " ({$where})",
                    Paths::blocks() . "/{$dir}/functions.php", null,
                    'What the page shows when an editor inserts the block and saves it before filling it in: give each field a fallback (|default, {% if %}).');
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
                if (function_exists('acf_reset_meta')) {
                    \acf_reset_meta($id);
                }
            }
        }
    }

    /**
     * Block data whose field keys no ACF field has (a field renamed or removed).
     *
     * @param array<object> $rows
     */
    private function stale_fields(Report $report, array $rows): void
    {
        if (!function_exists('acf_get_field')) {
            return;
        }

        $stale = [];
        $walk = function (array $blocks, string $post) use (&$walk, &$stale): void {
            foreach ($blocks as $block) {
                foreach ($block['attrs']['data'] ?? [] as $name => $key) {
                    if (is_string($name) && str_starts_with($name, '_') && is_string($key) && str_starts_with($key, 'field_') && !acf_get_field($key)) {
                        $stale[$block['blockName']][substr($name, 1)][$post] = true;
                    }
                }
                $walk($block['innerBlocks'] ?? [], $post);
            }
        };
        foreach ($rows as $row) {
            $walk(parse_blocks($row->post_content), "{$row->post_type} {$row->ID}");
        }

        foreach ($stale as $block => $fields) {
            foreach ($fields as $field => $posts) {
                // The posts in the hint: doctor-baseline.json matches messages, and content changes.
                $report->warning('wp', "{$block}: content stores \"{$field}\" for a field that no longer exists", null, null,
                    'In ' . self::listed(array_map(strval(...), array_keys($posts))) . '. Renamed field? php gaffer migrate:rename-field <block> <old> <new>. Removed on purpose? php gaffer migrate:remove-field <block> <field>.');
            }
        }
    }

    private function acf_sync(Report $report): void
    {
        if (!function_exists('acf_get_field_group_post')) {
            return;
        }

        foreach (Paths::acf_json_files('group_*.json') as $file) {
            $json = json_decode((string) file_get_contents($file), true);
            if (!is_array($json) || !isset($json['key'])) {
                continue; // AcfJsonCheck reports invalid files
            }

            $post = acf_get_field_group_post($json['key']);
            if (!$post) {
                $report->warning('wp', "ACF field group \"{$json['title']}\": only in JSON (sync it in ACF → Field Groups)", $file);
                continue;
            }
            // By content, not by timestamp: ACF's own sync leaves the database newer than an identical JSON file.
            $database = self::database_group($json['key']);
            if ($database !== null && self::normalized($database) == self::normalized($json)) {
                continue;
            }

            $report->warning('wp', "ACF field group \"{$json['title']}\": the JSON and the database differ, " . (
                ($json['modified'] ?? 0) >= strtotime("{$post->post_modified_gmt} UTC")
                    ? 'the JSON is newer (sync it in ACF → Field Groups)'
                    : 'the database is newer (re-save the group in ACF to write the JSON)'
            ), $file);
        }
    }

    /**
     * The database copy of a field group with its fields, read with local JSON
     * switched off the way ACF's own sync does.
     *
     * @return array<string, mixed>|null
     */
    private static function database_group(string $key): ?array
    {
        acf_disable_filter('local');
        try {
            $group = acf_get_field_group($key);
            if (!is_array($group)) {
                return null;
            }
            $group['fields'] = acf_get_fields($group);

            return $group;
        } finally {
            acf_enable_filter('local');
        }
    }

    /**
     * A field group with ACF's defaults filled in and in its export shape, so an
     * older JSON file (without settings a newer ACF added) still equals its
     * database copy.
     *
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private static function normalized(array $group): array
    {
        $fields = static function (array $list) use (&$fields): array {
            return array_map(static function (array $field) use ($fields): array {
                $field = acf_validate_field($field);
                if (is_array($field['sub_fields'] ?? null)) {
                    $field['sub_fields'] = $fields($field['sub_fields']);
                }
                return $field;
            }, $list);
        };
        $group = acf_validate_field_group($group);
        $group['fields'] = $fields(is_array($group['fields'] ?? null) ? $group['fields'] : []);
        $group = acf_prepare_field_group_for_export($group);
        unset($group['modified']);

        return $group;
    }

    /**
     * Every type in blocks/*\/fields.php is a field type ACF has registered (asked at
     * runtime, so new ACF versions and plugin field types need no Gaffer update).
     */
    private function field_types(Report $report): void
    {
        if (!function_exists('acf_get_field_type')) {
            return;
        }

        $check = function (array $fields, string $file) use (&$check, $report): void {
            foreach ($fields as $field) {
                if (!acf_get_field_type((string) $field['type'])) {
                    $report->error('wp', "Unknown ACF field type \"{$field['type']}\" (field \"" . ($field['name'] ?? $field['label'] ?? '?') . '")', $file);
                }
                if (is_array($field['sub_fields'] ?? null)) {
                    $check($field['sub_fields'], $file);
                }
            }
        };
        foreach (glob(Paths::blocks() . '/*/fields.php') ?: [] as $file) {
            try {
                $check(BlockFields::group(basename(dirname($file)))['fields'], $file);
            } catch (\Throwable) {
                continue; // BlocksCheck reports invalid fields.php
            }
        }
        foreach (FieldGroups::targets() as $target => $file) {
            try {
                $check(FieldGroups::group($target)['fields'], $file);
            } catch (\Throwable) {
                continue; // FieldGroupsCheck reports it
            }
        }
    }

    /**
     * Private folders still in the theme's storage/ (private_dir() before 2026-11-23): no longer
     * used since 2026-11-27, so their files (visitors' uploads, migrate backups, logs) are missing
     * from the site until they're moved. The hint moves them to this site's uploads/gaffer/.
     */
    private function storage_before(Report $report): void
    {
        $before = \Gaffer\Storage::before();
        if ($before === []) {
            return;
        }
        $data = Paths::data();
        $moves = array_map(static fn(string $name, string $dir): string => 'mv ' . escapeshellarg($dir) . ' ' . escapeshellarg("{$data}/{$name}"), array_keys($before), $before);
        $report->error('wp', 'Private folders are still in the theme\'s storage/, where Gaffer no longer reads them: ' . implode(', ', array_keys($before)) . ' (they moved to uploads/gaffer/)', null, null,
            'Their files (visitors\' uploads, migrate backups, logs) are missing from the site until they\'re moved. Move them once '
            . (\is_multisite() ? '(on a network: into the main site\'s folder, run with its SITE_URL) ' : '') . 'with: mkdir -p ' . escapeshellarg($data) . ' && ' . implode(' && ', $moves));
    }

    /**
     * Gaffer's own files where it kept them before 2026-11-27 (uploads/gaffer/logs, backups/migrate):
     * Gaffer writes them to uploads/gaffer/gaffer/ now (migrate backups are still read from both).
     */
    private function gaffer_before(Report $report): void
    {
        $before = \Gaffer\Storage::gaffer_before();
        if ($before === []) {
            return;
        }
        $data = Paths::data();
        $dirs = [];
        $moves = [];
        foreach ($before as $file) {
            $from = dirname($file);
            $to = "{$data}/gaffer/" . substr($from, strlen($data) + 1);
            $dirs[$to] = escapeshellarg($to);
            // Backups as one glob; a log by name (the folder may hold the theme's own logs too).
            $moves[str_ends_with($file, '.json') ? $from : $file] = 'mv -n ' . (str_ends_with($file, '.json') ? escapeshellarg($from) . '/*.json' : escapeshellarg($file)) . ' ' . escapeshellarg($to) . '/';
        }
        $report->warning('wp', count($before) . ' of Gaffer\'s own files are in uploads/gaffer/logs or backups/migrate: they moved to uploads/gaffer/gaffer/', null, null,
            'Gaffer writes there now, so the logs would continue in two places (migrate backups are still read from both). Move them once: mkdir -p '
            . implode(' ', $dirs) . ' && ' . implode(' && ', $moves));
    }

    /**
     * What's made in the ACF UI but only in the database, not in acf-json/ (ACF names
     * each file after its key, the post's post_name): not in git, so another checkout or a
     * fresh site doesn't have it.
     */
    private function acf_database_only(Report $report): void
    {
        global $wpdb;

        $kinds = ['acf-field-group' => 'field group', 'acf-post-type' => 'post type', 'acf-taxonomy' => 'taxonomy', 'acf-ui-options-page' => 'options page'];
        $rows = $wpdb->get_results(
            "SELECT post_type, post_name, post_title FROM {$wpdb->posts}
             WHERE post_type IN ('" . implode("', '", array_keys($kinds)) . "') AND post_status IN ('publish', 'acf-disabled') ORDER BY post_type, post_title",
        );
        foreach ($rows as $row) {
            if (Paths::acf_json_files("{$row->post_name}.json") !== []) {
                continue;
            }
            $kind = $kinds[$row->post_type] ?? $row->post_type;
            $code = $row->post_type === 'acf-field-group' ? self::code_target((string) $row->post_name) : null;
            $report->warning('wp', "ACF {$kind} \"{$row->post_title}\" is only in the database, not in acf-json/", null, null, match (true) {
                $code !== null => "Its target defines its fields in code ({$code}): php gaffer migrate:adopt-fields " . (str_starts_with($code, 'blocks/') ? self::block_of($code) : substr($code, strlen('fields/'), -4)) . ', then delete this group in ACF.',
                $row->post_type === 'acf-field-group' => "Move its fields to code (fields/ or a block's fields.php, gaffer-fields skill); until then save it once in ACF so it writes acf-json/{$row->post_name}.json, and commit that.",
                default => "Open it in ACF and save it once: ACF writes acf-json/{$row->post_name}.json; commit that.",
            });
        }
    }

    /**
     * The code file that already defines the fields of this field group's target, if any:
     * "blocks/contentFaq/fields.php" or "fields/post_type/product.php".
     */
    private static function code_target(string $key): ?string
    {
        $group = function_exists('acf_get_field_group') ? acf_get_field_group($key) : false;
        if (!is_array($group)) {
            return null;
        }
        $target = FieldGroups::target_of($group['location'] ?? null);
        if ($target !== null && isset(FieldGroups::targets()[$target])) {
            return "fields/{$target}.php";
        }
        $blocks = array_flip(BlockFields::names());
        foreach (is_array($group['location'] ?? null) ? $group['location'] : [] as $and) {
            foreach (is_array($and) ? $and : [] as $rule) {
                $dir = is_array($rule) && ($rule['param'] ?? null) === 'block' ? ($blocks[$rule['value'] ?? ''] ?? null) : null;
                if ($dir !== null && is_file(Paths::blocks() . "/{$dir}/fields.php")) {
                    return "blocks/{$dir}/fields.php";
                }
            }
        }

        return null;
    }

    /** blocks/contentFaq/fields.php → acf/content-faq */
    private static function block_of(string $file): string
    {
        return (string) (BlockFields::names()[basename(dirname($file))] ?? basename(dirname($file)));
    }

    /**
     * acf-field posts whose group or parent field no longer exists (left behind when a group
     * was deleted outside ACF): invisible in the ACF UI, never loaded, only clutter.
     */
    private function acf_orphans(Report $report): void
    {
        global $wpdb;

        $ids = $wpdb->get_col(
            "SELECT f.ID FROM {$wpdb->posts} f LEFT JOIN {$wpdb->posts} p ON p.ID = f.post_parent
             WHERE f.post_type = 'acf-field' AND (p.ID IS NULL OR p.post_type NOT IN ('acf-field-group', 'acf-field')) ORDER BY f.ID",
        );
        if ($ids !== []) {
            $report->warning('wp', 'ACF field posts belong to a field group or field that no longer exists', null, null,
                count($ids) . ' post(s): ' . implode(', ', $ids) . ". Delete them (wp post delete --force) after checking they're not a group you still need.");
        }
    }

    /**
     * Every fields/ file targets a registered post type, taxonomy or options page, and no
     * stored reference points to a derived key its file no longer has (a field renamed or
     * removed in code: ACF then returns that value unformatted).
     */
    private function field_groups(Report $report): void
    {
        global $wpdb;

        $keys = [];
        $stale_by_target = [];
        foreach (FieldGroups::targets() as $target => $file) {
            [$param, $value] = explode('/', $target, 2);
            $exists = match ($param) {
                'post_type' => post_type_exists($value),
                'taxonomy' => taxonomy_exists($value),
                default => !function_exists('acf_get_options_page') || acf_get_options_page($value) !== false,
            };
            if (!$exists && is_multisite()) {
                // One theme, several sites: a WooCommerce attribute or post type may exist on only some of them.
                $report->warning('wp', 'Targets ' . str_replace('_', ' ', $param) . " \"{$value}\", which isn't registered on this site", $file, null,
                    'Fine when another site of the network has it; check the site that should.');
            } elseif (!$exists) {
                $report->error('wp', 'Targets ' . str_replace('_', ' ', $param) . " \"{$value}\", which isn't registered", $file);
            }
            try {
                $walk = static function (array $fields) use (&$walk, &$keys): void {
                    foreach ($fields as $field) {
                        $keys[$field['key']] = true;
                        $walk(is_array($field['sub_fields'] ?? null) ? $field['sub_fields'] : []);
                    }
                };
                $walk(FieldGroups::group($target)['fields']);
            } catch (\Throwable) {
                continue;
            }

            $like = $wpdb->esc_like(FieldGroups::prefix($target) . '__') . '%';
            $stale = [];
            foreach ([[$wpdb->postmeta, 'meta_key', 'meta_value'], [$wpdb->termmeta, 'meta_key', 'meta_value'], [$wpdb->options, 'option_name', 'option_value']] as [$table, $name, $column]) {
                foreach ($wpdb->get_results($wpdb->prepare(
                    "SELECT {$column} AS k, COUNT(*) AS n FROM {$table} WHERE {$name} LIKE '\\_%%' AND {$column} LIKE %s GROUP BY {$column}",
                    $like,
                )) as $row) {
                    if (!isset($keys[$row->k])) {
                        $stale[$row->k] = ($stale[$row->k] ?? 0) + (int) $row->n;
                    }
                }
            }
            $stale_by_target[$target] = [$file, $stale];
        }

        // After every target's keys are known: a field moved to another target (an options page
        // to another) keeps its stored values under its old key, which adopt-fields repairs.
        foreach ($stale_by_target as $target => [$file, $stale]) {
            foreach ($stale as $key => $count) {
                $path = substr($key, strlen(FieldGroups::prefix($target) . '__'));
                $moved = array_find(array_keys(FieldGroups::targets()), static fn(string $other): bool => $other !== $target && isset($keys[FieldGroups::prefix($other) . '__' . $path]));
                $report->warning('wp', "Stored values point to {$key}, which fields/{$target}.php no longer has", $file, null, $moved !== null
                    ? "{$count} stored value(s). Moved to fields/{$moved}.php? php gaffer migrate:adopt-fields {$moved} points them at its key."
                    : "{$count} stored value(s). Renamed or removed a field? Restore its name, or delete the old values.");
            }
        }

        $this->shared_options($report);
        $this->deleted_targets($report);
    }

    /** The same field name on two options pages that store under one post_id: one stored value (FieldGroupsCheck::shared_options()). */
    private function shared_options(Report $report): void
    {
        $groups = [];
        foreach (array_keys(FieldGroups::targets()) as $target) {
            try {
                $groups[$target] = str_starts_with($target, 'options_page/') ? FieldGroups::group($target)['fields'] : [];
            } catch (\Throwable) {
                continue; // FieldGroupsCheck reports it
            }
        }
        $post_id = static function (string $page): string {
            $settings = function_exists('acf_get_options_page') ? acf_get_options_page($page) : false;
            $id = is_array($settings) && is_scalar($settings['post_id'] ?? null) ? (string) $settings['post_id'] : 'options';

            return $id === 'option' ? 'options' : $id;
        };
        foreach (FieldGroupsCheck::shared_options($groups, $post_id) as $name => $targets) {
            $report->error('acf', "Field \"{$name}\" is on two options pages with the same post_id (" . implode(', ', $targets) . '): they share one stored value',
                FieldGroups::targets()[$targets[1]], null, 'Give one of them another name, or give a page its own post_id (acf_add_options_page([\'post_id\' => …])).');
        }
    }

    /**
     * Stored values of a fields/ target whose file is gone (deleting the file is how a target's
     * fields go): their references hold its derived keys, field_{param}_{value}__{name}.
     */
    private function deleted_targets(Report $report): void
    {
        global $wpdb;

        $files = [];
        foreach (array_keys(FieldGroups::targets()) as $target) {
            $files[FieldGroups::prefix($target)] = true;
        }
        $fields = [];
        foreach ([[$wpdb->postmeta, 'meta_key', 'meta_value'], [$wpdb->termmeta, 'meta_key', 'meta_value'], [$wpdb->options, 'option_name', 'option_value']] as [$table, $name, $column]) {
            foreach ($wpdb->get_results(
                "SELECT SUBSTRING_INDEX({$column}, '__', 2) AS k, COUNT(*) AS n FROM {$table}
                 WHERE {$name} LIKE '\\_%' AND ({$column} LIKE 'field\\_post\\_type\\_%\\_\\_%' OR {$column} LIKE 'field\\_taxonomy\\_%\\_\\_%' OR {$column} LIKE 'field\\_options\\_page\\_%\\_\\_%')
                 GROUP BY k",
            ) as $row) {
                [$prefix, $field] = explode('__', (string) $row->k, 2) + [1 => ''];
                if (!isset($files[$prefix]) && $field !== '') {
                    $fields[$prefix][$field] = ($fields[$prefix][$field] ?? 0) + (int) $row->n;
                }
            }
        }
        foreach ($fields as $prefix => $counts) {
            $id = substr($prefix, strlen('field_'));
            $param = array_find(['post_type', 'taxonomy', 'options_page'], static fn(string $p): bool => str_starts_with($id, "{$p}_"));
            $target = "{$param}/" . substr($id, strlen("{$param}_"));
            $report->warning('wp', "Stored values belong to fields/{$target}.php, which no longer exists", null, null,
                array_sum($counts) . ' stored reference(s), fields: ' . implode(', ', array_keys($counts))
                . ". Delete them per field with php gaffer migrate:remove-field {$target} <field> (dry run first), or restore the file.");
        }
    }

    /**
     * Every file in woocommerce/ overrides a template WooCommerce has (else
     * WooCommerce never loads it by itself, and a renamed or removed template
     * silently stops being overridden), says the @version it mirrors and isn't behind it, and no
     * custom woocommerce.php router.
     */
    private function woocommerce_templates(Report $report): void
    {
        if (!function_exists('WC')) {
            return;
        }

        $dir = Paths::base('woocommerce');
        $files = is_dir($dir) ? array_map(static fn(string $f): string => substr($f, strlen($dir) + 1), ThemeFiles::find(['php'], $dir)) : [];
        $core = WC()->plugin_path() . '/templates/';
        // Besides its template files, WooCommerce's loader looks for per-taxonomy and per-product page templates
        $loader = '/^(?:taxonomy-(?:' . implode('|', array_map(static fn(string $t): string => preg_quote($t, '/'), get_object_taxonomies('product'))) . ')(?:-[^\/]+)?|single-product-[^\/]+)\.php$/';
        foreach (self::unknown_templates($files, static fn(string $relative): bool => is_file($core . $relative) || preg_match($loader, $relative) === 1) as $relative) {
            $report->warning('wp', "woocommerce/{$relative} is not a WooCommerce template: WooCommerce never loads it by itself", "{$dir}/{$relative}", null,
                'Use the name of the WooCommerce template it should replace, or render the view from that template.');
        }

        // Each override says which WooCommerce template it mirrors (@version, as WooCommerce's own
        // status page reads it): a newer one is a change to carry over (markup, hooks, data).
        ['unversioned' => $unversioned, 'outdated' => $outdated] = self::template_versions($files, static fn(string $relative): ?string => self::template_version($core . $relative),
            static fn(string $relative): ?string => self::template_version("{$dir}/{$relative}"));
        foreach ($outdated as ['file' => $relative, 'theme' => $theme, 'core' => $version]) {
            $report->warning('wp', "woocommerce/{$relative} mirrors WooCommerce's template {$theme}; WooCommerce has {$version} now", "{$dir}/{$relative}", null,
                "Compare with WooCommerce's templates/{$relative} (its changes to markup, hooks and the data it passes), carry over what the theme needs, then set @version {$version}.");
        }
        if ($unversioned !== []) {
            $report->warning('wp', count($unversioned) . ' WooCommerce override(s) without @version: ' . implode(', ', array_map(static fn(string $f): string => "woocommerce/{$f}", $unversioned)), $dir, null,
                'Without it nothing says when WooCommerce changes the template underneath (its status page lists them as outdated anyway). Compare each with WooCommerce\'s templates/<same path> and add its " * @version x.y.z" line to the file\'s docblock.');
        }

        if (is_file(Paths::base('woocommerce.php'))) {
            $report->warning('wp', 'woocommerce.php replaces WooCommerce\'s own template choice for every shop page', Paths::base('woocommerce.php'), null,
                'Delete it and use WooCommerce\'s hierarchy: single-product.php, archive-product.php, taxonomy-product_cat.php in woocommerce/.');
        }
    }

    /**
     * The overrides whose WooCommerce template has a newer @version than they say, and those that
     * say none (only where WooCommerce's template has one).
     *
     * @param list<string> $files paths relative to woocommerce/
     * @param Closure(string): ?string $core WooCommerce's template's @version at that path
     * @param Closure(string): ?string $theme the override's @version
     * @return array{unversioned: list<string>, outdated: list<array{file: string, theme: string, core: string}>}
     */
    public static function template_versions(array $files, Closure $core, Closure $theme): array
    {
        $unversioned = [];
        $outdated = [];
        foreach ($files as $file) {
            $current = $core($file);
            if ($current === null) {
                continue;
            }
            $own = $theme($file);
            if ($own === null) {
                $unversioned[] = $file;
            } elseif (version_compare($own, $current, '<')) {
                $outdated[] = ['file' => $file, 'theme' => $own, 'core' => $current];
            }
        }
        sort($unversioned);

        return ['unversioned' => $unversioned, 'outdated' => $outdated];
    }

    /** A template file's @version (the first in its first 8 KB, as WooCommerce reads it), null without one. */
    private static function template_version(string $path): ?string
    {
        $head = is_file($path) ? (string) file_get_contents($path, false, null, 0, 8192) : '';

        return preg_match('/@version\s+([0-9][0-9.]*)/', $head, $m) === 1 ? rtrim($m[1], '.') : null;
    }

    /**
     * @param list<string> $files paths relative to woocommerce/
     * @param Closure(string): bool $exists whether WooCommerce has a template at that path
     * @return list<string>
     */
    public static function unknown_templates(array $files, Closure $exists): array
    {
        return array_values(array_filter($files, static fn(string $file): bool => !$exists($file)));
    }

    /**
     * Each views/forms/{name}.twig has an active Gravity Forms form titled like it,
     * sends only fields the form has, and sends every required one.
     */
    private function forms(Report $report): void
    {
        $templates = FormTemplates::all();
        if ($templates === []) {
            return;
        }
        if (!class_exists('GFAPI')) {
            $report->error('forms', 'views/forms/ has form templates, but Gravity Forms is not active');
            return;
        }

        foreach ($templates as $name => $file) {
            $gravity = GravityForm::find($name);
            if ($gravity === null) {
                $report->error('forms', "No active Gravity Forms form titled like \"{$name}\"", $file, null,
                    'The form\'s title must slug to the template name (php gaffer forms:show).');
                continue;
            }
            $fields = $gravity->fields();
            $sent = FormTemplates::field_names($file);
            foreach (array_diff($sent, array_keys($fields)) as $unknown) {
                $report->error('forms', "Sends \"{$unknown}\", which {$gravity->title()} has no field for", $file, null,
                    'Set it as the Admin Field Label of the field in Gravity Forms, or fix the name.');
            }
            foreach ($fields as $field_name => $field) {
                if ($field->isRequired && !in_array($field_name, $sent, true)) {
                    $report->error('forms', "Doesn't send \"{$field_name}\", which {$gravity->title()} requires", $file);
                }
            }
            foreach ($gravity->unnamed() as $field) {
                $report->warning('forms', "{$gravity->title()}: field \"{$field->label}\" has no Admin Field Label, so the theme can't send it", $file);
            }
            $this->form_files($report, $gravity, $name, $file, $sent);
        }
    }

    /**
     * File Upload fields: from a form that sends multipart, fields[x][] (or the older files[x][])
     * when the field takes several files; files[x] only for File Upload fields.
     *
     * @param list<string> $sent
     */
    private function form_files(Report $report, GravityForm $gravity, string $form, string $file, array $sent): void
    {
        $uploads = array_filter($gravity->fields(), static fn(\GF_Field $f): bool => $f->type === 'fileupload');
        if (array_intersect(array_keys($uploads), $sent) !== [] && !FormTemplates::multipart("forms/{$form}.twig")) {
            $report->error('forms', 'Sends files without multipart, so none arrive', $file, null,
                'Add hx-encoding="multipart/form-data" to the <form>.');
        }
        $several = [...FormTemplates::literal_names($file, 'fields', list: true), ...FormTemplates::literal_names($file, 'files', list: true)];
        foreach ([...FormTemplates::literal_names($file, 'fields'), ...FormTemplates::literal_names($file, 'files')] as $name) {
            if (isset($uploads[$name]) && $uploads[$name]->multipleFiles && !in_array($name, $several, true)) {
                $report->warning('forms', "Sends one file for \"{$name}\", a field that takes several: only one arrives", $file, null,
                    "Name the input fields[{$name}][] and give it multiple.");
            }
        }
        $fields = $gravity->fields();
        foreach (FormTemplates::literal_names($file, 'files') as $name) {
            if (!isset($uploads[$name]) && isset($fields[$name])) {
                $report->error('forms', "Sends \"{$name}\" as files[{$name}], but it isn't a File Upload field in {$gravity->title()}", $file, null,
                    "Send it as fields[{$name}].");
            }
        }
    }

    /**
     * The search as the engine sees it: config/search.php's definitions (the engine's problems()),
     * every index built and from the current definition, and one real card rendered with strict
     * variables, the way the index renders them.
     */
    private function search(Report $report): void
    {
        $indexes = Indexes::all();
        if ($indexes === []) {
            return;
        }
        $file = Paths::base('config/search.php');
        $engine = SearchEngine::find();
        if ($engine === null) {
            $report->error('search', 'config/search.php defines indexes, but the gaffer-search plugin isn\'t active (or doesn\'t speak contract ' . SearchEngine::CONTRACT . ')', $file, null,
                'Activate gaffer-search (or update it); until then search shows nothing.');
            return;
        }
        $definitions = Indexes::definitions($indexes);
        foreach ($engine->problems($definitions) as $problem) {
            // Warnings: the plugin writes this text, and a plugin release mustn't add Gaffer errors.
            $report->warning('search', $problem, $file);
        }
        $this->search_taxonomies($report, $file);
        if ((array) Config::get('search.archive.bounds') !== [] && !$engine->supports('facet_stats')) {
            $report->info('search', 'archive.bounds counts every value of its fields on each archive page', $file, null,
                'An update of gaffer-search (feature facet_stats) asks for only their ranges: a whole shop\'s price bounds in about 3 ms instead of 25.');
        }

        $status = $engine->status();
        if (!$engine->supports('pending_updates')) {
            $report->info('search', 'gaffer-search doesn\'t report content changes its indexes haven\'t taken in', $file, null,
                'An update of gaffer-search (feature pending_updates) does: doctor then warns when WP-cron doesn\'t apply them (a password-protected site).');
        }
        if (!$engine->supports('health_checks')) {
            $report->info('search', 'gaffer-search doesn\'t check its indexes against the database or its folders over HTTP', $file, null,
                'gaffer-search 0.2.0 (feature health_checks) does, daily: doctor then shows content written without WordPress\'s hooks and index files a visitor can download.');
        }
        $this->search_updates($report, $engine, $status, $file);
        foreach ($definitions as $name => $definition) {
            $state = $status[$name] ?? null;
            if ($state === null) {
                $report->error('search', "Index \"{$name}\" isn't defined in the engine", $file, null, 'Its definition has problems (above), or Gaffer didn\'t boot.');
                continue;
            }
            if ($state['error'] !== null) {
                $report->error('search', "Index \"{$name}\": the last build failed: {$state['error']}", $file);
            }
            if (!$state['built'] && $state['building']) {
                $report->info('search', "Index \"{$name}\" isn't built yet (building now)", $file, null, 'Run doctor --wp again when it\'s done.');
                continue;
            }
            if (!$state['built']) {
                $report->error('search', "Index \"{$name}\" isn't built", $file, null, 'It builds itself on the next request (WP-cron); wp gaffer-search rebuild builds it now.');
                continue;
            }
            if ($state['version'] !== $definition['version']) {
                $report->warning('search', "Index \"{$name}\" was built from an older definition or card template", $file, null,
                    ($state['building'] ? 'It is rebuilding now. ' : 'It rebuilds in the background (WP-cron); ') . 'wp gaffer-search rebuild does it now.');
            } else {
                $published = self::published($indexes[$name] ?? []);
                if ($state['documents'] === 0 && $published > 0) {
                    $report->warning('search', "Index \"{$name}\": built and current, but with 0 documents while posts are published", $file, null,
                        "{$published} published. It was built before the content existed (or the content was added without the hooks that index it): wp gaffer-search rebuild.");
                } else {
                    // Said when it's fine too: a check that passes silently reads like one that didn't run.
                    $report->info('search', "Index \"{$name}\": built and current, {$state['documents']} documents", $file);
                }
            }
            $this->search_pending($report, $state, $name, $file);
            $this->search_health($report, $engine, $state, $name, $file);
            $this->search_http($report, $engine, $name, $file);
            $this->search_card($report, $engine, $name);
            $this->search_labels($report, $engine, $name);
        }
    }

    /**
     * Whether the plugin's updater still finds its releases: a failed check looks like "no update"
     * to it, so a site could stay on an old release unnoticed (feature update_checks).
     *
     * @param array<string, array<string, mixed>> $status
     */
    private function search_updates(Report $report, SearchEngine $engine, array $status, string $file): void
    {
        if (!$engine->supports('update_checks')) {
            $report->info('search', 'gaffer-search doesn\'t say whether its updater still finds its releases', $file, null,
                'An update of gaffer-search (feature update_checks) does: a failed check otherwise looks like "no update".');
            return;
        }
        $state = reset($status);
        if (!is_array($state) || !is_int($state['updates_checked'] ?? null)) {
            return;
        }
        $days = intdiv(time() - $state['updates_checked'], 86400);
        $error = is_string($state['update_error'] ?? null) ? " ({$state['update_error']})" : '';
        if ($days >= Health::UPDATE_DAYS) {
            $report->warning('search', "gaffer-search's updater last found its releases {$days} days ago{$error}: this site gets no plugin updates", $file, null,
                'GitHub unreachable from this server, its rate limit for the server\'s IP address, or a moved repository: wp gaffer-search status, and gaffer-search docs/hosting.md, "Plugin updates".');
        } else {
            $report->info('search', "gaffer-search's updater found its releases " . ($days === 0 ? 'today' : "{$days} day(s) ago") . $error, $file);
        }
    }

    /**
     * Yoast SEO keeps each post's title, description and canonical in its own table (indexables)
     * and writes it only on production: on a dev copy, content changed or imported there is shown
     * with the rows Yoast had before (a live database's), silently. Asked from Yoast itself.
     */
    private function yoast(Report $report): void
    {
        if (!function_exists('YoastSEO')) {
            return;
        }
        try {
            $writes = (bool) \YoastSEO()->helpers->indexable->should_index_indexables();
        } catch (\Throwable) {
            return; // another Yoast than this was written for: nothing to say
        }
        if ($writes) {
            return;
        }
        $report->info('wp', 'Yoast SEO doesn\'t update its SEO data on this site (WP_ENVIRONMENT_TYPE is ' . \wp_get_environment_type() . ', not production)', null, null,
            'Titles, descriptions and canonicals of content changed or imported here still come from Yoast\'s older rows (a copied live database has them). '
            . 'Check them in gaffer-render\'s seo; rebuild them with wp eval \'add_filter("Yoast\\WP\\SEO\\should_index_indexables", "__return_true"); '
            . 'WP_CLI::runcommand("yoast index --reindex --skip-confirmation", ["launch" => false]);\' (their URLs are this site\'s: '
            . 'after moving to production, wp yoast index --reindex there).');
    }

    /** Minutes an unapplied content change may wait before doctor calls the updates stuck (they run seconds after a change). */
    private const int PENDING_MINUTES = 5;

    /**
     * Content changes the index hasn't taken in for a while: the update job runs from WP-cron,
     * which a password-protected site (its loopback request is refused) or WP-CLI never runs.
     *
     * @param array{pending: ?int, pending_since: ?int} $state
     */
    private function search_pending(Report $report, array $state, string $index, string $file): void
    {
        $since = $state['pending_since'];
        if ($since === null || $since > time() - self::PENDING_MINUTES * 60) {
            return;
        }
        $report->warning('search', "Index \"{$index}\": content changes wait for the index for more than " . self::PENDING_MINUTES . ' minutes', $file, null,
            "{$state['pending']} change(s), the oldest from " . intdiv(time() - $since, 60) . ' minutes ago: WP-cron doesn\'t run here (HTTP auth or a firewall refuses its loopback request, '
            . 'or DISABLE_WP_CRON without a system cron), so search shows stale results. wp gaffer-search update applies them now; '
            . 'a system cron runs it every minute (gaffer-search docs/hosting.md).');
    }

    /**
     * The engine's daily health check (feature health_checks): documents its sample found
     * different from the database (content written without WordPress's hooks; the engine put them
     * in the update log), and its folders a visitor could fetch files from.
     *
     * @param array{drift: ?int, drift_checked: ?int, served: ?list<string>} $state
     */
    private function search_health(Report $report, SearchEngine $engine, array $state, string $index, string $file): void
    {
        if (!$engine->supports('health_checks')) {
            return;
        }
        if ($state['served'] !== null && $state['served'] !== []) {
            $report->error('search', 'A visitor can download gaffer-search\'s files from ' . implode(', ', $state['served']) . ' (an index holds hidden documents too)', $file, null,
                'The web server ignores the deny .htaccess there (nginx does): block the folders in its config (gaffer-search docs/hosting.md, "Endpoint URLs and config").');
        }
        if ($state['drift_checked'] === null) {
            $report->info('search', "Index \"{$index}\": the engine's daily check of a sample against the database hasn't run yet", $file, null,
                'It\'s a WP-cron job (gaffer_search_health_check): first an hour after the plugin set it up, then daily; wp cron event run --due-now runs it now.');
        } elseif ($state['drift_checked'] < time() - Health::CHECK_DAYS * DAY_IN_SECONDS) {
            $report->warning('search', "Index \"{$index}\": the engine's daily check last ran " . intdiv(time() - $state['drift_checked'], DAY_IN_SECONDS) . ' days ago', $file, null,
                'It\'s a WP-cron job (gaffer_search_health_check), so WP-cron doesn\'t run here any more: with DISABLE_WP_CRON a system cron must run WordPress\'s due jobs (wp cron event run --due-now, or a request to wp-cron.php), and a firewall or HTTP auth can stop its loopback request. '
                . 'Scheduled rebuilds, content updates and WordPress\'s own jobs (scheduled posts and sales) stop with it.');
        } elseif (($state['drift'] ?? 0) > 0) {
            $report->warning('search', "Index \"{$index}\": {$state['drift']} document(s) of the engine's last sample differed from the database", $file, null,
                'Content was written without WordPress\'s hooks (direct SQL, an import that bypasses WordPress, a sync plugin): the index misses such changes until the daily sample or a rebuild finds them. '
                . 'Those were updated; wp gaffer-search verify compares every document. Find what writes that way, or give the index a rebuild schedule.');
        }
    }

    /**
     * One search of the index through the endpoint over HTTP, as the browser does it: what the
     * CLI can't see (PHP refused in the plugins folder, the endpoint not finding its config, a web
     * PHP with another SQLite than the CLI's, two Cache-Control headers).
     */
    private function search_http(Report $report, SearchEngine $engine, string $index, string $file): void
    {
        $endpoint = $engine->endpoint();
        if ($endpoint === '') {
            return;
        }
        $url = \add_query_arg(['token' => rawurlencode($engine->token($index, ['limit' => 1, 'attributes' => ['id']])), 'q' => ''], $endpoint);
        $response = \wp_remote_get($url, ['timeout' => 15, 'redirection' => 0, 'sslverify' => false, 'cookies' => []]);
        if (\is_wp_error($response)) {
            $report->warning('search', "Index \"{$index}\": the endpoint wasn't reached over HTTP ({$response->get_error_message()})", $file, null,
                'So doctor can\'t tell whether the browser\'s searches work: open the site in a browser and search.');
            return;
        }
        $status = (int) \wp_remote_retrieve_response_code($response);
        $body = json_decode(\wp_remote_retrieve_body($response), true);
        $body = is_array($body) ? $body : [];
        if ($status !== 200 || !is_array($body['results'] ?? null)) {
            $code = is_string($body['code'] ?? null) ? $body['code'] : null;
            $hint = match ($code) {
                'config_missing' => 'The endpoint doesn\'t find the config WordPress wrote (another layout: GAFFER_SEARCH_CONFIG_DIR, gaffer-search docs/hosting.md).',
                'invalid_token', 'index_unknown' => 'The endpoint reads an older config than WordPress wrote (OPcache with validate_timestamps=0 keeps it: reload PHP-FPM), or another server\'s.',
                'index_not_built' => 'The web server finds no index file where WordPress built it: the CLI and the web server see other paths (GAFFER_SEARCH_INDEX_DIR the same for both).',
                'search_failed' => 'The web server\'s PHP fails the search: its error log says why (an SQLite older than 3.46 there, while the CLI\'s is newer).',
                null => $status === 403 || $status === 404 ? 'The web server refuses PHP in wp-content/plugins (a security rule or plugin): allow endpoints/search.php.' : 'Not the endpoint\'s answer: something in front of it (a firewall, a maintenance page) answers.',
                default => 'gaffer-search docs/contract.md, "The browser side", lists the codes.',
            };
            $report->error('search', "Index \"{$index}\": the browser's search fails over HTTP (HTTP {$status}" . ($code !== null ? ", {$code}" : '') . ')', $file, null, $hint);
            return;
        }
        $cache = \wp_remote_retrieve_header($response, 'cache-control');
        if (is_array($cache) || str_contains($cache, ',') && substr_count(strtolower($cache), 'max-age') > 1) {
            $report->warning('search', "Index \"{$index}\": the endpoint's answers carry two Cache-Control policies", $file, null,
                'A server rule (Header set, ExpiresByType, a caching plugin\'s rules for PHP) adds its own: exclude endpoints/search.php from it (gaffer-search docs/hosting.md, "Caching").');
        }
        $report->info('search', "Index \"{$index}\": searched through the endpoint over HTTP like a visitor (HTTP 200)", $file);
    }

    /**
     * Values a visitor would see as they are stored: the archive's facets and the fields the
     * index's labels method names, with values the engine has no name for.
     */
    private function search_labels(Report $report, SearchEngine $engine, string $index): void
    {
        $definition = Indexes::get($index) ?? [];
        $labelled = is_callable($definition['labels'] ?? null) ? array_keys((array) ($definition['labels'])()) : [];
        $shown = \Gaffer\Search\Search::archive_index() === $index ? (array) Config::get('search.archive.facets') : [];
        $fields = array_values(array_unique(array_map(strval(...), [...$shown, ...$labelled])));
        if ($fields === []) {
            return;
        }
        $response = $engine->search($index, ['limit' => 1, 'attributes' => ['id'], 'facets' => $fields, 'facet_values' => array_fill_keys($fields, 1000)]);
        foreach ($fields as $field) {
            if (isset($response['facetStats'][$field])) {
                continue; // numbers: shown as numbers
            }
            $names = (array) ($response['labels'][$field] ?? []);
            $missing = array_values(array_filter(array_map(strval(...), array_keys((array) ($response['facets'][$field] ?? []))), static fn(string $value): bool => !isset($names[$value])));
            if ($missing !== []) {
                $report->warning('search', "Index \"{$index}\": field \"{$field}\" has values without a name: visitors would see them as stored", Paths::base('config/search.php'), null,
                    implode(', ', array_slice($missing, 0, 10)) . (count($missing) > 10 ? ', …' : '') . ". Name them in the index's labels method ([Theme\\X::class, 'method'] returning ['{$field}' => ['value' => 'Name']]).");
            }
        }
    }

    /**
     * Product taxonomies with archive pages the archive's index doesn't store: their pages are
     * archives (Search::on_archive()), but nothing locks them to the term, so each shows the
     * whole shop.
     */
    private function search_taxonomies(Report $report, string $file): void
    {
        $index = \Gaffer\Search\Search::archive_index();
        if ($index === null || !function_exists('WC')) {
            return;
        }
        $stored = array_keys((array) (Indexes::get($index)['taxonomies'] ?? []));
        foreach (\get_object_taxonomies('product', 'objects') as $taxonomy) {
            if (!$taxonomy->public || !$taxonomy->publicly_queryable || $taxonomy->rewrite === false || in_array($taxonomy->name, $stored, true)) {
                continue;
            }
            // Unused (WooCommerce's brands on a shop without any): no pages to show.
            $used = \wp_count_terms(['taxonomy' => $taxonomy->name, 'hide_empty' => true]);
            if (is_numeric($used) && (int) $used > 0) {
                $report->warning('search', "Product taxonomy \"{$taxonomy->name}\" has archive pages, but index \"{$index}\" doesn't store it: each of its pages shows the whole shop", $file, null,
                    "Add it to the index's taxonomies ('{$taxonomy->name}' => 'field'), or turn its archives off (an attribute's \"Enable archives\").");
            }
        }
    }

    /**
     * Published posts of what an index holds (products, or its post_types).
     *
     * @param array<mixed> $definition
     */
    private static function published(array $definition): int
    {
        $types = ($definition['type'] ?? null) === 'products' ? ['product'] : array_map(strval(...), (array) ($definition['post_types'] ?? ['post']));
        $count = 0;
        foreach ($types as $type) {
            $count += \post_type_exists($type) ? (int) (\wp_count_posts($type)->publish ?? 0) : 0;
        }

        return $count;
    }

        private function search_card(Report $report, SearchEngine $engine, string $index): void
    {
        $definition = Indexes::get($index) ?? [];
        if (Indexes::templates($definition) === []) {
            return;
        }
        $id = (int) ($engine->search($index, ['limit' => 1, 'attributes' => ['id']])['results'][0]['id'] ?? 0);
        if ($id === 0) {
            return;
        }
        View::env()->enableStrictVariables();
        try {
            $fields = Cards::fields($index, $id);
            if ($fields === []) {
                $report->warning('search', "Index \"{$index}\": no card for its first document", Paths::base('config/search.php'), null, "Document {$id}: Post::from() found no post for it.");
            }
        } catch (\Throwable $e) {
            $report->error('search', "Index \"{$index}\": the card doesn't render for document {$id}: " . ($e instanceof \Twig\Error\Error ? $e->getRawMessage() : $e->getMessage()),
                $e instanceof \Twig\Error\Error ? $e->getSourceContext()?->getPath() : $e->getFile(), $e instanceof \Twig\Error\Error ? $e->getTemplateLine() : $e->getLine());
        }
    }

    private function menus(Report $report): void
    {
        $assigned = get_nav_menu_locations();

        foreach (get_registered_nav_menus() as $location => $label) {
            $menu = $assigned[$location] ?? 0;
            if (!$menu) {
                $report->warning('wp', "Menu location \"{$location}\" ({$label}) has no menu assigned", null, null,
                    'Appearance → Menus → Manage Locations.');
            } elseif (!wp_get_nav_menu_object($menu)) {
                $report->error('wp', "Menu location \"{$location}\" points at menu {$menu}, which doesn't exist");
            }
        }
    }
}
