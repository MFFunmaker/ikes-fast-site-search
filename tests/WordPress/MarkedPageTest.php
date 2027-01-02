<?php

/**
 * Until a page is finished, two characters that nobody sees stand around each word. Whatever a theme has done with its texts until
 * then, without the marks the page is to the last byte what it would be if its owner wanted none.
 */

use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;

// What themes and plugins write with an excerpt, $e.
const WRITTEN = array(
	'text'                         => '"<p>$e</p>"',
	'text as WordPress prints it'  => 'apply_filters( "the_excerpt", $e )',
	'escaped text'                 => '"<p>" . esc_html( $e ) . "</p>"',
	'text that is escaped twice'   => '"<p>" . htmlspecialchars( htmlspecialchars( $e ) ) . "</p>"',
	'an attribute'                 => '"<p title=\"" . esc_attr( $e ) . "\">x</p>"',
	'a title'                      => '"<title>$e</title>"',
	'a field'                      => '"<textarea>" . esc_textarea( $e ) . "</textarea>"',
	'a comment'                    => '"<!-- $e -->"',
	'a script'                     => '"<script>var a = \'" . esc_js( $e ) . "\';</script>"',
	'JSON'                         => '"<script>var a = " . wp_json_encode( array( $e => $e ) ) . ";</script>"',
	'JSON as it is'                => '"<script>var a = " . wp_json_encode( $e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ";</script>"',
	'JSON for HTML'                => '"<script>var a = " . wp_json_encode( $e, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ";</script>"',
	'JSON in JSON'                 => '"<script>var a = " . wp_json_encode( wp_json_encode( $e ) ) . ";</script>"',
	'JSON in JSON as it is'        => '"<script>var a = " . wp_json_encode( wp_json_encode( $e, JSON_UNESCAPED_UNICODE ) ) . ";</script>"',
	'JSON in JSON in JSON'         => '"<script>var a = " . wp_json_encode( wp_json_encode( wp_json_encode( $e ) ) ) . ";</script>"',
	'four of them'                 => '"<script>var a = " . wp_json_encode( wp_json_encode( wp_json_encode( wp_json_encode( $e ) ) ) ) . ";</script>"',
	'JSON in a script\'s text'     => '"<script>var a = JSON.parse( \'" . addslashes( wp_json_encode( $e ) ) . "\' );</script>"',
	'a script in JSON'             => '"<script>var a = " . wp_json_encode( esc_js( $e ) ) . ";</script>"',
	'JSON in an attribute'         => '"<p data-a=\"" . esc_attr( wp_json_encode( $e ) ) . "\">x</p>"',
	'JSON in JSON in an attribute' => '"<p data-a=\"" . esc_attr( wp_json_encode( wp_json_encode( $e ) ) ) . "\">x</p>"',
	'HTML in JSON'                 => '"<script>var a = " . wp_json_encode( "<p title=\"" . esc_attr( $e ) . "\">" . esc_html( $e ) . "</p>" ) . ";</script>"',
	'an address'                   => '"<a href=\"/?a=" . rawurlencode( $e ) . "&amp;b=" . urlencode( $e ) . "\">x</a>"',
	'an address in another'        => '"<a href=\"/?a=" . rawurlencode( "/?a=" . rawurlencode( $e ) ) . "\">x</a>"',
	'three of them'                => '"<a href=\"/?a=" . rawurlencode( rawurlencode( rawurlencode( $e ) ) ) . "\">x</a>"',
	'an address in JSON'           => '"<script>var a = " . wp_json_encode( "/?a=" . rawurlencode( $e ) ) . ";</script>"',
	'JSON in an address'           => '"<a href=\"/?a=" . rawurlencode( wp_json_encode( $e ) ) . "\">x</a>"',
	'JSON in JSON in an address'   => '"<a href=\"/?a=" . rawurlencode( rawurlencode( wp_json_encode( wp_json_encode( $e ) ) ) ) . "\">x</a>"',
	'numbers for characters'       => '"<p>" . mb_encode_numericentity( $e, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), "UTF-8" ) . "</p>"',
	'numbers in hexadecimal'       => '"<p title=\"" . esc_attr( mb_encode_numericentity( $e, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), "UTF-8", true ) ) . "\">x</p>"',
	'numbers that are escaped'     => '"<p>" . htmlspecialchars( mb_encode_numericentity( $e, array( 0x80, 0x10FFFF, 0, 0x1FFFFF ), "UTF-8" ) ) . "</p>"',
);

beforeEach( fn () => empty_site() );

afterEach( fn () => $GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query() );

/**
 * A theme that does this for each result, with its excerpt in $e.
 */
function for_each_result( string $php, string $before = '' ): string {
	return "<!DOCTYPE html><html><head><title>Results</title><?php wp_head(); ?></head><body><main>$before<?php while ( have_posts() ) { the_post(); \$e = get_the_excerpt(); $php } ?></main><?php wp_footer(); ?></body></html>";
}

/**
 * The same page with marks and without, where nothing is left of them but what they should be.
 *
 * @return array{string, string, int} And how many marks there are.
 */
function with_and_without_marks( string $search, string $template ): array {
	$pages = array();

	foreach ( array( true, false ) as $is_on ) {
		update_option( OptionMarks::OPTION, array( 'on' => $is_on ) );
		// What WordPress prints below the results, it prints once in a process.
		$pages[] = strstr( strstr( visited( array( 's' => $search, 'posts_per_page' => -1 ), $template ), '<main>' ), '</main>', true );
	}

	return array(
		preg_replace( '~<mark class="ikes-fast-site-search-mark">|</mark>~', '', $pages[0] ),
		$pages[1],
		substr_count( $pages[0], '<mark' ),
	);
}

it( 'changes nothing but the marks, whatever a text has and a theme makes of it', function ( string $word ) {
	$pieces = array(
		...array_fill( 0, 9, $word ),
		...array( ' ', ' ', ' ', '"', "'", '\\', '\\', '\\\\', '/', 'n', 'u', 'x', '&amp;', '&quot;', '&#039;', '&lt;', '&gt;', 'é', '😀', "\n", '.', ',' ),
		...array( '[', ']', '{{', '}}', '%', '%25', '<b>', '</b>', '"}];', "');", '&lt;/script&gt;', '--&gt;' ),
		// Next to what is taken out.
		...array( '\\u2063', '\\udb40\\uddef', '\\udb40', '\\uddf0', 'udb40', '%F3%A0%87%AF', '%25F3', '&#917999;', '&amp;#xE01EF;', "\u{2063}", "\u{E01EF}" ),
	);

	mt_srand( crc32( $word ) );

	foreach ( range( 1, 40 ) as $i ) {
		$text = '';

		foreach ( range( 1, 24 ) as $ignored ) {
			$text .= $pieces[ mt_rand( 0, count( $pieces ) - 1 ) ];
		}

		// Half of them are texts that WordPress takes the excerpt from, and the other ones are excerpts, in which quotes stay as they are.
		$i % 2 ? a_post( "Text $i", "$text $word" ) : a_post( "Excerpt $i", $word, array( 'post_excerpt' => "$text $word" ) );
	}

	$template                  = for_each_result( implode( ' ', array_map( fn ( string $php ) => "echo $php, \"\\n\";", WRITTEN ) ) );
	[ $with, $without, $marks ] = with_and_without_marks( $word, $template );
	$with                      = explode( "\n", $with );

	// So that a failure shows its line.
	foreach ( explode( "\n", $without ) as $i => $line ) {
		expect( $with[ $i ] ?? null )->toBe( $line );
	}

	expect( $marks )->toBeGreaterThan( 200 );
	// The first letters of some of them mean something behind a backslash, or could belong to a number before them.
} )->with( array( 'oak', 'unicorn', 'xylophone', 'zebra', 'bed', 'næse', 'd83d' ) );

it( 'lets nobody end a text in a script, not even with the right characters', function ( string $typed ) {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );

	// Nobody can know them, as they are others on each page. Here somebody does.
	$template = for_each_result(
		'preg_match( "/of (.)oak(.)/u", $e, $signs );
		foreach ( array_slice( $signs, 1 ) as $sign ) {
			$typed = ' . var_export( $typed, true ) . ';
			$typed = str_replace( array( "JSON", "SIGN" ), array( trim( wp_json_encode( $sign ), "\"" ), $sign ), $typed );
			echo "<script type=\"once\">", wp_json_encode( array( "term" => $typed ) ), "</script>";
			echo "<script type=\"once\">", wp_json_encode( array( "term" => $typed ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "</script>";
			echo "<script type=\"twice\">", wp_json_encode( array( "posts" => wp_json_encode( array( "s" => $typed ) ) ) ), "</script>";
			echo "<script type=\"twice\">", wp_json_encode( array( "posts" => wp_json_encode( array( "s" => esc_attr( $typed ) ) ) ) ), "</script>";
			echo "<script type=\"js\">", "\'", esc_js( $typed ), "\'", "</script>";
			echo "<script type=\"js\">", "\'", addslashes( wp_json_encode( $typed ) ), "\'", "</script>";
		}'
	);
	$page     = visited( array( 's' => 'oak' ), $template );

	preg_match_all( '~<script type="(once|twice|js)">(.*?)</script>~s', $page, $scripts, PREG_SET_ORDER );
	expect( $scripts )->toHaveCount( 12 );

	foreach ( $scripts as [ , $kind, $script ] ) {
		if ( $kind === 'js' ) {
			// One text from the first quote to the last, and no other in between.
			expect( $script )->toMatch( "~^'(?:[^'\\\\]|\\\\.)*+'$~s" );
			continue;
		}

		$parsed = json_decode( $script, true );
		expect( $parsed )->toBeArray( $script );
		expect( $kind === 'twice' ? json_decode( $parsed['posts'], true ) : $parsed )->toBeArray( $script );
	}
} )->with( array(
	'JSON"});alert(1)<!--',
	'\\JSON"});alert(1)<!--',
	'\\\\JSON"});alert(1)<!--',
	"garden\\JSON';alert(1);//",
	"garden\\\\JSON';alert(1);//",
	"garden\\\\\\JSON';alert(1);//",
	'SIGN"});alert(1)<!--',
	'\\SIGN"});alert(1)<!--',
	'\\SIGN&quot;});alert(1)<!--',
	"\\SIGN\\SIGN';alert(1);//",
	"\\JSON\\JSON\\\\JSON\\\\\\JSON';alert(1);//\"",
	'garden\\u2063"});alert(1)<!--',
	"garden\\\\u2063';alert(1);//",
	'&#918000;"});alert(1)<!-- %F3%A0%87%B0',
) );

it( 'has other characters on each page', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$signs = array();

	foreach ( range( 1, 8 ) as $i ) {
		// Base64 keeps them. Nothing that people read is written like that.
		preg_match( '~<i>(.*?)</i>~', visited( array( 's' => 'oak' ), for_each_result( 'echo "<i>", base64_encode( $e ), "</i>";' ) ), $found );
		$signs[] = preg_replace( '/^.* of (.)oak(.)\.$/u', '$1$2', base64_decode( $found[1] ) );
	}

	expect( count( array_unique( $signs ) ) )->toBeGreaterThan( 5 )
		->and( array_unique( array_map( mb_strlen( ... ), $signs ) ) )->toBe( array( 2 ) );
} );

it( 'marks a page for which another plugin has turned off what WordPress has for changing it', function () {
	// As Elementor does.
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$template = for_each_result( 'echo "<p title=\"", esc_attr( $e ), "\">$e</p>";' );
	$page     = with_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_false', fn () => visited( array( 's' => 'oak' ), $template ), 1 );

	expect( $page )->toContain( '<p title="The cabinets are made of oak.">The cabinets are made of <mark class="ikes-fast-site-search-mark">oak</mark>.</p>' )
		->toContain( '<style id="ikes-fast-site-search-marks">' );
} );

it( 'puts nothing into a page that nobody can change any more', function ( string $ending, bool $is_off ) {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	a_post( 'Bedroom', 'The bed.', array( 'post_excerpt' => 'All of oak.' ) );
	$template = for_each_result( 'echo "<p>$e</p>", wp_json_encode( $e );', "<?php $ending ?>" );
	$visit    = fn () => visited( array( 's' => 'oak' ), $template );

	expect( $is_off ? with_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_false', $visit, 1 ) : $visit() )
		->toContain( '<p>The cabinets are made of oak.</p>"The cabinets are made of oak."' )
		->toContain( '<p>All of oak.</p>"All of oak."' );
} )->with( array(
	'a theme sends its head, as it means to' => array( 'ob_end_flush();' ),
	'a plugin throws away all that is there' => array( 'ob_end_clean();' ),
) )->with( array( 'with WordPress\'s own' => array( false ), 'without' => array( true ) ) );

it( 'gives the finished page to a plugin that has held it back before', function ( string $hook ) {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$taken    = '';
	$take     = function () use ( &$taken ): void {
		$taken = (string) ob_get_clean();
		echo str_replace( '<title>Results', '<title>Found', $taken );
	};
	$template = for_each_result( 'echo "<p title=\"", esc_attr( $e ), "\">$e</p>";' ) . '<?php do_action( "shutdown" ); ?>';
	$page     = with_filter(
		'wp_should_output_buffer_template_for_enhancement',
		'__return_false',
		fn () => with_filter( 'template_redirect', fn () => ob_start(), fn () => with_filter( $hook, $take, fn () => visited( array( 's' => 'oak' ), $template ), -1 ) ),
		1
	);

	expect( $taken )->toContain( '<p title="The cabinets are made of oak.">The cabinets are made of <mark class="ikes-fast-site-search-mark">oak</mark>.</p>' )
		->toContain( '<style id="ikes-fast-site-search-marks">' )
		->and( $page )->toContain( '<title>Found' )->not->toMatch( '/[\x{E01F0}-\x{E0FFF}]/u' );
} )->with( array( 'in the footer, as Yoast SEO does' => array( 'wp_footer' ), 'at the end' => array( 'shutdown' ) ) );

it( 'marks nothing where pages are not in UTF-8', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$visit = fn () => visited( array( 's' => 'oak' ), for_each_result( 'echo "<p>$e</p>";' ) );

	expect( with_filter( 'option_blog_charset', fn () => 'ISO-8859-1', $visit ) )->toContain( '<p>The cabinets are made of oak.</p>' );
} );

it( 'gives no marks to whoever takes the page for something else', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$type = (string) ini_get( 'default_mimetype' );

	try {
		$page = visited( array( 's' => 'oak' ), for_each_result( 'ini_set( "default_mimetype", "text/plain" ); echo $e, wp_json_encode( array( $e ) );' ) );
	} finally {
		ini_set( 'default_mimetype', $type );
	}

	expect( $page )->toContain( 'The cabinets are made of oak.["The cabinets are made of oak."]' )->not->toContain( '<mark' )->not->toContain( '<style id="ikes' );
} );

it( 'lets other plugins see the finished page', function () {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$seen   = '';
	$listen = function ( string $page ) use ( &$seen ): string {
		return $seen = $page;
	};
	$page   = with_filter( 'wp_template_enhancement_output_buffer', $listen, fn () => visited( array( 's' => 'oak' ), for_each_result( 'echo "<p>$e</p>";' ) ) );

	expect( $seen )->toContain( '<mark' )->toBe( $page );
} )->skip( fn () => version_compare( $GLOBALS['wp_version'], '6.9', '<' ), 'WordPress has this since 6.9.' );

it( 'finishes a page quickly in which nothing ends', function ( string $piece ) {
	a_post( 'Kitchen', 'The cabinets are made of oak.' );
	$times = array();

	foreach ( array( 2_000, 20_000 ) as $count ) {
		$template = for_each_result( 'echo "<p>$e</p>", str_repeat( ' . var_export( $piece, true ) . ", $count );" );
		$started  = hrtime( true );
		$page     = visited( array( 's' => 'oak' ), $template );
		$times[]  = ( hrtime( true ) - $started ) / 1e6;

		expect( $page )->toContain( 'of <mark class="ikes-fast-site-search-mark">oak</mark>' )->toContain( str_repeat( $piece, $count ) );
	}

	// Ten times as much would take a hundred times as long if each of them was looked for to the end of the page.
	expect( $times[1] )->toBeLessThan( 300 + 15 * $times[0] );
} )->with( array( '<textarea> ', '<!-- ', '<script>a</scrip>', '<svg', '<p title="', '\\\\', '%25', '&amp;', '<title ' ) );
