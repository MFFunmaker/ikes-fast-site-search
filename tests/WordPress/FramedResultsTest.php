<?php

/**
 * The site's own page of results in the frame on the settings page: who gets it, and what it shows.
 */

use IkesFastSiteSearch\Searching\Domain\MarkLook;
use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\PassageUse;
use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;
use IkesFastSiteSearch\Searching\WordPress\FramedResults;

/** As most themes are, with what stands in the place of "%s" for each result. */
const A_THEME = '<!DOCTYPE html><html <?php language_attributes(); ?>><head><?php wp_head(); ?></head><body><?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); %s } wp_footer(); ?></body></html>';

beforeEach( function () {
	empty_site();
	wp_set_current_user( 1 );
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	// As on a site whose visitors see no marks at all. Only the frame has some then.
	update_option( OptionMarks::OPTION, array( 'on' => false, 'look' => 'line', 'color' => '#2a7dd4', 'passage' => 'automatic' ) );
} );

afterEach( function () {
	wp_set_current_user( 0 );
	remove_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX );
	unset( $_GET[ FramedResults::NAME ], $_GET[ FramedResults::PASSAGE ], $GLOBALS['show_admin_bar'] );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
} );

/**
 * The page at the address that the settings page has, as whoever is logged in gets it.
 */
function framed( string $result = 'the_excerpt();' ): string {
	wp_parse_str( (string) wp_parse_url( FramedResults::url(), PHP_URL_QUERY ), $query );
	$_GET = $query + $_GET;

	return visited( array( 's' => 'oak' ), str_contains( $result, '<!-- wp:' ) ? $result : sprintf( A_THEME, $result ) );
}

it( 'has marks in it, also while visitors see none', function () {
	expect( framed() )->toContain( '<mark class="ikes-fast-site-search-mark">oak</mark>' )
		->toContain( 'text-decoration-color:#2a7dd4' );

	// And nobody else gets any of that.
	unset( $_GET[ FramedResults::NAME ] );
	expect( visited( array( 's' => 'oak' ), sprintf( A_THEME, 'the_excerpt();' ) ) )->toContain( 'made of oak' )->not->toContain( '<mark' )
		->and( get_option( OptionMarks::OPTION )['on'] )->toBeFalse();
} );

it( 'is an ordinary page of results for everybody else, whatever the address says', function ( Closure $visit ) {
	$page = $visit( FramedResults::url() );

	expect( $page )->toContain( 'made of oak' )
		->not->toContain( '<mark' )
		->not->toContain( FramedResults::NAME )
		->not->toContain( ' inert' );
} )->with( array(
	'a visitor with the address of the owner'     => array( function (): string {
		framed();
		wp_set_current_user( 0 );

		return visited( array( 's' => 'oak' ), sprintf( A_THEME, 'the_excerpt();' ) );
	} ),
	'another owner with that address'             => array( function (): string {
		framed();
		wp_set_current_user( wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'role' => 'administrator' ) ) );

		return visited( array( 's' => 'oak' ), sprintf( A_THEME, 'the_excerpt();' ) );
	} ),
	'an editor with an address of his own'        => array( function (): string {
		wp_set_current_user( wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'role' => 'editor' ) ) );

		return framed();
	} ),
	'the owner, whom somebody has sent a link'    => array( function (): string {
		$_GET[ FramedResults::NAME ] = '0123456789';

		return visited( array( 's' => 'oak' ), sprintf( A_THEME, 'the_excerpt();' ) );
	} ),
	'the owner, with something that is no number' => array( function (): string {
		$_GET[ FramedResults::NAME ] = array( '0123456789' );

		return visited( array( 's' => 'oak' ), sprintf( A_THEME, 'the_excerpt();' ) );
	} ),
) );

it( 'takes the choice of passages from the address, because that one has not been saved yet', function ( mixed $asked, PassageUse $expected ) {
	$_GET[ FramedResults::NAME ]    = wp_create_nonce( FramedResults::NAME );
	$_GET[ FramedResults::PASSAGE ] = $asked;

	expect( ( new FramedResults() )->marks( new Marks( false, MarkLook::LINE, '#2a7dd4', PassageUse::ALWAYS ) ) )->toEqual( new Marks( true, MarkLook::LINE, '#2a7dd4', $expected ) );
} )->with( array(
	array( 'never', PassageUse::NEVER ),
	array( 'automatic', PassageUse::AUTOMATIC ),
	array( 'sometimes', PassageUse::ALWAYS ),
	array( array( 'never' ), PassageUse::ALWAYS ),
	array( null, PassageUse::ALWAYS ),
) );

it( 'is not kept by any cache', function () {
	// What a search does anyway comes before "then", and nobody can read the headers themselves here.
	$request = 'ob_start(); wp_set_current_user( 1 ); %s function batcache_cancel() { echo "batcache "; }'
		. ' add_action( "litespeed_control_set_nocache", fn () => print( "litespeed " ) ); add_filter( "nocache_headers", function ( $headers ) { echo "headers "; return $headers; } );'
		. ' wp( "s=oak" ); remove_action( "template_redirect", "redirect_canonical" ); echo "then "; do_action( "template_redirect" ); echo (int) defined( "DONOTCACHEPAGE" );';
	$address = sprintf( '$_GET["%1$s"] = wp_create_nonce( "%1$s" );', FramedResults::NAME );

	expect( another_request( sprintf( $request, $address ) ) )->toEndWith( 'then headers litespeed batcache 1' )
		->and( another_request( sprintf( $request, '' ) ) )->toEndWith( 'then 0' );
} );

it( 'takes neither the keyboard nor room from the settings', function () {
	expect( framed() )->toMatch( '/<html lang="[^"]*" inert>/' )
		->and( is_admin_bar_showing() )->toBeFalse();

	unset( $_GET[ FramedResults::NAME ], $GLOBALS['show_admin_bar'] );
	remove_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX );
	visited( array( 's' => 'oak' ), sprintf( A_THEME, 'the_excerpt();' ) );
	expect( is_admin_bar_showing() )->toBeTrue();
} );

it( 'tells the settings page what the theme shows of a result, which is why there may be no marks', function ( string $result, string $shown ) {
	expect( framed( $result ) )->toContain( sprintf( '<meta name="%s" content="%s">', FramedResults::NAME, $shown ) );
} )->with( array(
	'excerpts'                                => array( 'the_excerpt();', 'excerpts' ),
	'excerpts in blocks'                      => array( '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-excerpt /--><!-- /wp:post-template --></div><!-- /wp:query -->', 'excerpts' ),
	'whole texts'                             => array( 'the_content();', 'texts' ),
	'whole texts of some, and excerpts of others' => array( 'the_excerpt(); the_content();', 'excerpts' ),
	'only titles'                             => array( '', '' ),
	'a text elsewhere on the page'            => array( '} echo apply_filters( "the_content", "Hello." ); if ( false ) {', '' ),
) );
