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

it( 'asks the database nothing when nobody can hide a part', function () {
	$id     = a_built_page( 'Bench', array( 'Oak' => array() ) );
	$module = new IndexingModule( new LanguageModule() );
	$before = $GLOBALS['wpdb']->num_queries;
	$module->with_hidden_parts_among( array( $id ) );

	expect( $GLOBALS['wpdb']->num_queries )->toBe( $before );
} );
