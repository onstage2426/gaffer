<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Config;
use Gaffer\Console\Checks\AjaxCheck;
use Gaffer\Console\Checks\GlobalClassesCheck;
use Gaffer\Console\Checks\AppCheck;
use Gaffer\Console\Checks\AssetsCheck;
use Gaffer\Acf;
use Gaffer\BlockFields;
use Gaffer\Console\Checks\BlocksCheck;
use Gaffer\Console\Checks\AcfJsonCheck;
use Gaffer\Console\Checks\Check;
use Gaffer\Console\Checks\FieldGroupsCheck;
use Gaffer\Console\Checks\FinalParentCheck;
use Gaffer\Console\Checks\ConfigCheck;
use Gaffer\Console\Checks\ReservedCheck;
use Gaffer\Console\Checks\GuidelinesCheck;
use Gaffer\Console\Checks\IncCheck;
use Gaffer\Console\Checks\MarkupCheck;
use Gaffer\Console\Checks\RenderCheck;
use Gaffer\Console\Checks\SearchCheck;
use Gaffer\Console\Checks\SourceCheck;
use Gaffer\Console\Checks\TemplateGlobalsCheck;
use Gaffer\Console\Checks\TagsCheck;
use Gaffer\Console\Checks\TemplatesCheck;
use Gaffer\Console\Checks\TexturizeCheck;
use Gaffer\Console\Checks\WordPressCheck;
use Gaffer\Console\Env;
use Gaffer\Console\FinalParentLoaded;
use Gaffer\Console\FinalParents;
use Gaffer\Console\Report;
use Gaffer\Console\Templates;
use Gaffer\Console\ThemeFiles;
use Gaffer\Console\WordPress;
use Gaffer\Gaffer;
use Gaffer\Paths;
use Gaffer\View;
use Gaffer\Vite;
use Symfony\Component\Console\Output\BufferedOutput;

final class ChecksTest extends TestCase
{
    private string $theme;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->theme = sys_get_temp_dir() . '/gaffer-checks-' . bin2hex(random_bytes(4));
        mkdir("{$this->theme}/blocks/contentFaq", 0755, true);
        mkdir("{$this->theme}/config", 0755, true);
        Paths::set_base($this->theme);
        Config::load("{$this->theme}/config");
    }

    #[\Override]
    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->theme));
    }

    public function test_composer_must_autoload_app_as_theme(): void
    {
        file_put_contents("{$this->theme}/composer.json", '{"autoload": {"psr-4": {"Theme\\\\Types\\\\": "app/Types"}}}');
        self::assertStringContainsString('doesn\'t autoload', $this->messages(new ConfigCheck()));

        file_put_contents("{$this->theme}/composer.json", '{"autoload": {"psr-4": {"Theme\\\\": "app/"}}}');
        self::assertStringNotContainsString('autoload', $this->messages(new ConfigCheck()));

        file_put_contents("{$this->theme}/config/ai.php", '<?php return [];');
        self::assertStringContainsString('doesn\'t run ai:update', $this->messages(new ConfigCheck()));
        file_put_contents("{$this->theme}/composer.json", '{"autoload": {"psr-4": {"Theme\\\\": "app/"}}, "scripts": {"post-update-cmd": ["@php gaffer ai:update --ansi"]}}');
        self::assertStringNotContainsString('ai:update', $this->messages(new ConfigCheck()));
    }

    public function test_fields_functions_php_never_reads_are_reported(): void
    {
        file_put_contents("{$this->theme}/blocks/contentFaq/block.json", '{"name": "acf/content-faq", "description": "FAQ.", "acf": {"renderTemplate": "functions.php"}}');
        file_put_contents("{$this->theme}/blocks/contentFaq/contentFaq.twig", '');
        file_put_contents("{$this->theme}/blocks/contentFaq/fields.php", "<?php return [
            ['label' => 'Velden', 'type' => 'tab'],
            ['name' => 'titel', 'type' => 'text'],
            ['name' => 'subtitel', 'type' => 'text'],
            ['name' => 'vragen', 'type' => 'repeater', 'sub_fields' => [['name' => 'vraag', 'type' => 'text'], ['name' => 'bron', 'type' => 'text']]],
        ];");
        file_put_contents("{$this->theme}/blocks/contentFaq/functions.php", "<?php\nif (is_admin()) { return; }\n"
            . "View::render('x', ['title' => get_field('titel'), 'q' => array_map(fn(\$r) => \$r[\"vraag\"], Acf::field_array(\"vragen\"))]);\n");

        $messages = $this->messages(new BlocksCheck());

        self::assertStringContainsString('Field "subtitel" is never read', $messages);
        self::assertStringContainsString('Field "bron" is never read', $messages);
        self::assertStringNotContainsString('"titel"', $messages);
        self::assertStringNotContainsString('"vraag"', $messages);
        self::assertStringNotContainsString('"vragen"', $messages);
    }

    public function test_blocks_need_only_what_gaffer_cant_derive(): void
    {
        file_put_contents("{$this->theme}/blocks/contentFaq/block.json", '{"title": "FAQ", "description": "FAQ."}');
        file_put_contents("{$this->theme}/blocks/contentFaq/contentFaq.twig", '');
        file_put_contents("{$this->theme}/blocks/contentFaq/functions.php", "<?php\nView::render('x', []);\n");
        self::assertSame('', $this->messages(new BlocksCheck()));
        self::assertSame(['contentFaq' => 'acf/content-faq'], BlockFields::names());

        // The block's own ACF settings aren't Gaffer's.
        file_put_contents("{$this->theme}/blocks/contentFaq/block.json", '{"title": "FAQ", "description": "FAQ.", "acf": {"mode": "preview"}}');
        self::assertSame('', $this->messages(new BlocksCheck()));

        // What Gaffer sets itself, still written: one warning for the whole theme.
        file_put_contents("{$this->theme}/blocks/contentFaq/block.json", '{"name": "acf/content-faq", "description": "FAQ.", "acf": {"blockVersion": 3, "renderTemplate": "functions.php"}}');
        file_put_contents("{$this->theme}/blocks/contentFaq/functions.php", "<?php\nif (is_admin()) {\n    return;\n}\nView::render('x', []);\n");
        $messages = $this->messages(new BlocksCheck());
        self::assertStringContainsString('1 block still writes what Gaffer sets', $messages);
        self::assertStringNotContainsString('Name is', $messages);

        // A name that isn't the folder's stays an error (it's in post content).
        file_put_contents("{$this->theme}/blocks/contentFaq/block.json", '{"name": "acf/faq", "description": "FAQ.", "acf": {"blockVersion": 2}}');
        $messages = $this->messages(new BlocksCheck());
        self::assertStringContainsString('Name is "acf/faq", expected "acf/content-faq"', $messages);
        self::assertStringContainsString('acf.blockVersion is not 3', $messages);
    }

    public function test_block_folders_make_clean_names(): void
    {
        foreach (['heroHome' => true, 'hero-home' => true, 'slider-top10' => true, 'herohome' => true, 'FAQBlock' => false, 'sliderUSPs' => false, 'hero_home' => false, 'Hero-Home' => false, 'hero-' => false] as $folder => $clean) {
            $dir = "{$this->theme}/blocks/{$folder}";
            mkdir($dir);
            file_put_contents("{$dir}/block.json", '{"title": "X", "description": "X."}');
            file_put_contents("{$dir}/{$folder}.twig", '');
            file_put_contents("{$dir}/functions.php", "<?php\nView::render('x', []);\n");
            $messages = $this->messages(new BlocksCheck());
            if ($clean) {
                self::assertStringNotContainsString('make a clean block name', $messages, $folder);
            } else {
                self::assertStringContainsString("Folder \"{$folder}\" doesn't make a clean block name", $messages);
            }
            array_map(unlink(...), glob("{$dir}/*") ?: []);
            rmdir($dir);
        }
    }

    public function test_block_metadata_fills_in_what_block_json_leaves_out(): void
    {
        $metadata = Acf::block_metadata(['file' => "{$this->theme}/blocks/contentFaq/block.json", 'title' => 'FAQ']);
        self::assertSame('acf/content-faq', $metadata['name']);
        self::assertSame(['blockVersion' => 3, 'renderCallback' => Acf::class . '::render_block'], $metadata['acf']);

        // An older block.json says it itself: the same result.
        $metadata = Acf::block_metadata(['file' => 'x/blocks/contentFaq/block.json', 'name' => 'acf/content-faq', 'acf' => ['blockVersion' => 3, 'renderTemplate' => 'functions.php']]);
        self::assertSame(['blockVersion' => 3, 'renderCallback' => Acf::class . '::render_block'], $metadata['acf']);

        // Its own template is left alone.
        $metadata = Acf::block_metadata(['file' => 'x/blocks/contentFaq/block.json', 'acf' => ['renderTemplate' => 'other.php']]);
        self::assertSame(['renderTemplate' => 'other.php', 'blockVersion' => 3], $metadata['acf']);
    }

    public function test_field_groups_in_code(): void
    {
        mkdir("{$this->theme}/fields/options_page", 0755, true);
        mkdir("{$this->theme}/fields/user", 0755, true);
        mkdir("{$this->theme}/inc", 0755, true);
        file_put_contents("{$this->theme}/fields/options_page/algemeen.php", "<?php return [['name' => 'team', 'type' => 'text'], ['name' => 'telefoon', 'type' => 'text']];");
        file_put_contents("{$this->theme}/fields/options_page/footer.php", "<?php return [['name' => 'team', 'type' => 'text']];");
        file_put_contents("{$this->theme}/inc/x.php", "<?php\nget_field('team', 'option');\n");

        $messages = $this->messages(new FieldGroupsCheck());

        self::assertStringContainsString("fields/user/ isn't an ACF location", $messages);
        self::assertStringNotContainsString('two options pages', $messages); // WordPressCheck's: only ACF knows each page's post_id
        self::assertStringContainsString('Field "telefoon" is never read', $messages);
        self::assertStringNotContainsString('Field "team" is never read', $messages);

        file_put_contents("{$this->theme}/fields/options_page/footer.php", "<?php return [['name' => 'thumbnail_id', 'type' => 'image']];");
        self::assertStringNotContainsString('"thumbnail_id" is never read', $this->messages(new FieldGroupsCheck())); // Term::thumbnail() reads it
    }

    public function test_conditional_logic_on_a_field_that_does_not_exist(): void
    {
        $fields = [
            ['key' => 'field_a', 'name' => 'aan', 'type' => 'true_false'],
            ['key' => 'field_b', 'name' => 'tekst', 'type' => 'text', 'conditional_logic' => [[['field' => 'field_a', 'operator' => '==', 'value' => '1']]]],
            ['key' => 'field_c', 'name' => 'uit', 'type' => 'text', 'conditional_logic' => [[['field' => 'field_weg', 'operator' => '==', 'value' => 'dit veld is uit geschakeld']]]],
            ['key' => 'field_d', 'name' => 'rijen', 'type' => 'repeater', 'conditional_logic' => 0, 'sub_fields' => [
                ['key' => 'field_e', 'name' => 'x', 'type' => 'text', 'conditional_logic' => [[['field' => 'field_zzz', 'operator' => '!=empty']]]],
            ]],
        ];

        self::assertSame(['uit', 'x'], AcfJsonCheck::dead_conditions($fields));
    }

    public function test_ui_field_groups_are_code_now(): void
    {
        mkdir("{$this->theme}/acf-json", 0755, true);
        mkdir("{$this->theme}/fields/post_type", 0755, true);
        file_put_contents("{$this->theme}/fields/post_type/review.php", "<?php return [['name' => 'score', 'type' => 'number']];");
        $group = static fn(string $title, string $param, string $value): string => (string) json_encode(['key' => 'group_' . md5($title), 'title' => $title, 'fields' => [],
            'location' => [[['param' => $param, 'operator' => '==', 'value' => $value]]]]);
        file_put_contents("{$this->theme}/acf-json/group_a.json", $group('Review: Info', 'post_type', 'review'));
        file_put_contents("{$this->theme}/acf-json/group_b.json", $group('Tax: pa_kleur', 'taxonomy', 'pa_kleur'));
        file_put_contents("{$this->theme}/acf-json/post_type_c.json", '{"key": "post_type_c", "title": "Reviews", "post_type": "review"}');

        $findings = $this->findings(new AcfJsonCheck());

        file_put_contents("{$this->theme}/acf-json/group_d.json", (string) json_encode(['key' => 'group_d', 'title' => 'Merk en categorie', 'fields' => [],
            'location' => [[['param' => 'taxonomy', 'operator' => '==', 'value' => 'product_cat']], [['param' => 'taxonomy', 'operator' => '==', 'value' => 'pa_merk']]]]));
        $findings = $this->findings(new AcfJsonCheck());
        self::assertStringContainsString('"Merk en categorie" (taxonomy == product_cat or taxonomy == pa_merk)', (string) end($findings)['hint']);
        array_pop($findings);

        self::assertSame(['error', 'warning'], array_column($findings, 'level'));
        self::assertStringContainsString('targets post_type/review, which defines its fields in fields/post_type/review.php', $findings[0]['message']);
        self::assertStringContainsString('"Tax: pa_kleur" is made in the ACF UI', $findings[1]['message']);
    }


    public function test_inner_blocks_are_reported(): void
    {
        file_put_contents("{$this->theme}/blocks/contentFaq/block.json", '{"name": "acf/content-faq", "description": "FAQ.", "acf": {"renderTemplate": "functions.php"}}');
        file_put_contents("{$this->theme}/blocks/contentFaq/functions.php", "<?php\nif (is_admin()) { return; }\n");
        file_put_contents("{$this->theme}/blocks/contentFaq/contentFaq.twig", '<div><InnerBlocks /></div>');

        self::assertStringContainsString('Uses <InnerBlocks>', $this->messages(new BlocksCheck()));
    }

    public function test_templates_missing_unused_and_not_isolated(): void
    {
        mkdir("{$this->theme}/views/components", 0755, true);
        file_put_contents("{$this->theme}/views/components/card.twig", '{{ post }}');
        file_put_contents("{$this->theme}/views/components/old.twig", 'unused');
        file_put_contents("{$this->theme}/views/page.twig", "{{ include('components/card.twig', { post: post }, with_context = false) }}\n{{ include('components/card.twig') }}\n{{ include('components/gone.twig', {}, with_context = false) }}");
        file_put_contents("{$this->theme}/views/footer.twig", 'footer');
        file_put_contents("{$this->theme}/page.php", "<?php View::render('page.twig', []);\nView::render(\"missing.twig\");\nView::render(\n    'footer.twig',\n    ['a' => 1],\n);\n");
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $messages = $this->messages(new TemplatesCheck());

        self::assertStringContainsString("Renders missing.twig, which doesn't exist", $messages);
        self::assertStringContainsString("include() loads components/gone.twig, which doesn't exist", $messages);
        self::assertSame(1, substr_count($messages, 'passes all of this template'));
        self::assertSame(1, substr_count($messages, 'Nothing renders or includes this template')); // old.twig, not the multi-line footer.twig
    }

    public function test_t_needs_a_text_domain(): void
    {
        mkdir("{$this->theme}/views", 0755, true);
        file_put_contents("{$this->theme}/views/page.twig", "<p>\n{{ 'Lees meer'|t }}</p>");
        file_put_contents("{$this->theme}/page.php", "<?php View::render('page.twig', []);");
        file_put_contents("{$this->theme}/style.css", "/*\nTheme Name: X\n*/");
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $found = array_map(static fn(array $f): string => basename((string) $f['file']) . ":{$f['line']} {$f['level']}", array_filter(
            $this->findings(new TemplatesCheck()),
            static fn(array $f): bool => str_contains($f['message'], 'Text Domain'),
        ));
        self::assertSame(['page.twig:2 error'], array_values($found));

        file_put_contents("{$this->theme}/style.css", "/*\nTheme Name: X\nText Domain: x\n*/");
        self::assertStringNotContainsString('Text Domain', $this->messages(new TemplatesCheck()));
    }

    public function test_nested_forms_and_meta_in_templates(): void
    {
        mkdir("{$this->theme}/views/components", 0755, true);
        file_put_contents("{$this->theme}/views/components/card.twig", "{{ term.meta('tint') }}\n{{ include('components/add-to-cart.twig', {}, with_context = false) }}");
        file_put_contents("{$this->theme}/views/components/add-to-cart.twig", '<form method="post"></form>');
        file_put_contents("{$this->theme}/views/components/fields.twig", "{# the fields; the caller writes the <form> tag #}<input name=\"x\">");
        file_put_contents("{$this->theme}/views/contact.twig", "<form>\n{{ include('components/fields.twig', {}, with_context = false) }}\n</form>");
        file_put_contents("{$this->theme}/contact.php", "<?php View::render('contact.twig', []);");
        file_put_contents("{$this->theme}/views/archive.twig", "<form>\n{{ include('components/card.twig', {}, with_context = false) }}\n</form>\n{{ include('components/card.twig', {}, with_context = false) }}");
        file_put_contents("{$this->theme}/archive.php", "<?php View::render('archive.twig', []);");
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $found = array_map(static fn(array $f): string => basename((string) $f['file']) . ":{$f['line']} {$f['message']}", $this->findings(new TemplatesCheck()));
        sort($found);
        self::assertSame([
            'archive.twig:2 Includes components/card.twig inside a <form>, and it includes components/add-to-cart.twig, which has a <form> itself',
            'card.twig:1 Calls meta(): the template reads a field by name',
        ], $found);
    }

    public function test_a_gt_inside_an_attribute(): void
    {
        $source = <<<'TWIG'
            <div class="[&>svg]:size-8">
            <p x-show="count > 0" class='a>b'>{{ a > b ? 'x' : 'y' }}</p>
            {% if a > b %}<span class="{{ x > 1 ? 'a' : 'b' }}">{# > #}</span>{% endif %}
            <!-- <i class="a>b"> -->
            <script>if (a > b) { el.innerHTML = '<b class="c">x</b>' }</script>
            <a href="/x">></a>
            TWIG;

        self::assertSame([1, 2], TexturizeCheck::lines($source));
    }

    public function test_texturize_checks_only_what_blocks_render(): void
    {
        mkdir("{$this->theme}/views/components", 0755, true);
        file_put_contents("{$this->theme}/blocks/contentFaq/contentFaq.twig", "{{ include('components/icon.twig', {}, with_context = false) }}");
        file_put_contents("{$this->theme}/blocks/contentFaq/functions.php", "<?php View::render('components/card.twig', []);\n");
        file_put_contents("{$this->theme}/views/components/icon.twig", '<i class="[&>svg]:size-8"></i>');
        file_put_contents("{$this->theme}/views/components/card.twig", "\n<p class=\"a>b\"></p>");
        file_put_contents("{$this->theme}/views/footer.twig", '<i class="[&>svg]:size-8"></i>'); // not post content
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $findings = $this->findings(new TexturizeCheck());

        self::assertSame([['card.twig', 2], ['icon.twig', 1]], array_map(static fn(array $f): array => [basename((string) $f['file']), $f['line']], $findings));
    }

    public function test_html_in_php_outside_the_shell(): void
    {
        file_put_contents("{$this->theme}/header.php", "<?php ?>\n<html><body>");
        file_put_contents("{$this->theme}/page.php", "<?php\n// a <div> in a comment is fine\n\$x = 1;\necho '<div class=\"a\">';\n\$y = <<<HTML\n    <p>x</p>\nHTML;\n\$z = 'a < b';\n");

        $findings = $this->findings(new MarkupCheck());

        self::assertSame('HTML in PHP', $findings[0]['message']); // stable for doctor-baseline.json
        self::assertSame(4, $findings[0]['line']);
        self::assertStringStartsWith('On line 4, 6.', $findings[0]['hint']);
    }

    public function test_a_preg_pattern_is_not_html(): void
    {
        file_put_contents("{$this->theme}/page.php", "<?php\npreg_match_all('#<h2\\b[^>]*>(.*?)</h2>#s', \$html, \$m);\n\\preg_replace( \"/<p>/\", '', \$html);\n\$tag = '<h2>';\n");

        $findings = $this->findings(new MarkupCheck());

        self::assertCount(1, $findings);
        self::assertSame(4, $findings[0]['line']); // the replacement '' and the patterns aren't markup; '<h2>' is
    }

    public function test_a_css_comment_in_inline_output_is_not_html(): void
    {
        mkdir("{$this->theme}/woocommerce/emails", 0755, true);
        file_put_contents("{$this->theme}/woocommerce/emails/email-styles.php", "<?php defined('ABSPATH') || exit; ?>\n/* each <br> keeps its height */\np { margin: 0; }\n");
        self::assertSame([], $this->findings(new MarkupCheck()));

        file_put_contents("{$this->theme}/woocommerce/emails/email-styles.php", "<?php ?>\n/* x */ <style>p {}</style>\n");
        self::assertCount(1, $this->findings(new MarkupCheck()));
    }

    public function test_raw_and_new_markup_need_a_trust_comment(): void
    {
        mkdir("{$this->theme}/views", 0755, true);
        mkdir("{$this->theme}/inc", 0755, true);
        file_put_contents("{$this->theme}/views/a.twig", implode("\n", [
            '{{ a|raw }}',
            '{{ b }}',
            '{{ c|raw }}{# trusted: WordPress content #}',
            '{# trusted: a Gravity Forms confirmation #}',
            '{{ d|raw }}',
            '{# trusted: #}{{ e|raw }}',
        ]) . "\n");
        file_put_contents("{$this->theme}/inc/x.php", "<?php\n\$c = new \\Twig\\Markup(\$html, 'UTF-8');\n\$d = new MarkupThing();\n// trusted: rendered by Theme\\Search\n\$e = new Markup(\$card, 'UTF-8');\n");

        $found = array_map(static fn(array $f): string => basename((string) $f['file']) . ":{$f['line']} {$f['message']}", $this->findings(new SourceCheck()));
        sort($found);
        self::assertSame(['a.twig:1 |raw without a trust comment', 'a.twig:6 |raw without a trust comment', 'x.php:2 new Markup without a trust comment'], $found);
    }

    public function test_declarations_in_inc(): void
    {
        $code = <<<'PHP'
            <?php
            use function strlen;
            function bs_helper(): void {}
            if (!function_exists('bs_guarded')) { function bs_guarded(): void {} }
            final class Thing {}
            enum Mode {}
            add_action('init', function (): void {});
            add_filter('x', fn(): string => Foo::class);
            $anon = new class {};
            PHP;

        self::assertSame(
            [['function', 'bs_helper()', 3], ['function', 'bs_guarded()', 4], ['class', 'Thing', 5], ['enum', 'Mode', 6]],
            IncCheck::declarations($code),
        );
    }

    public function test_assets_build_missing_stale_and_unknown_entries(): void
    {
        mkdir("{$this->theme}/assets/js", 0755, true);
        file_put_contents("{$this->theme}/assets/js/app.js", '');
        self::reset(Vite::class, 'manifest', null);
        self::assertStringContainsString('No Vite build', $this->messages(new AssetsCheck()));

        mkdir("{$this->theme}/public/.vite", 0755, true);
        file_put_contents("{$this->theme}/public/.vite/manifest.json", '{"assets/js/app.js": {"file": "assets/app-1.js"}}');
        touch("{$this->theme}/public/.vite/manifest.json", time() - 60);
        file_put_contents("{$this->theme}/page.php", "<?php Vite::tags([\n    \"assets/js/app.js\",\n    'assets/js/gone.js',\n]);\n");
        touch("{$this->theme}/assets/js/app.js", time() - 120);
        mkdir("{$this->theme}/assets/img", 0755, true);
        file_put_contents("{$this->theme}/assets/img/new.png", 'x'); // served directly, not built
        self::reset(Vite::class, 'manifest', null);

        $findings = $this->findings(new AssetsCheck());
        self::assertSame(["assets/js/gone.js is not a Vite entry (not in the manifest)"], array_column($findings, 'message'));
        self::assertSame(1, $findings[0]['line']); // where the multi-line call starts

        touch("{$this->theme}/assets/js/app.js");
        $findings = $this->findings(new AssetsCheck());
        self::assertSame('The build is older than its sources', $findings[0]['message']);
        self::assertStringStartsWith('assets/js/app.js changed since.', (string) $findings[0]['hint']);
    }

    public function test_assets_vite_dev_server_leftovers(): void
    {
        mkdir("{$this->theme}/assets/js", 0755, true);
        mkdir("{$this->theme}/public/.vite", 0755, true);
        file_put_contents("{$this->theme}/public/.vite/manifest.json", '{}');
        file_put_contents("{$this->theme}/vite.config.js", "import FullReload from \"vite-plugin-full-reload\";\nimport gaffer from \"./vendor/onstage2426/gaffer/resources/vite.js\";\nexport default { plugins: [gaffer(), FullReload([])],\n    server: { port: 5173 } };");
        file_put_contents("{$this->theme}/package.json", '{"scripts": {"dev": "vite serve", "build": "vite build"}}');
        self::reset(Vite::class, 'manifest', null);
        $warning = array_values(array_filter($this->findings(new AssetsCheck()), static fn(array $f): bool => str_contains($f['message'], 'dev server')))[0];
        self::assertStringContainsString('remove the vite-plugin-full-reload plugin, a server: block, a "dev" script in package.json', (string) $warning['hint']);
    }

    public function test_assets_rollup_options_on_vite_8(): void
    {
        mkdir("{$this->theme}/assets/js", 0755, true);
        mkdir("{$this->theme}/public/.vite", 0755, true);
        file_put_contents("{$this->theme}/public/.vite/manifest.json", '{}');
        self::reset(Vite::class, 'manifest', null);
        mkdir("{$this->theme}/node_modules/vite", 0755, true);
        file_put_contents("{$this->theme}/node_modules/vite/package.json", '{"version": "8.3.1"}');
        file_put_contents("{$this->theme}/vite.config.js", "import gaffer from \"./vendor/onstage2426/gaffer/resources/vite.js\";\nexport default { plugins: [gaffer()], build: { rollupOptions: { input: [] } } };");
        $messages = array_column($this->findings(new AssetsCheck()), 'message');
        self::assertContains('vite.config.js uses build.rollupOptions, which Vite 8 deprecates', $messages);

        file_put_contents("{$this->theme}/vite.config.js", "import gaffer from \"./vendor/onstage2426/gaffer/resources/vite.js\";\nexport default { plugins: [gaffer()], build: { rolldownOptions: { input: [] } } };");
        self::assertNotContains('vite.config.js uses build.rollupOptions, which Vite 8 deprecates', array_column($this->findings(new AssetsCheck()), 'message'));
    }

    public function test_assets_two_lockfiles(): void
    {
        file_put_contents("{$this->theme}/bun.lock", '{}');
        self::assertSame('', $this->messages(new AssetsCheck()));
        file_put_contents("{$this->theme}/package-lock.json", '{}');
        self::assertSame(['Two package managers\' lockfiles: bun.lock, package-lock.json'], array_column($this->findings(new AssetsCheck()), 'message'));
    }

    public function test_camel_case_methods_in_app(): void
    {
        $code = <<<'PHP'
            <?php
            final class X implements \JsonSerializable {
                public function snake_case(): void {}
                public static function relativeLink(): void {}
                private function helperThing(): void {}
                public function __toString(): string { return ''; }
                #[\Override]
                public function jsonSerialize(): mixed { return null; }
                #[\Deprecated] #[\Override] public static function getIterator(): void {}
                public function run(): void { $f = function () {}; }
            }
            PHP;

        self::assertSame([['relativeLink', 4], ['helperThing', 5]], AppCheck::camel_case_methods($code));
    }

    public function test_unknown_config_keys(): void
    {
        file_put_contents("{$this->theme}/config/theme.php", "<?php return ['cahce' => true, 'cache' => false];");
        Config::load("{$this->theme}/config");

        $messages = $this->messages(new ConfigCheck());

        self::assertStringContainsString('Unknown key theme.cahce', $messages);
        self::assertStringNotContainsString('theme.cache ', $messages);
    }

    public function test_config_keys_the_theme_reads(): void
    {
        file_put_contents("{$this->theme}/config/lease.php", "<?php return ['quote' => ['max_cars' => 3], 'note' => null, 'list' => [1, 2]];");
        file_put_contents("{$this->theme}/config/theme.php", "<?php return ['types' => []];");
        Config::load("{$this->theme}/config");
        mkdir("{$this->theme}/app", 0755, true);
        mkdir("{$this->theme}/views", 0755, true);
        file_put_contents("{$this->theme}/app/Cart.php", "<?php\nConfig::get('lease.quote.max_cars');\nConfig::get('lease.quote.max_car');\nConfig::get('lease.note');\nConfig::get(\"lease.{\$x}\");\nConfig::get('theme.cache');\n\$this->config('nope.x');\n");
        file_put_contents("{$this->theme}/views/x.twig", "{{ config('leas.quote') }} {{ config('lease.list.0') }} {{ config('turnstile.site_key') }}");

        $messages = $this->messages(new ConfigCheck());

        self::assertStringContainsString('Reads the config key lease.quote.max_car, which config/lease.php\'s lease.quote doesn\'t have', $messages);
        self::assertContains('Did you mean lease.quote.max_cars?', array_column($this->findings(new ConfigCheck()), 'hint'));
        self::assertStringContainsString('Reads the config key leas.quote, which config/leas.php doesn\'t have', $messages);
        self::assertStringNotContainsString('lease.note', $messages); // set to null: defined
        self::assertStringNotContainsString('theme.cache', $messages); // Gaffer's default
        self::assertStringNotContainsString('nope.x', $messages); // not Config's
        self::assertSame(2, substr_count($messages, 'Reads the config key'));
    }

    public function test_a_themes_product_type_extends_gaffers(): void
    {
        file_put_contents("{$this->theme}/config/theme.php", "<?php return ['types' => ['product' => \\Gaffer\\Types\\Post::class, 'page' => \\Gaffer\\Types\\Post::class]];");
        Config::load("{$this->theme}/config");

        $messages = $this->messages(new ConfigCheck());

        self::assertStringContainsString("theme.types.product: Gaffer\\Types\\Post doesn't extend Gaffer\\Types\\Product", $messages);
        self::assertStringNotContainsString('theme.types.page', $messages);

        file_put_contents("{$this->theme}/config/theme.php", "<?php return ['types' => ['product' => \\Gaffer\\Types\\Product::class]];");
        Config::load("{$this->theme}/config");
        self::assertStringNotContainsString('theme.types', $this->messages(new ConfigCheck()));
    }

    public function test_ajax_names_and_keys_templates_send(): void
    {
        mkdir("{$this->theme}/app/Ajax/CartRemove", 0755, true);
        mkdir("{$this->theme}/views", 0755, true);
        file_put_contents("{$this->theme}/app/Ajax/CartRemove/CartRemove.php", "<?php\nnamespace Theme\\Ajax\\CartRemove;\nfinal class CartRemove extends \\Gaffer\\AjaxAction\n{\n    public function run(string \$cart_item_key, array \$attributes = []): void {}\n}\n");
        require_once "{$this->theme}/app/Ajax/CartRemove/CartRemove.php";
        file_put_contents("{$this->theme}/views/cart.twig", <<<'TWIG'
            <button hx-post="{{ ajax_url('CartRemove') }}" hx-vals='{ "cart_item_key": "{{ item.key }}", "attributes[pa_size]": "xl", "quantty": 1 }'>x</button>
            <button hx-post="{{ ajax_url('CartRemove') }}" hx-vals="{{ { key: item.key }|json_encode }}">x</button>
            <button hx-post="/?wc-ajax=remove_coupon" hx-vals='{ "security": "x" }'>x</button>
            <a hx-get="{{ ajax_url('CartRmove') }}">x</a> <form hx-post="{{ ajax_url('Form') }}"></form>
            TWIG);

        $messages = $this->messages(new AjaxCheck());

        self::assertStringContainsString('hx-vals sends "quantty" to CartRemove, whose run() has no $quantty', $messages);
        self::assertStringNotContainsString('"cart_item_key"', $messages);
        self::assertStringNotContainsString('"attributes"', $messages);
        self::assertStringNotContainsString('security', $messages); // not an ajax action
        self::assertStringContainsString('Calls the ajax action CartRmove, which doesn\'t exist (404)', $messages);
        self::assertContains('Did you mean CartRemove?', array_column($this->findings(new AjaxCheck()), 'hint'));
        self::assertStringNotContainsString('action Form', $messages); // Gaffer's own
    }

    public function test_unqualified_global_classes_in_namespaced_files(): void
    {
        $code = <<<'PHP'
            <?php
            namespace Theme\Cart;
            use Gaffer\Types\Post;
            use WC_Order as Order;
            final class Customer extends WC_Data implements Countable, JsonSerializable
            {
                public function a(): void
                {
                    $c = new WC_Customer(1);
                    $o = new Order(1) instanceof WC_Order;
                    $p = Post::from(1) ?? Helper::x() ?? WC::y() ?? self::z() ?? $this->x::class;
                    try {} catch (Exception|WC_Data_Exception $e) {}
                    $f = function () use ($c) { return new \WC_Customer(); };
                }
            }
            PHP;
        $global = ['WC_Data', 'Countable', 'WC_Customer', 'WC_Order', 'Exception', 'WC_Data_Exception', 'WC', 'Gaffer\Types\Post'];
        $found = GlobalClassesCheck::unqualified($code, static fn(string $c): bool => in_array($c, [...$global, 'Theme\Cart\Helper', 'Theme\Cart\JsonSerializable'], true));

        self::assertSame([
            ['WC_Data', 'Theme\Cart\WC_Data', 5],
            ['Countable', 'Theme\Cart\Countable', 5],
            ['WC_Customer', 'Theme\Cart\WC_Customer', 9],
            ['WC_Order', 'Theme\Cart\WC_Order', 10],
            ['WC', 'Theme\Cart\WC', 11],
            ['Exception', 'Theme\Cart\Exception', 12],
            ['WC_Data_Exception', 'Theme\Cart\WC_Data_Exception', 12],
        ], $found);
        self::assertSame([], GlobalClassesCheck::unqualified("<?php\n\$c = new WC_Customer();\n", static fn(string $c): bool => $c === 'WC_Customer')); // no namespace
    }

    public function test_ajax_urls_only_gaffers_and_not_in_comments(): void
    {
        mkdir("{$this->theme}/app/Support", 0755, true);
        file_put_contents("{$this->theme}/app/Support/Links.php", <<<'PHP'
            <?php
            namespace Theme\Support;
            use Gaffer\Ajax;
            /** Like Ajax::url('Commented'). */
            final class Links
            {
                // Ajax::url('AlsoCommented')
                public static function a(): string { return Ajax::url('Missing1') . \Theme\Support\Ajax::url('Theirs'); }
                public static function b(): string { return \Gaffer\Ajax::url('Missing2'); }
            }
            PHP);
        file_put_contents("{$this->theme}/app/Support/Own.php", "<?php\nnamespace Theme\\Support;\nfinal class Own { public static function a(): string { return Ajax::url('OwnAjax'); } }\n");

        $messages = $this->messages(new AjaxCheck());

        self::assertStringContainsString('action Missing1,', $messages);
        self::assertStringContainsString('action Missing2,', $messages);
        self::assertStringNotContainsString('Commented', $messages);
        self::assertStringNotContainsString('Theirs', $messages);
        self::assertStringNotContainsString('OwnAjax', $messages); // the theme's own Ajax class
        self::assertSame(8, array_values(array_filter($this->findings(new AjaxCheck()), static fn(array $f): bool => str_contains($f['message'], 'Missing1')))[0]['line']);
    }

    public function test_env_file(): void
    {
        file_put_contents("{$this->theme}/.env", "# comment\nSITE_URL=\"https://blueprint.test\"\nEMPTY=\n");
        self::reset(Env::class, 'values', null);

        self::assertSame('https://blueprint.test', Env::get('SITE_URL'));
        self::assertNull(Env::get('EMPTY'));
        self::assertNull(Env::get('MISSING'));
        self::reset(Env::class, 'values', null);
    }

    public function test_env_set_keeps_other_lines(): void
    {
        file_put_contents("{$this->theme}/.env.example", "# Vite\nSITE_URL=\nVITE_PORT=5173\n");
        self::reset(Env::class, 'values', null);

        Env::set('SITE_URL', 'https://example.test/shop/');
        self::assertSame("# Vite\nSITE_URL=https://example.test/shop/\nVITE_PORT=5173\n", file_get_contents("{$this->theme}/.env"));
        self::assertSame('https://example.test/shop/', Env::get('SITE_URL'));

        Env::set('OTHER', 'x');
        self::assertStringEndsWith("VITE_PORT=5173\nOTHER=x\n", (string) file_get_contents("{$this->theme}/.env"));
        self::reset(Env::class, 'values', null);
    }

    public function test_json_decoded_string_parameters(): void
    {
        $action = new class {
            /** @param array<string, string> $attributes */
            public function run(string $variation, string $note = '', array $attributes = []): void {}
        };
        $code = '$selected = json_validate($variation) ? json_decode($variation, true) : []; echo esc_html($note);';

        self::assertSame(['variation'], AjaxCheck::json_strings(new \ReflectionMethod($action, 'run'), $code));
    }

    public function test_unknown_woocommerce_templates(): void
    {
        $known = ['single-product.php', 'archive-product.php', 'notices/success.php'];

        self::assertSame(
            ['archive-product-shop.php', 'notices/succes.php'],
            WordPressCheck::unknown_templates(
                ['single-product.php', 'archive-product-shop.php', 'notices/succes.php', 'archive-product.php'],
                static fn(string $file): bool => in_array($file, $known, true),
            ),
        );
    }

    public function test_woocommerce_overrides_say_the_version_they_mirror(): void
    {
        $core = ['notices/notice.php' => '10.4.0', 'single-product.php' => '1.6.4', 'archive-product.php' => '8.6.0', 'myaccount/form-login.php' => '9.9.0'];
        $theme = ['notices/notice.php' => '8.6.0', 'single-product.php' => '1.6.4', 'myaccount/form-login.php' => '10.0.0'];

        self::assertSame(
            ['unversioned' => ['archive-product.php'], 'outdated' => [['file' => 'notices/notice.php', 'theme' => '8.6.0', 'core' => '10.4.0']]],
            WordPressCheck::template_versions(
                ['single-product.php', 'notices/notice.php', 'archive-product.php', 'myaccount/form-login.php', 'taxonomy-product_cat.php'],
                static fn(string $file): ?string => $core[$file] ?? null,
                static fn(string $file): ?string => $theme[$file] ?? null,
            ),
            'a template WooCommerce has no version for (the taxonomy loader\'s) is no warning',
        );
    }

    public function test_stale_mentions_in_guidelines(): void
    {
        mkdir("{$this->theme}/views/components", 0755, true);
        file_put_contents("{$this->theme}/views/components/hero.twig", '');
        $markdown = 'Uses `components/hero.twig`, `components/gone.twig`, `blocks/x/{name}.twig`, '
            . '`acf/content-faq`, `acf/faq-old`, `Theme\\Gone::make()`, `assets.php`, `views/*.twig`, `wp-content/mu-plugins/gone-x9.php`.';

        self::assertSame(
            ['components/gone.twig', 'acf/faq-old', 'Theme\\Gone::make()', 'wp-content/mu-plugins/gone-x9.php'],
            GuidelinesCheck::missing($markdown, ['acf/content-faq' => 'contentFaq']),
        );
    }

    public function test_a_missing_path_hints_at_the_wordpress_root_for_plugin_files(): void
    {
        mkdir("{$this->theme}/.ai/skills/import", 0755, true);
        file_put_contents("{$this->theme}/.ai/skills/import/SKILL.md", "The plugin's `views/admin.php`; `Theme\\Gone`.\n");

        $hints = array_column($this->findings(new GuidelinesCheck()), 'hint', 'message');

        self::assertStringContainsString('`wp-content/plugins/…`', (string) $hints["Mentions views/admin.php, which doesn't exist"]);
        self::assertArrayHasKey("Mentions Theme\\Gone, which doesn't exist", $hints);
        self::assertStringNotContainsString('wp-content', (string) $hints["Mentions Theme\\Gone, which doesn't exist"]);
    }

    public function test_replaced_gaffer_guidelines_and_skills_are_listed(): void
    {
        mkdir("{$this->theme}/.ai/guidelines/plugins", 0755, true);
        mkdir("{$this->theme}/.ai/skills/gaffer-form", 0755, true);
        file_put_contents("{$this->theme}/.ai/guidelines/views.md", "## Views\n");
        file_put_contents("{$this->theme}/.ai/guidelines/plugins/woocommerce.md", "## WooCommerce\n");
        file_put_contents("{$this->theme}/.ai/guidelines/shop.md", "## Shop\n");
        file_put_contents("{$this->theme}/.ai/skills/gaffer-form/SKILL.md", "---\nname: gaffer-form\n---\n");

        $messages = $this->messages(new GuidelinesCheck());

        self::assertStringContainsString("Replaces Gaffer's views guideline", $messages);
        self::assertStringContainsString("Replaces Gaffer's plugins/woocommerce guideline", $messages);
        self::assertStringContainsString("Replaces Gaffer's gaffer-form skill", $messages);
        self::assertStringNotContainsString('shop', $messages);
    }

    public function test_agents_md_older_than_its_sources(): void
    {
        mkdir("{$this->theme}/.ai/guidelines", 0755, true);
        file_put_contents("{$this->theme}/AGENTS.md", "<!-- gaffer:start -->\n<!-- gaffer:end -->\n");
        file_put_contents("{$this->theme}/.ai/guidelines/site.md", "## Site\n");
        $now = time() + 120; // newer than Gaffer's own resources/ai/ in this clone
        touch("{$this->theme}/.ai/guidelines/site.md", $now - 60);
        touch("{$this->theme}/AGENTS.md", $now);
        self::assertNull(GuidelinesCheck::stale());

        touch("{$this->theme}/.ai/guidelines/site.md", $now + 60);
        self::assertSame('.ai/guidelines/site.md', GuidelinesCheck::stale());
        self::assertStringContainsString('AGENTS.md is older than what it\'s made from', $this->messages(new GuidelinesCheck()));
    }

    public function test_twig_functions_that_look_content_up(): void
    {
        $code = <<<'PHP'
            <?php
            class E {
                #[AsTwigFunction("product")]
                public static function product(int $id): ?Product { return Product::from($id); }
                #[AsTwigFilter("money")]
                public static function money(float $v): string { return number_format($v, 2, ',', '.'); }
                #[\Twig\Attribute\AsTwigFunction("faq")]
                public static function faq(): array { return \get_field('vragen', 'option') ?: []; }
                public static function helper(): mixed { return get_field('x'); }
                #[AsTwigFunction("label")]
                public static function label($product): string { return $product->get_title() . self::from(1); }
            }
            PHP;

        self::assertSame(
            [['product', 'Product::from', 4], ['faq', 'get_field', 8]],
            AppCheck::twig_lookups($code),
        );
    }

    public function test_wordpress_globals_assigned_in_template_files(): void
    {
        $code = <<<'PHP'
            <?php
            global $product;
            $post = Post::current();
            $page = Post::current();
            foreach ($items as $wp_query) {}
            foreach ($items as $i => $posts) {}
            $product ??= null;
            $post->title();
            if ($post == null) {}
            $render = function () use ($x): void { $post = 1; };
            function helper(): void { $post = 2; }
            $html = "{$post}";
            PHP;

        self::assertSame(
            [['post', 3], ['page', 4], ['wp_query', 5], ['posts', 6], ['product', 7]],
            TemplateGlobalsCheck::assignments($code, ['post', 'posts', 'wp_query', 'page']),
        );
    }

    public function test_wordpress_declares_the_template_globals(): void
    {
        $code = <<<'PHP'
            <?php
            class WP_Query {
                public function the_post() { global $post; }
                public function setup_postdata($post) {
                    global $id, $authordata, $page, $pages;
                    if ($x) { $page = 1; }
                    $unrelated = 2;
                }
            }
            PHP;

        self::assertSame(['id', 'authordata', 'page', 'pages'], TemplateGlobalsCheck::declared_globals($code, 'setup_postdata'));
        self::assertSame([], TemplateGlobalsCheck::declared_globals($code, 'missing'));
    }

    public function test_only_template_files_are_checked(): void
    {
        mkdir("{$this->theme}/woocommerce", 0755, true);
        file_put_contents("{$this->theme}/page.php", "<?php\n\$post = 1;\n");
        file_put_contents("{$this->theme}/functions.php", "<?php\n\$post = 1;\n");
        file_put_contents("{$this->theme}/woocommerce/single-product.php", "<?php\nglobal \$product;\n\$product = 1;\n");
        // A WordPress around the theme: its root has wp-load.php and the files declaring the globals.
        mkdir("{$this->theme}/wp-includes");
        file_put_contents("{$this->theme}/wp-load.php", '<?php');
        file_put_contents("{$this->theme}/wp-includes/template.php", "<?php\nfunction load_template() { global \$posts, \$post; }\n");
        file_put_contents("{$this->theme}/wp-includes/class-wp-query.php", "<?php\nclass WP_Query { function setup_postdata() { global \$page; } }\n");
        Paths::set_base($this->theme);

        $messages = $this->messages(new TemplateGlobalsCheck());

        self::assertSame(2, substr_count($messages, 'a WordPress global'));
        self::assertStringContainsString('$product', $messages);
    }

    public function test_the_cli_skips_page_cache_drop_ins(): void
    {
        $before = $GLOBALS['wp_filter'] ?? null;
        WordPress::skip_page_cache();
        $hook = $GLOBALS['wp_filter']['enable_loading_advanced_cache_dropin'][10][0] ?? null;
        $GLOBALS['wp_filter'] = $before;

        self::assertIsCallable($hook['function'] ?? null);
        self::assertFalse(($hook['function'])(true));
    }

    public function test_the_cli_names_the_missing_multisite_site(): void
    {
        $before = $GLOBALS['wp_filter'] ?? null;
        WordPress::fail_on_unknown_site();
        $network = $GLOBALS['wp_filter']['ms_network_not_found'][10][0]['function'] ?? null;
        $site = $GLOBALS['wp_filter']['ms_site_not_found'][10][0]['function'] ?? null;
        $GLOBALS['wp_filter'] = $before;

        self::assertIsCallable($network);
        self::assertIsCallable($site);
        try {
            $site(new \stdClass(), 'localhost', '/');
            self::fail('No exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('no site at localhost/', $e->getMessage());
        }
    }

    public function test_search_archive_keys(): void
    {
        file_put_contents("{$this->theme}/config/search.php", <<<'PHP'
            <?php return [
                'indexes' => ['products' => ['type' => 'products', 'document' => 'nope', 'cards' => ['List' => 'x.twig', 'grid' => 'missing.twig']]],
                'archive' => ['index' => 'products', 'per_page' => 24, 'limits' => [12, 48], 'facet_values' => ['size' => '400'], 'max_docs' => 5000, 'bounds' => 'price',
                    'index_pages' => true, 'seo' => ['index_pages' => 'yes', 'indexable_filters' => ['on_sale' => 'yes'], 'canonical' => true],
                    'urls' => ['base_params' => ['show', 'offset'], 'redirect_params' => 'nope']],
            ];
            PHP);
        Config::load("{$this->theme}/config");

        $messages = $this->messages(new SearchCheck());
        foreach (['document is not callable', 'limits must include per_page (24)', 'facet_values must map', 'seo.index_pages must be', 'seo.indexable_filters must map',
            'urls.base_params can\'t name the archive\'s own param "offset"', 'urls.redirect_params is not callable', 'bounds must be a list', 'cards maps a layout name',
            'cards "grid" "missing.twig" is not a template', 'unknown key "index_pages"', 'unknown key "seo.canonical"', 'stored cards without a rebuild schedule'] as $expected) {
            self::assertStringContainsString($expected, $messages);
        }
        self::assertStringNotContainsString('max_docs', $messages);

        // An empty map is a map: config that builds it from WordPress is empty without it (static doctor).
        file_put_contents("{$this->theme}/config/search.php", "<?php return ['indexes' => ['products' => ['type' => 'products']], 'archive' => ['index' => 'products', 'facet_values' => []]];");
        Config::load("{$this->theme}/config");
        self::assertStringNotContainsString('facet_values must map', $this->messages(new SearchCheck()));
    }

    public function test_archive_sorts_on_fields_the_index_sorts_on(): void
    {
        $definition = ['type' => 'products', 'facets' => ['range'], 'meta' => ['_range' => ['range', 'int'], '_km' => ['range_km', 'int'], 'model' => 'model'], 'sortable' => ['title', 'model']];
        $archive = ['sorts' => ['', 'price:asc', 'range:desc', 'range_km:desc', 'model:asc'], 'default_sort' => ['total_sales:desc', 'title_sort:asc']];

        $found = SearchCheck::unsortable($archive, $definition);

        self::assertSame(['range_km', 'model'], array_keys($found));
        self::assertStringContainsString('"model_sort"', $found['model']);
    }

    public function test_unavailable_archive_only_for_gaffers_search(): void
    {
        mkdir("{$this->theme}/app", 0755, true);
        file_put_contents("{$this->theme}/app/Search.php", "<?php\nnamespace Theme;\nfinal class Search { public static function x() { return Search::archive('products'); } }\n");
        self::assertStringNotContainsString('search.available', $this->messages(new SearchCheck()), 'a theme\'s own Search class isn\'t Gaffer\'s');

        file_put_contents("{$this->theme}/app/Shop.php", "<?php\nnamespace Theme;\nuse Gaffer\\Search\\Search;\nfinal class Shop { public static function x() { return Search::archive(); } }\n");
        self::assertStringContainsString('search.available', $this->messages(new SearchCheck()));
    }

    public function test_search_forms_written_by_hand(): void
    {
        @mkdir("{$this->theme}/views", 0755, true);
        file_put_contents("{$this->theme}/views/old.twig", "<form method=\"get\"\n    data-gaffer-search-endpoint=\"{{ search.endpoint }}\">\n<input type=\"hidden\" name=\"token\" value=\"{{ search.token }}\"></form>");
        file_put_contents("{$this->theme}/views/new.twig", '<form method="get" action="{{ search.results_url }}" {{ search.attrs() }}><input name="q"></form>');
        file_put_contents("{$this->theme}/views/bar.twig", '<form method="get" action="{{ search.endpoint }}"><input name="q"></form>');
        $found = array_values(array_filter($this->findings(new SearchCheck()), static fn(array $f): bool => str_contains($f['message'], 'by hand')));

        self::assertSame([['bar.twig', 1, 'error'], ['old.twig', 2, 'warning']], array_map(static fn(array $f): array => [basename((string) $f['file']), $f['line'], $f['level']], $found));
    }

    public function test_a_search_component_that_never_shows_its_error(): void
    {
        @mkdir("{$this->theme}/views/parts", 0755, true);
        file_put_contents("{$this->theme}/views/silent.twig", "<div x-data=\"archive()\">\n<form method=\"get\" {{ search.attrs() }}></form><ul></ul></div>");
        file_put_contents("{$this->theme}/views/shown.twig", "<div x-data=\"searchbar\"><form method=\"get\" {{ search.attrs() }}></form>{% include 'parts/state.twig' %}</div>");
        file_put_contents("{$this->theme}/views/parts/state.twig", '<p x-show="error" x-cloak>Try again later.</p>');
        file_put_contents("{$this->theme}/views/plain.twig", '<form method="get" {{ search.attrs() }}></form>');
        $found = array_values(array_filter($this->findings(new SearchCheck()), static fn(array $f): bool => str_contains($f['message'], 'never shows its error')));

        self::assertSame([['silent.twig', 2]], array_map(static fn(array $f): array => [basename((string) $f['file']), $f['line']], $found));
    }

    public function test_search_form_attributes(): void
    {
        $bar = new \Gaffer\Search\Searchbar(true, 'https://s.test/search.php?a=1&b=2', 'T"1', '/winkel/');
        self::assertSame('data-gaffer-search-endpoint="https://s.test/search.php?a=1&amp;b=2" data-gaffer-search-token="T&quot;1"', (string) $bar->attrs());
        self::assertSame('', (string) \Gaffer\Search\Archive::unavailable()->attrs());
        self::assertSame('data-gaffer-search-endpoint="https://s.test/search.php" data-gaffer-search-token="C"', (string) new \Gaffer\Search\Counter(true, 'https://s.test/search.php', 'C')->attrs());
        self::assertSame('', (string) new \Gaffer\Search\Counter(false, '', '')->attrs());
    }

    public function test_card_templates_of_the_search_config_are_used(): void
    {
        mkdir("{$this->theme}/views/product", 0755, true);
        file_put_contents("{$this->theme}/views/product/list-item.twig", '<li>{{ post.title }}</li>');
        self::assertStringContainsString('Nothing renders or includes this template', $this->messages(new TemplatesCheck()));

        file_put_contents("{$this->theme}/config/search.php", "<?php return ['indexes' => ['products' => ['type' => 'products', 'cards' => ['grid' => 'x.twig', 'list' => 'product/list-item.twig']]]];");
        Config::load("{$this->theme}/config");
        self::assertStringNotContainsString('Nothing renders or includes this template', $this->messages(new TemplatesCheck()), 'the index renders it');
    }

    public function test_tags_alt_next_to_attrs_and_classes_in_both_class_and_bind(): void
    {
        $source = <<<'TWIG'
            <img class="h-8" {{ logo.attrs('medium') }} alt="">
            <img class="h-8" {{ logo.attrs('medium', decorative: true) }}>
            <button class="px-3 bg-deep text-white" :class="incl ? 'bg-white text-deep' : 'bg-deep text-white'">x</button>
            <div class="{{ open ? 'a' : 'b' }} rotate-0 block" :class="{ 'rotate-45': open, hidden: !open }"></div>
            <p class="hidden" x-bind:class="{ hidden: !open }"></p>
            <p class="hidden block" :class="open ? { hidden: false } : ['block', 'x']"></p>
            {{ "<img alt='x' class='q'>" }}
            {# <img {{ x.attrs() }} alt=""> #}
            TWIG;
        $problems = TagsCheck::problems($source);
        self::assertSame([[1, 'error'], [3, 'warning'], [6, 'warning']], array_map(static fn(array $p): array => [$p[2], $p[0]], $problems));
        self::assertStringStartsWith('bg-deep text-white stays on', $problems[1][3]);
        self::assertStringStartsWith('block stays on', $problems[2][3], 'object keys are removed while false; arrays are strings');
    }

    public function test_tags_reads_twig_inside_attribute_values(): void
    {
        $tags = TagsCheck::tags("<a href=\"{{ url ~ '\">' }}\" {% if x %}data-x{% endif %} class='a b'>\n<b>");
        self::assertSame(['a', 'b'], array_column($tags, 'name'));
        self::assertSame([['href', "{{ url ~ '\">' }}"], ['data-x', null], ['class', 'a b']], $tags[0]['attrs']);
        self::assertSame(['{% if x %}', '{% endif %}'], $tags[0]['twig']);
        self::assertSame(2, $tags[1]['line']);
    }

    public function test_assets_templates_changed_since_the_build_with_classes_it_lacks(): void
    {
        self::assertSame('md\:grid-cols-\[minmax\(0\,1fr\)_1fr\]', AssetsCheck::escape('md:grid-cols-[minmax(0,1fr)_1fr]'));
        self::assertSame('\32 xl\:p-4', AssetsCheck::escape('2xl:p-4'));
        self::assertSame(['flex', 'md:pt-16', 'js-x'], AssetsCheck::classes('<div class="flex md:pt-16 {{ x }}"><i class="js-x flex"></i></div>'));

        mkdir("{$this->theme}/assets/css", 0755, true);
        mkdir("{$this->theme}/public/.vite", 0755, true);
        mkdir("{$this->theme}/public/assets", 0755, true);
        mkdir("{$this->theme}/views", 0755, true);
        file_put_contents("{$this->theme}/assets/css/app.css", '');
        touch("{$this->theme}/assets/css/app.css", time() - 120);
        file_put_contents("{$this->theme}/public/.vite/manifest.json", '{"assets/css/app.css": {"file": "assets/app-1.css"}}');
        file_put_contents("{$this->theme}/public/assets/app-1.css", '.flex{display:flex}.md\:pt-4{padding-top:1rem}');
        touch("{$this->theme}/public/.vite/manifest.json", time() - 60);
        file_put_contents("{$this->theme}/views/old.twig", '<p class="md:pt-16"></p>');
        touch("{$this->theme}/views/old.twig", time() - 90); // built since: not checked
        file_put_contents("{$this->theme}/views/new.twig", '<p class="flex md:pt-4 md:pt-16"></p>');
        self::reset(Vite::class, 'manifest', null);
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $findings = $this->findings(new AssetsCheck());
        self::assertSame(['Changed since the build, with classes the built CSS doesn\'t have'], array_column($findings, 'message'));
        self::assertStringEndsWith('views/new.twig', (string) $findings[0]['file']);
        self::assertStringStartsWith('md:pt-16. Tailwind', (string) $findings[0]['hint']);
    }

    public function test_search_filters_on_fields_that_are_no_facets(): void
    {
        self::assertSame(['expected' => 2, 'price' => 2, 'brand' => 3], SearchCheck::filtered_fields("<?php\nSearch::cards('p', 4, filter: ['expected' => 'yes', 'price' => ['min' => 1]]);\n\$r = ['filter' => ['brand' => ['a']]];", true));
        self::assertSame(['expected' => 1, 'fuel' => 1], SearchCheck::filtered_fields('<a href="?filter[expected]=yes&amp;filter%5Bfuel%5D=x">', false));
        self::assertSame(['tags' => 2, 'on_sale' => 2, 'brand' => 2, 'price' => 2, 'color' => 3], SearchCheck::filtered_fields("<?php\nSearch::cards('p', 4, filter: ['tags' => ['all' => ['a', 'b']], 'any' => [['on_sale' => 'yes'], ['brand' => 'x', 'price' => ['max' => 2]]],\n'not' => ['color' => 'rood']]);", true), 'fields inside groups, not the groups or a range\'s min/max');
        self::assertSame(['on_sale' => 1, 'color' => 1, 'size' => 1], SearchCheck::filtered_fields('<input name="filter[any][0][on_sale]"><input name="filter[not][color]"><input name="filter[all][1][any][0][size]">', false));

        mkdir("{$this->theme}/views", 0755, true);
        file_put_contents("{$this->theme}/config/search.php", "<?php return ['indexes' => ['products' => ['type' => 'products', 'facets' => ['fuel'], 'meta' => ['_fuel' => 'fuel', '_x' => ['expected', 'string']], 'fields' => ['per_m2' => 'float']]]];");
        Config::load("{$this->theme}/config");
        file_put_contents("{$this->theme}/views/chips.twig", '<a href="?filter[fuel]=ev">EV</a> <a href="?filter[expected]=yes">Soon</a>');
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $findings = array_values(array_filter($this->findings(new SearchCheck()), static fn(array $f): bool => str_starts_with($f['message'], 'Filters on')));
        self::assertSame(['Filters on "expected", which index "products" stores but doesn\'t filter on'], array_column($findings, 'message'));
    }

    public function test_computed_render_names_are_not_missing_templates(): void
    {
        self::assertSame([
            ['template' => 'page.twig', 'pattern' => null],
            ['template' => null, 'pattern' => 'cards/*.twig'],
            ['template' => null, 'pattern' => 'a/*-*.twig'],
            ['template' => null, 'pattern' => null],
            ['template' => '$x.twig', 'pattern' => null], // single quotes: no interpolation
        ], array_map(static fn(array $r): array => ['template' => $r['template'], 'pattern' => $r['pattern']], Templates::php_renders(
            "View::render('page.twig'); View::render(\"cards/{\$type}.twig\", []); View::fetch(\"a/\$x->y-\${z}.twig\"); View::render(\"{\$name}\"); View::render('\$x.twig');",
        )));

        mkdir("{$this->theme}/views/cards", 0755, true);
        file_put_contents("{$this->theme}/views/cards/post.twig", 'x');
        file_put_contents("{$this->theme}/page.php", "<?php\nView::render(\"cards/{\$type}.twig\", []);\nView::render(\"teasers/{\$type}.twig\");\n");
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        $findings = $this->findings(new TemplatesCheck());

        self::assertSame([['info', 'Renders a computed name (teasers/*.twig) no template matches']], array_map(static fn(array $f): array => [$f['level'], $f['message']], $findings),
            'cards/post.twig is used, nothing is missing');
    }

    public function test_acfs_all_blocks_rule_is_no_missing_block(): void
    {
        mkdir("{$this->theme}/acf-json", 0755, true);
        file_put_contents("{$this->theme}/acf-json/group_x.json", (string) json_encode(['key' => 'group_x', 'title' => 'Every block', 'fields' => [],
            'location' => [[['param' => 'block', 'operator' => '==', 'value' => 'all']]]]));

        self::assertSame([], $this->findings(new AcfJsonCheck()));
    }

    public function test_composer_psr4_as_a_list_of_directories(): void
    {
        file_put_contents("{$this->theme}/composer.json", '{"autoload": {"psr-4": {"Theme\\\\": ["app/"]}}}');
        self::assertStringNotContainsString('autoload', $this->messages(new ConfigCheck()));

        self::assertTrue(ConfigCheck::autoloads_app(['src/', 'app']));
        self::assertFalse(ConfigCheck::autoloads_app(['app/Types']));
        self::assertFalse(ConfigCheck::autoloads_app(null));
    }

    public function test_tags_alt_and_attrs_in_separate_branches(): void
    {
        $source = <<<'TWIG'
            <img {% if image %}{{ image.attrs('large') }}{% else %}src="/x.png" alt=""{% endif %}>
            <img {% if image %}{{ image.attrs('large') }}{% endif %} alt="">
            <img {% if a %}{% if b %}{{ image.attrs() }}{% elseif c %}alt="x"{% endif %}{% endif %}>
            <img {% if a %}{{ image.attrs() }}{% endif %}{% if b %}alt="x"{% endif %}>
            TWIG;

        self::assertSame([2, 4], array_column(TagsCheck::problems($source), 2), 'only where both can be in the tag');
    }

    public function test_options_pages_share_a_value_only_under_one_post_id(): void
    {
        $groups = [
            'options_page/algemeen' => [['name' => 'team']],
            'options_page/footer' => [['name' => 'team']],
            'options_page/shop' => [['name' => 'team'], ['name' => 'x']],
            'post_type/page' => [['name' => 'x']],
        ];
        $post_ids = ['algemeen' => 'options', 'footer' => 'options', 'shop' => 'shop'];

        self::assertSame(['team' => ['options_page/algemeen', 'options_page/footer']],
            FieldGroupsCheck::shared_options($groups, static fn(string $page): string => $post_ids[$page]));
        self::assertSame([], FieldGroupsCheck::shared_options($groups, static fn(string $page): string => $page));
    }

    public function test_ajax_actions_are_not_constructed(): void
    {
        mkdir("{$this->theme}/app/Ajax/Boom", 0755, true);
        file_put_contents("{$this->theme}/app/Ajax/Boom/Boom.php", <<<'PHP'
            <?php
            namespace Theme\Ajax\Boom;
            final class Boom extends \Gaffer\AjaxAction
            {
                public function __construct() { \gaffer_test_wordpress_is_not_loaded(); }
                public function run(int $id, object $what): void {}
            }
            PHP);
        require_once "{$this->theme}/app/Ajax/Boom/Boom.php";

        self::assertStringContainsString('$what', $this->messages(new AjaxCheck()), 'run() is still checked');
    }

    public function test_names_reserved_for_gaffer(): void
    {
        // Ajax: an action named Gaffer*, run() parameters named action or gaffer_*.
        mkdir("{$this->theme}/app/Ajax/GafferThing", 0755, true);
        file_put_contents("{$this->theme}/app/Ajax/GafferThing/GafferThing.php", "<?php\nnamespace Theme\\Ajax\\GafferThing;\nfinal class GafferThing extends \\Gaffer\\AjaxAction\n{\n    public function run(string \$action = '', int \$gaffer_page = 0, int \$page = 0): void {}\n}\n");
        require_once "{$this->theme}/app/Ajax/GafferThing/GafferThing.php";
        $ajax = $this->messages(new AjaxCheck());
        self::assertStringContainsString('The action name GafferThing starts with Gaffer', $ajax);
        self::assertStringContainsString('parameter $action is a request key Gaffer reads itself', $ajax);
        self::assertStringContainsString('parameter $gaffer_page is a request key', $ajax);
        self::assertStringNotContainsString('$page is', $ajax);

        // Config: config/gaffer.php and files in config/gaffer/ that aren't Gaffer's.
        file_put_contents("{$this->theme}/config/gaffer.php", '<?php return [];');
        mkdir("{$this->theme}/config/gaffer");
        file_put_contents("{$this->theme}/config/gaffer/mine.php", "<?php return ['a' => 1];");
        Config::load("{$this->theme}/config");
        self::assertSame(1, Config::get('gaffer.mine.a'));
        $config = $this->messages(new ConfigCheck());
        self::assertStringContainsString('config/gaffer.php: the name gaffer is Gaffer\'s', $config);
        self::assertStringContainsString('config/gaffer/mine.php isn\'t one of Gaffer\'s config files', $config);

        // Templates and scripts.
        $known = ReservedCheck::gaffer_attributes();
        $twig = "<input data-gaffer-resize name=\"gaffer_mode\"><div data-gaffer-tabs></div>\n<a x-on:click=\"\$dispatch('gaffer:search')\">x</a>";
        self::assertSame([
            ['data-gaffer-tabs isn\'t one of Gaffer\'s attributes', 1],
            ['The input name gaffer_mode is a request key reserved for Gaffer', 1],
            ['Dispatches gaffer:search, an event name reserved for Gaffer', 2],
        ], ReservedCheck::findings($twig, $known, 'twig'));
        $js = "document.addEventListener('gaffer:search', track);\nwindow.gafferTrack = 1;\nif (window.gafferX === 1) {}\ndocument.dispatchEvent(new CustomEvent('gaffer:x'));\nform.dispatchEvent(new CustomEvent('gaffer-search:results'));";
        self::assertSame([
            ['Dispatches gaffer:x, an event name reserved for Gaffer', 4],
            ['Dispatches gaffer-search:results, an event name reserved for Gaffer', 5],
            ['Sets window.gafferTrack, a global reserved for Gaffer', 2],
        ], ReservedCheck::findings($js, $known, 'js'));
    }

    public function test_methods_gaffer_will_add_to_its_types(): void
    {
        mkdir("{$this->theme}/app", 0755, true);
        file_put_contents("{$this->theme}/app/ReservedPost.php", "<?php\nnamespace Theme;\nclass ReservedPost extends \\Gaffer\\Types\\Post\n{\n    public function reading_time(): int { return 1; }\n    public function label(): string { return ''; }\n}\n");
        require_once "{$this->theme}/app/ReservedPost.php";
        $class = 'Theme\\ReservedPost';

        self::assertSame(['reading_time'], \Gaffer\Console\ReservedMethods::clashes($class, [\Gaffer\Types\Post::class => ['reading_time'], \Gaffer\Types\Term::class => ['label']]));
        self::assertSame([], \Gaffer\Console\ReservedMethods::clashes($class));
    }

    public function test_theme_twig_names_that_are_gaffers(): void
    {
        mkdir("{$this->theme}/app", 0755, true);
        file_put_contents("{$this->theme}/app/ReservedTwig.php", "<?php\nnamespace Theme;\nuse Twig\\Attribute\\AsTwigFilter;\nuse Twig\\Attribute\\AsTwigFunction;\nfinal class ReservedTwig\n{\n    #[AsTwigFilter('t')] public static function t(string \$s): string { return \$s; }\n    #[AsTwigFunction('gaffer_thing')] public static function g(): string { return ''; }\n    #[AsTwigFilter('price')] public static function p(string \$s): string { return \$s; }\n}\n");
        require_once "{$this->theme}/app/ReservedTwig.php";
        file_put_contents("{$this->theme}/config/theme.php", "<?php return ['twig_extensions' => [Theme\\ReservedTwig::class]];");
        Config::load("{$this->theme}/config");

        $messages = $this->messages(new ConfigCheck());

        self::assertStringContainsString('registers the Twig filter t, a name that is Gaffer\'s', $messages);
        self::assertStringContainsString('registers the Twig function gaffer_thing', $messages);
        self::assertStringNotContainsString('filter price', $messages);
    }

    public function test_a_twig_extension_without_attributes_registers_nothing(): void
    {
        mkdir("{$this->theme}/app", 0755, true);
        file_put_contents("{$this->theme}/app/ClassicTwig.php", "<?php\nnamespace Theme;\nfinal class ClassicTwig extends \\Twig\\Extension\\AbstractExtension\n{\n    public function getFunctions(): array { return [new \\Twig\\TwigFunction('kenteken', 'strtoupper')]; }\n}\n");
        require_once "{$this->theme}/app/ClassicTwig.php";
        file_put_contents("{$this->theme}/config/theme.php", "<?php return ['twig_extensions' => [Theme\\ClassicTwig::class]];");
        Config::load("{$this->theme}/config");

        $findings = array_values(array_filter($this->findings(new ConfigCheck()), static fn(array $f): bool => str_contains($f['message'], 'ClassicTwig')));

        self::assertSame('theme.twig_extensions: Theme\\ClassicTwig registers no Twig function, filter or test', $findings[0]['message']);
        self::assertStringStartsWith('Gaffer registers these classes by their attributes, so getFunctions()', (string) $findings[0]['hint']);
    }

    public function test_theme_files_skips_only_the_theme_roots_directories(): void
    {
        foreach (['vendor', 'views/public', 'app/Storage', 'blocks/x/node_modules'] as $dir) {
            mkdir("{$this->theme}/{$dir}", 0755, true);
            file_put_contents("{$this->theme}/{$dir}/a.php", '<?php');
        }

        self::assertSame(["{$this->theme}/app/Storage/a.php", "{$this->theme}/views/public/a.php"], ThemeFiles::find(['php']));
        self::assertSame(["{$this->theme}/views/public/a.php"], ThemeFiles::find(['php'], "{$this->theme}/views"));
        self::assertSame([], ThemeFiles::find(['php'], "{$this->theme}/app/Ajax")); // a theme without ajax actions
    }

    public function test_texturize_findings_are_warnings_and_skipped_when_the_theme_turns_it_off(): void
    {
        file_put_contents("{$this->theme}/blocks/contentFaq/contentFaq.twig", '<i class="[&>svg]:size-8"></i>');
        self::reset(View::class, 'env', null);
        self::reset(Gaffer::class, 'twig', false);

        self::assertSame(['warning'], array_column($this->findings(new TexturizeCheck()), 'level'));

        mkdir("{$this->theme}/inc", 0755, true);
        file_put_contents("{$this->theme}/inc/content.php", "<?php\nadd_filter('run_wptexturize', '__return_false');\n");
        self::assertSame([], $this->findings(new TexturizeCheck()));

        foreach (["add_filter( \"run_wptexturize\", __return_false(...) );", "add_filter('run_wptexturize', static fn(): bool => false);",
            "add_filter('run_wptexturize', function () { return false; });", "remove_filter('the_content', 'wptexturize');"] as $code) {
            self::assertTrue(TexturizeCheck::turns_off($code), $code);
        }
        self::assertFalse(TexturizeCheck::turns_off("add_filter('run_wptexturize', fn() => is_admin());"));
    }

    public function test_render_notices_keep_file_and_line_out_of_the_message(): void
    {
        self::assertSame(['Undefined variable $x', "{$this->theme}/inc/a.php", 12], RenderCheck::notice('inc/a.php:12 Undefined variable $x'));
        self::assertSame(['gaffer-search slow', null, null], RenderCheck::notice('gaffer-search slow'));
    }

    public function test_an_empty_page_with_http_200_is_a_render_error(): void
    {
        $result = ['status' => 'ok', 'http' => 200, 'bytes' => 0];
        self::assertTrue(RenderCheck::blank($result));
        self::assertFalse(RenderCheck::blank(['bytes' => 10] + $result));
        self::assertFalse(RenderCheck::blank(['http' => 404] + $result));
        self::assertFalse(RenderCheck::blank(['status' => 'redirect', 'http' => 302] + $result));
    }

    public function test_a_final_gaffer_parent_is_found_without_loading_the_class(): void
    {
        mkdir("{$this->theme}/app/Fp", 0755, true);
        file_put_contents("{$this->theme}/app/Fp/Quote.php", <<<'PHP'
            <?php
            namespace Theme\Fp;

            use Gaffer\Forms\FormAction as Base;

            class Quote extends Base {}
            PHP);
        file_put_contents("{$this->theme}/app/Fp/Offer.php", <<<'PHP'
            <?php
            namespace Theme\Fp;

            class Offer extends \Gaffer\Types\Post
            {
                public static function from(int $id): ?static { return null; }
                public function badge(): string { return "{$this->id}"; }
            }
            PHP);
        file_put_contents("{$this->theme}/app/Fp/Fine.php", "<?php\nnamespace Theme\\Fp;\nclass Fine extends \\Gaffer\\Types\\Post { public function x(): void { new class extends \\Gaffer\\Forms\\FormAction {}; } }\n");

        self::assertSame(
            "Theme\\Fp\\Offer::from() overrides Gaffer\\Types\\Post::from(), which Gaffer made final: PHP stops with a fatal error wherever it loads\n"
            . "Theme\\Fp\\Quote extends Gaffer\\Forms\\FormAction, which Gaffer made final: PHP stops with a fatal error wherever it loads",
            $this->messages(new FinalParentCheck()),
        );

        // Loading one in the CLI throws instead of PHP's fatal error; the others load.
        $loader = new \Composer\Autoload\ClassLoader("{$this->theme}/vendor");
        $loader->addPsr4('Theme\\Fp\\', "{$this->theme}/app/Fp");
        $loader->register();
        FinalParents::guard();
        try {
            self::assertTrue(class_exists('Theme\\Fp\\Fine'));
            $this->expectException(FinalParentLoaded::class);
            $this->expectExceptionMessage('Theme\\Fp\\Quote extends Gaffer\\Forms\\FormAction');
            class_exists('Theme\\Fp\\Quote');
        } finally {
            $loader->unregister();
        }
    }

    private function messages(Check $check): string
    {
        return implode("\n", array_column($this->findings($check), 'message'));
    }

    /** @return list<array{level: string, check: string, message: string, file: ?string, line: ?int, hint: ?string}> */
    private function findings(Check $check): array
    {
        $report = new Report();
        $check->run($report);
        $output = new BufferedOutput();
        $report->render($output, true);
        $json = (array) json_decode($output->fetch(), true);
        // --json prints an object: the counts match the findings.
        self::assertSame(count($json['findings']), $json['errors'] + $json['warnings'] + $json['info']);
        self::assertArrayHasKey('baseline', $json);

        return $json['findings'];
    }

    public function test_theme_guidelines_over_the_budget(): void
    {
        mkdir("{$this->theme}/.ai/guidelines", 0755, true);
        file_put_contents("{$this->theme}/.ai/guidelines/site.md", str_repeat('x', 20_000));
        file_put_contents("{$this->theme}/.ai/guidelines/cart.md", str_repeat('x', 5_000));
        $files = glob("{$this->theme}/.ai/guidelines/*.md") ?: [];

        self::assertNull(GuidelinesCheck::over_budget($files));

        file_put_contents("{$this->theme}/.ai/guidelines/plan.md", str_repeat('x', 12_000));
        $hint = (string) GuidelinesCheck::over_budget(glob("{$this->theme}/.ai/guidelines/*.md") ?: []);

        self::assertStringStartsWith('37 KB, over 30 KB (largest: site.md 20 KB, plan.md 12 KB, cart.md 5 KB)', $hint);
        exec('rm -rf ' . escapeshellarg($this->theme));
    }
}
