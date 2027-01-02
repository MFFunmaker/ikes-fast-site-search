<?php

/**
 * The settings page: who may use it, what it shows, and what visitors find after a change.
 */

use IkesFastSiteSearch\Administration\WordPress\FieldNames;
use IkesFastSiteSearch\Indexing\WordPress\Worker;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach( function () {
	empty_site();
	wp_set_current_user( 1 );
} );

afterEach( function () {
	unset( $GLOBALS['current_screen'], $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
	wp_set_current_user( 0 );
} );

/**
 * What the page asks for, as another request.
 *
 * @param array<string, mixed>|null $data
 */
function ask( string $method, string $path, ?array $data = null ): WP_REST_Response {
	$GLOBALS['wp_rest_server'] = null;
	[ $route, $query ]         = array( ...explode( '?', $path ), '' );
	$request                   = new WP_REST_Request( $method, "/ikes-fast-site-search/v1/$route" );
	wp_parse_str( $query, $params );
	$request->set_query_params( $params );

	if ( $data !== null ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $data ) );
	}

	return rest_do_request( $request );
}

/**
 * All settings, as the page sends them.
 *
 * @param array<string, mixed> $changed
 *
 * @return array<string, mixed>
 */
function settings( array $changed = array() ): array {
	return $changed + array(
		'weights'        => (object) array(),
		'synonyms'       => array(),
		'left_out_types' => array(),
		'meta_keys'      => array(),
	);
}

/**
 * How words are marked, as the page sends it. That is always all of it.
 *
 * @param array<string, mixed> $changed
 *
 * @return array<string, mixed>
 */
function marks( array $changed = array() ): array {
	return $changed + array(
		'on'      => true,
		'look'    => 'color',
		'color'   => 'auto',
		'passage' => 'automatic',
	);
}

/**
 * @param array<string, mixed> $changed
 */
function save_settings( array $changed ): void {
	$response = ask( 'POST', 'settings', settings( $changed ) );

	expect( $response->get_status() )->toBe( 200, (string) wp_json_encode( $response->get_data() ) );
	end_request();
}

/**
 * @param array<string, mixed> $changed
 *
 * @return array<string, mixed>|null
 */
function tried( string $search, array $changed = array() ): ?array {
	$response = ask( 'POST', 'preview', array( 'search' => $search ) + settings( $changed ) );
	expect( $response->get_status() )->toBe( 200, (string) wp_json_encode( $response->get_data() ) );

	return $response->get_data();
}

/**
 * The page as a browser gets it.
 *
 * @return array{html: string, script: string, data: array<string, mixed>, handles: list<string>} With what its scripts
 *     start from, and the plugin's own scripts and styles on it.
 */
function settings_page( string $screen = 'settings_page_ikes-fast-site-search' ): array {
	set_current_screen( $screen );
	new_request();
	$GLOBALS['submenu']          = array();
	// From the menu of WordPress, which only its own pages load.
	$GLOBALS['admin_page_hooks'] = array( 'options-general.php' => 'settings' );
	do_action( 'admin_menu' );
	do_action( "admin_print_styles-$screen" );

	ob_start();
	do_action( 'settings_page_ikes-fast-site-search' );
	$html = (string) ob_get_clean();
	// Or the plugin would leave the searches that follow to WordPress, as it does in the admin.
	unset( $GLOBALS['current_screen'] );
	$before = wp_scripts()->registered['ikes-fast-site-search-page']->extra['before'] ?? array();
	$script = (string) end( $before );
	preg_match( '/^window\.ikesFastSiteSearch\.start = (.*);$/s', $script, $match );

	return array(
		'html'    => $html,
		'script'  => $script,
		'data'    => json_decode( $match[1] ?? '[]', true ),
		'handles' => array_values( preg_grep( '/^ikes-fast-site-search/', array( ...wp_scripts()->queue, ...wp_styles()->queue ) ) ),
	);
}

it( 'answers only who may change the settings of the site', function ( string $method, string $path, ?array $data ) {
	a_post( 'Oak cabinet' );
	expect( ask( $method, $path, $data )->get_status() )->toBe( 200 );

	$options = fn () => array_map( get_option( ... ), array( 'ikes_fast_site_search_index', 'ikes_fast_site_search_tuning', 'ikes_fast_site_search_marks' ) );
	$before  = $options();
	wp_set_current_user( wp_insert_user( array( 'user_login' => 'thessaly', 'user_pass' => 'x', 'role' => 'editor' ) ) );
	expect( ask( $method, $path, $data )->get_status() )->toBe( 403 );

	wp_set_current_user( 0 );
	expect( ask( $method, $path, $data )->get_status() )->toBe( 401 )
		->and( $options() )->toBe( $before );
} )->with( array(
	'preview'       => array( 'POST', 'preview', array( 'search' => 'oak' ) + settings() ),
	'settings'      => array( 'POST', 'settings', settings( array( 'weights' => array( 'title' => 9 ) ) ) ),
	'marked words'  => array( 'POST', 'settings', array( 'marks' => marks( array( 'on' => false ) ) ) ),
	'index'         => array( 'GET', 'index', null ),
	'work'          => array( 'POST', 'index/work', null ),
	'rebuild'       => array( 'POST', 'index/rebuild', null ),
	'custom fields' => array( 'GET', 'custom-fields', null ),
	'words'         => array( 'POST', 'words', array( 'words' => array( 'oak' ) ) ),
	'a rule'        => array( 'GET', 'left-out?rule=term:1', null ),
	'choices'       => array( 'GET', 'left-out/choices?about=pages', null ),
	'single items'  => array( 'GET', 'left-out/single', null ),
) );

it( 'changes at once what visitors find first', function () {
	$title = a_post( 'Oak cabinet', 'Made of pine.' );
	$text  = a_post( 'Cabinet', 'Made of oak.' );
	expect( found( 'oak' ) )->toBe( array( $title, $text ) );

	save_settings( array( 'weights' => array( 'title' => 1, 'content' => 10 ) ) );
	expect( found( 'oak' ) )->toBe( array( $text, $title ) )
		// The index stays as it is.
		->and( index()->stage )->toBeNull();

	save_settings( array( 'weights' => array( 'title' => 0, 'content' => 1 ) ) );
	expect( found( 'oak' ) )->toBe( array( $text ) );

	save_settings( array( 'weights' => array( 'title' => 5, 'content' => 1 ) ) );
	expect( found( 'oak' ) )->toBe( array( $title, $text ) )
		->and( get_option( 'ikes_fast_site_search_tuning' )['weights'] )->toBe( array() );
} );

it( 'finds the synonyms of its owner in every direction', function () {
	$sofa  = a_post( 'A sofa' );
	$couch = a_post( 'Two couches' );
	expect( found( 'sofa' ) )->toBe( array( $sofa ) );

	save_settings( array( 'synonyms' => array( array( 'sofa', 'couch' ) ) ) );
	expect( found( 'sofa' ) )->toBe( array( $sofa, $couch ) )
		->and( found( 'sofas' ) )->toEqualCanonicalizing( array( $sofa, $couch ) )
		->and( found( 'couch' ) )->toEqualCanonicalizing( array( $sofa, $couch ) );
} );

it( 'keeps everything as it was when some of it makes no sense', function ( array $changed, string $code, ?array $words = null ) {
	save_settings( array( 'weights' => array( 'title' => 7 ), 'synonyms' => array( array( 'sofa', 'couch' ) ) ) );
	$options  = fn () => array( get_option( 'ikes_fast_site_search_tuning' ), get_option( 'ikes_fast_site_search_selection' ), get_option( 'ikes_fast_site_search_index' ), get_option( 'ikes_fast_site_search_marks' ) );
	$before   = $options();
	$response = ask( 'POST', 'settings', array( 'weights' => $changed['weights'] ?? array( 'title' => 2 ) ) + settings( $changed ) );

	expect( $response->get_status() )->toBe( 400 )
		->and( $response->get_data()['code'] )->toBe( $code )
		->and( $response->get_data()['data']['words'] ?? null )->toBe( $words )
		->and( $options() )->toBe( $before );
} )->with( array(
	'several words as a synonym' => array( array( 'synonyms' => array( array( 'sofa', 'day bed' ) ) ), 'ikes_fast_site_search_unusable_words', array( 'day bed' ) ),
	'nothing to find'            => array( array( 'left_out_types' => array( 'post', 'page' ) ), 'ikes_fast_site_search_nothing_found' ),
	'a weight below nothing'     => array( array( 'weights' => array( 'title' => -1 ) ), 'ikes_fast_site_search_failed' ),
	'a weight above the most'    => array( array( 'weights' => array( 'title' => 11 ) ), 'ikes_fast_site_search_failed' ),
	'a weight in words'          => array( array( 'weights' => array( 'title' => 'much' ) ), 'rest_invalid_param' ),
	'synonyms without sets'      => array( array( 'synonyms' => array( 5 => array( array( 'sofa' ) ) ) ), 'rest_invalid_param' ),
	'a rule that is none'        => array( array( 'rules' => array( 'term:1', "older:2:post' OR 1=1" ) ), 'ikes_fast_site_search_failed' ),
	'rules that are no texts'    => array( array( 'rules' => array( array( 'term:1' ) ) ), 'rest_invalid_param' ),
	'a look that there is not'   => array( array( 'marks' => marks( array( 'look' => 'blink' ) ) ), 'rest_invalid_param' ),
	'a color with a style in it' => array( array( 'marks' => marks( array( 'color' => '#ffd54f}body{display:none' ) ) ), 'rest_invalid_param' ),
	'passages in another way'    => array( array( 'marks' => marks( array( 'passage' => 'sometimes' ) ) ), 'rest_invalid_param' ),
	'only some of the marks'     => array( array( 'marks' => array( 'on' => false ) ), 'rest_invalid_param' ),
	'marks with something else'  => array( array( 'marks' => marks( array( 'share' => 12 ) ) ), 'rest_invalid_param' ),
) );

it( 'changes only what it is sent, and tells what is saved now, also what somebody else has changed', function ( array $sent ) {
	$before = array(
		'weights'        => array( 'title' => 7, 'content' => 3 ),
		'synonyms'       => array( array( 'sofa', 'couch' ) ),
		'left_out_types' => array( 'page' ),
		'meta_keys'      => array( 'colour' ),
		'rules'          => array( 'term:1' ),
		'marks'          => marks( array( 'color' => '#a6e3a1' ) ),
	);
	save_settings( $before );
	$response = ask( 'POST', 'settings', $sent );
	expect( $response->get_status() )->toBe( 200, (string) wp_json_encode( $response->get_data() ) );
	$saved = $response->get_data()['saved'];

	expect( array_intersect_key( $saved, $before ) )->toMatchArray( array_diff_key( $sent + $before, array( 'weights' => 1 ) ) )
		->and( $saved['weights'] )->toMatchArray( ( $sent['weights'] ?? array() ) + $before['weights'] )
		->and( array_keys( $saved['labels'] ) )->toBe( array_keys( $saved['weights'] ) )
		->and( $saved['labels']['title'] )->toBe( 'Title' );

	// And the page shows the same when it is loaded again.
	end_request();
	$data = settings_page()['data'];
	expect( array_column( $data['fields'], 'weight', 'name' ) )->toEqual( $saved['weights'] )
		->and( $data['synonyms'] )->toBe( $saved['synonyms'] )
		->and( array_column( $data['rules'], 'rule' ) )->toBe( $saved['rules'] )
		->and( $data['marks'] )->toBe( $saved['marks'] );
} )->with( array(
	'the weights'             => array( array( 'weights' => array( 'title' => 2 ) ) ),
	'the synonyms'            => array( array( 'synonyms' => array() ) ),
	'the kinds of content'    => array( array( 'left_out_types' => array() ) ),
	'the custom fields'       => array( array( 'meta_keys' => array( 'level', 'material' ) ) ),
	'the rules'               => array( array( 'rules' => array( 'older:2:post' ) ) ),
	'the marks'               => array( array( 'marks' => array( 'on' => false, 'look' => 'line', 'color' => '#2a7dd4', 'passage' => 'never' ) ) ),
	'a new field, as it is'   => array( array( 'meta_keys' => array( 'colour', 'level' ), 'weights' => array( 'meta:level' => 4 ) ) ),
	'a field that is removed' => array( array( 'meta_keys' => array(), 'weights' => array() ) ),
) );

it( 'does not say that something is saved when the database has refused it', function ( string $option, array $sent ) {
	$before = array( 'weights' => array( 'title' => 7 ), 'meta_keys' => array( 'colour' ), 'left_out_types' => array( 'page' ), 'marks' => marks( array( 'look' => 'bold' ) ) );
	save_settings( $before );
	$stored = get_option( $option );

	while_failing(
		"/^\s*(INSERT|UPDATE).*$option/s",
		function () use ( $sent ) {
			expect( ask( 'POST', 'settings', $sent )->get_status() )->toBe( 500 );
		}
	);
	expect( get_option( $option ) )->toBe( $stored );

	// The next time it works, and once more changes nothing, which is no failure.
	foreach ( array( 1, 2 ) as $time ) {
		expect( ask( 'POST', 'settings', $sent )->get_status() )->toBe( 200, "The $time. time" );
	}
} )->with( array(
	'a weight'          => array( 'ikes_fast_site_search_tuning', array( 'weights' => array( 'title' => 2 ) ) ),
	'synonyms'          => array( 'ikes_fast_site_search_tuning', array( 'synonyms' => array( array( 'sofa', ' couch ', 'sofa' ) ) ) ),
	'rules'             => array( 'ikes_fast_site_search_tuning', array( 'rules' => array( 'older:2:post', 'term:1' ) ) ),
	'marked words'      => array( 'ikes_fast_site_search_marks', array( 'marks' => marks( array( 'on' => false ) ) ) ),
	'custom fields'     => array( 'ikes_fast_site_search_selection', array( 'meta_keys' => array( 'level', 'colour' ) ) ),
	'a kind of content' => array( 'ikes_fast_site_search_selection', array( 'left_out_types' => array( 'a_type_that_is_gone' ) ) ),
) );

it( 'keeps what a field is worth whose plugin is off', function () {
	update_option( 'ikes_fast_site_search_tuning', array( 'weights' => array( 'taxonomy:brand' => 8.0, 'title' => 2.0 ), 'synonyms' => array() ) );
	save_settings( array( 'weights' => array( 'title' => 3 ) ) );

	expect( get_option( 'ikes_fast_site_search_tuning' )['weights'] )->toEqual( array( 'title' => 3, 'taxonomy:brand' => 8 ) );
} );

it( 'tries settings without changing anything for visitors', function () {
	$title   = a_post( 'Oak cabinet', 'Made of pine.' );
	$text    = a_post( 'Cabinet', 'Made of oak.' );
	$bench   = a_post( 'Bench', 'An acorn.' );
	$changed = array( 'weights' => array( 'title' => 1, 'content' => 10 ), 'synonyms' => array( array( 'oak', 'acorn' ) ) );
	$tried   = tried( 'oak', $changed );

	expect( array_column( $tried['posts'], 'before', 'id' ) )->toBe( array( $text => 2, $bench => null, $title => 1 ) )
		->and( $tried['total'] )->toBe( 3 )
		->and( $tried['corrections'] )->toBe( array() )
		->and( $tried['posts'][0]['title'] )->toBe( 'Cabinet' )
		->and( array_keys( $tried['posts'][0]['evidence'][0][0]['1'] ) )->toBe( array( 'content' ) )
		->and( (array) $tried['labels'] )->toMatchArray( array( 'title' => 'Title', 'content' => 'Text' ) )
		->and( (array) $tried['weights'] )->toEqual( array( 'title' => 1, 'content' => 10 ) )
		->and( $tried['posts'][0]['url'] )->toBe( get_permalink( $text ) )
		->and( $tried['posts'][0]['type'] )->toBe( 'post' )
		->and( found( 'oak' ) )->toBe( array( $title, $text ) );

	// And it was no empty promise.
	save_settings( $changed );
	expect( found( 'oak' ) )->toBe( array( $text, $bench, $title ) );
} );

it( 'shows what is found without a kind of content, before there is an index without it', function () {
	$post = a_post( 'Oak cabinet' );
	a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );

	expect( array_column( tried( 'oak', array( 'left_out_types' => array( 'page' ) ) )['posts'], 'id' ) )->toBe( array( $post ) );
} );

it( 'gives the page all it needs to rank by itself', function () {
	foreach ( range( 1, 12 ) as $i ) {
		$posts[] = a_post( "Oak cabinet $i" );
	}

	$posts[] = a_post( 'Bench', 'Made of oak.', array( 'post_type' => 'page' ) );
	$changed = array( 'left_out_types' => array( 'page' ) );

	expect( tried( 'oak' )['posts'] )->toHaveCount( 8 )
		->and( array_column( tried( 'oak', array( 'thorough' => true, 'weights' => array( 'title' => 5, 'content' => 1 ) ) )['posts'], 'id' ) )->toEqualCanonicalizing( $posts )
		->and( tried( 'oak', array( 'thorough' => true ) + $changed )['total'] )->toBe( 12 );
} );

it( 'counts the posts that have a word', function () {
	a_post( 'Oak cabinet' );
	a_post( 'Two oaks', 'An oak.' );

	expect( (array) ask( 'POST', 'words', array( 'words' => array( 'oak', 'cabinets', 'elephant', '12' ) ) )->get_data() )->toBe( array( 'oak' => 2, 'cabinets' => 1, 'elephant' => 0, 12 => 0 ) )
		// A browser gets an object, whatever the words are.
		->and( wp_json_encode( ask( 'POST', 'words', array( 'words' => array() ) )->get_data() ) )->toBe( '{}' )
		->and( ask( 'POST', 'words', array( 'words' => array_fill( 0, 501, 'oak' ) ) )->get_status() )->toBe( 400 );
} );

it( 'tells what was looked for instead of a misspelled word', function () {
	a_post( 'Oak cabinets' );
	a_post( 'A cabinet' );

	expect( tried( 'cabnet' )['corrections'] )->toBe( array( array( 'typed' => 'cabnet', 'meant' => array( 'cabinet', 'cabinets' ) ) ) );
} );

it( 'takes no word for a misspelled one that a post can do without, as visitors are told', function () {
	a_post( 'Cabinet wish' );

	expect( tried( 'cabinet with' ) )
		->total->toBe( 1 )
		->corrections->toBe( array() );
} );

it( 'has no preview of what WordPress answers', function ( string $search ) {
	a_post( 'Oak cabinet' );

	expect( tried( $search ) )->toBeNull();
} )->with( array( '"oak cabinet"', 'oak -pine', '???' ) );

it( 'takes a search as it was typed', function () {
	$id = a_post( "O'Neill \\ Söhne" );

	expect( array_column( tried( "o'neill \\ söhne" )['posts'], 'id' ) )->toBe( array( $id ) );
} );

it( 'makes a new index when other content is chosen, and the old one answers until then', function () {
	$post = a_post( 'Oak cabinet' );
	$page = a_post( 'Oak guide', '', array( 'post_type' => 'page', 'meta_input' => array( 'colour' => 'Turquoise' ) ) );
	$both = found( 'oak' );
	expect( found( 'turquoise' ) )->toBe( array() );

	$status = ask( 'POST', 'settings', settings( array( 'left_out_types' => array( 'post' ), 'meta_keys' => array( 'colour' ) ) ) )->get_data();
	expect( $status )->toMatchArray( array( 'searchable' => true, 'posts' => 2, 'stage' => 'reading', 'read' => 0, 'expected' => 1, 'held_up' => false, 'failures' => array() ) )
		->and( found( 'oak' ) )->toBe( $both )->toHaveCount( 2 );

	// The page does the work while it is open. Without it, the background does.
	expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse()
		->and( ask( 'POST', 'index/work' )->get_data() )->toMatchArray( array( 'stage' => null, 'posts' => 1, 'waiting' => 0 ) )
		->and( ask( 'GET', 'index' )->get_data() )->toMatchArray( array( 'stage' => null, 'posts' => 1 ) )
		->and( found( 'oak' ) )->toBe( array( $page ) )
		->and( found( 'turquoise' ) )->toBe( array( $page ) );

	// The same once more is no other choice.
	save_settings( array( 'left_out_types' => array( 'post' ), 'meta_keys' => array( 'colour' ) ) );
	expect( index()->stage )->toBeNull();

	save_settings( array() );
	expect( index()->stage )->toBe( 'reading' );
	background_work();
	expect( found( 'oak' ) )->toBe( $both )->toContain( $post );
} );

it( 'leaves the reading to the background where a plugin keeps posts for members', function () {
	$id        = a_post( 'Oak cabinet', 'The door code is zanzibar.' );
	$is_script = true;

	// In the admin and for its scripts some plugins say that nothing is protected.
	with_filter(
		'ikes_fast_site_search_members_only',
		function ( array $members_only ) use ( $id, &$is_script ) {
			return $is_script ? $members_only : array( ...$members_only, $id );
		},
		function () use ( $id, &$is_script ) {
			ask( 'POST', 'index/rebuild' );
			wp_clear_scheduled_hook( 'ikes_fast_site_search_work' );
			expect( ask( 'POST', 'index/work' )->get_data() )->toMatchArray( array( 'stage' => 'reading', 'read' => 0 ) );

			$is_script = false;
			background_work();
			expect( index()->stage )->toBeNull()
				->and( found( 'oak' ) )->toBe( array( $id ) )
				->and( found( 'zanzibar' ) )->toBe( array() );
		}
	);
} );

it( 'does not find a kind of content that is left out, not even when WordPress has to answer', function () {
	$post = a_post( 'Oak cabinet', 'Made of solid oak.' );
	$page = a_post( 'Oak guide', 'All about solid oak.', array( 'post_type' => 'page' ) );
	save_settings( array( 'left_out_types' => array( 'page' ) ) );
	background_work();

	expect( found( 'solid oak' ) )->toBe( array( $post ) )
		->and( found( '"solid oak"' ) )->toBe( array( $post ) )
		->and( found( 'oak -cabinet' ) )->toBe( array() )
		->and( found( '"solid oak"', array( 'post_type' => 'any' ) ) )->toBe( array( $post ) )
		// Another plugin may look for the words elsewhere too.
		->and( with_filter( 'posts_where', fn ( string $where ) => "$where OR 1 = 0", fn () => found( '"solid oak"' ) ) )->toBe( array( $post ) )
		->and( array_column( page_of_results( array( 's' => '' ) )->posts, 'ID' ) )->toBe( array( $post ) )
		// Code that names it gets it.
		->and( found( '"solid oak"', array( 'post_type' => 'page' ) ) )->toBe( array( $page ) );
} );

it( 'shows what a rule would change before anybody saves it, and what taking one away would', function () {
	$category = wp_insert_term( 'Reports', 'category' )['term_id'];
	$report   = a_post( 'Oak report', '', array( 'post_category' => array( $category ) ) );
	$old      = a_post( 'Oak table', '', array( 'post_type' => 'page', 'post_date' => '2001-01-01 00:00:00' ) );
	$single   = a_post( 'Oak bench' );
	$other    = a_post( 'Oak chest' );
	update_post_meta( $single, PostsLeftOut::SINGLE, '1' );
	save_settings( array( 'rules' => array( 'older:2:page' ) ) );
	expect( found( 'oak' ) )->toEqualCanonicalizing( array( $report, $other ) );

	$tried = tried( 'oak', array( 'rules' => array( "term:$category" ) ) );
	expect( array_column( $tried['posts'], 'before', 'id' ) )->toEqualCanonicalizing( array( $other => 1, $old => null ) )
		->and( $tried['total'] )->toBe( 2 )
		->and( array_column( tried( 'oak', array( 'rules' => array( "term:$category" ), 'thorough' => true ) )['posts'], 'id' ) )->toEqualCanonicalizing( array( $other, $old ) )
		->and( found( 'oak' ) )->toEqualCanonicalizing( array( $report, $other ) );

	// A page that was open while the plugin was updated sends no rules. Then they stay.
	expect( array_column( tried( 'oak' )['posts'], 'id' ) )->toEqualCanonicalizing( array( $report, $other ) );
	save_settings( array( 'weights' => array( 'title' => 9 ) ) );
	expect( get_option( 'ikes_fast_site_search_tuning' ) )->toBe( array( 'weights' => array( 'title' => 9.0 ), 'synonyms' => array(), 'rules' => array( 'older:2:page' ) ) );

	save_settings( array( 'rules' => array() ) );
	expect( found( 'oak' ) )->toEqualCanonicalizing( array( $report, $other, $old ) )
		// The index stays as it is.
		->and( index()->stage )->toBeNull();
} );

it( 'says in words what each rule leaves out, and how much', function () {
	$above   = wp_insert_term( 'News & Reports', 'category' )['term_id'];
	$below   = wp_insert_term( 'Alps', 'category', array( 'parent' => $above ) )['term_id'];
	$tag     = wp_insert_term( 'Alps', 'post_tag' )['term_id'];
	$help    = a_post( 'Help', '', array( 'post_type' => 'page' ) );
	$returns = a_post( 'Returns <em>& more</em>', '', array( 'post_type' => 'page', 'post_parent' => $help ) );
	a_post( 'Oak', '', array( 'post_category' => array( $below ) ) );
	a_post( 'Pine', '', array( 'post_category' => array( $above ), 'post_password' => 'secret' ) );
	a_post( 'Elm', '', array( 'post_category' => array( $above ), 'post_status' => 'draft' ) );
	a_post( 'Ash', '', array( 'post_category' => array( $above ), 'post_date' => current_time( 'mysql' ) ) );
	$gone = wp_insert_term( 'Gone', 'category' )['term_id'];
	wp_delete_term( $gone, 'category' );

	$rules = array(
		"term:$above"    => array( 'Everything in News & Reports', 2 ),
		"term:$below"    => array( 'Everything in News & Reports › Alps', 1 ),
		"term:$tag"      => array( 'Everything in Tags › Alps', 0 ),
		"term:$gone"     => array( 'Everything in a category that no longer exists', 0 ),
		'older:1:page'   => array( 'Pages older than a year', 2 ),
		'older:2:post'   => array( 'Posts older than 2 years', 1 ),
		'older:2:recipe' => array( 'recipe older than 2 years', 0 ),
		"below:$help"    => array( 'Help, and all pages below it', 2 ),
		"below:$returns" => array( 'Help › Returns & more (help/returns-more), and all pages below it', 1 ),
		'below:99999999' => array( 'A page that no longer exists, and all pages below it', 0 ),
	);

	foreach ( $rules as $rule => [ $label, $posts ] ) {
		expect( ask( 'GET', "left-out?rule=$rule" )->get_data() )->toEqual( array( 'rule' => $rule, 'label' => $label, 'posts' => $posts ) );
	}

	expect( ask( 'GET', 'left-out?rule=nonsense' )->get_status() )->toBe( 400 );

	// The same is on the page.
	save_settings( array( 'rules' => array_keys( $rules ) ) );
	$page = settings_page();
	expect( array_column( $page['data']['rules'], 'posts', 'label' ) )->toBe( array_column( $rules, 1, 0 ) )
		->and( $page['html'] )->toContain( 'Everything in News &amp; Reports › Alps', 'aria-label="Don’t leave out any more: Pages older than a year"' )
		->and( substr_count( $page['html'], 'data-rule="' ) )->toBe( count( $rules ) + 1 );
} );

it( 'suggests only searches that find something for visitors', function () {
	$reports = wp_insert_term( 'Reports', 'category' )['term_id'];
	a_post( 'Walnut table' );
	$single = a_post( 'Lonely chest', '', array( 'post_date' => '2021-01-01 00:00:00' ) );
	update_post_meta( $single, PostsLeftOut::SINGLE, '1' );

	// More than the page looks at, and all of them newer.
	foreach ( range( 1, 21 ) as $number ) {
		a_post( 'Alpine report', '', array( 'post_category' => array( $reports ), 'post_date' => '2022-01-01 00:00:00' ) );
	}

	expect( settings_page()['data']['searches'] )->toContain( 'alpine' );

	save_settings( array( 'rules' => array( "term:$reports" ) ) );
	$kept = a_post( 'Secret drawer', '', array( 'post_date' => '2023-01-01 00:00:00' ) );
	$page = with_filter(
		'ikes_fast_site_search_post_ids',
		fn ( array $ids ) => array_diff( $ids, array( $kept ) ),
		function () use ( $kept ) {
			do_action( 'ikes_fast_site_search_reindex', array( $kept ) );
			end_request();

			return settings_page()['data'];
		}
	);
	expect( $page['searches'] )->toEqualCanonicalizing( array( 'walnut', 'table' ) )
		->and( array_column( $page['preview']['posts'], 'title' ) )->toBe( array( 'Walnut table' ) );
} );

it( 'names what can be left out, each with what is above it', function () {
	$above = wp_insert_term( 'Reports', 'category' )['term_id'];
	$below = wp_insert_term( 'Alps', 'category', array( 'parent' => $above ) )['term_id'];
	$other = wp_insert_term( 'Reports A', 'category' )['term_id'];
	$tag   = wp_insert_term( 'étape', 'post_tag' )['term_id'];
	$help  = a_post( 'Help', '', array( 'post_type' => 'page' ) );
	$ships = a_post( 'Shipping', '', array( 'post_type' => 'page', 'post_parent' => $help, 'post_status' => 'private' ) );
	$isles = a_post( 'Islands', '', array( 'post_type' => 'page', 'post_parent' => $ships ) );
	a_post( 'Help with drafts', '', array( 'post_type' => 'page', 'post_status' => 'draft' ) );
	a_post( 'Help', 'This one is a post.' );

	$named = fn ( string $about, string $search = '' ) => array_map( fn ( array $group ) => array_column( $group['choices'], 'label', 'rule' ), array_column( ask( 'GET', "left-out/choices?about=$about&search=$search" )->get_data()['groups'], null, 'label' ) );

	expect( $named( 'terms' ) )->toBe( array(
		'Categories' => array( "term:$above" => 'Reports', "term:$below" => 'Reports › Alps', "term:$other" => 'Reports A', 'term:1' => 'Uncategorized' ),
		'Tags'       => array( "term:$tag" => 'étape' ),
	) )
		->and( $named( 'terms', 'ALP' ) )->toBe( array( 'Categories' => array( "term:$below" => 'Reports › Alps' ) ) )
		->and( $named( 'terms', '%25' ) )->toBe( array() )
		->and( $named( 'pages' ) )->toBe( array( 'Pages' => array( "below:$help" => 'Help', "below:$ships" => 'Help › Shipping', "below:$isles" => 'Help › Shipping › Islands' ) ) )
		->and( $named( 'pages', 'isl' ) )->toBe( array( 'Pages' => array( "below:$isles" => 'Help › Shipping › Islands' ) ) )
		->and( ask( 'GET', 'left-out/choices?about=posts' )->get_status() )->toBe( 400 );
} );

it( 'finds names with an "&" in them, which WordPress keeps as HTML or not', function () {
	$term = wp_insert_term( 'News & Reports', 'category' )['term_id'];
	$html = a_post( 'Questions &amp; answers', '', array( 'post_type' => 'page' ) );
	$text = a_post( 'Questions & more', '', array( 'post_type' => 'page' ) );
	expect( array( get_term( $term )->name, get_post( $html )->post_title, get_post( $text )->post_title ) )->toBe( array( 'News &amp; Reports', 'Questions &amp; answers', 'Questions & more' ) );

	$rules = fn ( string $about, string $search ) => array_column( ask( 'GET', "left-out/choices?about=$about&search=" . rawurlencode( $search ) )->get_data()['groups'][0]['choices'] ?? array(), 'rule' );

	expect( $rules( 'terms', 'news & rep' ) )->toBe( array( "term:$term" ) )
		->and( $rules( 'pages', 'questions &' ) )->toBe( array( "below:$html", "below:$text" ) );
} );

it( 'adds the end of the address where the name and what is above it are the same', function () {
	$page   = fn ( string $title, int $above = 0 ) => a_post( $title, '', array( 'post_type' => 'page', 'post_parent' => $above ) );
	$first  = $page( 'Contact' );
	$second = $page( 'Contact' );
	$berlin = $page( 'Berlin', $second );
	$oak    = $page( 'Oak' );
	$oak_2  = $page( 'Oak' );
	$care   = $page( 'Care', $oak );
	$care_2 = $page( 'Care', $oak_2 );
	$ja     = $page( '連絡' );
	$ja_2   = $page( '連絡' );
	a_post( 'Berlin', '', array( 'post_type' => 'page', 'post_status' => 'draft', 'post_parent' => $second ) );
	$alps   = wp_insert_term( 'Alps & more', 'category' )['term_id'];
	$alps_2 = wp_insert_term( 'Alps & more', 'category', array( 'slug' => 'summer' ) )['term_id'];
	$tag    = wp_insert_term( 'Alps & more', 'post_tag' )['term_id'];

	$pages = array(
		$first  => 'Contact (contact)',
		$second => 'Contact (contact-2)',
		$berlin => 'Contact › Berlin',
		$oak    => 'Oak (oak)',
		$oak_2  => 'Oak (oak-2)',
		$care   => 'Oak › Care (oak/care)',
		$care_2 => 'Oak › Care (oak-2/care)',
		$ja     => '連絡 (連絡)',
		$ja_2   => '連絡 (連絡-2)',
	);
	$terms = array( $alps => 'Alps & more (alps-more)', $alps_2 => 'Alps & more (summer)', $tag => 'Alps & more' );
	$named = function ( string $about, string $search ): array {
		$choices = array_merge( ...array_column( ask( 'GET', "left-out/choices?about=$about&search=" . rawurlencode( $search ) )->get_data()['groups'], 'choices' ) );

		return array_combine( array_map( fn ( array $choice ) => (int) substr( strstr( $choice['rule'], ':' ), 1 ), $choices ), array_column( $choices, 'label' ) );
	};
	$label = fn ( string $rule ) => ask( 'GET', "left-out?rule=$rule" )->get_data()['label'];

	expect( $named( 'pages', '' ) )->toBe( $pages )
		->and( $named( 'terms', 'alps' ) )->toBe( $terms );

	foreach ( $pages as $id => $name ) {
		expect( $label( "below:$id" ) )->toBe( "$name, and all pages below it" );
	}

	expect( $label( "term:$alps_2" ) )->toBe( 'Everything in Alps & more (summer)' )
		->and( $label( "term:$tag" ) )->toBe( 'Everything in Tags › Alps & more' );
} );

it( 'tells pages apart whose names only look the same once the address is there, or in the browser', function () {
	wp_set_current_user( 1 );
	$page  = fn ( string $title, string $slug ) => a_post( $title, '', array( 'post_type' => 'page', 'post_name' => $slug ) );
	$first = $page( 'Contact', 'contact' );
	$two   = $page( 'Contact', 'contact-2' );
	$named = $page( 'Contact (contact-2)', 'elsewhere' );
	$html  = $page( 'Questions &amp; answers', 'html' );
	$text  = $page( 'Questions & answers', 'text' );
	$wide  = $page( 'Questions  & answers', 'wide' );
	$two_s = $page( 'Opening  hours', 'hours' );
	$three = $page( 'Opening   hours', 'hours-2' );
	$long  = $page( str_repeat( 'Long ', 1800 ) . 'name', 'long' );
	// WordPress makes an address of this that is no text.
	$bad   = $page( '100%bad', '' );
	$bad_2 = $page( '100%bad', '' );
	$alone = $page( 'Help (desk)', 'desk' );
	expect( mb_check_encoding( rawurldecode( get_post( $bad )->post_name ), 'UTF-8' ) )->toBeFalse();

	$pages = array(
		$first => 'Contact (contact)',
		$two   => "Contact (contact-2) ($two)",
		$named => "Contact (contact-2) ($named)",
		$html  => 'Questions & answers (html)',
		$text  => 'Questions & answers (text)',
		$wide  => 'Questions & answers (wide)',
		$two_s => 'Opening hours (hours)',
		$three => 'Opening hours (hours-2)',
		$bad   => '100%bad (100%bad)',
		$bad_2 => '100%bad (100%bad-2)',
		$alone => 'Help (desk)',
	);
	$offered = array_column( ask( 'GET', 'left-out/choices?about=pages' )->get_data()['groups'][0]['choices'], 'label', 'rule' );
	$rules   = array_map( fn ( int $id ) => "below:$id", array_keys( $pages ) );

	expect( array_intersect_key( $offered, array_flip( $rules ) ) )->toEqual( array_combine( $rules, $pages ) );

	save_settings( array( 'rules' => array( ...$rules, "below:$long" ) ) );
	// Some hosts throw long statements away.
	[ $page, $thrown_away ] = without_long_selects( fn () => settings_page() );
	$read                   = array_column( $page['data']['rules'], 'label', 'rule' );
	expect( $thrown_away )->toBe( array() )
		->and( $read[ "below:$long" ] )->toEndWith( 'Long name (long), and all pages below it' );
	unset( $read[ "below:$long" ] );
	expect( $read )->toEqual( array_map( fn ( string $name ) => "$name, and all pages below it", array_combine( $rules, $pages ) ) )
		->and( $page['html'] )->toContain( '100%bad (100%bad), and all' );
} );

it( 'says of which kind a page is that is left out with those below it, where that is none of the usual ones', function () {
	wp_set_current_user( 1 );
	register_post_type( 'guide', array( 'public' => true, 'hierarchical' => true, 'label' => 'Guides' ) );

	try {
		$page  = a_post( 'Contact', '', array( 'post_type' => 'page' ) );
		$guide = a_post( 'Contact', '', array( 'post_type' => 'guide' ) );
		$label = fn ( int $id ) => ask( 'GET', "left-out?rule=below:$id" )->get_data()['label'];

		expect( $label( $page ) )->toBe( 'Contact, and all pages below it' )
			->and( $label( $guide ) )->toBe( 'Guides › Contact, and all pages below it' );
	} finally {
		unregister_post_type( 'guide' );
	}
} );

it( 'asks for a part of the name where there is too much for one list', function () {
	global $wpdb;
	$wpdb->query( "INSERT INTO $wpdb->posts ( post_title, post_type, post_status, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', array_map( fn ( int $number ) => "( 'Page $number', 'page', 'publish', '', '', '', '', '' )", range( 1000, 1500 ) ) ) );

	$all  = ask( 'GET', 'left-out/choices?about=pages' )->get_data();
	$some = ask( 'GET', 'left-out/choices?about=pages&search=99' )->get_data();

	expect( $all['groups'][0]['choices'] )->toHaveCount( 500 )
		->and( $all['has_more'] )->toBeTrue()
		->and( array_column( $some['groups'][0]['choices'], 'label' ) )->toBe( array( 'Page 1099', 'Page 1199', 'Page 1299', 'Page 1399', 'Page 1499' ) )
		->and( $some['has_more'] )->toBeFalse();
} );

it( 'names the posts that were left out one by one', function () {
	a_post( 'Oak table' );
	expect( settings_page() )
		->data->single->toBe( 0 )
		->html->toContain( 'Each one has a checkbox for it where you edit it.' )->not->toContain( 'data-show-single' );

	$old = a_post( 'Oak <b>bench</b>', '', array( 'post_date' => '2001-01-01 00:00:00' ) );
	$new = a_post( 'Oak chest', '', array( 'post_type' => 'page' ) );
	array_map( fn ( int $id ) => update_post_meta( $id, PostsLeftOut::SINGLE, '1' ), array( $old, $new ) );
	end_request();

	expect( settings_page() )
		->data->single->toBe( 2 )
		->html->toContain( 'data-show-single' )
		->and( ask( 'GET', 'left-out/single' )->get_data() )->toBe( array(
			'items' => array(
				array( 'title' => 'Oak chest', 'url' => admin_url( "post.php?post=$new&action=edit" ) ),
				array( 'title' => 'Oak bench', 'url' => admin_url( "post.php?post=$old&action=edit" ) ),
			),
			'total' => 2,
		) );
} );

it( 'finds a kind of content that a plugin brings later', function () {
	save_settings( array( 'left_out_types' => array( 'page' ) ) );
	register_post_type( 'recipe', array( 'public' => true ) );
	hourly_check();
	$recipe = a_post( 'Oak smoked cheese', '', array( 'post_type' => 'recipe' ) );
	a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );

	expect( found( 'oak' ) )->toBe( array( $recipe ) );
	unregister_post_type( 'recipe' );
} );

it( 'rebuilds the index when asked, but not while another process works on it', function () {
	$id   = a_post( 'Oak cabinet' );
	$lock = index_lock( new Database( another_connection() ) );
	expect( $lock->acquire() )->toBeTrue();

	try {
		$response = ask( 'POST', 'index/rebuild' );
		expect( $response->get_status() )->toBe( 409 )
			->and( $response->get_data()['message'] )->toContain( 'Another process' )
			->and( index()->stage )->toBeNull();
	} finally {
		$lock->release();
	}

	expect( ask( 'POST', 'index/rebuild' )->get_data()['stage'] )->toBe( 'reading' )
		->and( found( 'oak' ) )->toBe( array( $id ) );
	background_work();
	expect( index()->stage )->toBeNull()->and( found( 'oak' ) )->toBe( array( $id ) );
} );

it( 'does not forget a choice that is made while another process works on the index', function () {
	a_post( 'Oak cabinet' );
	$page = a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );
	$lock = index_lock( new Database( another_connection() ) );
	expect( $lock->acquire() )->toBeTrue();
	$status = fn () => array_intersect_key( ask( 'GET', 'index' )->get_data(), array( 'stage' => 1, 'outdated' => 1 ) );
	expect( $status() )->toBe( array( 'outdated' => false, 'stage' => null ) );

	try {
		save_settings( array( 'left_out_types' => array( 'post' ) ) );
		expect( found( 'oak' ) )->toHaveCount( 2 )
			// So the page knows that there is work to do.
			->and( $status() )->toBe( array( 'outdated' => true, 'stage' => null ) );
	} finally {
		$lock->release();
	}

	background_work();
	expect( found( 'oak' ) )->toBe( array( $page ) )
		->and( $status() )->toBe( array( 'outdated' => false, 'stage' => null ) );
} );

it( 'tells whether visitors find what was chosen, whatever else is done to the index', function () {
	a_post( 'Oak cabinet' );
	$is_outdated = fn () => ask( 'GET', 'index' )->get_data()['outdated'];

	expect( ask( 'POST', 'index/rebuild' )->get_data() )
		->stage->not->toBeNull()
		->outdated->toBeFalse();

	save_settings( array( 'meta_keys' => array( 'colour' ) ) );
	expect( $is_outdated() )->toBeTrue();
	// They still have an index with exactly this.
	save_settings( array() );
	expect( $is_outdated() )->toBeFalse();
} );

it( 'tells which posts hold a new index up, and why', function () {
	$id   = a_post( 'Oak &amp; pine' );
	$fail = fn ( array $fields, int $post_id ) => $post_id === $id ? throw new RuntimeException( 'No such oak' ) : $fields;

	with_filter( 'ikes_fast_site_search_fields', $fail, function () use ( $id ) {
		ask( 'POST', 'index/rebuild' );
		$status = ask( 'POST', 'index/work' )->get_data();

		expect( $status['held_up'] )->toBeTrue()
			->and( $status['searchable'] )->toBeTrue()
			->and( $status['failures'] )->toHaveCount( 1 )
			->and( $status['failures'][0]['title'] )->toBe( 'Oak & pine' )
			->and( $status['failures'][0]['reason'] )->toContain( 'No such oak' )
			->and( $status['failures'][0]['url'] )->toBe( get_edit_post_link( $id, 'raw' ) );
	} );
} );

it( 'tells which posts are found without what their blocks and shortcodes show, and why', function () {
	$id = a_post( 'Oak &amp; pine' );
	give_up_on( $id );
	$told = array( array( 'title' => 'Oak & pine', 'url' => get_edit_post_link( $id, 'raw' ), 'reason' => '[map]: No such key' ) );

	expect( ask( 'GET', 'index' )->get_data()['unprinted'] )->toBe( $told );
	[ 'html' => $html, 'data' => $data ] = settings_page();
	expect( $data['status']['unprinted'] )->toBe( $told )->and( $html )->toContain( 'data-unprinted' );

	rename_post( $id, 'Oak' );
	expect( ask( 'GET', 'index' )->get_data()['unprinted'] )->toBe( array() );
} );

it( 'tells that a changed pattern waits until the posts with it are found', function () {
	$pattern = a_post( 'Woods', 'Oak', array( 'post_type' => 'wp_block' ) );
	run_events();
	expect( ask( 'GET', 'index' )->get_data()['waiting'] )->toBe( 0 );

	rename_post( $pattern, 'Other woods' );
	expect( ask( 'GET', 'index' )->get_data()['waiting'] )->toBe( 1 );

	run_events();
	expect( ask( 'GET', 'index' )->get_data()['waiting'] )->toBe( 0 );
} );

it( 'tells the page where to have the work done that only visitors can do, and again with every answer because the address expires', function () {
	$prefix = 'http://example.test/wp-cron.php?ikes_fast_site_search_work=';

	foreach ( array( settings_page()['data']['status'], ask( 'POST', 'index/work' )->get_data(), ask( 'POST', 'index/rebuild' )->get_data() ) as $status ) {
		expect( $status['cron'] ?? '' )->toStartWith( $prefix )
			->and( Worker::is_valid_cron_token( substr( $status['cron'], strlen( $prefix ) ) ) )->toBeTrue();
	}
} );

it( 'suggests the custom fields that people see, with what is in them', function () {
	a_post( 'Oak table', '', array( 'meta_input' => array( 'colour' => 'red', 'level' => '' ) ) );
	a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'colour' => 'dark red', '_edit_lock' => '1', 'Größe' => 'L', '12' => 'x', 'isbn_code' => 'AB-1', 'supplierPrice' => '9' ) ) );
	a_post( 'Oak guide', '', array( 'post_type' => 'page', 'meta_input' => array( 'colour' => 'blue', 'level' => 'easy' ) ) );
	// Nobody finds these, so they are no reason to search a field.
	a_post( 'Order 7', '', array( 'post_type' => 'shop_order', 'meta_input' => array( 'customer' => 'Thessaly' ) ) );
	a_post( 'Oak draft', '', array( 'post_status' => 'draft', 'meta_input' => array( 'reviewer' => 'Ondine' ) ) );

	$fields = ask( 'GET', 'custom-fields' )->get_data();

	expect( array_column( $fields, 'label', 'name' ) )->toBe( array( 'colour' => 'Colour', 12 => '12', 'Größe' => 'Größe', 'isbn_code' => 'ISBN code', 'level' => 'Level', 'supplierPrice' => 'Supplier price' ) )
		->and( $fields[0]['samples'] )->toEqualCanonicalizing( array( 'red', 'dark red', 'blue' ) )
		->and( $fields[0]['posts'] )->toBe( array( array( 'type' => 'Posts', 'with' => 2, 'of' => 2 ), array( 'type' => 'Pages', 'with' => 1, 'of' => 1 ) ) )
		->and( array_column( $fields, 'example', 'name' )['level'] )->toBe( array( 'search' => 'easy', 'title' => 'Oak guide' ) )
		->and( array_column( $fields, 'kind', 'name' ) )->toMatchArray( array( 'colour' => 'text', 'isbn_code' => 'code', 'supplierPrice' => 'number' ) )
		->and( array_keys( array_filter( array_column( $fields, 'is_private', 'name' ) ) ) )->toBe( array( 'supplierPrice' ) );
} );

it( 'calls a custom field what a plugin calls it', function () {
	register_post_meta( 'page', 'wd_type', array( 'type' => 'string', 'single' => true, 'label' => 'Kind of <b>wood</b> &amp; colour' ) );
	$names = new FieldNames();

	expect( $names->of( 'wd_type' ) )->toBe( is_wp_version_compatible( '6.7' ) ? 'Kind of wood & colour' : 'Wd type' )
		->and( $names->of( '_' ) )->toBe( '_' )
		->and( $names->of( 'product-URL' ) )->toBe( 'Product URL' )
		->and( $names->of( 'countryOfOrigin' ) )->toBe( 'Country of origin' )
		// Somebody has already written this one for people.
		->and( $names->of( 'Care Instructions' ) )->toBe( 'Care Instructions' );

	unregister_post_meta( 'page', 'wd_type' );
} );

it( 'searches as if nothing was set when something else has written to the settings', function ( mixed $nonsense ) {
	$id = a_post( 'Oak cabinet' );
	update_option( 'ikes_fast_site_search_tuning', $nonsense );
	update_option( 'ikes_fast_site_search_selection', $nonsense );
	hourly_check();

	expect( found( 'oak' ) )->toBe( array( $id ) )
		->and( is_answered( array( 's' => 'oak' ) ) )->toBeTrue()
		->and( tried( 'oak' )['total'] )->toBe( 1 );
} )->with( array(
	'text'          => array( 'much' ),
	'other lists'   => array( array( 'weights' => 'much', 'synonyms' => 5, 'left_out_types' => 5, 'meta_keys' => null ) ),
	'other values'  => array( array( 'weights' => array( 'title' => 'much' ), 'synonyms' => array( 'sofa' ), 'left_out_types' => array( array() ), 'meta_keys' => array( null ) ) ),
	'a weight of 99' => array( array( 'weights' => array( 'title' => 99 ), 'synonyms' => array( array( array() ) ) ) ),
) );

it( 'shows the site as it is', function () {
	register_taxonomy( 'mood', 'post', array( 'public' => true, 'labels' => array( 'name' => 'Moods' ) ) );
	a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'colour' => 'red' ) ) );
	a_post( 'Oak guide', '', array( 'post_type' => 'page' ) );
	save_settings( array( 'weights' => array( 'title' => 9, 'taxonomy:mood' => 0 ), 'synonyms' => array( array( 'sofa', 'couch' ) ), 'left_out_types' => array( 'page' ), 'meta_keys' => array( 'colour' ) ) );
	background_work();

	[ 'html' => $html, 'data' => $data, 'handles' => $handles ] = settings_page();
	$fields = array_column( $data['fields'], null, 'label' );

	expect( array_keys( $fields ) )->toBe( array( 'Title', 'Categories', 'Moods', 'Tags', 'Excerpt', 'Text', 'Author', 'Colour' ) )
		->and( $fields['Title'] )->toEqual( array( 'name' => 'title', 'label' => 'Title', 'weight' => 9, 'usual' => 5, 'is_custom' => false ) )
		->and( $fields['Moods']['weight'] )->toEqual( 0 )
		->and( $fields['Colour']['is_custom'] )->toBeTrue()
		->and( $data['synonyms'] )->toBe( array( array( 'sofa', 'couch' ) ) )
		->and( array_column( $data['types'], 'is_found', 'name' ) )->toBe( array( 'post' => true, 'page' => false ) )
		->and( $data['status']['posts'] )->toBe( 1 )
		// Its first search is one that finds something.
		->and( $data['search'] )->toBe( 'cabinet' )
		->and( array_column( $data['preview']['posts'], 'title' ) )->toBe( array( 'Oak cabinet' ) )
		->and( (array) $data['words'] )->toBe( array( 'sofa' => 0, 'couch' => 0 ) )
		->and( $html )->toContain( 'data-word="sofa"', 'data-word="couch"', 'id="fss-field-taxonomy%3Amood"', 'data-custom' )
		->and( substr_count( $html, 'type="range"' ) )->toBe( 8 + 1 )
		->and( $handles )->toContain( 'ikes-fast-site-search', 'ikes-fast-site-search-ranking' );

	unregister_taxonomy( 'mood' );
} );

it( 'has tabs with addresses of their own, and the settings of all of them on the page', function ( mixed $asked, string $shown ) {
	$_GET['tab'] = $asked;
	$tags        = new WP_HTML_Tag_Processor( settings_page()['html'] );
	$tabs        = array();
	$sections    = array();
	unset( $_GET['tab'] );

	while ( $tags->next_tag() ) {
		if ( $tags->get_attribute( 'data-tab' ) ) {
			$tabs[ $tags->get_attribute( 'data-tab' ) ] = array( $tags->get_attribute( 'href' ), $tags->get_attribute( 'aria-current' ) );
		} elseif ( $tags->get_tag() === 'SECTION' ) {
			$sections[ $tags->get_attribute( 'aria-labelledby' ) ] = array( $tags->get_attribute( 'data-on' ), $tags->get_attribute( 'hidden' ) );
		} elseif ( $tags->get_tag() === 'ASIDE' ) {
			// What is tried there is how results are ranked, and what is found at all.
			$preview = $tags->get_attribute( 'hidden' );
		}
	}

	$address = 'http://example.test/wp-admin/options-general.php?page=ikes-fast-site-search&tab=';
	$is_on   = fn ( string $tab ) => array( $tab, $tab === $shown ? null : true );

	expect( $tabs )->toBe( array(
		'ranking' => array( $address . 'ranking', $shown === 'ranking' ? 'page' : null ),
		'content' => array( $address . 'content', $shown === 'content' ? 'page' : null ),
		'site'    => array( $address . 'site', $shown === 'site' ? 'page' : null ),
	) )->and( $sections )->toMatchArray( array(
		'fss-fields'   => $is_on( 'ranking' ),
		'fss-synonyms' => $is_on( 'ranking' ),
		'fss-types'    => $is_on( 'content' ),
		'fss-marks'    => $is_on( 'site' ),
	) )->and( $preview )->toBe( $shown === 'site' ? true : null );
} )->with( array(
	'the plain address'         => array( null, 'ranking' ),
	'Ranking'                   => array( 'ranking', 'ranking' ),
	'Content'                   => array( 'content', 'content' ),
	'On your site'              => array( 'site', 'site' ),
	'a tab that there is not'   => array( 'weather', 'ranking' ),
	'something that is no name' => array( array( 'content' ), 'ranking' ),
) );

it( 'keeps how words are marked where each page of results can read it without asking the database', function () {
	$marks = marks( array( 'color' => '#a6e3a1', 'passage' => 'always' ) );
	$shown = function () {
		a_post( 'Kitchen', 'The cabinets are made of oak.' );

		return visited( array( 's' => 'oak' ), '<head><?php wp_head(); ?></head><?php the_post(); the_excerpt();' );
	};
	expect( $shown() )->toContain( 'currentcolor' );

	save_settings( array( 'marks' => $marks ) );
	expect( get_option( 'ikes_fast_site_search_marks' ) )->toEqual( $marks )
		->and( wp_load_alloptions( true ) )->toHaveKey( 'ikes_fast_site_search_marks' )
		->and( $shown() )->toContain( 'background:#a6e3a1' );

	// Some plugins that clean up a site turn that off. The choice still counts, and saving the same again turns it on.
	wp_set_option_autoload( 'ikes_fast_site_search_marks', false );
	expect( $shown() )->toContain( 'background:#a6e3a1' );
	save_settings( array( 'marks' => $marks ) );
	expect( wp_load_alloptions( true ) )->toHaveKey( 'ikes_fast_site_search_marks' );
} );

it( 'offers the colors of the theme, as far as a field for colors can have them', function () {
	$palette = array( '#FFCF5C', 'var(--brand)', '#abc', '#ffcf5c', '#12345680', '#16291f' );
	$colors  = array_map( fn ( string $color, int $i ) => array( 'slug' => "color-$i", 'name' => "Color $i", 'color' => $color ), $palette, array_keys( $palette ) );
	wp_clean_theme_json_cache();

	with_filter(
		'wp_theme_json_data_theme',
		fn ( WP_Theme_JSON_Data $data ) => $data->update_with( array( 'version' => 2, 'settings' => array( 'color' => array( 'palette' => $colors ) ) ) ),
		function () {
			$page = settings_page();

			expect( $page['data']['theme_colors'] )->toBe( array( '#ffcf5c', '#16291f' ) )
				->and( $page['html'] )->toContain( '<option value="#16291f">' );
		}
	);
	wp_clean_theme_json_cache();
} );

it( 'tells when other plugins have a say', function () {
	$others = fn () => array_intersect_key( settings_page()['data'], array( 'has_other_weights' => 1, 'has_other_contents' => 1 ) );

	expect( $others() )->toBe( array( 'has_other_weights' => false, 'has_other_contents' => false ) )
		->and( with_filter( 'ikes_fast_site_search_weights', fn ( array $weights ) => $weights, $others ) )->toBe( array( 'has_other_weights' => true, 'has_other_contents' => false ) )
		->and( with_filter( 'ikes_fast_site_search_post_ids', fn ( array $ids ) => $ids, $others ) )->toBe( array( 'has_other_weights' => false, 'has_other_contents' => true ) );

	// The browser would go by the slider of the text, although nobody's search looks there.
	$oak = a_post( 'Oak cabinet' );
	a_post( 'Table', 'Made of oak.' );
	with_filter( 'post_search_columns', fn () => array( 'post_title' ), function () use ( $oak, $others ) {
		expect( array_column( tried( 'oak' )['posts'], 'id' ) )->toBe( array( $oak ) )
			->and( $others()['has_other_weights'] )->toBeTrue();
	} );
} );

it( 'tells the page how the index writes the letters that are not the same in all languages', function ( string $locale, array $expected ) {
	with_filter( 'pre_option_WPLANG', fn () => $locale, function () use ( $locale, $expected ) {
		$letters = settings_page()['data']['letters'];

		expect( $letters )->toMatchArray( $expected );

		foreach ( $letters as $letter => $written ) {
			expect( ( new LanguageModule() )->analysis( $locale )->tokenizer->count( "x{$letter}x" )->counts )->toBe( array( "x{$written}x" => 1 ) );
		}
	} );
} )->with( array(
	'English' => array(
		'',
		array(
			'ö' => 'o',
			'å' => 'a',
			'ß' => 's',
		),
	),
	'German'  => array(
		'de_DE',
		array(
			'ö' => 'oe',
			'å' => 'a',
			'ß' => 'ss',
		),
	),
	'Danish'  => array(
		'da_DK',
		array(
			'ö' => 'o',
			'å' => 'aa',
			'ø' => 'oe',
		),
	),
	'Serbian' => array( 'sr_RS', array( 'đ' => 'dj' ) ),
) );

it( 'warns when it can not tell which posts a membership plugin protects', function () {
	$told = fn () => settings_page()['data']['unknown_memberships'];
	$html = fn () => settings_page()['html'];

	expect( $told() )->toBe( array() )->and( $html() )->not->toContain( 'are protected with' )->not->toContain( 'For now all results show' );

	with_filter( 'pre_option_active_plugins', fn () => array( 'ikes-fast-site-search/ikes-fast-site-search.php', 'restrict-user-access/restrict-user-access.php', 'memberpress/memberpress.php', 'members/members.php', 'hello.php' ), function () use ( $told, $html ) {
		expect( $told() )->toBe( array( 'MemberPress', 'Restrict User Access' ) )
			->and( $html() )->toContain( 'which posts are protected with MemberPress and Restrict User Access. So' )->toContain( 'no result shows the passage' )
			// And next to the choice of passages.
			->toContain( 'For now all results show the excerpt of your theme, whatever you choose here. This plugin can’t tell which posts are protected with MemberPress and Restrict User Access.</p>' )
			// Somebody tells it.
			->and( with_filter( 'ikes_fast_site_search_members_only', fn ( array $ids ) => $ids, $told ) )->toBe( array() );
	} );

	// Without the function that it asks, a plugin that it knows is too old.
	with_filter( 'pre_option_active_plugins', fn () => array( 'advanced-access-manager/aam.php', 'content-control/content-control.php' ), fn () => expect( $told() )->toBe( array( 'Advanced Access Manager before version 7.0', 'Content Control before version 2.7.5' ) ) );
} );

it( 'shows what other plugins add as they call it, and lets the owner decide what it is worth', function () {
	$text  = fn ( array $fields ) => array_map( fn ( array $of_post ) => $of_post + array( 'barcodes' => '4006381333931', 'reviews' => 'Lovely.' ), $fields );
	$named = fn ( array $fields ) => $fields + array(
		'barcodes' => array( 'label' => fn () => 'Barcodes <b>', 'weight' => 5 ),
		'reviews'  => array( 'label' => 'Reviews', 'weight' => 0.4 ),
		'nothing'  => array(),
	);

	with_filter( 'ikes_fast_site_search_batch_fields', $text, fn () => with_filter( 'ikes_fast_site_search_added_fields', $named, function () {
		hourly_check();
		a_post( 'Oak cabinet' );

		[ 'html' => $html, 'data' => $data ] = settings_page();
		$fields = array_column( $data['fields'], null, 'name' );

		expect( array_column( $data['fields'], 'label' ) )->toBe( array( 'Title', 'Categories', 'Tags', 'Excerpt', 'Text', 'Author', 'Barcodes <b>', 'Reviews', 'nothing' ) )
			->and( $fields['barcodes'] )->toEqual( array( 'name' => 'barcodes', 'label' => 'Barcodes <b>', 'weight' => 5, 'usual' => 5, 'is_custom' => false ) )
			// The sliders have no 0.4, and browsers would show the nearest number that they have.
			->and( $fields['reviews'] )->toEqual( array( 'name' => 'reviews', 'label' => 'Reviews', 'weight' => 1, 'usual' => 1, 'is_custom' => false ) )
			->and( $html )->toContain( 'Barcodes &lt;b&gt;' )
			// The browser can rank by itself, because no filter changes a weight after the owner.
			->and( $data['has_other_weights'] )->toBeFalse()
			->and( tried( 'lovely' )['labels']->reviews )->toBe( 'Reviews' );

		save_settings( array( 'weights' => array( 'barcodes' => 5, 'reviews' => 0 ) ) );

		expect( get_option( 'ikes_fast_site_search_tuning' )['weights'] )->toEqual( array( 'reviews' => 0 ) )
			->and( found( '4006381333931' ) )->toHaveCount( 1 )
			->and( found( 'lovely' ) )->toBe( array() );
	} ) );
} );

it( 'works on an empty site and before there is an index', function () {
	expect( settings_page()['data'] )->toMatchArray( array( 'search' => '', 'preview' => null ) );

	take_plugin_away();
	( new IkesFastSiteSearch\Plugin() )->uninstall();
	wp_insert_post( array( 'post_title' => 'Oak cabinet', 'post_status' => 'publish' ) );
	$data = settings_page()['data'];

	expect( $data['status'] )->toMatchArray( array( 'searchable' => false, 'posts' => 0 ) )
		->and( $data['preview'] )->toBeNull()
		->and( $data['search'] )->toBe( 'cabinet' );

	// An owner who changes something before the first index is ready gets the first index with that choice.
	save_settings( array( 'weights' => array( 'title' => 7 ), 'left_out_types' => array( 'page' ) ) );
	background_work();
	expect( is_answered( array( 's' => 'oak' ) ) )->toBeTrue()->and( found( 'oak' ) )->toHaveCount( 1 );
} );

it( 'opens and saves also when a table of the index is not there, as in half a copy of a site', function ( string $missing ) {
	global $wpdb;
	$sent = array( 'title' => 8, 'meta:colour' => 4 );
	a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'colour' => 'red' ) ) );
	save_settings( array( 'meta_keys' => array( 'colour' ) ) );
	check_everything();
	$table = "{$wpdb->prefix}ikes_fast_site_search_" . json_decode( get_option( 'ikes_fast_site_search_index' ) )->live->number . "_$missing";
	$wpdb->query( "RENAME TABLE $table TO {$wpdb->prefix}aside" );
	$wpdb->suppress_errors();
	new_request();

	try {
		$warnings = warnings_of(
			function () use ( $sent, $missing ) {
				expect( array_column( settings_page()['data']['fields'], 'weight', 'name' ) )->toMatchArray( array( 'title' => 5, 'meta:colour' => 1 ) );

				$response = ask( 'POST', 'settings', array( 'weights' => $sent ) );
				expect( $response->get_status() )->toBe( 200 )
					->and( $response->get_data()['saved']['weights'] )->toMatchArray( $sent )
					// So the page says that searches can be tried as soon as the index is ready, and counts nothing until then.
					->and( $response->get_data()['searchable'] )->toBeFalse()
					->and( ask( 'POST', 'words', array( 'words' => array( 'oak' ) ) )->get_data() )->toBeNull();

				if ( $missing === 'fields' ) {
					expect( tried( 'oak' ) )->toBeNull();
				}
			}
		);
		expect( $warnings )->toBe( array() );

		// What was saved counts from the first search on.
		check_everything();
		expect( found( 'red' ) )->toHaveCount( 1 )
			->and( get_option( 'ikes_fast_site_search_tuning' )['weights'] )->toEqual( $sent );
	} finally {
		$wpdb->suppress_errors( false );
		$wpdb->query( "RENAME TABLE {$wpdb->prefix}aside TO $table" );
	}
} )->with( array( 'fields', 'terms' ) );

it( 'opens when a table of the index can not be read, and the button on it makes a new index', function ( string $table ) {
	global $wpdb;
	$id     = a_post( 'Oak cabinet' );
	$number = fn () => json_decode( get_option( 'ikes_fast_site_search_index' ) )->live->number;
	$old    = $number();
	$break  = fn ( string $sql ) => preg_match( "/^\\s*(SELECT|INSERT|REPLACE|UPDATE|DELETE).*ikes_fast_site_search_{$old}_$table\\b/s", $sql ) ? 'SELECT nothing FROM no_such_table' : $sql;

	// As after a crash or on a full disk: the table is on the list, and every statement about it fails.
	$wpdb->suppress_errors();
	add_filter( 'query', $break );

	try {
		warnings_of(
			function () use ( $id, $number, $old ) {
				rename_post( $id, 'Fir cabinet' );
				expect( settings_page()['html'] )->toContain( 'data-rebuild' )
					->and( ask( 'POST', 'index/rebuild' )->get_status() )->toBe( 200 );

				for ( $tries = 0; $tries < 5 && $number() === $old; $tries++ ) {
					expect( ask( 'POST', 'index/work' )->get_status() )->toBe( 200 );
				}
			}
		);
	} finally {
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( false );
	}

	expect( $number() )->not->toBe( $old )
		->and( is_answered( array( 's' => 'fir' ) ) )->toBeTrue()
		->and( found( 'fir' ) )->toBe( array( $id ) );
} )->with( array( 'terms', 'postings', 'words', 'posts', 'fields', 'kinds', 'changes' ) );

it( 'opens when what is in a table of the index is damaged', function () {
	$id     = a_post( 'Oak cabinet' );
	$number = json_decode( get_option( 'ikes_fast_site_search_index' ) )->live->number;
	$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}ikes_fast_site_search_{$number}_terms SET terms = 'x'" );

	// Visitors get what WordPress finds then, so the page says of each search that WordPress answers it.
	$warnings = warnings_of(
		function () {
			expect( settings_page()['data']['preview'] )->toBeNull()
				->and( tried( 'oak' ) )->toBeNull()
				->and( ask( 'POST', 'words', array( 'words' => array( 'oak' ) ) )->get_data() )->toBeNull()
				->and( ask( 'POST', 'index/rebuild' )->get_status() )->toBe( 200 );
		}
	);
	expect( $warnings )->toBe( array_fill( 0, 2, 'IkesFastSiteSearch\\Searching\\WordPress\\SiteTuning::preview(): A part of the index is damaged.' ) );

	background_work();
	expect( array_column( tried( 'oak' )['posts'], 'id' ) )->toBe( array( $id ) );
} );

it( 'says that there is no index yet when the one in use is from a version that split texts in another way', function () {
	$id    = a_post( 'Oak cabinet' );
	$state = json_decode( get_option( 'ikes_fast_site_search_index' ), true );
	update_option( 'ikes_fast_site_search_index', wp_json_encode( array( 'live' => array( 'analysis' => 'en_US words-1 english-2' ) + $state['live'] ) + $state ) );
	new_request();

	expect( is_answered( array( 's' => 'oak' ) ) )->toBeFalse()
		->and( ask( 'GET', 'index' )->get_data()['searchable'] )->toBeFalse()
		->and( settings_page()['data']['status']['searchable'] )->toBeFalse();

	// The open page sees to a new one.
	expect( ask( 'POST', 'index/work' )->get_data()['searchable'] )->toBeTrue()
		->and( array_column( tried( 'oak' )['posts'], 'id' ) )->toBe( array( $id ) );
} );

it( 'works where no kind of content may be found at all', function () {
	wp_set_current_user( 1 );
	$types = array_map( get_post_type_object( ... ), get_post_types( array( 'exclude_from_search' => false ) ) );
	array_walk( $types, fn ( WP_Post_Type $type ) => $type->exclude_from_search = true );

	try {
		expect( settings_page() )
			->data->types->toBe( array() )
			->html->toContain( 'data-types' );
		// The rest can be changed all the same.
		expect( ask( 'POST', 'settings', array( 'weights' => array( 'title' => 2 ) ) )->get_status() )->toBe( 200 );
	} finally {
		array_walk( $types, fn ( WP_Post_Type $type ) => $type->exclude_from_search = false );
	}
} );

it( 'shows names and titles as text, whatever is in them', function () {
	$evil = '</script><img src=x onerror=alert(1)>"\'';
	register_post_type( 'evil', array( 'public' => true, 'labels' => array( 'name' => $evil ) ) );
	a_post( 'Oak cabinet' . $evil, '', array( 'post_type' => 'evil' ) );
	save_settings( array( 'synonyms' => array( array( 'oak"><', 'tree' ) ), 'meta_keys' => array( $evil ) ) );
	hourly_check();
	$page = settings_page();

	expect( $page['html'] )->not->toContain( '<img' )
		->and( $page['html'] )->not->toContain( 'oak">' )
		->and( $page['html'] )->toContain( 'data-word="oak&quot;&gt;&lt;"' )
		->and( $page['script'] )->not->toContain( '<' )
		->and( $page['data']['preview']['posts'] )->not->toBe( array() )
		->and( array_column( $page['data']['types'], 'label', 'name' )['evil'] )->toBe( $evil );

	unregister_post_type( 'evil' );
} );

it( 'is in the menu and on the Plugins screen for those who may use it', function ( bool $is_owner ) {
	if ( ! $is_owner ) {
		wp_set_current_user( wp_insert_user( array( 'user_login' => 'ondine', 'user_pass' => 'x', 'role' => 'editor' ) ) );
	}

	settings_page();
	$links = apply_filters( 'plugin_action_links_ikes-fast-site-search/ikes-fast-site-search.php', array( 'deactivate' => 'Deactivate' ) );

	expect( in_array( 'ikes-fast-site-search', array_column( $GLOBALS['submenu']['options-general.php'] ?? array(), 2 ), true ) )->toBe( $is_owner )
		->and( array_keys( $links ) )->toBe( $is_owner ? array( 'settings', 'deactivate' ) : array( 'deactivate' ) )
		->and( $links['settings'] ?? 'options-general.php?page=ikes-fast-site-search' )->toContain( 'options-general.php?page=ikes-fast-site-search' );
} )->with( array( 'an owner' => true, 'an editor' => false ) );

it( 'leaves all other pages alone', function () {
	expect( settings_page( 'edit-post' )['handles'] )->toBe( array() );

	unset( $GLOBALS['current_screen'] );
	new_request();
	expect( own_statements( fn () => do_action( 'admin_menu' ) ) )->toBe( array() )
		->and( has_filter( 'plugin_action_links_ikes-fast-site-search/ikes-fast-site-search.php' ) )->toBeFalse();

	// Every REST request of any plugin gets there.
	$GLOBALS['wp_rest_server'] = null;
	wp_cache_flush();
	expect( own_statements( fn () => rest_get_server() ) )->toBe( array() );

	// And a page of the site has nothing of it.
	$code = '$_SERVER["HTTP_HOST"] = "example.test"; define( "DISABLE_WP_CRON", true ); require getenv( "WP_TESTS_PATH" ) . "/wp-load.php"; echo implode( " ", preg_grep( "/^IkesFastSiteSearch.Administration/", get_declared_classes() ) );';
	exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1', $output );
	expect( end( $output ) )->toBe( 'IkesFastSiteSearch\\Administration\\AdministrationModule' );
} );

it( 'still opens with a rule about a very large category where a host throws away long statements', function () {
	wp_set_current_user( 1 );
	$reports = wp_insert_term( 'Reports', 'category' )['term_id'];
	$hidden  = a_post( 'Oak bench' );
	a_post( 'Oak table' );
	wp_set_post_categories( $hidden, array( a_very_large_category( $reports ) ) );
	end_request();
	save_settings( array( 'rules' => array( "term:$reports" ) ) );

	[ $page, $thrown_away ] = without_long_selects( fn () => settings_page() );

	expect( $page['html'] )->toContain( 'Reports' )
		->and( $page['data']['rules'][0]['posts'] )->toBe( 1 )
		->and( $thrown_away )->toBe( array() );
} );

it( 'still opens with a rule about one of very many pages with the same name where a host throws away long statements', function () {
	global $wpdb;
	wp_set_current_user( 1 );
	$last = a_post( 'Oak table' );
	$row  = fn ( int $id, string $title, string $slug, int $above ) => "( $id, '$title', '$slug', $above, 'page', 'publish', '', '', '', '', '' )";
	$rows = array();

	foreach ( range( 1, 4000 ) as $number ) {
		$rows[] = $row( $last + $number, "City $number", "city-$number", 0 );
		$rows[] = $row( $last + 4000 + $number, 'Contact', 'contact', $last + $number );
	}

	$wpdb->query( "INSERT INTO $wpdb->posts ( ID, post_title, post_name, post_parent, post_type, post_status, post_content, post_excerpt, to_ping, pinged, post_content_filtered ) VALUES " . implode( ',', $rows ) );
	save_settings( array( 'rules' => array( 'below:' . ( $last + 4007 ) ) ) );
	end_request();

	[ $page, $thrown_away ] = without_long_selects( fn () => settings_page() );

	expect( $page['data']['rules'][0]['label'] )->toBe( 'City 7 › Contact (city-7/contact), and all pages below it' )
		->and( $thrown_away )->toBe( array() );
} );

it( 'tries a search as visitors do, also for a plugin that asks what it is', function () {
	wp_set_current_user( 1 );
	$id      = a_post( 'Cabinet' );
	$queries = array();

	with_filter(
		'ikes_fast_site_search_corrects',
		function ( bool $corrects, WP_Query $query ) use ( &$queries ): bool {
			$queries[] = array( $query->is_search(), $query->get( 's' ), $query->get( 'post_type' ), $query->query['s'] ?? null );

			return $query->is_search();
		},
		fn () => expect( array_column( tried( 'cabnet' )['posts'], 'id' ) )->toBe( array( $id ) )->toBe( found( 'cabnet' ) )
	);

	expect( array_unique( $queries, SORT_REGULAR ) )->toBe( array( array( true, 'cabnet', 'any', 'cabnet' ) ) );
} );

it( 'finds in the preview what visitors find when a plugin tells the search of the page from others', function () {
	wp_set_current_user( 1 );
	$id = a_post( 'Cabinet' );

	with_filter(
		'ikes_fast_site_search_corrects',
		fn ( bool $corrects, WP_Query $query ): bool => $query->is_main_query(),
		fn () => expect( array_column( tried( 'cabnet' )['posts'], 'id' ) )->toBe( array( $id ) )
			->and( array_column( page_of_results( array( 's' => 'cabnet' ) )->posts, 'ID' ) )->toBe( array( $id ) )
	);
} );

it( 'tries a search with the same characters that visitors have typed', function ( string $typed ) {
	wp_set_current_user( 1 );
	a_post( 'C++ for 100%25 of oak+table and %2Dred', 'AC\DC' );
	$heard = array();
	$hear  = function ( array $columns, string $search, WP_Query $query ) use ( &$heard ): array {
		$heard[] = array( $search, $query->get( 's' ), $query->query['s'], $query->get( 'search_terms' ) );

		return $columns;
	};

	with_filter(
		'post_search_columns',
		$hear,
		function () use ( $typed ) {
			$tried = tried( $typed );
			// As the form sends it, and as WordPress reads it.
			$_GET['s'] = wp_slash( $typed );

			try {
				$found = page_of_results( array( 's' => $_GET['s'] ) )->posts;
			} finally {
				unset( $_GET['s'] );
			}

			expect( $found )->toHaveCount( 1 )
				->and( array_column( $tried['posts'] ?? array(), 'id' ) )->toBe( array_column( $found, 'ID' ) );
		}
	);

	expect( $heard[0] )->toBe( $heard[1] )->and( $heard[0][0] )->toBe( $typed );
} )->with( array( 'C++', '%2Dred', 'oak+table', '100%25', 'AC\DC' ) );

it( 'finds in the preview only what visitors find in the fields that a plugin has chosen', function () {
	wp_set_current_user( 1 );
	a_post( 'Chair', 'Indigo' );

	with_filter(
		'post_search_columns',
		fn () => array( 'post_title' ),
		fn () => expect( tried( 'indigo' )['total'] )->toBe( count( found( 'indigo' ) ) )->toBe( 0 )
			->and( tried( 'chair' )['total'] )->toBe( count( found( 'chair' ) ) )->toBe( 1 )
	);
} );

it( 'counts nothing in the preview for custom fields that a plugin has turned off', function () {
	wp_set_current_user( 1 );
	a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'colour' => 'red' ) ) );
	save_settings( array( 'meta_keys' => array( 'colour' ) ) );
	check_everything();

	$as_it_is = array(
		'meta_keys' => array( 'colour' ),
		'weights'   => array( 'meta:colour' => 1 ),
	);
	expect( tried( 'red', $as_it_is )['total'] )->toBe( 1 );

	with_filter(
		'ikes_fast_site_search_weights',
		fn ( array $weights ) => array( 'meta:*' => 0 ) + $weights,
		fn () => expect( tried( 'red', $as_it_is )['total'] )->toBe( count( found( 'red' ) ) )->toBe( 0 )
	);

	save_settings( array() );
	check_everything();
} );

it( 'says that the page can rank everything itself only when it looked for the words as they were typed', function () {
	wp_set_current_user( 1 );
	$id       = a_post( 'Cabnet' );
	$cabinets = array_map( fn () => a_post( 'Cabinet' ), range( 1, 11 ) );
	$thorough = fn ( array $changed = array() ) => tried( 'cabnet', array( 'thorough' => true ) + $changed );

	expect( $thorough()['has_all'] )->toBeTrue()
		->and( $thorough()['total'] )->toBe( 1 );

	// Nobody finds the only post with the word, so the search looks for a similar one.
	update_post_meta( $id, PostsLeftOut::SINGLE, '1' );
	$found = $thorough();
	expect( $found['total'] )->toBe( 11 )
		->and( array_column( $found['posts'], 'id' ) )->toEqualCanonicalizing( $cabinets )
		->and( $found['has_all'] )->toBeFalse();

	// The same when it is only in a field that counts nothing, until that changes.
	$text = a_post( 'Chair', 'Cabnet' );
	expect( array_column( $thorough( array( 'weights' => array( 'title' => 5, 'content' => 0 ) ) )['posts'], 'id' ) )->not->toContain( $text )
		->and( $thorough( array( 'weights' => array( 'title' => 5, 'content' => 0 ) ) )['has_all'] )->toBeFalse()
		->and( $thorough( array( 'weights' => array( 'title' => 5, 'content' => 1 ) ) ) )->toMatchArray( array( 'total' => 1, 'has_all' => true ) );
} );

it( 'remembers what was left out while the plugin that has made it is off', function () {
	wp_set_current_user( 1 );
	$register = fn () => register_post_type( 'book', array( 'public' => true, 'label' => 'Books' ) );
	$register();
	$id = a_post( 'Oak book', '', array( 'post_type' => 'book' ) );

	try {
		save_settings( array( 'left_out_types' => array( 'book' ) ) );
		check_everything();
		expect( found( 'oak' ) )->toBe( array() );

		unregister_post_type( 'book' );
		new_request();
		save_settings( array( 'weights' => array( 'title' => 7 ) ) );
		$register();
		new_request();
		check_everything();
		expect( found( 'oak' ) )->toBe( array() );

		save_settings( array() );
		check_everything();
		expect( found( 'oak' ) )->toBe( array( $id ) );
	} finally {
		unregister_post_type( 'book' );
	}
} );

it( 'has a slider of its own for each custom field, also when their names only differ in a space', function () {
	wp_set_current_user( 1 );
	save_settings( array( 'meta_keys' => array( 'book-title', 'book title', 'book  title' ) ) );
	$tags     = new WP_HTML_Tag_Processor( settings_page()['html'] );
	$labels   = array();
	$controls = array();

	while ( $tags->next_tag() ) {
		if ( $tags->get_tag() === 'LABEL' && $tags->get_attribute( 'for' ) ) {
			$labels[] = $tags->get_attribute( 'for' );
		} elseif ( $tags->get_attribute( 'type' ) === 'range' ) {
			$controls[] = $tags->get_attribute( 'id' );
		}
	}

	expect( $controls )->toBe( array_unique( $controls ) )
		->and( array_diff( $controls, $labels ) )->toBe( array() )
		->and( preg_grep( '/\s/', $controls ) )->toBe( array() );
} );

it( 'names each field so that nobody takes it for another one', function () {
	wp_set_current_user( 1 );
	register_taxonomy( 'colour', 'post', array( 'public' => true, 'label' => 'Colour' ) );
	$keys = array( 'book-title', 'book title', 'book  title', 'colour', 'title', 'material' );

	try {
		// The last one can't be searched, because names are kept without the spaces around them. So nobody can choose it.
		a_post( 'Oak cabinet', '', array( 'meta_input' => array_fill_keys( array( ...$keys, ' colour' ), 'beech' ) ) );
		save_settings( array( 'meta_keys' => $keys ) );
		$labels = array_column( settings_page()['data']['fields'], 'label', 'name' );

		expect( array_intersect_key( $labels, array_flip( array( 'title', 'taxonomy:colour', ...array_map( fn ( string $key ) => "meta:$key", $keys ) ) ) ) )->toEqual( array(
			'title'            => 'Title',
			'taxonomy:colour'  => 'Colour (taxonomy:colour)',
			'meta:book-title'  => 'Book title (book-title)',
			'meta:book title'  => 'Book title (book title)',
			// Or the browser would show both with one space.
			'meta:book  title' => 'Book title (book ␣title)',
			'meta:colour'      => 'Colour (meta:colour)',
			'meta:title'       => 'Title (title)',
			'meta:material'    => 'Material',
		) )
			->and( array_column( ask( 'GET', 'custom-fields' )->get_data(), 'label', 'name' ) )->toEqual( array(
				'book-title'  => 'Book title (book-title)',
				'book title'  => 'Book title (book title)',
				'book  title' => 'Book title (book ␣title)',
				'colour'      => 'Colour (meta:colour)',
				'title'       => 'Title (title)',
				'material'    => 'Material',
			) );
	} finally {
		unregister_taxonomy( 'colour' );
	}
} );

it( 'gives the page the name of a custom field as it is, also one with HTML in it', function () {
	wp_set_current_user( 1 );
	$keys = array( 'a&amp;b', 'a&b', '100%25', 'a "b"', 'größe' );
	save_settings( array( 'meta_keys' => $keys ) );
	$html  = settings_page()['html'];
	$tags  = new WP_HTML_Tag_Processor( $html );
	$names = array();

	while ( $tags->next_tag() ) {
		if ( $tags->get_attribute( 'data-custom' ) && $tags->get_attribute( 'data-field' ) ) {
			// As the page reads it.
			$names[] = rawurldecode( $tags->get_attribute( 'data-field' ) );
		}
	}

	preg_match_all( '~<label for="fss-field-meta[^>]+>([^<]*)</label>~', $html, $labels );

	expect( $names )->toEqualCanonicalizing( array_map( fn ( string $key ) => "meta:$key", $keys ) )
		// As a browser shows them.
		->and( array_map( html_entity_decode( ... ), $labels[1] ) )->toEqualCanonicalizing( array( 'A&amp;b', 'A&b', '100%25', 'A "b"', 'Größe' ) );
} );

it( 'has no slider for a custom field that was just removed, so it can be added again before the new index is ready', function () {
	wp_set_current_user( 1 );
	a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'colour' => 'red', 'level' => 'easy' ) ) );
	$sliders = fn () => array_intersect_key( array_column( settings_page()['data']['fields'], 'is_custom', 'name' ), array_flip( array( 'meta:level', 'meta:colour' ) ) );

	with_filter(
		'ikes_fast_site_search_meta_keys',
		fn ( array $keys ) => array( ...$keys, 'level' ),
		function () use ( $sliders ) {
			save_settings( array( 'meta_keys' => array( 'colour' ) ) );
			check_everything();
			expect( $sliders() )->toBe( array( 'meta:level' => false, 'meta:colour' => true ) );

			save_settings( array() );
			expect( found( 'red' ) )->toHaveCount( 1 )
				->and( $sliders() )->toBe( array( 'meta:level' => false ) );
		}
	);
} );

it( 'counts nothing in the preview for a custom field that was removed, also before the new index is ready', function ( array $weights ) {
	a_post( 'Oak cabinet', '', array( 'meta_input' => array( 'colour' => 'red' ) ) );
	save_settings( array( 'meta_keys' => array( 'colour' ), 'weights' => $weights ) );
	check_everything();
	expect( tried( 'red', array( 'meta_keys' => array( 'colour' ), 'weights' => array( 'meta:colour' => 1 ) ) )['total'] )->toBe( 1 );

	save_settings( array() );
	expect( found( 'red' ) )->toHaveCount( 1 )
		->and( tried( 'red' )['total'] )->toBe( 0 )
		->and( tried( 'oak' )['total'] )->toBe( 1 );
} )->with( array(
	'with its usual weight' => array( array() ),
	'with one of its own'   => array( array( 'meta:colour' => 4 ) ),
) );

it( 'takes as many fields as a shop has', function () {
	wp_set_current_user( 1 );
	$weights = array();

	foreach ( range( 1, 1500 ) as $number ) {
		$weights[ "taxonomy:pa_$number" ] = 2;
	}

	expect( ask( 'POST', 'settings', settings( array( 'weights' => $weights ) ) )->get_status() )->toBe( 200 )
		->and( ask( 'POST', 'preview', array( 'search' => 'oak' ) + settings( array( 'weights' => $weights ) ) )->get_status() )->toBe( 200 );
} );
