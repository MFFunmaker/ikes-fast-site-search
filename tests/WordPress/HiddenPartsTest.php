<?php

/**
 * For an excerpt WordPress takes what stands in a group, in columns and the like, and never asks whether the group itself is hidden
 * from this visitor. So a post that has such a part shows no passage. Its first words are what it showed without this plugin.
 */

use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;

const OPEN_TEXT   = '<!-- wp:paragraph --><p>Hello. ' . 'Boards come from a mill near us and dry for a year before anybody looks at them again. Boards come from a mill near us and dry for a year before anybody looks at them again. Boards come from a mill near us and dry for a year before anybody looks at them again. Boards come from a mill near us and dry for a year before anybody looks at them again.' . '</p><!-- /wp:paragraph -->';
const HIDDEN_TEXT = '<!-- wp:paragraph --><p>The garden gate opens with the code zanzibar.</p><!-- /wp:paragraph -->';
const A_LIST      = '<!-- wp:post-title /--><!-- wp:post-excerpt /-->';

beforeEach( function () {
	empty_site();
	// Kadence and others add their own block that has others in it.
	register_block_type( 'lab/row', array( 'render_callback' => fn ( array $attributes, string $content ) => is_user_logged_in() ? $content : '' ) );
	register_block_type( 'lab/box' );
	add_filter( 'excerpt_allowed_wrapper_blocks', 'with_blocks_of_the_lab' );
} );

afterEach( function () {
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
	unset( $GLOBALS['_wp_current_template_content'] );
	unregister_block_type( 'lab/row' );
	unregister_block_type( 'lab/box' );
	remove_filter( 'excerpt_allowed_wrapper_blocks', 'with_blocks_of_the_lab' );
} );

function with_blocks_of_the_lab( array $blocks ): array {
	return array( ...$blocks, 'lab/row', 'lab/box' );
}

/**
 * The lists of results in a classic theme and in one of blocks, as somebody reads them who isn't logged in.
 */
function lists_of_results( string $search ): string {
	return preg_replace(
		'~</?mark[^>]*>~',
		'',
		visited( array( 's' => $search ), str_replace( '"</h2>" );', '"</h2>" ); the_excerpt();', A_CLASSIC_THEME ) )
			. visited( array( 's' => $search ), str_replace( '<!-- wp:post-title /-->', A_LIST, A_BLOCK_THEME ) )
	);
}

it( 'shows no passage of a post with a part that is hidden from some people', function ( string $part, string $setting = '' ) {
	$text = OPEN_TEXT . sprintf( $part, HIDDEN_TEXT );
	a_post( 'Garden gate', $text );
	a_post( 'Garden gate for cooks', $text, array( 'post_excerpt' => 'A garden for cooks.' ) );
	a_post( 'Another', 'Our zanzibar.' );

	// A plugin for members hides each block with this setting.
	$hide  = fn ( string $html, array $block ) => isset( $block['attrs']['labShowTo'] ) ? '' : $html;
	$shown = function () use ( $setting, $hide ): string {
		$lists = fn () => lists_of_results( 'garden gate' ) . lists_of_results( 'zanzibar' ) . lists_of_results( 'garden zanzibar' );

		return $setting === '' ? $lists() : with_filter( 'render_block', $hide, $lists );
	};

	foreach ( array( 'automatic', 'always' ) as $passage ) {
		update_option( OptionMarks::OPTION, array( 'passage' => $passage ) );

		expect( $shown() )->toContain( 'Hello. Boards' )->toContain( 'A garden for cooks.' )->not->toContain( 'the code' );
	}

	// A site can't ask for it either.
	expect( with_filter( 'ikes_fast_site_search_shows_passage', '__return_true', $shown ) )->not->toContain( 'the code' );
} )->with( array(
	'a group that WordPress hides'   => array( '<!-- wp:group {"metadata":{"blockVisibility":false}} --><div class="wp-block-group">%s</div><!-- /wp:group -->' ),
	'columns'                        => array( '<!-- wp:columns {"metadata":{"blockVisibility":false}} --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">%s</div><!-- /wp:column --></div><!-- /wp:columns -->' ),
	'one column'                     => array( '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column {"metadata":{"blockVisibility":false}} --><div class="wp-block-column">%s</div><!-- /wp:column --></div><!-- /wp:columns -->' ),
	'a group in a group'             => array( '<!-- wp:group --><div class="wp-block-group"><!-- wp:group {"metadata":{"name":"Members","blockVisibility":false}} --><div class="wp-block-group">%s</div><!-- /wp:group --></div><!-- /wp:group -->' ),
	'a list'                         => array( '<!-- wp:list {"metadata":{"blockVisibility":false}} --><ul class="wp-block-list"><!-- wp:list-item --><li>The garden gate opens with the code zanzibar.</li><!-- /wp:list-item --></ul><!-- /wp:list -->' ),
	'a group that a plugin hides'    => array( '<!-- wp:group {"labShowTo":"members"} --><div class="wp-block-group">%s</div><!-- /wp:group -->', 'labShowTo' ),
	'one column that a plugin hides' => array( '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column {"labShowTo":"members"} --><div class="wp-block-column">%s</div><!-- /wp:column --></div><!-- /wp:columns -->', 'labShowTo' ),
	'a list that a plugin hides'     => array( '<!-- wp:list {"labShowTo":"members"} --><ul class="wp-block-list"><!-- wp:list-item --><li>The garden gate opens with the code zanzibar.</li><!-- /wp:list-item --></ul><!-- /wp:list -->', 'labShowTo' ),
	'a row that hides itself'        => array( '<!-- wp:lab/row --><div>%s</div><!-- /wp:lab/row -->' ),
	'a group in such a row'          => array( '<!-- wp:lab/row --><div><!-- wp:group --><div class="wp-block-group">%s</div><!-- /wp:group --></div><!-- /wp:lab/row -->' ),
	'a plugin\'s block that is always shown, next to one that hides' => array( '<!-- wp:lab/box {"labShowTo":"members"} --><div>%s</div><!-- /wp:lab/box -->', 'labShowTo' ),
	'a text from somewhere else'     => array( '<!-- wp:group {"metadata":{"bindings":{"content":{"source":"lab/members"}}}} --><div class="wp-block-group">%s</div><!-- /wp:group -->' ),
) );

it( 'shows the passage from a group that nobody hides', function ( string $part, bool $has_hider = false ) {
	a_post( 'Garden gate', OPEN_TEXT . sprintf( $part, '<!-- wp:paragraph --><p>The garden gate opens with the key.</p><!-- /wp:paragraph -->' ) );
	$hide  = fn ( string $html, array $block ) => isset( $block['attrs']['labShowTo'] ) ? '' : $html;
	$lists = fn () => lists_of_results( 'garden gate' );

	expect( substr_count( $has_hider ? with_filter( 'render_block', $hide, $lists ) : $lists(), 'The garden gate opens with the key.' ) )->toBe( 2 );
} )->with( array(
	'no group'                         => array( '%s' ),
	'a group'                          => array( '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group">%s</div><!-- /wp:group -->' ),
	'a group with a class'             => array( '<!-- wp:group {"className":"wide"} --><div class="wp-block-group wide">%s</div><!-- /wp:group -->' ),
	'a group next to a plugin that hides others' => array( '<!-- wp:group {"layout":{"type":"constrained"},"metadata":{"name":"Gate"}} --><div class="wp-block-group">%s</div><!-- /wp:group -->', true ),
	'a hidden paragraph next to it'    => array( '%s<!-- wp:paragraph {"labShowTo":"members"} --><p>The code is zanzibar.</p><!-- /wp:paragraph -->', true ),
	'a plugin\'s block that is always shown' => array( '<!-- wp:lab/box --><div>%s</div><!-- /wp:lab/box -->' ),
) );

it( 'does not take its own line about a corrected word for something that hides blocks', function () {
	a_post( 'Garden gate', OPEN_TEXT . '<!-- wp:group {"className":"wide"} --><div class="wp-block-group wide"><!-- wp:paragraph --><p>The garden gate opens with the key.</p><!-- /wp:paragraph --></div><!-- /wp:group -->' );
	$lists = lists_of_results( 'gardn gate' );

	expect( substr_count( $lists, 'Showing results for' ) )->toBe( 2 )
		->and( substr_count( $lists, 'The garden gate opens with the key.' ) )->toBe( 2 );
} );

it( 'reads the blocks of a post once more only where that can matter', function ( string $text, int $more, bool $has_hider = false ) {
	a_post( 'Garden gate', $text );
	$read  = 0;
	$count = function ( string $parser ) use ( &$read ): string {
		++$read;

		return $parser;
	};
	$times = function ( string $passage ) use ( &$read, $count, $has_hider ): int {
		update_option( OptionMarks::OPTION, array( 'passage' => $passage ) );
		$read  = 0;
		$visit = fn () => with_filter( 'block_parser_class', $count, fn () => visited( array( 's' => 'garden' ), str_replace( '"</h2>" );', '"</h2>" ); the_excerpt();', A_CLASSIC_THEME ) ) );
		$has_hider ? with_filter( 'render_block', fn ( string $html ) => $html, $visit ) : $visit();

		return $read;
	};

	expect( $times( 'automatic' ) - $times( 'never' ) )->toBe( $more );
} )->with( array(
	'no blocks'          => array( 'A garden.', 0 ),
	'no blocks, and a plugin that changes some' => array( 'A garden.', 0, true ),
	'blocks of WordPress' => array( '<!-- wp:group --><div class="wp-block-group">' . HIDDEN_TEXT . '</div><!-- /wp:group -->', 0 ),
	'a hidden one'       => array( '<!-- wp:group {"metadata":{"blockVisibility":false}} --><div class="wp-block-group">' . HIDDEN_TEXT . '</div><!-- /wp:group --><!-- wp:paragraph --><p>A garden.</p><!-- /wp:paragraph -->', 0 ),
	'blocks of a plugin' => array( '<!-- wp:lab/box --><div>' . HIDDEN_TEXT . '</div><!-- /wp:lab/box -->', 1 ),
	'a plugin that changes some' => array( '<!-- wp:group --><div class="wp-block-group">' . HIDDEN_TEXT . '</div><!-- /wp:group -->', 1, true ),
) );
