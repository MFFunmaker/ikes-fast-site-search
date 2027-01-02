<?php

/**
 * Pages of a page builder, whose content has the text of all parts, also of those that only some people see.
 * The builders themselves, and the plugins that hide something in them, are tried for real by tests/plugins/page-builders.php.
 */

use IkesFastSiteSearch\Indexing\IndexingModule;
use IkesFastSiteSearch\Indexing\Infrastructure\PageBuilders;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

if ( ! class_exists( 'Elementor\Plugin' ) ) {
	require __DIR__ . '/../Fakes/elementor.php';
}

beforeEach(
	function () {
		// Code of the site's owner, which nobody knows.
		$this->hide = fn ( bool $shown, array $part ) => $shown && ( is_user_logged_in() || ! isset( $part['settings']['members'] ) );
		empty_site();
	}
);

afterEach( fn () => remove_filter( 'elementor/frontend/container/should_render', $this->hide ) );

/**
 * From here on, something can hide parts of a page.
 */
function start_hiding( Closure $hide ): void {
	add_filter( 'elementor/frontend/container/should_render', $hide, 10, 2 );
	hourly_check();
}

/**
 * A page as the builder saves it: with a layout, and with the text of all its parts as content.
 *
 * @param array<string, array<string, string>> $parts The settings of each part by its text.
 */
function a_built_page( string $title, array $parts ): int {
	$layout = array_map( fn ( string $text, array $settings ) => array( 'text' => $text, 'settings' => $settings ), array_keys( $parts ), $parts );

	return a_post( $title, '<p>' . implode( '</p><p>', array_keys( $parts ) ) . '</p>', array( 'post_type' => 'page', 'meta_input' => array( '_elementor_data' => wp_json_encode( $layout ) ) ) );
}

function builders( string ...$hiders ): PageBuilders {
	return new PageBuilders( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'], $hiders );
}

/**
 * A page with one widget. Whoever saved the page has seen both texts there, and a visitor sees only the first one.
 *
 * @param array<string, mixed> $widget
 */
function a_page_with( array $widget, string $for_all = 'Oak', string $for_members = 'Zebrawood' ): int {
	$layout = array( array( 'elType' => 'container', 'text' => $for_all, 'settings' => array(), 'elements' => array( $widget ) ) );

	return a_post( 'Bench', "<p>$for_all</p><p>$for_members</p>", array( 'post_type' => 'page', 'meta_input' => array( '_elementor_data' => wp_json_encode( $layout ) ) ) );
}

it( 'does not find a page by a part that is hidden from visitors', function ( bool $is_known_at_save ) {
	start_hiding( $this->hide );

	if ( ! $is_known_at_save ) {
		// Some plugins do nothing in the admin.
		remove_filter( 'elementor/frontend/container/should_render', $this->hide );
	}

	$id = a_built_page( 'Bench', array( 'It\'s "oak", 3x4 cm -- by Wordpress' => array(), 'Zebrawood' => array( 'members' => 'yes' ) ) );
	expect( found( 'zebrawood' ) )->toBe( array() )->and( found( 'bench' ) )->toBe( array( $id ) )->and( index()->waiting )->toBe( 1 );

	remove_filter( 'elementor/frontend/container/should_render', $this->hide );
	add_filter( 'elementor/frontend/container/should_render', $this->hide, 10, 2 );
	background_work();

	expect( found( 'zebrawood' ) )->toBe( array() )
		->and( found( 'oak' ) )->toBe( array( $id ) )
		->and( found( 'wordpress' ) )->toBe( array( $id ) )
		// The page shows that too, but it isn't its own text.
		->and( found( 'basswood' ) )->toBe( array() )
		->and( index()->waiting )->toBe( 0 );
} )->with( array(
	'when the admin knows who hides it' => array( true ),
	'when the admin does not know it'   => array( false ),
) );

it( 'reads a page as it is stored as long as nobody can hide a part of it', function () {
	$id = a_built_page( 'Bench', array( 'Oak' => array(), 'Zebrawood' => array( 'members' => 'yes' ) ) );

	expect( found( 'oak' ) )->toBe( array( $id ) )->and( found( 'zebrawood' ) )->toBe( array( $id ) )->and( index()->waiting )->toBe( 0 );

	// And it is read again when somebody can.
	start_hiding( $this->hide );
	expect( found( 'oak' ) )->toBe( array( $id ) )->and( found( 'zebrawood' ) )->toBe( array() );

	remove_filter( 'elementor/frontend/container/should_render', $this->hide );
	hourly_check();
	expect( found( 'zebrawood' ) )->toBe( array( $id ) );
} );

it( 'reads a page as visitors see it when a widget may have shown more to whoever saved it', function ( array $widget, bool $may_show_more ) {
	$id = a_page_with( $widget );

	expect( found( 'zebrawood' ) )->toBe( $may_show_more ? array() : array( $id ) )
		->and( index()->waiting )->toBe( $may_show_more ? 1 : 0 )
		->and( ( new IndexingModule( new LanguageModule() ) )->with_hidden_parts_among( array( $id ) ) )->toBe( $may_show_more ? array( $id ) : array() );

	if ( $may_show_more ) {
		background_work();
		expect( found( 'zebrawood' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );
	}
} )->with( array(
	'a text, which is stored with its shortcodes' => array( array( 'widgetType' => 'text-editor', 'settings' => array( 'editor' => '[for_members]Zebrawood[/for_members]' ) ), false ),
	'a widget of WordPress'             => array( array( 'widgetType' => 'wp-widget-custom_html' ), false ),
	'a new kind of heading'             => array( array( 'widgetType' => 'e-heading' ), false ),
	'an accordion'                      => array( array( 'widgetType' => 'accordion', 'settings' => array( 'tabs' => array( array( 'tab_title' => '[1]', 'tab_content' => '<p class="a">Oak</p>' ) ) ) ), false ),
	'a container with nothing in it'    => array( array( 'elType' => 'container' ), false ),
	'an accordion with a shortcode'     => array( array( 'widgetType' => 'accordion', 'settings' => array( 'tabs' => array( array( 'tab_title' => 'A', 'tab_content' => '<p class="a">Oak</p>[for_members]Zebrawood[/for_members]' ) ) ) ), true ),
	'a shortcode that began before'     => array( array( 'widgetType' => 'toggle', 'settings' => array( 'tabs' => array( array( 'tab_content' => 'Zebrawood[/for_members]' ) ) ) ), true ),
	'a widget of another plugin'        => array( array( 'widgetType' => 'eael-adv-tabs', 'settings' => array( 'eael_primary_templates' => '12' ) ), true ),
	'one whose name only begins alike'  => array( array( 'widgetType' => 'text-editor-of-acme' ), true ),
	'a component, which is a template'  => array( array( 'widgetType' => 'e-component' ), true ),
) );

it( 'reads a page again when a saved template changes that it shows, also inside of another one', function ( Closure $settings ) {
	$is_open = true;
	$show    = function ( bool $shown, array $part ) use ( &$is_open ): bool {
		return $shown && ( $is_open || $part['text'] !== 'Zebrawood' );
	};
	$a_page  = fn ( string $title, int $shows, string $type = 'page' ) => a_post( $title, '<p>Oak</p><p>Zebrawood</p>', array( 'post_type' => $type, 'meta_input' => array( '_elementor_data' => wp_json_encode( array( array( 'text' => 'Oak' ), array( 'text' => 'Zebrawood', 'elements' => array( array( 'widgetType' => 'acme', 'settings' => $settings( $shows ) ) ) ) ) ) ) ) );

	with_filter(
		'elementor/frontend/container/should_render',
		$show,
		function () use ( $a_page, &$is_open ) {
			$inner = a_post( 'Rules', '', array( 'post_type' => 'elementor_library' ) );
			$outer = $a_page( 'Box', $inner, 'elementor_library' );
			$pages = array( $a_page( 'Bench', $inner ), $a_page( 'Chair', $outer ) );
			// This one shows another template, whose number begins with the same digits.
			$other = $a_page( 'Shelf', $inner * 10 );
			hourly_check();
			expect( found( 'zebrawood' ) )->toEqualCanonicalizing( array( ...$pages, $other ) );
			_set_cron_array( array() );

			$is_open = false;
			rename_post( $inner, 'New rules' );
			run_events();
			run_events();
			expect( found( 'zebrawood' ) )->toBe( array( $other ) )->and( found( 'oak' ) )->toHaveCount( 3 );
		}
	);
} )->with( array(
	'its number as a text' => array( fn ( int $id ) => array( 'template' => (string) $id ) ),
	'as a number'          => array( fn ( int $id ) => array( 'template' => $id, 'more' => 1 ) ),
	'as the last one'      => array( fn ( int $id ) => array( 'template' => $id ) ),
	'in a shortcode'       => array( fn ( int $id ) => array( 'text' => "[elementor-template id=\"$id\"]" ) ),
) );

it( 'leaves the content out when the page builder can not print it', function () {
	$fail = fn () => throw new RuntimeException( 'No such part' );
	start_hiding( $fail );

	try {
		$id     = a_built_page( 'Bench', array( 'Oak' => array(), 'Zebrawood' => array( 'members' => 'yes' ) ) );
		$others = a_post( 'Shelf', 'Walnut' );

		expect( implode( warnings_of( background_work( ... ), E_USER_NOTICE ) ) )->toContain( "in post $id: No such part" )
			->and( found( 'zebrawood' ) )->toBe( array() )
			->and( found( 'oak' ) )->toBe( array() )
			->and( found( 'bench' ) )->toBe( array( $id ) )
			->and( found( 'walnut' ) )->toBe( array( $others ) );
	} finally {
		remove_filter( 'elementor/frontend/container/should_render', $fail );
	}
} );

it( 'keeps the content of a page that is not built any more', function () {
	start_hiding( $this->hide );
	$id = a_post( 'Bench', '<p>Oak</p>', array( 'post_type' => 'page', 'meta_input' => array( '_elementor_data' => '[]' ) ) );
	background_work();

	expect( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'says of which pages an excerpt may show a hidden part', function () {
	$hidden = a_built_page( 'Bench', array( 'Zebrawood' => array( 'pmpro_require_membership' => '1' ) ) );
	$open   = a_built_page( 'Chair', array( 'Oak' => array() ) );
	$post   = a_post( 'Shelf', '"pmpro_require_membership"' );
	$all    = array( $hidden, $open, $post );

	// Nobody can hide anything, or somebody who leaves a setting in the layout, or somebody whom nobody knows.
	expect( builders()->shown_in_excerpts_among( $all ) )->toBe( array() )
		->and( builders( 'paid-memberships-pro' )->shown_in_excerpts_among( $all ) )->toBe( array( $hidden ) )
		->and( builders( 'paid-memberships-pro', 'acme' )->shown_in_excerpts_among( $all ) )->toEqualCanonicalizing( array( $hidden, $open ) )
		->and( builders( 'acme' )->shown_in_excerpts_among( array() ) )->toBe( array() )
		->and( array_keys( builders( 'paid-memberships-pro' )->hiding_among( $all ) ) )->toBe( array( $hidden ) );

	$module = new IndexingModule( new LanguageModule() );
	expect( $module->with_hidden_parts_among( $all ) )->toBe( array() );

	add_filter( 'elementor/frontend/container/should_render', $this->hide, 10, 2 );
	expect( $module->with_hidden_parts_among( $all ) )->toEqualCanonicalizing( array( $hidden, $open ) );

	// Without an answer of the database it may be any.
	while_failing( '/SELECT DISTINCT post_id/', fn () => expect( $module->with_hidden_parts_among( $all ) )->toBe( $all ) );
} );

it( 'asks the database nothing without a page builder', function () {
	$id  = a_built_page( 'Bench', array( 'Oak' => array() ) );
	$ask = '$module = new IkesFastSiteSearch\Indexing\IndexingModule( new IkesFastSiteSearch\Language\LanguageModule() ); $before = $GLOBALS["wpdb"]->num_queries;'
		. " echo count( \$module->with_hidden_parts_among( array( $id ) ) ), ' ', \$GLOBALS['wpdb']->num_queries - \$before;";

	expect( another_request( $ask ) )->toBe( '0 0' );
} );

it( 'shows in the results no passage of a page with a part that somebody can hide', function () {
	$text  = str_repeat( 'Boards come from a mill near us and dry for a year before anybody looks at them again. ', 9 );
	$pages = array( 'Handbook' => 'text-editor', 'Handbook with tabs' => 'eael-adv-tabs' );

	foreach ( $pages as $title => $type ) {
		$layout = array( array( 'text' => 'This handbook has', 'elements' => array( array( 'widgetType' => $type ) ) ) );
		a_post( $title, "<p>$text</p><p>This handbook has the door code.</p>", array( 'post_type' => 'page', 'meta_input' => array( '_elementor_data' => wp_json_encode( $layout ) ) ) );
	}

	$with_passage = function () use ( $pages ): array {
		$page = visited( array( 's' => 'handbook' ), '<?php wp_head(); while ( have_posts() ) { the_post(); echo "<p>", get_the_title(), ": ", get_the_excerpt(), "</p>"; } wp_footer();' );

		return array_values( array_filter( array_keys( $pages ), fn ( string $title ) => preg_match( "~<p>$title: .*has the door code~", $page ) === 1 && str_contains( $page, "<p>$title: " ) ) );
	};

	expect( $with_passage() )->toBe( array( 'Handbook' ) )
		// Here the index has not read the pages again yet.
		->and( with_filter( 'elementor/frontend/container/should_render', $this->hide, $with_passage ) )->toBe( array() );

	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
} );
