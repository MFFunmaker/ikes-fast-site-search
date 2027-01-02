<?php

/**
 * Some themes show the whole text of each result and no excerpt. The words are marked in it, and all else stays as it is.
 */

use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;

// A classic theme, and Twenty Twenty-Five as it comes.
const WHOLE_TEXTS = array(
	'a classic theme'   => array( '<!DOCTYPE html><html><head><title>Results</title><?php wp_head(); ?></head><body><main><?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); ?><div class="text"><?php the_content( "Read on" ); ?></div><?php } ?></main><?php wp_footer(); ?></body></html>' ),
	'a theme of blocks' => array( '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title {"isLink":true} /--><!-- wp:post-content /--><!-- /wp:post-template --></div><!-- /wp:query -->' ),
);

beforeEach( fn () => empty_site() );

afterEach( function () {
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
	unset( $GLOBALS['_wp_current_template_content'] );
} );

/**
 * A text by somebody who may write everything.
 */
function a_whole_text( string $title, string $html, array $more = array() ): int {
	kses_remove_filters();

	try {
		return a_post( $title, $html, $more );
	} finally {
		kses_init();
	}
}

/**
 * The page with the marked words in brackets.
 */
function with_brackets( string $page ): string {
	return preg_replace( '~<mark class="ikes-fast-site-search-mark">(.*?)</mark>~', '[$1]', $page );
}

it( 'marks the words in whole texts', function ( string $template ) {
	a_whole_text( 'Kitchen', "<p>The cabinets are made of <strong>o</strong>ak.</p>\n<p>Oak&nbsp;is hard, and <a href=\"/oak/\" title=\"oak\">oaks</a> are old.</p>" );
	$page = visited( array( 's' => 'oak' ), $template );

	// A mark can't begin in one element and end in another.
	expect( with_brackets( $page ) )->toContain( "<p>The cabinets are made of <strong>[o]</strong>[ak].</p>\n<p>[Oak]&nbsp;is hard, and <a href=\"/oak/\" title=\"oak\">[oaks]</a> are old.</p>" )
		->and( substr_count( $page, '<style id="ikes-fast-site-search-marks">' ) )->toBe( 1 );
} )->with( WHOLE_TEXTS );

it( 'marks only what people read', function ( string $template ) {
	$odd = '<p title="oak" data-x=\'{"a":"oak, oak"}\' class="oak">A</p><!-- oak --><script>var oak = "oak";</script><script type="application/json">{"oak":"oak"}</script><style>.oak{color:red}</style>'
		. '<form action="/oak/"><label>oak</label><input value="oak"><select><option>oak</option></select><textarea>oak</textarea><button>oak</button></form><button>oak</button>'
		. '<pre class="mermaid">graph oak</pre><code>x</code><svg><title>oak</title><text>oak</text></svg><math><mi>oak</mi></math><iframe src="/oak/">oak</iframe><noscript>oak</noscript><template><p>oak</p></template>'
		. '<object data="oak.pdf">oak</object><video src="oak.mp4">oak</video><audio src="oak.mp3">oak</audio><canvas>oak</canvas><p>{{ oak }}</p><img src="oak.jpg" alt="oak"><a href="/?s=oak">B<span class="a screen-reader-text"> oak</span></a><p>3 < 4, soak &amp;oak; &#111;ak</p>';
	a_whole_text( 'Kitchen', "<!-- wp:html -->$odd<!-- /wp:html --><!-- wp:paragraph --><p>Here is oak.</p><!-- /wp:paragraph -->" );
	$pages = array();

	foreach ( array( true, false ) as $is_on ) {
		update_option( OptionMarks::OPTION, array( 'on' => $is_on ) );
		$pages[] = strstr( visited( array( 's' => 'oak' ), $template ), '<h2' );
	}

	expect( substr_count( $pages[1], 'oak' ) )->toBeGreaterThan( 30 )
		->and( substr_count( $pages[0], '<mark' ) )->toBe( 3 )
		->and( with_brackets( $pages[0] ) )->toContain( '&amp;[oak]; [&#111;ak]</p>' )->toContain( '>Here is [oak].</p>' )
		->and( preg_replace( '~</?mark\b[^>]*>~', '', $pages[0] ) )->toBe( $pages[1] );
} )->with( WHOLE_TEXTS );

it( 'marks an excerpt with odd HTML in it', function () {
	// WordPress changes none of this in an excerpt, as it does in a text.
	a_whole_text( 'Kitchen', 'Here.', array( 'post_excerpt' => '<!-- oak > oak --><a title="1 > oak" data-x=\'oak > "oak"\' href="/oak/">oak</a><br/>o<b>a</b>k <style>oak{}</style><script>oak()</script> <!oak> <?oak ?> </ oak> <p class=a"oak> <i a=oak<oak>i</i> a<oak 1 <!-- - -- oak ->--> oak' ) );
	$page = visited( array( 's' => 'oak' ), '<?php wp_head(); while ( have_posts() ) { the_post(); echo "<p>", get_the_excerpt(), "</p>"; } wp_footer();' );

	expect( with_brackets( $page ) )->toContain( '<p><!-- oak > oak --><a title="1 > oak" data-x=\'oak > "oak"\' href="/oak/">[oak]</a><br/>[o]<b>[a]</b>[k] <style>oak{}</style><script>oak()</script> <!oak> <?oak ?> </ oak> <p class=a"oak> <i a=oak<oak>i</i> a<oak 1 <!-- - -- oak ->--> [oak]</p>' );
} );

it( 'leaves a shortcode as it is that runs later', function () {
	// As some themes do that run them once more, and a plugin that puts them in last.
	add_shortcode( 'plank', fn ( $settings ) => '<i>' . esc_html( $settings['of'] ?? 'nothing' ) . '</i>' );
	a_whole_text( 'Kitchen', 'Here is oak.', array( 'post_excerpt' => 'See [plank of="oak"] and oak [1] [oak].' ) );

	try {
		$page = visited( array( 's' => 'oak' ), '<?php wp_head(); while ( have_posts() ) { the_post(); echo "<p>", do_shortcode( get_the_excerpt() ), "</p>"; } wp_footer();' );
	} finally {
		remove_shortcode( 'plank' );
	}

	expect( with_brackets( $page ) )->toContain( '<p>See <i>oak</i> and [oak] [1] [[oak]].</p>' );
} );

it( 'marks nothing in other texts on the page, on other pages and in feeds', function ( string $template ) {
	$id    = a_whole_text( 'Kitchen', '<p>The cabinets are made of oak.</p>' );
	$plain = '<p>The cabinets are made of oak.</p>';
	$also  = function () use ( $id ): void {
		echo '<aside>', apply_filters( 'the_content', get_post( $id )->post_content ), '</aside>';
	};
	$page  = with_filter( 'wp_footer', $also, fn () => visited( array( 's' => 'oak' ), $template ) );

	expect( substr_count( $page, '<mark' ) )->toBe( 1 )
		->and( $page )->toMatch( '~<aside>' . preg_quote( $plain, '~' ) . '\s*</aside>~' )
		->and( visited( array( 'post_type' => 'post' ), $template ) )->toContain( $plain )->not->toContain( '<mark' )
		->and( visited( array( 'p' => $id ), $template ) )->toContain( $plain )->not->toContain( '<mark' )
		->and( by_wordpress( fn () => visited( array( 's' => 'oak' ), $template ) ) )->toContain( $plain )->not->toContain( '<mark' );

	// In the head, plugins for search engines read the text.
	$describe = function (): void {
		while ( have_posts() ) {
			the_post();
			echo '<meta name="description" content="' . esc_attr( wp_strip_all_tags( apply_filters( 'the_content', get_the_content() ) ) ) . '">';
		}

		rewind_posts();
	};

	expect( with_filter( 'wp_head', $describe, fn () => visited( array( 's' => 'oak' ), $template ) ) )->toMatch( '~content="The cabinets are made of oak\.\s*"~' );
} )->with( WHOLE_TEXTS );

it( 'keeps a feed as it is', function () {
	a_whole_text( 'Kitchen', '<p>The cabinets are made of oak.</p>' );

	// WordPress loads the file of each kind only once, so this is in a request of its own.
	expect( another_request( 'wp( "s=oak&feed=rdf" ); do_feed();' ) )->toContain( 'The cabinets are made of oak.' )->not->toContain( '<mark' )->not->toMatch( '/[\x{E01F0}-\x{E0FFF}]/u' );
} );

it( 'marks a list of posts in a text together with it', function () {
	a_whole_text( 'Shelf', '<p>The shelf is made of oak.</p>', array( 'post_type' => 'page' ) );
	a_whole_text( 'Kitchen', '<p>Oak. LIST</p>' );
	$shelf = get_page_by_path( 'shelf' );
	$list  = fn ( string $content ) => str_contains( $content, 'LIST' ) ? str_replace( 'LIST', apply_filters( 'the_content', $shelf->post_content ), $content ) : $content;
	$page  = with_filter( 'the_content', $list, fn () => visited( array( 's' => 'oak', 'post_type' => 'post' ), WHOLE_TEXTS['a classic theme'][0] ) );

	expect( with_brackets( $page ) )->toContain( '[Oak].' )->toContain( 'made of [oak].' )->not->toContain( '[[' )
		->and( $page )->not->toMatch( '/[\x{E01F0}-\x{E0FFF}]/u' );
} );

it( 'marks nothing when the owner wants none', function ( string $template ) {
	a_whole_text( 'Kitchen', '<p>The cabinets are made of oak.</p>' );
	update_option( OptionMarks::OPTION, array( 'on' => false ) );

	expect( visited( array( 's' => 'oak' ), $template ) )->toContain( '<p>The cabinets are made of oak.</p>' )->not->toContain( '<mark' )->not->toContain( '<style id="ikes' );
} )->with( WHOLE_TEXTS );

it( 'shows the whole text as before when it is longer than a book, or broken', function () {
	$book = str_repeat( '<p>Boards come from a mill near us and dry for a year.</p>', 6_000 ) . '<p>And oak.</p>';
	a_whole_text( 'Book', $book );
	background_work_of_long_texts();
	$odd = "<p>A \xC3 broken</p><p>oak</p>";
	a_whole_text( 'Broken', 'The oak.' );

	expect( visited( array( 's' => 'oak' ), WHOLE_TEXTS['a classic theme'][0] ) )->toContain( '<p>And oak.</p>' )
		->and( with_filter( 'the_content', fn () => $odd, fn () => visited( array( 's' => 'oak' ), WHOLE_TEXTS['a classic theme'][0] ), 99 ) )->toContain( $odd );
} );

/**
 * A long text is indexed in the background.
 */
function background_work_of_long_texts(): void {
	if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
		background_work();
	}
}
