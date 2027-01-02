<?php

/**
 * "Showing results for oak cabinet", above the results when somebody has typed "oak cabnet".
 */

use IkesFastSiteSearch\Indexing\Infrastructure\PrintedNames;
use IkesFastSiteSearch\Searching\Domain\CorrectedSearch;
use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;
use IkesFastSiteSearch\Searching\Infrastructure\OptionTunings;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Searching\WordPress\CorrectionNotice;
use IkesFastSiteSearch\Searching\WordPress\Corrections;

const THE_BLOCK = '<!-- wp:ikes-fast-site-search/notice /-->';

beforeEach( function () {
	empty_site();
	$this->cabinet = a_post( 'Oak cabinet' );
	$this->table   = a_post( 'Oak table', 'It goes well with a cabinet.' );
	$this->couch   = a_post( 'Couch' );
} );

afterEach( function () {
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
	unset( $GLOBALS['_wp_current_template_content'] );
	forget_notice_block();
	remove_shortcode( 'stripes' );
} );

/**
 * @return list<string> What each of them says, as HTML.
 */
function notices( string $page ): array {
	preg_match_all( '~<p class="ikes-fast-site-search-notice\b[^>]*>(.*?)</p>~s', $page, $found );

	return $found[1];
}

it( 'says once above the results which word was looked for', function ( string $template ) {
	$page = visited( array( 's' => 'oak cabnet' ), $template );

	expect( notices( $page ) )->toBe( array( 'Showing results for <bdi>oak <strong>cabinet</strong></bdi>' ) )
		->and( strpos( $page, 'ikes-fast-site-search-notice' ) )->toBeGreaterThan( strpos( $page, '<h1' ) )
		->and( strpos( $page, 'ikes-fast-site-search-notice' ) )->toBeLessThan( strpos( $page, '<h2' ) )
		// This theme shows no excerpts, so nothing is marked in them either.
		->and( preg_match( '~<(?:style|script|link)\b[^>]*ikes~', $page ) )->toBe( 0 );
} )->with( array( 'a classic theme' => array( A_CLASSIC_THEME ), 'a theme of blocks' => array( A_BLOCK_THEME ) ) );

it( 'says nothing when nothing was corrected', function ( array $query, int $posts ) {
	with_filter(
		'ikes_fast_site_search_synonyms',
		fn () => array( 'sofa' => array( 'couch' ) ),
		function () use ( $query, $posts ) {
			foreach ( array( A_CLASSIC_THEME, A_BLOCK_THEME, THE_BLOCK . A_BLOCK_THEME ) as $template ) {
				expect( visited( $query, $template ) )->not->toContain( 'ikes-fast-site-search-notice' );
				expect( $GLOBALS['wp_query']->post_count )->toBe( $posts );
			}
		}
	);
} )->with( array(
	'the right words'              => array( array( 's' => 'oak cabinet' ), 2 ),
	'another form'                 => array( array( 's' => 'cabinets' ), 2 ),
	'the beginning of a word'      => array( array( 's' => 'cabi' ), 2 ),
	'a synonym'                    => array( array( 's' => 'sofa' ), 1 ),
	'a word like none of the site' => array( array( 's' => 'couch xylophone' ), 1 ),
	'nothing found'                => array( array( 's' => 'xylophone' ), 0 ),
	'no search'                    => array( array( 'post_type' => 'post' ), 3 ),
	'a page after the last one'    => array( array( 's' => 'cabnet', 'paged' => 9 ), 0 ),
) );

it( 'stands on every page of the results', function () {
	foreach ( array( 1, 2 ) as $number ) {
		expect( notices( visited( array( 's' => 'cabnet', 'posts_per_page' => 1, 'paged' => $number ) ) ) )->toHaveCount( 1, "page $number" );
	}
} );

it( 'says the same in every order, and when WordPress sorts the posts', function ( array $more ) {
	expect( notices( visited( array( 's' => 'oak cabnet' ) + $more ) ) )->toBe( array( 'Showing results for <bdi>oak <strong>cabinet</strong></bdi>' ) );
} )->with( array(
	'the newest first'  => array( array( 'orderby' => 'date' ) ),
	'by chance'         => array( array( 'orderby' => 'rand' ) ),
	'all on one page'   => array( array( 'posts_per_page' => -1 ) ),
	'without its total' => array( array( 'no_found_rows' => true ) ),
) );

it( 'says the same when another plugin has added what the posts are sorted by', function () {
	$sort = fn ( array $clauses ) => array( 'fields' => $clauses['fields'] . ', LENGTH( post_title ) AS title_length', 'orderby' => 'title_length DESC' ) + $clauses;
	$page = with_filter( 'posts_clauses', $sort, fn () => visited( array( 's' => 'cabnet' ) ) );

	expect( strpos( $page, '<h2>Oak cabinet</h2>' ) )->toBeLessThan( strpos( $page, '<h2>Oak table</h2>' ) )
		->and( notices( $page ) )->toBe( array( 'Showing results for <bdi><strong>cabinet</strong></bdi>' ) );
} );

it( 'says the same when the answer was kept', function () {
	$pages      = array();
	$statements = array();

	foreach ( array( 'first', 'again' ) as $time ) {
		$statements[ $time ] = count( own_statements( function () use ( &$pages ) { $pages[] = notices( visited( array( 's' => 'oak cabnet' ) ) ); } ) );
	}

	expect( $pages[0] )->toHaveCount( 1 )
		->and( $pages[1] )->toBe( $pages[0] )
		// Only the one that asks whether the index has changed.
		->and( $statements['again'] )->toBeLessThan( min( 3, $statements['first'] ) );
} );

it( 'takes no statement of its own, and another page loads nothing of it', function () {
	// Until somebody has saved how words are marked, each page of results looks whether that is there.
	update_option( OptionMarks::OPTION, array( 'on' => true ) );
	$statements = function ( string $search, string $template ): int {
		wp_cache_flush();
		$before = $GLOBALS['wpdb']->num_queries;
		visited( array( 's' => $search ), $template );

		return $GLOBALS['wpdb']->num_queries - $before;
	};

	foreach ( array( A_CLASSIC_THEME, A_BLOCK_THEME ) as $template ) {
		// With Redis the first page leaves something for the next ones.
		visited( array( 's' => 'oak cabnet' ), $template );
		$with    = $statements( 'oak cabnet', $template );
		$without = with_filter( 'template_include', function ( $file ) { remove_all_filters( 'template_include', PHP_INT_MAX ); return $file; }, fn () => $statements( 'oak cabnet', $template ) );

		expect( $with )->toBe( $without );
	}

	$classes = ' apply_filters( "template_include", "index.php" ); foreach ( array( "' . addslashes( Corrections::class ) . '", "' . addslashes( CorrectedSearch::class ) . '", "' . addslashes( CorrectionNotice::class ) . '" ) as $class ) { echo (int) class_exists( $class, false ); }';
	expect( another_request( 'wp( "s=cabnet" );' . $classes ) )->toBe( '111' )
		->and( another_request( 'wp( "s=cabinet" );' . $classes ) )->toBe( '000' )
		->and( another_request( 'wp( "" );' . $classes ) )->toBe( '000' );
} );

it( 'escapes what was typed', function ( string $typed, string $shown ) {
	foreach ( array( A_CLASSIC_THEME, str_replace( '<!-- wp:query-title {"type":"search"} /-->', '', A_BLOCK_THEME ) ) as $template ) {
		$page = visited( array( 's' => wp_slash( $typed ) ), $template );

		expect( notices( $page ) )->toBe( array( "Showing results for <bdi>$shown</bdi>" ) );
	}
} )->with( array(
	'a script'    => array( '<script>alert(1)</script> cabnet', '&lt;script&gt;alert(1)&lt;/script&gt; <strong>cabinet</strong>' ),
	'a quote'     => array( '5" cabnet', '5&quot; <strong>cabinet</strong>' ),
	'a shortcode' => array( '[gallery] cabnet', '&#91;gallery] <strong>cabinet</strong>' ),
) );

it( 'runs no shortcode that somebody has typed', function () {
	add_shortcode( 'secret', fn () => 'kx4711qz' );
	$elements = '<?php echo do_shortcode( do_blocks( "' . THE_BLOCK . '" ) ); ?>' . A_CLASSIC_THEME;

	expect( notices( visited( array( 's' => '[secret] cabnet' ), $elements ) ) )->toBe( array( 'Showing results for <bdi>&#91;secret] <strong>cabinet</strong></bdi>' ) );
	remove_shortcode( 'secret' );
} );

it( 'writes the word as the posts on the page do', function ( Closure $make, string $typed, string $word ) {
	$make();

	foreach ( array( array(), array( 'orderby' => 'date' ) ) as $more ) {
		expect( notices( visited( array( 's' => $typed ) + $more ) ) )->toBe( array( "Showing results for <bdi><strong>$word</strong></bdi>" ) );
	}
} )->with( array(
	'in a title'                     => array( fn () => a_post( 'The Étagère' ), 'etagre', 'étagère' ),
	'in a text'                      => array( fn () => a_post( 'Køkkenbord', '<p class="kokkenskab">Bord</p><p>Et <em>Køkkenskab</em> med <a href="/kokkenskab/">låger</a>.</p>' ), 'køkkenskb', 'køkkenskab' ),
	'in a text, as HTML'             => array( fn () => a_post( 'Bord', 'Et k&oslash;kkenskab.' ), 'køkkenskb', 'køkkenskab' ),
	'in an excerpt'                  => array( fn () => a_post( 'La ville', '', array( 'post_excerpt' => 'Une bibliothèque' ) ), 'bibliothque', 'bibliothèque' ),
	'in the name of a category'      => array( fn () => a_post( 'Skab', '', array( 'post_category' => array( wp_create_category( 'Rødgrød' ) ) ) ), 'rødgrd', 'rødgrød' ),
	'in Greek, with its last letter' => array( fn () => a_post( 'Χρώματα', 'Ο κήπος είναι πράσινος.' ), 'πράσνος', 'πράσινος' ),
	'in Arabic'                      => array( fn () => a_post( 'كتاب', 'هذه مدرسة كبيرة' ), 'مدررسة', 'مدرسة' ),
	'a Turkish capital letter'       => array( fn () => a_post( 'İstanbul' ), 'istanbl', 'istanbul' ),
	'only where a shortcode says it' => array(
		function () {
			add_shortcode( 'stripes', fn () => 'Zebrastripe' );
			a_post( 'Shelf', '[stripes]' );
			background_work();
		},
		'zebrastrpe',
		'zebrastripe',
	),
	'with a hyphen'                  => array( fn () => a_post( 'Zebra-stripe' ), 'zebrastrpe', 'zebrastripe' ),
) );

it( 'can be translated into languages with another order of words', function () {
	$translate = fn ( string $text, string $original ) => $original === 'Showing results for %s' ? '„%s“ wird gezeigt' : $text;

	with_filter(
		'gettext_ikes-fast-site-search',
		$translate,
		fn () => expect( notices( visited( array( 's' => 'cabnet' ) ) ) )->toBe( array( '„<bdi><strong>cabinet</strong></bdi>“ wird gezeigt' ) )
	);
} );

it( 'stays away from everything that is not the page with the results', function () {
	$feed = '';
	warnings_of( function () use ( &$feed ) { $feed = visited( array( 's' => 'cabnet', 'feed' => 'rss2' ) ); }, E_WARNING );
	expect( $feed )->toContain( '<title>Oak cabinet</title>' )->not->toContain( 'Showing results' );

	$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
	$request->set_query_params( array( 'search' => 'cabnet' ) );
	new_request();
	$answer = rest_do_request( $request );
	expect( $answer->get_data() )->toHaveCount( 2 )
		->and( wp_json_encode( array( $answer->get_data(), $answer->get_headers() ) ) )->not->toContain( 'Showing results' );
} );

it( 'stays away from other lists on the page', function () {
	$classic = str_replace( '<main>', '<?php $other = new WP_Query( array( "s" => "cabnet" ) ); while ( $other->have_posts() ) { $other->the_post(); the_title( "<h3>", "</h3>" ); } wp_reset_postdata(); ?><main>', A_CLASSIC_THEME );
	$blocks  = str_replace( '"inherit":true', '"inherit":false,"search":"cabnet","postType":"post"', THE_RESULTS );

	foreach ( array( $classic => '<main>', "$blocks<!-- wp:latest-posts /-->" . A_BLOCK_THEME => '<main' ) as $template => $main ) {
		$page = visited( array( 's' => 'cabnet' ), $template );

		expect( notices( $page ) )->toHaveCount( 1 )->and( strpos( $page, 'ikes-fast-site-search-notice' ) )->toBeGreaterThan( strpos( $page, $main ) );
	}

	// And from such a list on a page that is no search at all.
	expect( visited( array( 'p' => $this->couch ), $classic ) )->toContain( '<h3>Oak cabinet</h3>' )->not->toContain( 'Showing results' )
		->and( visited( array( 'p' => $this->couch ), $blocks ) )->toContain( 'Oak cabinet' )->not->toContain( 'Showing results' );
} );

it( 'stays out of the head of the page, where some plugins read the posts', function () {
	$read = function () {
		while ( have_posts() ) {
			the_post();
		}

		rewind_posts();
	};

	$page = with_filter( 'wp_head', $read, fn () => visited( array( 's' => 'cabnet' ) ) );

	expect( notices( $page ) )->toHaveCount( 1 )->and( strpos( $page, 'ikes-fast-site-search-notice' ) )->toBeGreaterThan( strpos( $page, '<main>' ) );
} );

it( 'stays out of what a template answers to a script', function () {
	$template = '<?php $titles = array(); while ( have_posts() ) { the_post(); $titles[] = get_the_title(); } echo wp_json_encode( $titles );';

	expect( json_decode( visited( array( 's' => 'cabnet' ), $template ) ) )->toBe( array( 'Oak cabinet', 'Oak table' ) );
} );

it( 'is there when a theme makes the results before the head', function () {
	// Blade does: what extends a layout is made before the layout.
	$template = '<?php ob_start(); while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); } $results = ob_get_clean(); ?><html><head><?php wp_head(); ?></head><body><main><?php echo $results; ?></main></body></html>';

	expect( visited( array( 's' => 'cabnet' ), $template ) )->toMatch( '~<main><p class="ikes-fast-site-search-notice">.*?</p>\s*<h2>~' );
} );

it( 'goes where an owner has put it, and nowhere else', function ( string $template, string $before, string $after ) {
	$page = visited( array( 's' => 'cabnet' ), $template );

	expect( notices( $page ) )->toBe( array( 'Showing results for <bdi><strong>cabinet</strong></bdi>' ) )
		->and( strpos( $page, 'ikes-fast-site-search-notice' ) )->toBeGreaterThan( strpos( $page, $before ) )
		->and( strpos( $page, 'ikes-fast-site-search-notice' ) )->toBeLessThan( strpos( $page, $after ) );
} )->with( array(
	'a block above the title'    => array( '<p>Top</p>' . THE_BLOCK . A_BLOCK_THEME, 'Top', '<main' ),
	'a block below the results'  => array( A_BLOCK_THEME . THE_BLOCK . '<p>End</p>', '</main>', 'End' ),
	'a block inside of the list' => array( str_replace( '<!-- wp:post-template -->', '<p>In</p>' . THE_BLOCK . '<!-- wp:post-template -->', A_BLOCK_THEME ), 'In', '<h2' ),
	'a line of code'             => array( str_replace( '<main>', '<?php do_action( "ikes_fast_site_search_show_notice" ); ?><main>', A_CLASSIC_THEME ), '<body>', '<main>' ),
) );

it( 'keeps what an owner has chosen for the block', function () {
	$page = visited( array( 's' => 'cabnet' ), '<!-- wp:ikes-fast-site-search/notice {"align":"wide","textColor":"accent","className":"quiet"} /-->' . A_BLOCK_THEME );

	expect( $page )->toMatch( '~<p class="[^"]*\bikes-fast-site-search-notice\b[^"]*"[^>]*>Showing~' )
		->and( $page )->toMatch( '~<p class="[^"]*\balignwide\b[^"]*"[^>]*>Showing~' )
		->and( $page )->toMatch( '~<p class="[^"]*\bhas-accent-color\b[^"]*"[^>]*>Showing~' )
		->and( $page )->toMatch( '~<p class="[^"]*\bquiet\b[^"]*"[^>]*>Showing~' );
} );

it( 'does nothing for that line of code when nothing was corrected', function () {
	$template = str_replace( '<main>', '<?php do_action( "ikes_fast_site_search_show_notice" ); ?><main>', A_CLASSIC_THEME );

	expect( visited( array( 's' => 'cabinet' ), $template ) )->toContain( '<body><main>' );
} );

it( 'is as wide as the list, and never at the edge of the window', function ( string $of_the_query, string $of_the_list, string $pattern ) {
	$template = str_replace(
		array( '{"query":{"inherit":true}}', '<!-- wp:post-template -->' ),
		array( '{"query":{"inherit":true}' . $of_the_query . '}', "<!-- wp:post-template $of_the_list-->" ),
		A_BLOCK_THEME
	);

	expect( visited( array( 's' => 'cabnet' ), $template ) )->toMatch( $pattern );
} )->with( array(
	'as the text' => array( '', '', '~<div class="wp-block-query[^>]*><p class="ikes-fast-site-search-notice">.*?</p>\s*<ul~s' ),
	'wide'        => array( ',"align":"wide"', '{"align":"wide","layout":{"type":"grid","columnCount":3}} ', '~<div class="wp-block-query[^>]*><p class="ikes-fast-site-search-notice alignwide">.*?</p>\s*<ul class="[^"]*is-layout-grid~s' ),
	'full'        => array( ',"align":"full"', '{"align":"full"} ', '~<p class="ikes-fast-site-search-notice"[^>]*>.*?</p>\s*<div class="wp-block-query~s' ),
) );

it( 'has the class that a theme needs to keep it in line with the posts', function ( string $theme, string $classes ) {
	with_filter(
		'template',
		fn () => $theme,
		fn () => expect( visited( array( 's' => 'cabnet' ) ) )->toContain( '<div><p class="ikes-fast-site-search-notice' . $classes . '">' )
	);
} )->with( array(
	'most need none'    => array( 'some-theme', '' ),
	'Twenty Twenty-One' => array( 'twentytwentyone', ' default-max-width' ),
	'Sydney'            => array( 'sydney', ' col-md-12' ),
) );

it( 'leaves alone what another plugin gives to the filter for blocks', function () {
	$given = null;
	$give  = function () use ( &$given ) {
		$given = apply_filters( 'render_block', '<p>Text</p>', array( 'blockName' => 'core/post-template' ), (object) array( 'block_type' => null ) );
	};

	expect( notices( with_filter( 'wp_body_open', $give, fn () => visited( array( 's' => 'cabnet' ), A_BLOCK_THEME ) ) ) )->toHaveCount( 1 )
		->and( $given )->toContain( 'Text' )->not->toContain( 'Showing results' );
} );

it( 'stands above the grid in a theme that has a place there', function () {
	$template = str_replace( '<div>', '<?php do_action( "blocksy:loop:before" ); ?><div class="entries">', A_CLASSIC_THEME );

	expect( visited( array( 's' => 'cabnet' ), $template ) )->toMatch( '~</p>\s*<div class="entries"><h2>~' );
} );

it( 'stands before a list and not in it', function () {
	$template = str_replace( array( '<div>', '</div>', 'h2>' ), array( "<ul class=\"results\">\n\t", '</ul>', 'li>' ), A_CLASSIC_THEME );
	$page     = visited( array( 's' => 'cabnet' ), $template );

	expect( notices( $page ) )->toHaveCount( 1 )
		->and( $page )->toMatch( '~</p>\s*<ul class="results">\s*<li>~' )
		// Elementor turns off what WordPress 6.9 and newer have for changing the finished page.
		->and( with_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_false', fn () => visited( array( 's' => 'cabnet' ), $template ), 1 ) )->toBe( $page );
} );

it( 'stands above the products of a shop', function () {
	// WooCommerce's own template prints this action and then the list, with the loop inside. Lists in a text do the same action.
	if ( ! function_exists( 'wc_get_loop_prop' ) ) {
		function wc_get_loop_prop( string $name ): mixed {
			return $GLOBALS['woocommerce_loop'][ $name ] ?? false;
		}
	}

	$shop = str_replace( '<div>', '<?php $GLOBALS["woocommerce_loop"] = array( "is_shortcode" => false ); do_action( "woocommerce_before_shop_loop" ); ?><div class="products">', A_CLASSIC_THEME );
	$text = str_replace( '<main>', '<?php $GLOBALS["woocommerce_loop"] = array( "is_shortcode" => true ); do_action( "woocommerce_before_shop_loop" ); ?><main>', $shop );

	foreach ( array( $shop, $text ) as $template ) {
		expect( visited( array( 's' => 'cabnet' ), $template ) )->toMatch( '~<h1>Results</h1><p class="ikes-fast-site-search-notice">(?:(?!<h2).)*<div class="products">~s' );
	}
} );

it( 'does not need WooCommerce where a theme only does its action', function () {
	$code = 'wp( "s=cabnet" ); apply_filters( "template_include", "search.php" ); do_action( "woocommerce_before_shop_loop" ); echo "The page goes on.";';

	expect( another_request( $code ) )->toEndWith( 'The page goes on.' );
} );

it( 'lets a site say something else, or nothing', function () {
	$given = array();
	$other = function ( string $html, array $corrections, WP_Query $query ) use ( &$given ): string {
		$given = array( $corrections, $query->get( 's' ) );

		return "$html. Typed: " . implode( ', ', array_keys( $corrections ) );
	};

	with_filter( 'ikes_fast_site_search_notice', $other, fn () => expect( notices( visited( array( 's' => 'oak Cabnet' ) ) ) )->toBe( array( 'Showing results for <bdi>oak <strong>cabinet</strong></bdi>. Typed: Cabnet' ) ) );
	expect( $given )->toBe( array( array( 'Cabnet' => 'cabinet' ), 'oak Cabnet' ) );

	foreach ( array( A_CLASSIC_THEME, A_BLOCK_THEME, THE_BLOCK . A_BLOCK_THEME ) as $template ) {
		with_filter( 'ikes_fast_site_search_notice', '__return_empty_string', fn () => expect( visited( array( 's' => 'cabnet' ), $template ) )->not->toContain( 'ikes-fast-site-search-notice' ) );
	}
} );

it( 'lets a site turn the correction off, for some searches or for all', function () {
	expect( found( 'cabnet' ) )->toHaveCount( 2 );

	with_filter(
		'ikes_fast_site_search_corrects',
		fn ( bool $corrects, WP_Query $query ) => $corrects && $query->get( 'post_type' ) !== 'post',
		function () {
			expect( found( 'cabnet', array( 'post_type' => 'post' ) ) )->toBe( array() )
				->and( found( 'cabinets', array( 'post_type' => 'post' ) ) )->toHaveCount( 2 )
				->and( found( 'cabnet' ) )->toHaveCount( 2 );
		}
	);

	expect( found( 'cabnet', array( 'post_type' => 'post' ) ) )->toHaveCount( 2 );
} );

it( 'tells other code which words were corrected', function () {
	$ask = fn ( mixed $query ) => apply_filters( 'ikes_fast_site_search_corrections', array(), $query );

	expect( $ask( new WP_Query( array( 's' => 'Oak cabnet tabel' ) ) ) )->toBe( array( 'cabnet' => 'cabinet', 'tabel' => 'table' ) )
		->and( $ask( new WP_Query( array( 's' => 'cabnet', 'fields' => 'ids' ) ) ) )->toBe( array( 'cabnet' => 'cabinet' ) )
		->and( $ask( new WP_Query( array( 's' => 'oak cabinet' ) ) ) )->toBe( array() )
		->and( $ask( new WP_Query( array( 'post_type' => 'post' ) ) ) )->toBe( array() )
		->and( $ask( null ) )->toBe( array() );
} );

it( 'says nothing when somebody else has answered', function () {
	$expect_nothing = fn () => expect( visited( array( 's' => 'cabnet' ) ) )->toContain( '<h2>' )->not->toContain( 'Showing results' );

	foreach ( array( 5, 99 ) as $priority ) {
		with_filter( 'posts_pre_query', fn () => array( get_post( $this->couch ), get_post( $this->cabinet ) ), $expect_nothing, $priority );
	}

	// Also when that happens to be the same posts.
	with_filter( 'posts_pre_query', fn () => array( get_post( $this->cabinet ), get_post( $this->table ) ), $expect_nothing, 5 );

	with_filter( 'posts_request', fn () => "SELECT * FROM {$GLOBALS['wpdb']->posts} WHERE ID = $this->couch", $expect_nothing );
	with_filter( 'posts_search', fn () => " AND {$GLOBALS['wpdb']->posts}.ID = $this->couch", $expect_nothing );
	by_wordpress( fn () => expect( visited( array( 's' => 'cabnet' ) ) )->not->toContain( 'Showing results' ) );
} );

it( 'never shows a word of a text that the visitor can not read', function ( Closure $hide, string $typed, string $word ) {
	$hide();

	foreach ( array( $typed, "oak $typed", "$typed cabnet" ) as $search ) {
		foreach ( array( A_CLASSIC_THEME, A_BLOCK_THEME ) as $template ) {
			expect( visited( array( 's' => $search ), $template ) )->not->toContain( $word );
		}

		$query = new WP_Query( array( 's' => $search ) );
		expect( wp_json_encode( apply_filters( 'ikes_fast_site_search_corrections', array(), $query ) ) )->not->toContain( $word );

		foreach ( array( '/wp/v2/posts', '/wp/v2/search' ) as $route ) {
			$request = new WP_REST_Request( 'GET', $route );
			$request->set_query_params( array( 'search' => $search ) );
			$answer = rest_do_request( $request );
			expect( wp_json_encode( array( $answer->get_data(), $answer->get_headers() ) ) )->not->toContain( $word );
		}

		if ( function_exists( 'graphql' ) ) {
			$answer = graphql( array( 'query' => '{ posts( where: { search: ' . wp_json_encode( $search ) . ' } ) { nodes { title } } }' ) );
			expect( $answer )->not->toHaveKey( 'errors' )->and( wp_json_encode( $answer ) )->not->toContain( $word );
		}
	}
} )->with( array(
	'a private post'            => array( fn () => a_post( 'Zebrastripe', '', array( 'post_status' => 'private' ) ), 'zebrastrpe', 'zebrastripe' ),
	'a draft'                   => array( fn () => a_post( 'Zebrastripe', '', array( 'post_status' => 'draft' ) ), 'zebrastrpe', 'zebrastripe' ),
	'a post with a password'    => array( fn () => a_post( 'Locked', 'zebrastripe', array( 'post_password' => 'x' ) ), 'zebrastrpe', 'zebrastripe' ),
	'a text for members'        => array( fn () => with_filter( 'ikes_fast_site_search_members_only', fn () => get_posts( array( 'post_type' => 'page', 'fields' => 'ids' ) ), fn () => a_post( 'Handbook', 'zebrastripe', array( 'post_type' => 'page' ) ) ), 'zebrastrpe', 'zebrastripe' ),
	'a post that was deleted'   => array( fn () => wp_delete_post( a_post( 'Zebrastripe' ), true ) && end_request(), 'zebrastrpe', 'zebrastripe' ),
) );

it( 'names only a word that the visitor can find when another plugin keeps some posts from him', function () {
	// The word that only hidden posts have is as near and more common.
	$hidden = array( a_post( 'Zebrastripe' ), a_post( 'Zebrastripe', 'zebrastripe' ), a_post( 'Zebrastripe' ) );
	a_post( 'Zebrastrike' );

	expect( notices( visited( array( 's' => 'oak zebrastrihe' ) ) ) )->toBe( array( 'Showing results for <bdi>oak <strong>zebrastripe</strong></bdi>' ) );

	with_filter(
		'posts_where',
		fn ( string $sql ) => $sql . " AND {$GLOBALS['wpdb']->posts}.ID NOT IN (" . implode( ',', $hidden ) . ')',
		function () {
			foreach ( array( array(), array( 'orderby' => 'date' ) ) as $more ) {
				expect( notices( visited( array( 's' => 'oak zebrastrihe' ) + $more ) ) )->toBe( array( 'Showing results for <bdi>oak <strong>zebrastrike</strong></bdi>' ) )
					->and( notices( visited( array( 's' => 'zebrastrihe' ) + $more ) ) )->toBe( array( 'Showing results for <bdi><strong>zebrastrike</strong></bdi>' ) );
			}
		}
	);
} );

it( 'names no word that only those posts have which the owner has left out', function ( Closure $leave_out ) {
	// The word that only these have is as near and more common.
	$left_out = array( a_post( 'Zebrastripe' ), a_post( 'Zebrastripe', 'zebrastripe' ), a_post( 'Zebrastripe' ) );

	foreach ( array( 'oak zebrastrihe', 'zebrastrihe' ) as $search ) {
		expect( visited( array( 's' => $search ) ) )->toContain( '<strong>zebrastripe</strong>' );
	}

	$leave_out( $left_out );
	end_request();

	in_every_order( 'oak zebrastrihe', fn ( string $page, string $words ) => expect( $page )->toContain( 'Oak cabinet' )->not->toContain( 'Showing results' )->and( $words )->toBe( '[]' ) );
	in_every_order( 'zebrastrihe', fn ( string $page, string $words ) => expect( $page )->not->toContain( 'ebrastripe' )->not->toContain( 'Showing results' )->and( $words )->toBe( '[]' ) );

	// Another word that is as near is looked for instead, if visitors can find it.
	a_post( 'Zebrastrike' );
	end_request();

	in_every_order( 'oak zebrastrihe', fn ( string $page ) => expect( notices( $page ) )->toBe( array( 'Showing results for <bdi>oak <strong>zebrastrike</strong></bdi>' ) ) );
	in_every_order( 'zebrastrihe', fn ( string $page ) => expect( notices( $page ) )->toBe( array( 'Showing results for <bdi><strong>zebrastrike</strong></bdi>' ) ) );
} )->with( array(
	'one by one'    => array( fn ( array $posts ) => array_map( fn ( int $id ) => update_post_meta( $id, PostsLeftOut::SINGLE, '1' ), $posts ) ),
	'by a category' => array(
		function ( array $posts ) {
			$term = wp_insert_term( 'Animals', 'category' )['term_id'];
			array_map( fn ( int $id ) => wp_set_post_categories( $id, array( $term ) ), $posts );
			update_option( OptionTunings::OPTION, array( 'rules' => array( "term:$term" ) ) );
		},
	),
) );

/**
 * The same search in every way in which its posts can get onto the page.
 *
 * @param Closure(string, string): void $look Gets the page and what other code is told, as JSON.
 */
function in_every_order( string $search, Closure $look ): void {
	$sort = fn ( array $clauses ) => array( 'fields' => $clauses['fields'] . ', LENGTH( post_title ) AS title_length', 'orderby' => 'title_length DESC' ) + $clauses;

	foreach ( array( A_CLASSIC_THEME, A_BLOCK_THEME ) as $template ) {
		$visit = function ( array $more = array() ) use ( $search, $template, $look ) {
			$page = visited( array( 's' => $search ) + $more, $template );
			$look( $page, wp_json_encode( apply_filters( 'ikes_fast_site_search_corrections', array(), $GLOBALS['wp_query'] ) ) );
		};

		$visit();
		$visit( array( 'orderby' => 'date' ) );
		$visit( array( 'posts_per_page' => -1 ) );
		with_filter( 'posts_clauses', $sort, fn () => $visit() );
	}
}

it( 'names no word that only those posts have which another plugin takes off the page', function () {
	// As Content Control does it with posts that only members may see.
	$hidden = array( a_post( 'Takeover of Zebrastripe' ), a_post( 'Zebrastripe', 'zebrastripe' ) );
	$hide   = fn ( array $posts ) => array_values( array_filter( $posts, fn ( WP_Post $post ) => ! in_array( $post->ID, $hidden, true ) ) );

	in_every_order( 'oak zebrastrpe', fn ( string $page, string $words ) => expect( $page )->toContain( 'Zebrastripe' )->toContain( '<strong>zebrastripe</strong>' )->and( $words )->toBe( '{"zebrastrpe":"zebrastripe"}' ) );

	with_filter(
		'the_posts',
		$hide,
		function () {
			foreach ( array( 'oak zebrastrpe', 'oak takover' ) as $search ) {
				in_every_order( $search, fn ( string $page, string $words ) => expect( $page )->toContain( 'Oak cabinet' )->not->toContain( 'Showing results' )->and( $words )->toBe( '[]' ) );
			}

			in_every_order( 'cabnet zebrastrpe', fn ( string $page, string $words ) => expect( notices( $page ) )->toBe( array( 'Showing results for <bdi><strong>cabinet</strong> zebrastrpe</bdi>' ) )->and( $words )->toBe( '{"cabnet":"cabinet"}' ) );

			// Another word that is as near is named instead, if it is on the page.
			a_post( 'Zebrastrike' );
			in_every_order( 'oak zebrastrihe', fn ( string $page ) => expect( notices( $page ) )->toBe( array( 'Showing results for <bdi>oak <strong>zebrastrike</strong></bdi>' ) ) );
		}
	);
} );

it( 'names no word of a title that another plugin keeps back', function () {
	$locked  = a_post( 'Zebrastripe' );
	$nothing = fn () => in_every_order( 'oak zebrastrpe', fn ( string $page, string $words ) => expect( $page )->toContain( 'For members' )->not->toContain( 'Showing results' )->and( $words )->toBe( '[]' ) );

	// As Ultimate Member and User Access Manager can do it.
	$rename = function ( array $posts ) use ( $locked ): array {
		foreach ( $posts as $post ) {
			$post->post_title = $post->ID === $locked ? 'For members' : $post->post_title;
		}

		return $posts;
	};

	with_filter( 'the_posts', $rename, $nothing );

	// And as Paid Member Subscriptions does it for attachments.
	with_filter( 'the_title', fn ( string $title, int $post_id ) => $post_id === $locked ? 'For members' : $title, $nothing );
} );

it( 'names no word of posts that were hidden a moment ago', function ( array $change ) {
	$posts = array( a_post( 'Zebrastripe' ), a_post( 'Plans', 'zebrastripe' ) );
	expect( visited( array( 's' => 'oak zebrastrpe' ) ) )->toContain( '<strong>zebrastripe</strong>' );

	// The index doesn't know of this yet.
	take_plugin_away();

	foreach ( $posts as $id ) {
		wp_update_post( array( 'ID' => $id ) + $change );
	}

	in_every_order( 'oak zebrastrpe', fn ( string $page, string $words ) => expect( $page )->toContain( 'Oak cabinet' )->not->toContain( 'Showing results' )->and( $words )->toBe( '[]' ) );
	expect( tables_with_word( 'zebrastripe' ) )->not->toBe( array() );
} )->with( array(
	'by making them private'   => array( array( 'post_status' => 'private' ) ),
	'by giving them a password' => array( array( 'post_password' => 'x' ) ),
) );

it( 'offers the block in the editor, and nowhere else', function () {
	$is_there = fn () => WP_Block_Type_Registry::get_instance()->is_registered( CorrectionNotice::BLOCK );

	try {
		foreach ( array( 'dashboard' => false, 'edit-post' => false, 'site-editor' => true, 'post' => true ) as $screen => $is_offered ) {
			new_request();
			forget_notice_block();
			set_current_screen( $screen );
			expect( $is_there() )->toBe( $is_offered, $screen );
		}

		expect( get_block_editor_server_block_settings()[ CorrectionNotice::BLOCK ] )->toHaveKeys( array( 'title', 'description', 'category', 'keywords' ) );
	} finally {
		unset( $GLOBALS['current_screen'] );
	}
} );

it( 'offers the block once when a plugin sets the screen again', function () {
	$told = array();
	add_action( 'doing_it_wrong_run', $note = function ( string $function_name, string $message ) use ( &$told ) {
		$told[] = $message;
	}, 10, 2 );

	try {
		new_request();
		set_current_screen( 'post' );
		set_current_screen( 'post' );
		expect( $told )->toBe( array() );
	} finally {
		remove_action( 'doing_it_wrong_run', $note );
		unset( $GLOBALS['current_screen'] );
	}
} );

it( 'is no reason to read all posts again, though not every request has the block', function () {
	$names   = fn (): array => ( new PrintedNames() )->influences( array() );
	$without = $names();

	expect( ( new PrintedNames() )->are_missing_in( THE_BLOCK ) )->toBeFalse();
	CorrectionNotice::register_example();
	expect( $names() )->toBe( $without )->and( ( new PrintedNames() )->are_in( THE_BLOCK ) )->toBeFalse();
} );

it( 'shows an example in the editor, and nothing in the texts that the REST API gives out', function () {
	$id      = a_post( 'About our search', '<!-- wp:paragraph --><p>Here it is:</p><!-- /wp:paragraph -->' . THE_BLOCK );
	$ask_for = function ( string $route, array $parameters ): mixed {
		new_request();
		forget_notice_block();
		$GLOBALS['wp']->query_vars['rest_route'] = $route;
		$GLOBALS['wp_rest_server']               = null;
		$request                                 = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $parameters );

		try {
			return rest_do_request( $request )->get_data();
		} finally {
			unset( $GLOBALS['wp']->query_vars['rest_route'] );
			$GLOBALS['wp_rest_server'] = null;
		}
	};

	wp_set_current_user( 1 );
	expect( $ask_for( '/wp/v2/block-renderer/' . CorrectionNotice::BLOCK, array( 'context' => 'edit' ) )['rendered'] )->toContain( 'Showing results for <bdi><strong>cabinet</strong></bdi>' );
	wp_set_current_user( 0 );
	expect( $ask_for( "/wp/v2/posts/$id", array() )['content']['rendered'] )->toContain( 'Here it is:' )->not->toContain( 'Showing results' );
} );

it( 'shows the example also as an owner has styled it', function ( array $attributes, string $pattern ) {
	wp_set_current_user( 1 );
	new_request();
	$GLOBALS['wp_rest_server'] = null;
	$route                     = '/wp/v2/block-renderer/' . CorrectionNotice::BLOCK;
	$GLOBALS['wp']->query_vars['rest_route'] = $route;

	try {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$request->set_body( wp_json_encode( array( 'attributes' => $attributes ) ) );
		$response = rest_do_request( $request );

		expect( $response->get_status() )->toBe( 200, (string) wp_json_encode( $response->get_data() ) )
			->and( $response->get_data()['rendered'] )->toMatch( $pattern );
	} finally {
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( 0 );
	}
} )->with( array(
	'without anything' => array( array(), '/<p class="/' ),
	'its width'        => array( array( 'align' => 'wide' ), '/alignwide/' ),
	'its color'        => array( array( 'textColor' => 'contrast' ), '/has-contrast-color/' ),
	'its size'         => array( array( 'fontSize' => 'small' ), '/has-small-font-size/' ),
	'its margins'      => array( array( 'style' => array( 'spacing' => array( 'margin' => array( 'top' => '1rem' ) ) ) ), '/margin-top:1rem/' ),
) );

it( 'finds the word in a title that a theme decorates', function ( string $title ) {
	wp_delete_post( $this->table, true );
	end_request();

	with_filter( 'the_title', fn () => $title, fn () => expect( visited( array( 's' => 'cabnet' ) ) )->toContain( '<strong>cabinet</strong>' ) );
} )->with( array( '<span class="first">C</span>abinet', 'Cab<wbr>inet', '<em>Cabinet</em>', 'Oak<br>Cabinet', 'Cabinet<span hidden>New</span>', '<i class="icon">New</i>Cabinet' ) );

it( 'says nothing, and breaks nothing, when a theme shows no titles at all', function () {
	$template = str_replace( 'the_title( "<h2>", "</h2>" );', 'the_ID();', A_CLASSIC_THEME );
	wp_delete_post( $this->table, true );
	end_request();

	with_filter( 'the_title', '__return_null', fn () => expect( notices( visited( array( 's' => 'cabnet' ), $template ) ) )->toBe( array() ), PHP_INT_MAX );
} );

it( 'stands above a list that is as wide as the window, also where the block says nothing of its query', function () {
	$template = str_replace( array( '{"query":{"inherit":true}}', '<!-- wp:post-template -->' ), array( '{"queryId":1}', '<!-- wp:post-template {"align":"full"} -->' ), A_BLOCK_THEME );

	expect( visited( array( 's' => 'cabnet' ), $template ) )->toMatch( '~<p class="ikes-fast-site-search-notice"[^>]*>.*?</p>\s*<div class="wp-block-query~s' );
} );

it( 'stands above results that are shown without a word', function ( string $shown ) {
	$template = preg_replace( '~<!-- wp:post-template -->.*<!-- /wp:post-template -->~s', "<!-- wp:post-template --><!-- wp:html --><figure>$shown</figure><!-- /wp:html --><!-- /wp:post-template -->", A_BLOCK_THEME );

	expect( $template )->not->toBe( A_BLOCK_THEME )
		->and( visited( array( 's' => 'cabnet' ), $template ) )->toMatch( '~<p class="ikes-fast-site-search-notice"[^>]*>.*?</p>\s*<ul~s' );
} )->with( array( '<img src="a.jpg" alt="">', '<video controls src="a.mp4"></video>', '<svg viewBox="0 0 1 1"><path d="M0 0h1v1z"/></svg>', '<iframe src="https://example.org/"></iframe>' ) );

it( 'does not stand above a block that only says when nothing was found', function () {
	$nothing_found = '<!-- wp:query {"queryId":1} --><div class="wp-block-query"><!-- wp:query-no-results --><p>Nothing.</p><!-- /wp:query-no-results --></div><!-- /wp:query -->';

	expect( visited( array( 's' => 'cabnet' ), $nothing_found . A_BLOCK_THEME ) )->toMatch( '~<h1[^>]*>.*<p class="ikes-fast-site-search-notice">.*?</p>\s*<ul~s' );
} );

it( 'is replaced with the results where the next page comes without loading everything', function ( string $template, int $regions ) {
	$page = visited( array( 's' => 'cabnet' ), $template );

	expect( notices( $page ) )->toHaveCount( 1 )
		// WordPress turns this off for a list with a block in it that doesn't say that it can do it.
		->and( wp_interactivity_config( 'core/router' ) )->not->toHaveKey( 'clientNavigationDisabled' )
		->and( preg_match_all( '~<p class="[^"]*ikes-fast-site-search-notice[^>]* data-wp-interactive="ikes-fast-site-search" data-wp-router-region="ikes-fast-site-search-notice">~', $page ) )->toBe( $regions );
} )->with( array(
	'above a list as wide as the window' => array( str_replace( array( '{"query":{"inherit":true}}', '<!-- wp:post-template -->' ), array( '{"queryId":1,"query":{"inherit":true},"enhancedPagination":true}', '<!-- wp:post-template {"align":"full"} -->' ), A_BLOCK_THEME ), 1 ),
	// What is in the block with the results is replaced with it.
	'directly above the list'            => array( str_replace( '{"query":{"inherit":true}}', '{"queryId":1,"query":{"inherit":true},"enhancedPagination":true}', A_BLOCK_THEME ), 0 ),
	'where an owner has put it'          => array( THE_BLOCK . A_BLOCK_THEME, 1 ),
	'also inside of the results'         => array( str_replace( '<!-- wp:post-template -->', THE_BLOCK . '<!-- wp:post-template -->', str_replace( '{"query":{"inherit":true}}', '{"queryId":1,"query":{"inherit":true},"enhancedPagination":true}', A_BLOCK_THEME ) ), 0 ),
) );

it( 'lets WordPress bring the next page quickly also where nothing was corrected', function ( array $query ) {
	$template = str_replace( '<!-- wp:post-template -->', THE_BLOCK . '<!-- wp:post-template -->', str_replace( '{"query":{"inherit":true}}', '{"queryId":1,"query":{"inherit":true},"enhancedPagination":true}', A_BLOCK_THEME ) );

	expect( notices( visited( $query, $template ) ) )->toBe( array() )
		->and( wp_interactivity_config( 'core/router' ) )->not->toHaveKey( 'clientNavigationDisabled' );
} )->with( array(
	'in a search'            => array( array( 's' => 'cabinet' ) ),
	'on a page with no search' => array( array( 'post_type' => 'post' ) ),
) );
