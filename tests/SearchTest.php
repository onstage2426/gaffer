<?php

declare(strict_types=1);

namespace Gaffer\Tests;

use Gaffer\Config;
use Gaffer\Paths;
use Gaffer\Search\Cards;
use Gaffer\Search\Engine;
use Gaffer\Search\Indexes;
use Gaffer\Search\Search;
use Gaffer\View;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class SearchTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Engine::reset();
        Search::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Engine::reset();
    }

    public function test_definitions_leave_gaffer_keys_out_and_add_version_and_document(): void
    {
        self::boot_fixture();
        $definitions = Indexes::definitions([
            'news' => ['type' => 'posts', 'post_types' => ['post']],
            'products' => ['type' => 'products', 'card_variants' => ['business' => [self::class, 'excl']], 'card_variant' => [self::class, 'business'], 'card_context' => [self::class, 'context']],
        ]);

        self::assertSame(['type', 'post_types', 'version'], array_keys($definitions['news']));
        self::assertSame(['type', 'version'], array_keys($definitions['products']), 'no card: no document callable');
        self::assertNotSame($definitions['news']['version'], Indexes::definitions(['news' => ['type' => 'posts', 'post_types' => ['page']]])['news']['version']);
    }

    public function test_extra_card_templates_are_views_with_their_own_fields(): void
    {
        self::config(['indexes' => [
            'products' => ['type' => 'products', 'cards' => ['grid' => 'card.twig', 'list' => 'list.twig'], 'card_variants' => ['business' => [self::class, 'excl']], 'card_variant' => [self::class, 'business']],
            'plain' => ['type' => 'products', 'cards' => ['grid' => 'card.twig', 'list' => 'list.twig']],
        ]]);

        self::assertSame(['grid' => 'card.twig', 'list' => 'list.twig'], Indexes::templates((array) Indexes::get('plain')));
        self::assertSame('card_list', Indexes::card_field('plain', 'list'));
        self::assertSame('card', Indexes::card_field('plain'), 'the first layout is the default: its field is card');
        self::assertSame('card', Indexes::card_field('plain', 'grid'));
        self::assertSame('card_business', Indexes::card_field('products'));
        self::assertNull(Indexes::card_field('plain', 'table'), 'not one of its views');
        self::assertSame('card_list_business', Indexes::card_field('products', 'list'), 'the visitor\'s variant of the view\'s card');
    }

    public function test_the_themes_document_method_adds_fields(): void
    {
        self::boot_fixture();
        $definition = ['type' => 'products', 'fields' => ['price_m2' => 'float']];
        $definitions = Indexes::definitions(['products' => [...$definition, 'document' => [self::class, 'fields']]]);

        self::assertSame(['type', 'fields', 'document', 'version'], array_keys($definitions['products']), 'its own document closure, fields passed on');
        self::assertInstanceOf(\Closure::class, $definitions['products']['document']);
        self::assertSame(['id' => 7], ($definitions['products']['document'])(['id' => 7], 'products'), 'a post that doesn\'t exist: nothing added');
    }

    public function test_the_themes_labels_method_names_values(): void
    {
        self::boot_fixture();
        $definitions = Indexes::definitions(['products' => ['type' => 'products', 'labels' => [self::class, 'labels']]]);

        self::assertSame(['type', 'labels', 'version'], array_keys($definitions['products']), 'its own labels closure');
        self::assertSame(['fuel' => ['plugin_hybride' => 'Plug-in hybride']], ($definitions['products']['labels'])('products'));
    }

    public function test_the_first_cards_load_their_images_eagerly(): void
    {
        $card = '<article><img class="a" src="x.jpg" loading="lazy"><img src="y.jpg" loading=\'lazy\'></article>';

        self::assertSame('<article><img fetchpriority="high" class="a" src="x.jpg" loading="eager"><img src="y.jpg" loading=\'lazy\'></article>', Cards::eager($card, true));
        self::assertSame('<article><img class="a" src="x.jpg" loading="eager"><img src="y.jpg" loading=\'lazy\'></article>', Cards::eager($card), 'a hover image stays lazy');
        self::assertSame('<img fetchpriority="low" loading="eager">', Cards::eager('<img fetchpriority="low" loading="lazy">', true), 'the template\'s own fetchpriority stays');
    }

    public function test_cards_are_stored_without_indentation(): void
    {
        self::assertSame("<div>\n<h3>\nA  title\n</h3>\n<pre>  a\n    b</pre>\n<span>a</span> <span>b</span>\n</div>", Cards::compact("\n  <div>\n\n    <h3>\n      A  title\n    </h3>\n    <pre>  a\n    b</pre>\n    <span>a</span> <span>b</span>\n  </div>\n"));
    }

    public function test_the_archive_base_keeps_the_params_that_make_another_page(): void
    {
        $_GET = ['show' => 'all', 'offset' => '24', 'utm_source' => 'x'];
        self::config(['archive' => ['urls' => ['base_params' => ['show']]]]);
        self::assertSame('/page/1/?show=all', Search::archive_base());

        self::config(['archive' => []]);
        self::assertSame('/page/1/', Search::archive_base());
        $_GET = [];
    }

    public function test_the_card_field_follows_the_visitors_variant(): void
    {
        self::config(['indexes' => [
            'products' => ['type' => 'products', 'cards' => ['grid' => 'card.twig'], 'card_variants' => ['business' => [self::class, 'excl']], 'card_variant' => [self::class, 'business']],
            'plain' => ['type' => 'products', 'cards' => ['grid' => 'card.twig']],
            'unknown' => ['type' => 'products', 'cards' => ['grid' => 'card.twig'], 'card_variant' => [self::class, 'business']],
            'none' => ['type' => 'posts'],
        ]]);

        self::assertSame('card_business', Indexes::card_field('products'));
        self::assertSame('card', Indexes::card_field('plain'));
        self::assertSame('card', Indexes::card_field('unknown'), 'a variant the index has no card for');
        self::assertNull(Indexes::card_field('none'));
    }

    public function test_a_cards_files_are_it_and_everything_it_includes(): void
    {
        $theme = (string) realpath(sys_get_temp_dir()) . '/gaffer-search-' . bin2hex(random_bytes(4));
        mkdir("{$theme}/views/product/icons", 0777, true);
        file_put_contents("{$theme}/views/product/card.twig", "{{ include('product/badges.twig') }}{{ source('product/icons/' ~ icon ~ '.svg') }}{% include 'product/badges.twig' %}");
        file_put_contents("{$theme}/views/product/badges.twig", "{{ include('product/price.twig', with_context = false) }}");
        file_put_contents("{$theme}/views/product/price.twig", 'price');
        file_put_contents("{$theme}/views/product/icons/a.svg", '<svg/>');
        file_put_contents("{$theme}/views/product/icons/b.svg", '<svg/>');
        file_put_contents("{$theme}/views/product/other.twig", 'not included');
        Paths::set_base($theme);
        View::set_env(new Environment(new FilesystemLoader("{$theme}/views")));

        self::assertSame(
            ['badges.twig', 'card.twig', 'icons/a.svg', 'icons/b.svg', 'price.twig'],
            array_map(static fn(string $file): string => substr($file, strlen('views/product/')), array_keys(Cards::files('product/card.twig'))),
        );
        View::env()->addExtension(new \Twig\Extension\StringLoaderExtension());
        self::assertTrue(View::env()->hasExtension(\Twig\Extension\StringLoaderExtension::class), 'the main environment still takes extensions');
        $before = Cards::version('product/card.twig');
        file_put_contents("{$theme}/views/product/price.twig", 'price, changed');
        self::assertNotSame($before, Cards::version('product/card.twig'), 'a change two includes deep');

        exec('rm -rf ' . escapeshellarg($theme));
    }

    public function test_a_change_to_a_card_method_changes_the_version(): void
    {
        $theme = (string) realpath(sys_get_temp_dir()) . '/gaffer-search-' . bin2hex(random_bytes(4));
        mkdir("{$theme}/app", 0777, true);
        $class = 'CardMethods' . bin2hex(random_bytes(4));
        file_put_contents("{$theme}/app/{$class}.php", "<?php final class {$class} { public static function wrap(\\Closure \$r): string { return \$r(); } }");
        require "{$theme}/app/{$class}.php";
        Paths::set_base($theme);

        $before = Cards::code_version([[$class, 'wrap']]);
        file_put_contents("{$theme}/app/{$class}.php", "<?php // changed\n", FILE_APPEND);

        self::assertNotSame($before, Cards::code_version([[$class, 'wrap']]));
        self::assertSame(Cards::code_version([]), Cards::code_version([[self::class, 'excl']]), 'files outside the theme don\'t count');

        exec('rm -rf ' . escapeshellarg($theme));
    }

    public function test_a_change_to_a_twig_extension_changes_the_card_version(): void
    {
        $theme = (string) realpath(sys_get_temp_dir()) . '/gaffer-search-' . bin2hex(random_bytes(4));
        mkdir("{$theme}/app/Twig", 0777, true);
        $class = 'TwigExtension' . bin2hex(random_bytes(4));
        file_put_contents("{$theme}/app/Twig/{$class}.php", "<?php final class {$class} { public static function price(string \$v): string { return \$v; } }");
        require "{$theme}/app/Twig/{$class}.php";
        Paths::set_base($theme);
        $none = Cards::extensions_version();
        new \ReflectionProperty(Config::class, 'config')->setValue(null, ['theme' => ['twig_extensions' => [$class]]]);

        $before = Cards::extensions_version();
        self::assertNotSame($none, $before);
        file_put_contents("{$theme}/app/Twig/{$class}.php", "<?php // another price format\n", FILE_APPEND);
        self::assertNotSame($before, Cards::extensions_version());

        exec('rm -rf ' . escapeshellarg($theme));
    }

    public function test_answers_in_an_unexpected_shape_become_empty_results(): void
    {
        $response = Engine::response(['total' => '3', 'results' => [['id' => 1], 'junk'], 'warnings' => ['x', ['y']], 'time' => '1ms']);

        self::assertSame(3, $response['total']);
        self::assertSame([['id' => 1]], $response['results']);
        self::assertSame(['x'], $response['warnings']);
        self::assertStringContainsString('"time":"1ms"', (string) json_encode($response), 'keys Gaffer doesn\'t read stay');
        self::assertSame([], Engine::response(null)['results']);
    }

    public function test_cards_search_the_index_and_return_the_visitors_cards(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products', 'cards' => ['grid' => 'card.twig']]]]);
        $engine = new FakeEngine([['id' => 1, 'card' => '<article>1</article>'], ['id' => 2]]);
        Engine::reset(new Engine($engine));

        $cards = Search::cards('products', 4, ['total_sales:desc']);

        self::assertSame(['<article>1</article>'], array_map(strval(...), $cards), 'a hit without its card is left out');
        self::assertSame(['products', ['visibility' => 'catalog', 'limit' => 4, 'sort' => ['total_sales:desc'], 'attributes' => ['id', 'card']]], $engine->calls[0]);
    }

    public function test_a_filter_with_groups_needs_an_engine_that_reads_them(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products', 'cards' => ['grid' => 'card.twig']]]]);
        $engine = new FakeEngine([]);
        Engine::reset(new Engine($engine));
        $filter = ['any' => [['on_sale' => 'yes'], ['tags' => 'new']]];

        try {
            Search::facet_counts('products', ['brand'], filter: $filter);
            self::fail('an older engine would drop the group and find more');
        } catch (\LogicException $e) {
            self::assertStringContainsString('feature filter_groups', $e->getMessage());
        }
        self::assertCount(0, $engine->calls);

        $engine->features = ['filter_groups'];
        Search::facet_counts('products', ['brand'], filter: $filter);
        self::assertSame($filter, $engine->calls[0][1]['filter']);
    }

    public function test_a_counter_signs_counts_scope_for_the_cheapest_request_and_searches_nothing(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products'], 'news' => ['type' => 'posts']]]);
        $engine = new FakeEngine([]);
        Engine::reset(new Engine($engine));

        $counter = Search::counter('products');
        Search::counter('news');

        self::assertTrue($counter->available);
        self::assertSame('https://shop.test/search.php', $counter->endpoint);
        self::assertSame('signed', $counter->token);
        self::assertSame(['products', ['visibility' => 'catalog', 'limit' => 1, 'attributes' => ['id']]], $engine->tokens[0], 'no facets, no ttl');
        self::assertSame(['news', ['limit' => 1, 'attributes' => ['id']]], $engine->tokens[1]);
        self::assertSame([], $engine->calls, 'signing searches nothing');
    }

    public function test_facet_counts_are_null_when_the_search_fails(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products']]]);
        $engine = new FakeEngine([]);
        Engine::reset(new Engine($engine));
        self::assertSame(['brand' => []], Search::facet_counts('products', ['brand']));

        $engine->code = 'index_building';
        self::assertNull(Search::facet_counts('products', ['brand']), 'not "no brands"');
    }

    public function test_a_searchbar_without_attributes_is_refused(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products']]]);

        $this->expectException(\InvalidArgumentException::class);
        Search::searchbar('products', []);
    }

    public function test_wordpress_search_without_a_post_type_goes_to_the_shop(): void
    {
        // WordPress sets post_type to `any` for every search without one (WP_Query::get_posts()).
        foreach (['', 'any', 'product', ['product']] as $type) {
            self::assertTrue(\Gaffer\Search\Integration::searches_products($type), var_export($type, true));
        }
        foreach (['post', ['post', 'page'], ['product', 'post']] as $type) {
            self::assertFalse(\Gaffer\Search\Integration::searches_products($type), var_export($type, true));
        }
    }

    public function test_without_the_plugin_templates_get_empty_states(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products', 'cards' => ['grid' => 'card.twig']]]]);

        self::assertSame([], Search::cards('products', 4));
        self::assertFalse(Search::searchbar('products', ['id'])->available);
        self::assertFalse(Search::counter('products')->available);
        self::assertSame('', Search::counter('products')->token);
        $archive = \Gaffer\Search\Archive::unavailable();
        self::assertSame([0, 0, []], [$archive->results['offset'], $archive->results['total'], $archive->results['results']], 'the response shape, so templates read it as usual');
    }

    public function test_without_the_plugin_a_page_that_shows_search_stays_out_of_caches(): void
    {
        self::config(['indexes' => ['products' => ['type' => 'products']]]);
        self::assertNull(Engine::failure());

        Search::searchbar('products', ['id']);

        self::assertSame(Engine::MISSING, Engine::failure(), 'an empty searchbar or shop is temporary: a cache must not keep it');
        self::assertSame(Engine::MISSING, \Gaffer\Search\Archive::unavailable(Engine::MISSING)->results['code'] ?? null, 'the archive answers 503 like a search that couldn\'t run');
    }

    public function test_without_indexes_a_missing_plugin_is_nothing(): void
    {
        self::config([]);
        Search::cards('products', 4);

        self::assertNull(Engine::failure());
    }

    /** @param array<string, mixed> $search */
    private static function config(array $search): void
    {
        new \ReflectionProperty(Config::class, 'config')->setValue(null, ['search' => $search]);
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function fields(mixed $post, array $document): array
    {
        return ['price_m2' => 1.5];
    }

    /** @return array<string, array<string, string>> */
    public static function labels(): array
    {
        return ['fuel' => ['plugin_hybride' => 'Plug-in hybride']];
    }

    public static function business(): string
    {
        return 'business';
    }

    public static function excl(\Closure $render): string
    {
        return $render();
    }

    /** @return array<string, mixed> */
    public static function context(mixed $post): array
    {
        return ['post' => $post];
    }
}

/** Answers searches with fixed hits and remembers what it was asked. */
final class FakeEngine
{
    /** @var list<array{string, array<string, mixed>}> */
    public array $calls = [];

    /** @var list<array{string, array<string, mixed>}> */
    public array $tokens = [];

    /** @var list<string> */
    public array $features = [];

    public ?string $code = null;

    /** @param list<mixed> $hits */
    public function __construct(private readonly array $hits) {}

    public function supports(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function search(string $index, array $request): array
    {
        $this->calls[] = [$index, $request];

        return ['query' => '', 'total' => count($this->hits), 'offset' => 0, 'limit' => 4, 'results' => $this->hits, ...($this->code !== null ? ['code' => $this->code] : [])];
    }

    public function endpoint(): string
    {
        return 'https://shop.test/search.php';
    }

    /** @param array<string, mixed> $request */
    public function token(string $index, array $request): string
    {
        $this->tokens[] = [$index, $request];

        return 'signed';
    }
}
