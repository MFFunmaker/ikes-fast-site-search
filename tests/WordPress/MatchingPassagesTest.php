<?php

/**
 * Each result shows the passage where the searched words stand, with the words marked.
 */

use IkesFastSiteSearch\Searching\Domain\PassageFinder;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;
use IkesFastSiteSearch\Searching\WordPress\FramedResults;
use IkesFastSiteSearch\Searching\WordPress\MarkedPage;
use IkesFastSiteSearch\Searching\WordPress\MatchingPassages;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;

const HEAD_AND_FOOT = '<!DOCTYPE html><html><head><title>Results</title><?php wp_head(); ?></head><body><main>%s</main><?php wp_footer(); ?></body></html>';
const ONE_RESULT    = '<?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); ?><p class="excerpt"><?php echo %s; ?></p><?php } ?>';
const EXCERPT_BLOCK = '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- wp:post-excerpt {"excerptLength":20} /--><!-- /wp:post-template --></div><!-- /wp:query -->';

// Long enough that WordPress's own excerpt would end before the word.
const FILLER = 'Boards come from a mill near us and dry for a year before anybody looks at them again. ';

// The characters that stand around a word until the page is finished, as they are, in JSON, in an address and as HTML.
const SIGNS = '/[\x{E01F0}-\x{E0FFF}]|\\\\udb4(?:0\\\\++ud(?:df|[ef])|[1-3])|%F3%A0|&#(?:x0*e0|9[12])[0-9a-f]{3,4};/ui';

beforeEach( fn () => empty_site() );

afterEach( function () {
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
	unset( $GLOBALS['_wp_current_template_content'] );
} );

/**
 * A theme that prints its excerpts with this PHP.
 */
function theme( string $excerpt = 'get_the_excerpt()' ): string {
	return sprintf( HEAD_AND_FOOT, sprintf( ONE_RESULT, $excerpt ) );
}

/**
 * What a visitor reads below each title, with the marked words in brackets.
 *
 * @param array<string, mixed> $more Of the query.
 *
 * @return array<string, string> By title.
 */
function excerpts( string $search, ?string $template = null, array $more = array() ): array {
	$page = visited( array( 's' => $search ) + $more, $template ?? theme() );

	// Nobody may ever get these, whatever a theme has done with them.
	expect( $page )->not->toMatch( SIGNS );
	preg_match_all( '~<h2[^>]*>(?:<a[^>]*>)?(.*?)(?:</a>)?</h2>.*?<p class="[^"]*excerpt[^"]*">(.*?)</p>~s', $page, $found );

	// Some versions of WordPress print a space behind it.
	return array_combine( $found[1], array_map( fn ( string $html ) => trim( preg_replace( '~<mark class="ikes-fast-site-search-mark">(.*?)</mark>~', '[$1]', $html ) ), $found[2] ) );
}

/**
 * The excerpt of the only result.
 */
function excerpt( string $search, ?string $template = null, array $more = array() ): string {
	return implode( ' | ', excerpts( $search, $template, $more ) );
}

it( 'shows the passage where the word stands, in every kind of theme', function ( string $template ) {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );

	expect( excerpt( 'oak', $template ) )->toContain( 'The cabinets are made of [oak].' )->not->toContain( '&lt;' );
} )->with( array(
	'as it is'                          => array( theme() ),
	'through the_excerpt'               => array( sprintf( HEAD_AND_FOOT, '<?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); echo str_replace( "<p>", "<p class=\"excerpt\">", apply_filters( "the_excerpt", get_the_excerpt() ) ); } ?>' ) ),
	'without tags'                      => array( theme( 'wp_strip_all_tags( get_the_excerpt() )' ) ),
	'escaped'                           => array( theme( 'esc_html( get_the_excerpt() )' ) ),
	'escaped twice'                     => array( theme( 'htmlspecialchars( esc_html( get_the_excerpt() ) )' ) ),
	'with only some tags'               => array( theme( 'wp_kses_post( get_the_excerpt() )' ) ),
	'cut once more'                     => array( theme( 'wp_trim_words( get_the_excerpt(), 12 )' ) ),
	'without tags, and cut once more'   => array( theme( 'wp_trim_words( wp_strip_all_tags( get_the_excerpt() ), 12 )' ) ),
	'with blocks, which cut once more'  => array( EXCERPT_BLOCK ),
	'made before the head, as by Blade' => array( '<?php ob_start(); ?>' . sprintf( ONE_RESULT, 'htmlspecialchars( wp_strip_all_tags( get_the_excerpt() ) )' ) . '<?php $results = ob_get_clean(); ?>' . sprintf( HEAD_AND_FOOT, '<?php echo $results; ?>' ) ),
) );

it( 'marks what the post was found by', function ( string $search, string $text, string $shown ) {
	with_filter(
		'ikes_fast_site_search_synonyms',
		fn () => array( 'sofa' => array( 'couch' ) ),
		function () use ( $search, $text, $shown ) {
			a_post( 'Result', $text );
			expect( excerpt( $search ) )->toBe( $shown );
		}
	);
} )->with( array(
	'another form'        => array( 'cabinet', 'Two cabinets.', 'Two [cabinets].' ),
	'a synonym'           => array( 'sofa', 'A couch.', 'A [couch].' ),
	'the word that was meant' => array( 'cabnet', 'A cabinet.', 'A [cabinet].' ),
	'an unfinished word'  => array( 'cabi', 'A cabinet.', 'A [cabinet].' ),
	'both words, and not the one that is everywhere' => array( 'the oak cabinet', 'The cabinet is of the best oak.', 'The [cabinet] is of the best [oak].' ),
	'an accent'           => array( 'etagere', 'Une étagère.', 'Une [étagère].' ),
	'HTML inside of the word' => array( 'hello', '<p><strong>H</strong>ello, you.</p>', '[Hello], you.' ),
	'an accent as HTML'   => array( 'kokkenskab', 'Et k&oslash;kkenskab &amp; en stol.', 'Et [køkkenskab] &amp; en stol.' ),
	'quotes around it'    => array( 'oak', 'We call it "oak", and it is Ike\'s oak\'s best.', 'We call it “[oak]”, and it is Ike’s [oak]’s best.' ),
	'two cells of a table' => array( 'oak pine', '<table><tr><td>Oak</td><td>Pine</td></tr></table>', '[Oak] [Pine]' ),
) );

it( 'shows and marks a size, of whose "x" WordPress makes another sign', function ( string $search, string $text, string $shown ) {
	a_post( 'Result', str_repeat( FILLER, 9 ) . $text );

	expect( excerpt( $search ) )->toContain( $shown );
} )->with( array(
	'lumber'            => array( '2x4', 'We have 2x4 and 12x40.', 'We have [2×4] and 12×40.' ),
	'with another word' => array( '2x4 lumber', 'We have 2x4 lumber.', 'We have [2×4] [lumber].' ),
	'a caliber'         => array( '7.62x39', 'Brass for 7.62x39 and 9x19mm.', 'Brass for [7.62×39] and 9x19mm.' ),
	'tires'             => array( '12x70', 'Tires of 12x70.', 'Tires of [12×70].' ),
) );

it( 'marks in Thai the word that was typed, and no others with a part of it', function ( array $more, string $distinct ) {
	a_post( 'Result', 'แฟนของฉันชอบการเดินทาง และดื่มกาแฟทุกวัน อากาศดีมาก' );

	with_filter(
		'posts_distinct',
		fn () => $distinct,
		fn () => expect( excerpt( 'กาแฟ', null, $more ) )->toBe( 'แฟนของฉันชอบการเดินทาง และดื่ม[กาแฟ]ทุกวัน อากาศดีมาก' )
	);
} )->with( array(
	'the best first'                   => array( array(), '' ),
	'in a statement of another plugin' => array( array( 'orderby' => 'date' ), 'DISTINCT' ),
) );

it( 'begins in a table with what a row is called, and not with its value', function ( string $html, string $begins ) {
	a_post( 'Result', str_repeat( FILLER, 3 ) . $html . str_repeat( FILLER, 9 ) );

	expect( excerpt( 'merino' ) )->toStartWith( $begins );
} )->with( array(
	'two cells'                 => array( '<table><tr><td>Brand</td><td>Ours</td></tr><tr><td>Material</td><td>Merino wool</td></tr><tr><td>Care</td><td>By hand</td></tr></table>', 'Material [Merino] wool Care By hand Boards' ),
	'with paragraphs, as in WooCommerce' => array( "<table><tr>\n<th scope=\"row\">Brand</th>\n<td><p>Ours</p>\n</td></tr><tr>\n<th scope=\"row\">Material</th>\n<td class=\"value\"><p>Merino wool</p>\n<p>Or silk</p></td></tr></table>", 'Material [Merino] wool Or silk Boards' ),
	'a term and what it means'  => array( '<dl><dt>Brand</dt><dd>Ours</dd><dt>Material</dt><dd>Merino wool</dd><dt>Care</dt><dd>By hand</dd></dl>', 'Material [Merino] wool Care By hand Boards' ),
	'an item of a list'         => array( '<ul><li>Our brand</li><li>Merino wool</li><li>By hand</li></ul>', '[Merino] wool By hand Boards' ),
) );

it( 'begins with a sentence, and says with the theme\'s own sign that there is more', function () {
	a_post( 'Kitchen', FILLER . FILLER . 'The cabinets are made of oak. ' . str_repeat( FILLER, 9 ) );

	expect( excerpt( 'oak' ) )->toStartWith( 'The cabinets are made of [oak]. Boards' )->toEndWith( ' [&hellip;]' )
		->and( with_filter( 'excerpt_more', fn () => ' <a href="/kitchen/">Read on</a>', fn () => excerpt( 'oak' ) ) )->toEndWith( ' <a href="/kitchen/">Read on</a>' )
		->and( with_filter( 'excerpt_length', fn () => 8, fn () => excerpt( 'oak' ) ) )->toBe( '…of [oak]. Boards come from a mill near [&hellip;]' );
} );

it( 'keeps the link to the post when the passage is the end of it', function () {
	$link = fn () => ' <a href="/kitchen/">Read on</a>';
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	a_post( 'Bedroom', 'A bed of elm.' );

	expect( with_filter( 'excerpt_more', $link, fn () => excerpt( 'oak' ) ) )->toEndWith( '[oak]. <a href="/kitchen/">Read on</a>' )
		->and( excerpt( 'oak' ) )->toEndWith( '[oak].' )
		// WordPress puts none behind a text that is there as a whole.
		->and( with_filter( 'excerpt_more', $link, fn () => excerpt( 'elm' ) ) )->toBe( 'A bed of [elm].' );
} );

it( 'shows a passage where its option says so', function ( mixed $option, string $written, string $none ) {
	a_post( 'Kitchen', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.', array( 'post_excerpt' => 'Everything for cooks.' ) );
	a_post( 'Shelf', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The shelf is made of oak.' );
	a_post( 'Bedroom', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The bed is made of oak.', array( 'post_excerpt' => ' ' ) );

	// Without marks it says the same.
	foreach ( array( true, false ) as $is_on ) {
		update_option( OptionMarks::OPTION, is_array( $option ) ? $option + array( 'on' => $is_on ) : $option );

		foreach ( array( theme(), EXCERPT_BLOCK ) as $template ) {
			$shown = str_replace( array( '[oak]' ), 'oak', excerpts( 'oak', $template ) );

			expect( $shown['Kitchen'] )->toContain( $written )
				->and( $shown['Shelf'] )->toContain( $none )
				->and( $shown['Bedroom'] )->toContain( $none );
		}
	}
} )->with( array(
	'as after installing' => array( false, 'Everything for cooks.', 'made of oak.' ),
	'automatic'           => array( array( 'passage' => 'automatic' ), 'Everything for cooks.', 'made of oak.' ),
	'always'              => array( array( 'passage' => 'always' ), 'The cabinets are made of oak.', 'made of oak.' ),
	'never'               => array( array( 'passage' => 'never' ), 'Everything for cooks.', 'Hello. Boards' ),
	'not there'           => array( array( 'look' => 'bold' ), 'Everything for cooks.', 'made of oak.' ),
	'nothing that there is' => array( array( 'passage' => 'sometimes' ), 'Everything for cooks.', 'made of oak.' ),
	'no text'             => array( array( 'passage' => array( 'always' ) ), 'Everything for cooks.', 'made of oak.' ),
	'an option that is none' => array( 'always', 'Everything for cooks.', 'made of oak.' ),
) );

it( 'marks the words in an excerpt that its owner has written', function ( string $passage ) {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.', array( 'post_excerpt' => 'All in <em>oak</em> &amp; brass, with <a href="/oak/">more oak</a>.' ) );
	update_option( OptionMarks::OPTION, array( 'passage' => $passage ) );

	expect( excerpt( 'oak' ) )->toBe( 'All in <em>[oak]</em> &amp; brass, with <a href="/oak/">more [oak]</a>.' )
		->and( excerpt( 'kitchen oak' ) )->toBe( 'All in <em>[oak]</em> &amp; brass, with <a href="/oak/">more [oak]</a>.' );
} )->with( array( 'automatic', 'always', 'never' ) );

it( 'always shows a passage when its owner wants that, but the excerpt when the text has none of the words either', function () {
	update_option( OptionMarks::OPTION, array( 'passage' => 'always' ) );
	$tag = wp_insert_term( 'Birch', 'category' )['term_id'];
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak. ' . str_repeat( FILLER, 9 ), array( 'post_excerpt' => 'Everything for cooks.', 'post_category' => array( $tag ) ) );
	$link = fn () => ' <a href="/kitchen/">Read on</a>';

	expect( with_filter( 'excerpt_more', $link, fn () => excerpt( 'oak' ) ) )->toStartWith( 'The cabinets are made of [oak].' )->toEndWith( '…' )->not->toContain( '<a' )
		->and( excerpt( 'kitchen' ) )->toBe( 'Everything for cooks.' )
		->and( excerpt( 'birch' ) )->toBe( 'Everything for cooks.' );
} );

it( 'leaves the theme\'s excerpt where the word is not in what WordPress takes it from', function ( Closure $content ) {
	update_option( OptionMarks::OPTION, array( 'passage' => 'always' ) );
	a_post( 'Kitchen', $content( FILLER ) );
	background_work_if_any();
	$shown = by_wordpress( fn () => excerpt( 'kitchen' ) );

	foreach ( array( '', 'Everything for cooks.' ) as $own ) {
		wp_update_post( array( 'ID' => page_of_results( array( 's' => 'kitchen' ) )->posts[0]->ID, 'post_excerpt' => $own ) );
		end_request();
		expect( excerpt( 'kitchen oak' ) )->toBe( $own === '' ? $shown : $own );
	}
} )->with( array(
	'behind "Read more"'          => array( fn ( string $filler ) => "$filler<!--more-->The cabinets are made of oak." ),
	'in a shortcode'              => array( fn ( string $filler ) => "$filler [caption]The cabinets are made of oak.[/caption]" ),
	'in a block that is left out' => array( fn ( string $filler ) => "<!-- wp:paragraph --><p>$filler</p><!-- /wp:paragraph --><!-- wp:details --><details class=\"wp-block-details\"><summary>Oak</summary></details><!-- /wp:details -->" ),
) );

it( 'runs the filters of other plugins for an excerpt as often as WordPress does', function () {
	update_option( OptionMarks::OPTION, array( 'passage' => 'always' ) );
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	a_post( 'Kitchen shelf', str_repeat( FILLER, 9 ) . 'The shelf is made of oak.', array( 'post_excerpt' => 'Everything for cooks.' ) );
	$counted = function ( string $search ): array {
		$count  = array( 'the_content' => 0, 'get_the_excerpt' => 0 );
		$listen = function ( string $hook ) use ( &$count ): Closure {
			return function ( $text ) use ( &$count, $hook ) {
				++$count[ $hook ];

				return $text;
			};
		};

		with_filter( 'the_content', $listen( 'the_content' ), fn () => with_filter( 'get_the_excerpt', $listen( 'get_the_excerpt' ), fn () => excerpts( $search ) ) );

		return $count;
	};

	// One more text for the post whose own excerpt doesn't have the word.
	expect( by_wordpress( fn () => $counted( 'oak' ) ) )->toBe( array( 'the_content' => 1, 'get_the_excerpt' => 2 ) )
		->and( $counted( 'oak' ) )->toBe( array( 'the_content' => 2, 'get_the_excerpt' => 2 ) )
		->and( $counted( 'kitchen' ) )->toBe( array( 'the_content' => 1, 'get_the_excerpt' => 2 ) );

	// What stands behind "Read more" can't be in an excerpt, so nothing is made for it.
	a_post( 'Shelf', "Boards.<!--more-->A shelf of walnut.", array( 'post_excerpt' => 'Everything for books.' ) );
	expect( $counted( 'walnut' ) )->toBe( array( 'the_content' => 0, 'get_the_excerpt' => 1 ) );
} );

it( 'shows only what the other plugins let this visitor read', function () {
	update_option( OptionMarks::OPTION, array( 'passage' => 'always' ) );
	// As most membership plugins do that we don't know: everything is there, until the text is shown.
	a_post( 'Handbook', FILLER . 'The door code is zanzibar.' );
	a_post( 'Secret handbook', FILLER . 'The door code is zanzibar.', array( 'post_excerpt' => 'For our members.' ) );
	$protect = fn ( string $content ) => str_contains( $content, 'zanzibar' ) ? '<p>Please log in to read about the door.</p>' : $content;

	foreach ( array( 1, 10, 99999, PHP_INT_MAX ) as $priority ) {
		foreach ( array( theme(), EXCERPT_BLOCK, theme( 'wp_trim_words( get_the_excerpt(), 5 )' ) ) as $template ) {
			$shown = with_filter( 'the_content', $protect, fn () => excerpts( 'zanzibar', $template ), $priority );

			expect( $shown )->toHaveCount( 2 )
				->and( implode( $shown ) )->not->toContain( 'zanzibar' )->not->toContain( 'code' )
				->and( $shown['Handbook'] )->toStartWith( 'Please log in' )
				->and( $shown['Secret handbook'] )->toBe( 'For our members.' );
		}
	}

	// It marks a word of what stands there instead.
	expect( with_filter( 'the_content', $protect, fn () => excerpts( 'zanzibar door' ) )['Handbook'] )->toBe( 'Please log in to read about the [door].' );
} );

it( 'shows nothing that a plugin takes back when the excerpt is done', function () {
	a_post( 'Handbook', FILLER . 'The door code is zanzibar.' );
	$protect = fn () => 'Only for members.';

	foreach ( array( 11, 99999 ) as $priority ) {
		foreach ( array( theme(), EXCERPT_BLOCK, theme( 'wp_trim_words( get_the_excerpt(), 2 )' ) ) as $template ) {
			expect( with_filter( 'get_the_excerpt', $protect, fn () => excerpt( 'zanzibar', $template ), $priority ) )->toStartWith( 'Only for' )->not->toContain( 'zanzibar' );
		}
	}
} );

it( 'never shows a passage from a text that a theme has taken from the database itself', function () {
	// Then no other plugin had a chance to protect it. What such a theme shows anyway is its first words.
	a_post( 'Handbook', 'Welcome, dear door keepers. ' . FILLER . 'The door code is zanzibar.' );
	$own = fn ( string $excerpt, WP_Post $post ) => wp_trim_words( $post->post_content, 4 );

	expect( with_filter( 'get_the_excerpt', $own, fn () => excerpt( 'zanzibar door' ), 9 ) )->toBe( 'Welcome, dear [door] keepers.&hellip;' )
		->and( excerpt( 'zanzibar', theme( 'wp_trim_words( get_post()->post_content, 4 )' ) ) )->toBe( 'Welcome, dear door keepers.&hellip;' );

	// Also when they have seen it, and it then takes the other one.
	$protect = fn ( string $content ) => str_replace( 'zanzibar', '(for members)', $content );
	$both    = function ( string $excerpt, WP_Post $post ): string {
		apply_filters( 'the_content', $post->post_content );

		return wp_trim_words( $post->post_content, 4 );
	};

	expect( with_filter( 'the_content', $protect, fn () => with_filter( 'get_the_excerpt', $both, fn () => excerpt( 'zanzibar' ), 9 ) ) )->toBe( 'Welcome, dear door keepers.&hellip;' );
} );

it( 'shows no passage of a post that only members may read, and marks the words in what the theme shows', function () {
	update_option( OptionMarks::OPTION, array( 'passage' => 'always' ) );
	// s2Member keeps visitors away with a redirect, and the text stays as it is. WordPress shows its first words.
	$id   = a_post( 'Handbook', 'Hints for door keepers. ' . str_repeat( FILLER, 9 ) . 'The door code is zanzibar.' );
	$own  = a_post( 'Handbook two', str_repeat( FILLER, 9 ) . 'The door code is zanzibar.', array( 'post_excerpt' => 'About a door.' ) );
	$all  = a_post( 'Handbook for all', str_repeat( FILLER, 9 ) . 'The back door is open.' );
	$only = fn ( array $members_only ) => array( ...$members_only, $id, $own );

	with_filter(
		'ikes_fast_site_search_members_only',
		$only,
		function () use ( $id, $own ) {
			$look = function (): void {
				foreach ( array( theme(), EXCERPT_BLOCK, theme( 'wp_trim_words( get_the_excerpt(), 10 )' ) ) as $template ) {
					foreach ( array( 'handbook zanzibar door', 'handbook door', 'zanzibar' ) as $search ) {
						// It is the same for whoever is logged in.
						foreach ( array( 1, 0 ) as $user ) {
							wp_set_current_user( $user );
							expect( implode( excerpts( $search, $template ) ) )->not->toContain( 'zanzibar' )->not->toContain( 'code' );
							expect( get_current_user_id() )->toBe( $user );
						}
					}
				}
			};

			// The index has not heard of it yet.
			expect( excerpts( 'zanzibar' ) )->toHaveCount( 2 );
			$look();

			do_action( 'ikes_fast_site_search_reindex', array( $id, $own ) );
			$look();
			end_request();
			background_work_if_any();
			$look();

			$shown = excerpts( 'handbook door' );
			expect( $shown['Handbook'] )->toStartWith( 'Hints for [door] keepers.' )
				->and( $shown['Handbook two'] )->toBe( 'About a [door].' )
				->and( $shown['Handbook for all'] )->toContain( 'The back [door] is open.' );

			// What a theme cuts off of its own excerpt isn't shown either.
			expect( excerpts( 'handbook looks', theme( 'wp_trim_words( get_the_excerpt(), 6 )' ) )['Handbook'] )->toBe( 'Hints for door keepers. Boards come&hellip;' )
				->and( excerpts( 'handbook looks' )['Handbook'] )->toContain( 'anybody [looks] at' );
		}
	);

	expect( $all )->toBeGreaterThan( 0 );
} );

it( 'shows no passage at all next to a membership plugin that nobody can ask', function ( array $active, bool $has_passage ) {
	a_post( 'Handbook', 'Hints for everybody. ' . str_repeat( FILLER, 9 ) . 'The door code is zanzibar.' );
	a_post( 'Zanzibar', 'Zanzibar is an island. ' . str_repeat( FILLER, 9 ) );
	$plugins = fn () => array( ...array( 'ikes-fast-site-search/ikes-fast-site-search.php' ), ...$active );

	with_filter(
		'pre_option_active_plugins',
		$plugins,
		function () use ( $has_passage ) {
			$shown = excerpts( 'zanzibar' );
			expect( str_contains( $shown['Handbook'], 'The door code is [zanzibar].' ) )->toBe( $has_passage )
				->and( $shown['Handbook'] )->toStartWith( $has_passage ? '…a year' : 'Hints for everybody.' )
				->and( $shown['Zanzibar'] )->toStartWith( '[Zanzibar] is an island.' );

			// As soon as somebody says which posts these are, the others get their passage.
			with_filter( 'ikes_fast_site_search_members_only', fn () => array(), fn () => expect( excerpts( 'zanzibar' )['Handbook'] )->toContain( 'The door code is [zanzibar].' ) );
		}
	);
} )->with( array(
	'Restrict User Access' => array( array( 'restrict-user-access/restrict-user-access.php' ), false ),
	'MemberPress'          => array( array( 'memberpress/memberpress.php' ), false ),
	'an old version of Advanced Access Manager' => array( array( 'advanced-access-manager/aam.php' ), false ),
	'an old version of Content Control' => array( array( 'content-control/content-control.php' ), false ),
	'another plugin'       => array( array( 'hello-dolly/hello.php' ), true ),
) );

it( 'says nothing about a post with a password', function () {
	$id = a_post( 'Handbook', 'The door code is zanzibar.' );
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_password' => 'x' ), array( 'ID' => $id ) );

	expect( excerpts( 'zanzibar' ) )->toBe( array() );

	// Another plugin may still put it on the page.
	a_post( 'Zanzibar' );
	$add = fn ( array $posts ) => array( ...$posts, get_post( $id ) );
	clean_post_cache( $id );

	expect( with_filter( 'the_posts', $add, fn () => implode( excerpts( 'zanzibar' ) ) ) )->not->toContain( 'door' );
} );

it( 'lets a site choose for each post', function () {
	a_post( 'Kitchen', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.', array( 'post_excerpt' => 'Everything for cooks.' ) );
	a_post( 'Shelf', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The shelf is made of oak.' );
	$given  = array();
	$choose = function ( bool $shows, WP_Post $post ) use ( &$given ): bool {
		$given[ $post->post_title ] = $shows;

		return ! $shows;
	};
	$shown  = with_filter( 'ikes_fast_site_search_shows_passage', $choose, fn () => excerpts( 'oak' ) );

	expect( $shown['Kitchen'] )->toContain( 'The cabinets are made of [oak].' )
		->and( $shown['Shelf'] )->toStartWith( 'Hello. Boards' )
		->and( $given )->toEqual( array( 'Kitchen' => false, 'Shelf' => true ) );
} );

it( 'shows text as text', function () {
	// As by somebody who may write everything.
	kses_remove_filters();
	a_post( 'Kitchen', 'Write &lt;b&gt;oak&lt;/b&gt; &amp;amp; not &lt;script&gt;alert(1)&lt;/script&gt;, and 3 &lt; 4. <script>oak()</script><style>oak{}</style>' );
	kses_init();

	foreach ( array( theme(), EXCERPT_BLOCK ) as $template ) {
		expect( excerpt( 'oak', $template ) )->toBe( 'Write &lt;b&gt;[oak]&lt;/b&gt; &amp;amp; not &lt;script&gt;alert(1)&lt;/script&gt;, and 3 &lt; 4.' );
	}
} );

it( 'runs no shortcode that a text only writes about', function () {
	add_shortcode( 'secret', fn () => 'kx4711qz' );
	a_post( 'Help', 'To show it, write &#91;secret] or &#091;/secret&#093; or &#91;oak] in a page.' );
	a_post( 'Help yourself', 'Nothing.', array( 'post_excerpt' => 'Write &#91;secret] in oak.' ) );

	foreach ( array( theme( 'do_shortcode( get_the_excerpt() )' ), theme( 'do_shortcode( wp_strip_all_tags( get_the_excerpt() ) )' ) ) as $template ) {
		foreach ( array( 'write', 'secret', 'oak' ) as $search ) {
			expect( implode( excerpts( $search, $template ) ) )->not->toContain( 'kx4711qz' );
		}
	}

	// What is no shortcode need not be escaped, as some themes escape once more.
	expect( excerpts( 'write', theme( 'htmlspecialchars( get_the_excerpt() )' ) )['Help'] )->toContain( 'or [oak] in' );
	remove_shortcode( 'secret' );
} );

it( 'has marks only where a tag may stand', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$everywhere = '<?php while ( have_posts() ) { the_post(); $e = get_the_excerpt(); ?>'
		. '<h2 title="<?php echo esc_attr( $e ); ?>">Kitchen</h2><!-- <?php echo $e; ?> --><script type="application/ld+json"><?php echo wp_json_encode( array( "text" => $e, "end" => "</head>" ) ); ?></script>'
		. '<textarea><?php echo $e; ?></textarea><title><?php echo $e; ?></title><svg><title><?php echo $e; ?></title></svg><a href="https://example.test/?text=<?php echo rawurlencode( $e ); ?>" data-x=\'<?php echo $e; ?>\'>Share</a>'
		. '<select><option><?php echo $e; ?></option></select><style>/* <?php echo $e; ?> */</style><p class="excerpt"><?php echo $e; ?></p><?php } ?>';

	foreach ( array( sprintf( HEAD_AND_FOOT, $everywhere ), '<?php ob_start(); ?>' . $everywhere . '<?php $results = ob_get_clean(); ?>' . sprintf( HEAD_AND_FOOT, '<?php echo $results; ?>' ) ) as $template ) {
		$page = visited( array( 's' => 'oak' ), $template );

		expect( substr_count( $page, '<mark' ) )->toBe( 1 )
			->and( $page )->toContain( '<p class="excerpt">The cabinets are made of <mark class="ikes-fast-site-search-mark">oak</mark>.</p>' )
			->and( substr_count( $page, 'The cabinets are made of oak.' ) )->toBe( 9 )
			->and( $page )->toContain( 'The%20cabinets%20are%20made%20of%20oak.' )
			->and( $page )->not->toMatch( SIGNS );
	}
} );

it( 'survives a theme that cuts after so many bytes, wherever that is', function () {
	a_post( 'Kitchen', 'Cabinets of oak.' );
	a_post( 'Kjøkken', 'Skap av eik, kjøkkenø og eik.' );
	$shown = array();

	// Each of the two characters has four bytes.
	foreach ( range( 1, 26 ) as $length ) {
		foreach ( array( "substr( get_the_excerpt(), 0, $length )", "esc_html( substr( get_the_excerpt(), 0, $length ) )", "esc_attr( substr( get_the_excerpt(), 0, $length ) )", "mb_substr( get_the_excerpt(), 0, $length )" ) as $code ) {
			$shown[ $code ] = str_replace( array( '[', ']' ), '', excerpt( 'oak', theme( $code ) ) );
			expect( $shown[ $code ] )->not->toBe( '', $code )
				->and( str_starts_with( 'Cabinets of oak.', $shown[ $code ] ) )->toBeTrue( $code );
		}
	}

	// What was broken before is as broken as it was.
	expect( excerpt( 'eik', theme( 'esc_html( substr( get_the_excerpt(), 0, 24 ) )' ) ) )->toBeIn( array( '', 'Skap av [eik], kj' ) );
} );

it( 'puts its one style into the head, and only when something is marked', function ( string $template ) {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );

	$page = visited( array( 's' => 'oak' ), $template );
	expect( substr_count( $page, '<style id="ikes-fast-site-search-marks">' ) )->toBe( 1 )
		->and( strpos( $page, '<style id="ikes' ) )->toBeLessThan( strrpos( $page, '</head>' ) )
		->and( strpos( $page, '<style id="ikes' ) )->toBeGreaterThan( strpos( $page, '<title>' ) )
		->and( visited( array( 's' => 'kitchen' ), $template ) )->toContain( 'Kitchen' )->not->toContain( '<style id="ikes' )
		->and( visited( array( 's' => 'elephant' ), $template ) )->not->toContain( '<style id="ikes' )
		->and( visited( array( 'post_type' => 'post' ), $template ) )->toContain( 'Kitchen' )->not->toContain( '<style id="ikes' );
} )->with( array(
	'a classic theme'         => array( theme() ),
	'a theme of blocks'       => array( EXCERPT_BLOCK ),
	'with a script that writes a head' => array( str_replace( '<title>', '<script>var frame = "<head></head>";</script><!-- </head> --><title>', theme() ) ),
) );

it( 'waits for the whole page when a theme wants to send its head first', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$page = visited( array( 's' => 'oak' ), str_replace( '<body>', '<?php @ob_flush(); ?><body>', theme() ) );

	expect( $page )->toContain( 'of <mark class="ikes-fast-site-search-mark">oak</mark>.' )
		->and( strpos( $page, '<style id="ikes' ) )->toBeGreaterThan( 0 )->toBeLessThan( strpos( $page, '</head>' ) );
} );

it( 'works without a head, with the browser\'s own color', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$page = visited( array( 's' => 'oak' ), '<?php wp_head(); ?><title>x</title><body>' . sprintf( ONE_RESULT, 'get_the_excerpt()' ) );

	expect( $page )->toContain( '<mark class="ikes-fast-site-search-mark">oak</mark>' )->not->toContain( '<style id="ikes' );
} );

it( 'marks nothing when the owner wants none, and shows the passage', function () {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	update_option( OptionMarks::OPTION, array( 'on' => false ) );

	foreach ( array( theme(), EXCERPT_BLOCK ) as $template ) {
		$page = visited( array( 's' => 'oak' ), $template );
		expect( $page )->toContain( 'The cabinets are made of oak.' )->not->toContain( '<mark' )->not->toContain( '<style id="ikes' );
	}
} );

it( 'looks as its option says, and as after installing when nobody can read that', function ( mixed $option, string $style ) {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	update_option( OptionMarks::OPTION, $option );

	expect( visited( array( 's' => 'oak' ), theme() ) )->toContain( $style );
} )->with( array(
	'a color'                 => array( array( 'on' => true, 'look' => 'color', 'color' => '#ffd54f' ), 'color:#000000;background:#ffd54f' ),
	'a line'                  => array( array( 'look' => 'line', 'color' => 'auto' ), 'text-decoration-thickness:2px' ),
	'bold'                    => array( array( 'look' => 'bold' ), 'font-weight:700' ),
	'no look that there is'   => array( array( 'look' => 'blink', 'color' => array( 'red' ) ), 'from currentcolor' ),
	'a text'                  => array( 'nonsense', 'from currentcolor' ),
	'a style in the color'    => array( array( 'color' => '#ffd54f}body{display:none' ), 'from currentcolor' ),
) );

it( 'stays away from everything but the page\'s own list', function () {
	$id    = a_post( 'Kitchen', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	$other = '<?php $other = new WP_Query( array( "s" => "oak" ) ); while ( $other->have_posts() ) { $other->the_post(); echo "<p class=\"other\">", get_the_excerpt(), "</p>"; } wp_reset_postdata(); ?>';
	$plain = '<p class="other">Hello. Boards';

	expect( visited( array( 's' => 'oak' ), str_replace( '<main>', "$other<main>", theme() ) ) )->toContain( $plain )->toContain( 'of <mark' )
		->and( visited( array( 's' => 'oak' ), str_replace( '</main>', "</main>$other", theme() ) ) )->toContain( $plain )->toContain( 'of <mark' )
		->and( visited( array( 's' => 'oak' ), str_replace( '</main>', '</main><p class="other"><?php echo get_the_excerpt( ' . $id . ' ); ?></p>', theme() ) ) )->toContain( $plain )
		// A page that is no search, with such a list on it.
		->and( visited( array( 'p' => $id ), str_replace( '<main>', "$other<main>", theme() ) ) )->toContain( $plain )->not->toContain( '<mark' );
} );

it( 'stays out of an excerpt that is made for another one', function () {
	a_post( 'Shelf', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The shelf is made of pine and oak.' );
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak. LIST' );
	$shelf = page_of_results( array( 's' => 'shelf' ) )->posts[0];
	// A list of posts inside of a text.
	$list  = fn ( string $content ) => str_contains( $content, 'LIST' ) ? str_replace( 'LIST', '(' . get_the_excerpt( $shelf ) . ')', $content ) : $content;

	$shown = with_filter( 'the_content', $list, fn () => excerpts( 'cabinets oak' ) );

	expect( $shown )->toHaveKey( 'Kitchen' )
		->and( $shown['Kitchen'] )->toStartWith( 'The [cabinets] are made of [oak]. (Hello. Boards' );
} );

it( 'stays out of feeds, the REST API and the head of the page', function () {
	a_post( 'Kitchen', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );

	// WordPress loads the file of each kind only once, and another test needs that of RSS.
	$feed = '';
	warnings_of( function () use ( &$feed ) { $feed = visited( array( 's' => 'oak', 'feed' => 'atom' ) ); }, E_WARNING );
	expect( $feed )->toContain( 'Hello. Boards' )->not->toContain( 'mark' )->not->toMatch( SIGNS );

	$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
	$request->set_query_params( array( 'search' => 'oak' ) );
	new_request();
	$answer = rest_do_request( $request )->get_data();
	expect( $answer )->toHaveCount( 1 )
		->and( $answer[0]['excerpt']['rendered'] )->toStartWith( '<p>Hello. Boards' )->not->toMatch( SIGNS );

	// As plugins for search engines do.
	$describe = function () {
		while ( have_posts() ) {
			the_post();
			echo '<meta name="description" content="' . esc_attr( get_the_excerpt() ) . '">';
		}

		rewind_posts();
	};

	expect( with_filter( 'wp_head', $describe, fn () => visited( array( 's' => 'oak' ), theme() ) ) )->toContain( 'content="Hello. Boards' )->toContain( 'of <mark' );
} );

it( 'gives a template that answers a script plain text', function () {
	a_post( 'Kitchen', 'Café of oak.' );
	$json = '<?php $all = array(); while ( have_posts() ) { the_post(); $all[] = get_the_excerpt(); } echo wp_json_encode( $all );';
	// The list as HTML, held back by the template itself, and nothing says that the answer is JSON.
	$html = '<?php ob_start(); while ( have_posts() ) { the_post(); echo "<p class=\"a\">", get_the_excerpt(), "</p>"; } $html = ob_get_clean(); ?>' . "\n" . '<?php echo json_encode( array( "html" => $html ), JSON_UNESCAPED_UNICODE );';

	expect( json_decode( visited( array( 's' => 'oak' ), $json ) ) )->toBe( array( 'Café of oak.' ) )
		->and( json_decode( visited( array( 's' => 'oak' ), $html ), true ) )->toBe( array( 'html' => '<p class="a">Café of oak.</p>' ) );
} );

it( 'gives plain text to whoever asks for JSON', function () {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	$_SERVER['HTTP_ACCEPT'] = 'application/json';

	try {
		expect( visited( array( 's' => 'oak' ), theme() ) )->toContain( 'The cabinets are made of oak.' )->not->toContain( '<mark' );
	} finally {
		unset( $_SERVER['HTTP_ACCEPT'] );
	}
} );

it( 'reads a very long text only as far as a small book goes', function () {
	a_post( 'Novel', 'Once. ' . str_repeat( FILLER, 3000 ) . 'A chair of oak. ' . str_repeat( FILLER, 1000 ) . 'A table of <b class="walnut">walnut</b>.' );
	background_work_if_any();

	expect( excerpt( 'oak' ) )->toContain( 'A chair of [oak].' )
		->and( excerpt( 'walnut' ) )->toStartWith( 'Once. Boards' )->toEndWith( ' [&hellip;]' );
} );

it( 'marks nothing in results that the index has not found', function () {
	$id = a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );

	expect( by_wordpress( fn () => excerpt( 'oak' ) ) )->toStartWith( 'Boards' )->not->toContain( '[oak]' )
		// Another search plugin has answered.
		->and( with_filter( 'posts_pre_query', fn () => array( get_post( $id ) ), fn () => excerpt( 'oak' ), 5 ) )->toStartWith( 'Boards' )->not->toContain( '[oak]' )
		// Or has changed what WordPress asks for.
		->and( with_filter( 'posts_request', fn () => "SELECT * FROM {$GLOBALS['wpdb']->posts} WHERE ID = $id", fn () => excerpt( 'oak' ) ) )->toStartWith( 'Boards' )->not->toContain( '[oak]' );
} );

it( 'marks the same in every order, on every page, and when WordPress sorts the posts', function ( array $more ) {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	a_post( 'Bedroom', str_repeat( FILLER, 9 ) . 'The bed is made of oak.' );

	expect( implode( excerpts( 'oak', null, $more ) ) )->toContain( 'is made of [oak].' );
} )->with( array(
	'the newest first'  => array( array( 'orderby' => 'date' ) ),
	'all on one page'   => array( array( 'posts_per_page' => -1 ) ),
	'without its total' => array( array( 'no_found_rows' => true ) ),
) );

it( 'marks the same when the answer was kept, and asks the database for nothing more', function () {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinet is made of oak.' );
	$pages      = array();
	$statements = array();

	foreach ( array( 'first', 'again' ) as $time ) {
		$statements[ $time ] = count( own_statements( function () use ( &$pages ) { $pages[] = excerpt( 'cabnet' ); } ) );
	}

	expect( $pages[0] )->toContain( 'The [cabinet] is' )
		->and( $pages[1] )->toBe( $pages[0] )
		// Only the one that asks whether the index has changed.
		->and( $statements['again'] )->toBeLessThan( min( 3, $statements['first'] ) );

} );

it( 'takes no statement of its own once somebody has saved how words are marked', function () {
	a_post( 'Kitchen', str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	update_option( OptionMarks::OPTION, array( 'on' => true ) );
	$statements = function ( string $template ): int {
		wp_cache_flush();
		// On a network, WordPress reads these at the beginning of each request.
		is_multisite() && get_site_option( 'active_sitewide_plugins' );
		$before = $GLOBALS['wpdb']->num_queries;
		excerpt( 'oak', $template );

		return $GLOBALS['wpdb']->num_queries - $before;
	};

	foreach ( array( theme(), EXCERPT_BLOCK ) as $template ) {
		// With Redis the first page leaves something for the next ones.
		$statements( $template );
		$with    = $statements( $template );
		$without = with_filter( 'template_include', function ( $file ) { remove_all_filters( 'template_include', PHP_INT_MAX ); return $file; }, fn () => $statements( $template ) );

		// Next to a page builder it asks which results have a layout.
		expect( $with )->toBe( $without + (int) class_exists( 'Elementor\Plugin', false ) );
	}
} );

it( 'asks for many results at once which ones are for members', function () {
	foreach ( range( 1, 23 ) as $i ) {
		a_post( "Kitchen $i", 'The cabinets are made of oak.' );
	}

	$asked  = array();
	$answer = function ( array $members_only, array $post_ids ) use ( &$asked ): array {
		$asked[] = count( $post_ids );

		return $members_only;
	};

	with_filter(
		'ikes_fast_site_search_members_only',
		$answer,
		function () use ( &$asked ) {
			excerpts( 'oak' );
			expect( $asked )->toBe( array( 10 ) );

			$asked = array();
			expect( excerpts( 'oak', null, array( 'posts_per_page' => -1 ) ) )->toHaveCount( 23 )
				->and( $asked )->toBe( array( 20, 3 ) );
		}
	);
} );

it( 'shows no passage when nobody can tell which posts are for members', function ( Throwable $error ) {
	a_post( 'Kitchen', 'Hello. ' . str_repeat( FILLER, 9 ) . 'The cabinets are made of oak.' );
	$running = $GLOBALS['wp_current_filter'];

	with_filter(
		'ikes_fast_site_search_members_only',
		fn () => throw $error,
		fn () => warnings_of( fn () => expect( excerpt( 'oak' ) )->toStartWith( 'Hello. Boards' )->not->toContain( '[oak]' ), E_USER_WARNING )
	);

	// And the next page isn't the worse for it.
	expect( $GLOBALS['wp_current_filter'] )->toBe( $running )
		->and( excerpt( 'oak' ) )->toContain( 'made of [oak].' );
} )->with( array(
	'the database fails'        => array( fn () => new DatabaseError( 'Gone away' ) ),
	'a membership plugin fails' => array( fn () => new RuntimeException( 'Oh no' ) ),
) );

it( 'loads nothing of it on any other page', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$classes = ' apply_filters( "template_include", "index.php" ); foreach ( array( ' . implode( ', ', array_map( fn ( string $class ) => '"' . addslashes( $class ) . '"', array( MatchingPassages::class, MarkedPage::class, OptionMarks::class, SearchedWords::class, PassageFinder::class, FramedResults::class ) ) ) . ' ) as $class ) { echo (int) class_exists( $class, false ); }';

	// The page that the settings show in a frame needs a class that no other one has.
	expect( another_request( 'wp( "s=oak" ); remove_action( "template_redirect", "redirect_canonical" ); do_action( "template_redirect" );' . $classes ) )->toMatch( '/^1111[01]0$/' )
		->and( another_request( 'wp( "" );' . $classes ) )->toBe( '000000' )
		->and( another_request( 'wp( "s=elephant" );' . $classes ) )->toMatch( '/^000[01]00$/' )
		// A list with a search on a page that is none.
		->and( another_request( 'wp( "" ); new WP_Query( "s=oak" );' . $classes ) )->toMatch( '/^000[01]00$/' );
} );

it( 'counts characters in the languages in which WordPress does', function () {
	$text = str_repeat( '今日は天気がいいです。', 30 ) . '昨日、東京都に行きました。' . str_repeat( 'とても楽しかったです。', 30 );
	a_post( '旅行', $text );

	// What the translations of WordPress say in Japanese.
	$japanese = fn ( string $translated, string $text, string $context ) => $context === 'Word count type. Do not translate!' ? 'characters_including_spaces' : $translated;
	$shown    = with_filter( 'gettext_with_context', $japanese, function () {
		// It remembers the answer.
		$GLOBALS['wp_locale'] = new WP_Locale();

		return with_filter( 'excerpt_length', fn () => 40, fn () => excerpt( '東京都' ) );
	} );

	$GLOBALS['wp_locale'] = new WP_Locale();

	expect( $shown )->toStartWith( '昨日、[東京都]に行きました。とても楽しかったです。' )->toEndWith( ' [&hellip;]' )
		->and( mb_strlen( str_replace( array( ' [&hellip;]', '[', ']' ), '', $shown ) ) )->toBe( 40 )
		// On a site that counts words, WordPress would show all of it as one single word.
		->and( mb_strlen( excerpt( '東京都' ) ) )->toBeLessThan( 130 );
} );

it( 'takes its own characters out of a text that has them', function () {
	a_post( 'Formulas', "We write a\u{E0200}b and oak\u{E0FFF} here." );
	a_post( 'More formulas', 'Nothing.', array( 'post_excerpt' => "We write a\u{E0200}b and oak\u{E0FFF} here." ) );

	expect( excerpts( 'oak' ) )->toEqual( array( 'Formulas' => 'We write ab and [oak] here.', 'More formulas' => 'We write ab and [oak] here.' ) );
} );

it( 'leaves everything else on the page as it is', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$odd  = "<p title='a > b' data-x=\"<mark>\">5 < 6 \xE2\x81\x84 \u{2063}\u{E0100}</p><!-- a -- b --><script>if (a<b && c>d) { x = '<!--'; }</script><p>Ende ß £ 日本</p><br/><P>x</P>";
	$page = visited( array( 's' => 'oak' ), str_replace( '</main>', "$odd</main>", theme() ) );

	expect( $page )->toContain( "$odd</main>" )->toContain( 'of <mark' );
} );

it( 'takes a very large page', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$large = '<script>' . str_repeat( 'var a = "<b>" + 1 < 2; ', 100_000 ) . '</script><!-- ' . str_repeat( 'a - b ', 100_000 ) . '--><p>' . str_repeat( 'word <i>x</i> ', 50_000 ) . '</p>';
	$page  = visited( array( 's' => 'oak' ), str_replace( '<main>', "<main>$large", theme() ) );

	expect( $page )->toContain( $large )->toContain( 'of <mark class="ikes-fast-site-search-mark">oak</mark>' )->toContain( '<style id="ikes' );
} );

it( 'leaves a page alone that somebody throws away', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$template = str_replace( '</main>', '</main><?php ob_clean(); echo "Something else."; ?>', theme() );

	expect( visited( array( 's' => 'oak' ), $template ) )->toStartWith( 'Something else.' )->not->toContain( 'oak' )->not->toContain( '<style id="ikes' );
} );

/**
 * Indexes what was left for the background, if there is anything.
 */
function background_work_if_any(): void {
	if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
		background_work();
	}
}
