<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Domain\CorrectedSearch;
use WP_Block;
use WP_Block_Supports;
use WP_Block_Type_Registry;
use WP_Query;

/**
 * Says above the results which word was looked for instead of a misspelled one: "Showing results for oak cabinet".
 *
 * It stands directly above the list of results, unless the owner has put it somewhere else. Wherever it is shown first, it is
 * not shown again. It is only made for a page with such results, so that all other pages load nothing of this.
 */
final class CorrectionNotice {

	public const string BLOCK = 'ikes-fast-site-search/notice';

	private const string HTML_CLASS = 'ikes-fast-site-search-notice';

	/**
	 * Where the next page of the results comes without loading everything again, WordPress replaces what has this. The block with the
	 * results has it too, so what stands in there doesn't need it.
	 */
	private const string REGION = ' data-wp-interactive="ikes-fast-site-search" data-wp-router-region="' . self::HTML_CLASS . '"';

	/** The blocks that are a list of posts. */
	private const array LISTS = array( 'core/post-template', 'woocommerce/product-template' );

	/**
	 * Where these themes let others print something above their grid, by priority. In the loop the paragraph would become one of
	 * the posts in it.
	 */
	private const array ABOVE_GRIDS = array(
		'astra_template_parts_content_top' => 1,
		'blocksy:loop:before'              => 10,
		'neve_page_header'                 => PHP_INT_MAX,
	);

	/**
	 * What these themes call a text that is in line with their posts. Without it the paragraph would touch the edge of the window,
	 * and in Sydney it would take the place of a post in the grid.
	 */
	private const array CLASSES_OF_THEMES = array(
		'generatepress'   => 'inside-article',
		'sydney'          => 'col-md-12',
		'twentysixteen'   => 'entry-summary',
		'twentynineteen'  => 'page-header',
		'twentytwenty'    => 'section-inner intro-text has-text-align-center',
		'twentytwentyone' => 'default-max-width',
	);

	private bool $is_shown = false;

	private readonly RunningTemplate $template;

	/**
	 * @param WP_Query $query That of the page.
	 */
	public function __construct(
		private readonly WP_Query $query,
		private readonly CorrectedSearch $corrected,
	) {}

	/**
	 * @param string $template The file that WordPress is about to load for the page.
	 */
	public function boot( string $template ): void {
		$this->template = new RunningTemplate( $template );

		self::register_block( fn ( array $attributes, string $content, WP_Block $block ): string => $this->html( get_block_wrapper_attributes( array( 'class' => self::HTML_CLASS ) ) . ( isset( $block->context['queryId'] ) ? '' : self::REGION ) ) );
		add_action( 'ikes_fast_site_search_show_notice', fn () => $this->show() );

		if ( self::is_in( $template ) ) {
			return;
		}

		// WooCommerce's own templates start the loop inside of the list, where a paragraph would become one of the products.
		if ( function_exists( 'wc_get_loop_prop' ) ) {
			add_action( 'woocommerce_before_shop_loop', $this->show_above_products( ... ), 1 );
		}

		if ( RunningTemplate::is_of_blocks( $template ) ) {
			// Here nothing can be printed in between: all blocks are rendered before the page begins. The last one to change a block,
			// because WordPress gives the classes for its layout to whatever comes first in it.
			add_filter( 'render_block', $this->add_to_block( ... ), PHP_INT_MAX, 3 );

			return;
		}

		foreach ( self::ABOVE_GRIDS as $hook => $priority ) {
			add_action( $hook, fn () => $this->show(), $priority );
		}

		add_action( 'loop_start', $this->show_above_loop( ... ) );
		add_filter( 'wp_template_enhancement_output_buffer', $this->move_out_of_list( ... ) );
	}

	/**
	 * For a page where nothing was corrected. If WordPress didn't know a block in a list of posts, the next page of that list would
	 * never come without loading everything again.
	 */
	public static function leave_empty( string $template ): void {
		if ( self::is_in( $template ) ) {
			self::register_block( fn (): string => '' );
		}
	}

	/**
	 * Whether an owner has put the block somewhere in the template.
	 */
	private static function is_in( string $template ): bool {
		return RunningTemplate::is_of_blocks( $template ) && has_block( self::BLOCK, (string) ( $GLOBALS['_wp_current_template_content'] ?? '' ) );
	}

	/**
	 * Lets the editor offer the block and show an example of it. Before WordPress 7.0 that takes a script, and we have none.
	 */
	public static function register_example(): void {
		// Some plugins set the screen of an admin page once more.
		if ( WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			return;
		}

		self::register_block(
			fn (): string => sprintf(
				'<p %1$s>%2$s</p>',
				get_block_wrapper_attributes( array( 'class' => self::HTML_CLASS ) ),
				self::sentence( '<strong>' . esc_html_x( 'cabinet', 'example of a word that was misspelled', 'ikes-fast-site-search' ) . '</strong>' )
			)
		);

		// WordPress has given all blocks their attributes for colors, sizes and the like already. Without them the editor would get
		// an error instead of a picture as soon as an owner changes one of these.
		WP_Block_Supports::init();
	}

	private static function register_block( callable $render ): void {
		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 3,
				'title'           => __( 'Showing results for…', 'ikes-fast-site-search' ),
				'description'     => __( 'Says which word was looked for when somebody has mistyped one. Without this block it stands directly above the results.', 'ikes-fast-site-search' ),
				'category'        => 'theme',
				'icon'            => 'search',
				'keywords'        => array( __( 'search', 'ikes-fast-site-search' ), __( 'typo', 'ikes-fast-site-search' ), __( 'spelling', 'ikes-fast-site-search' ) ),
				'supports'        => array(
					'autoRegister'  => true,
					'html'          => false,
					'multiple'      => false,
					'align'         => array( 'wide', 'full' ),
					// Inside of a list whose next page comes without loading everything, WordPress would load everything.
					'interactivity' => array( 'clientNavigation' => true ),
					'color'         => array( 'text' => true ),
					'spacing'       => array(
						'margin'  => true,
						'padding' => true,
					),
					'typography'    => array(
						'fontSize'  => true,
						'textAlign' => true,
					),
				),
				'uses_context'    => array( 'queryId' ),
				'render_callback' => $render,
			)
		);
	}

	private function show( string $classes = '' ): void {
		echo $this->html( self::classes( $classes ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where it is made.
	}

	private function show_above_loop( mixed $query ): void {
		if ( $query === $this->query && $this->template->is_in_page() ) {
			$this->show( self::CLASSES_OF_THEMES[ get_template() ] ?? '' );
		}
	}

	private function show_above_products(): void {
		// Lists of products in a text and in a widget do the same action.
		if ( ! in_the_loop() && ! wc_get_loop_prop( 'is_shortcode' ) ) {
			$this->show();
		}
	}

	/**
	 * In a list only its items may stand. So when a theme begins one before its loop, the paragraph goes before it. WordPress 6.9
	 * and newer let plugins change the finished page.
	 */
	private function move_out_of_list( mixed $page ): mixed {
		return preg_replace( '~(<[uo]l\b[^>]*>\s*)(<p class="' . self::HTML_CLASS . '.*?</p>\n)~s', '$2$1', (string) $page, 1 ) ?? $page;
	}

	/**
	 * Puts it directly before the list of results, and as wide. A list from one edge of the window to the other leaves it to
	 * its posts to keep away from them, so there it comes before the block with the list, where the theme takes care of that.
	 */
	private function add_to_block( mixed $html, mixed $block = null, mixed $instance = null ): mixed {
		$is_list = in_array( $block['blockName'] ?? '', self::LISTS, true );
		// What is as usual, the block doesn't say itself.
		$query = ( $is_list ? $instance->context['query'] ?? null : $instance->attributes['query'] ?? null ) ?? $block['attrs']['query'] ?? array();
		$align = $block['attrs']['align'] ?? '';

		if ( empty( $query['inherit'] ) || ( $is_list && $align === 'full' ) || in_the_loop() || self::is_empty( (string) $html ) ) {
			return $html;
		}

		return $this->html( self::classes( $align === 'wide' ? 'alignwide' : '' ) . ( $is_list ? '' : self::REGION ) ) . $html;
	}

	/**
	 * Whether there is nothing to see, as in a block that only says when nothing was found.
	 */
	private static function is_empty( string $html ): bool {
		return trim( strip_tags( $html, array( 'a', 'audio', 'canvas', 'embed', 'iframe', 'img', 'input', 'object', 'svg', 'video' ) ) ) === ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- It is only looked at, and the other function can't keep these.
	}

	private static function classes( string $more ): string {
		return 'class="' . trim( self::HTML_CLASS . " $more" ) . '"';
	}

	/**
	 * @param string $attributes Of the paragraph, as HTML.
	 */
	private function html( string $attributes ): string {
		if ( $this->is_shown ) {
			return '';
		}

		$this->is_shown = true;

		$search = '';

		foreach ( $this->corrected->parts as [ $typed, $meant ] ) {
			// Where the block stands in a text, WordPress runs the shortcodes after the blocks. Nobody may type one into an address.
			$search .= $meant === null ? str_replace( '[', '&#91;', esc_html( $typed ) ) : '<strong>' . esc_html( $meant ) . '</strong>';
		}

		/**
		 * Filters what stands above the results when a typo was corrected.
		 *
		 * @param string                $html        The content of a paragraph. Nothing is shown if it is empty.
		 * @param array<string, string> $corrections By word as it was typed: the one that was looked for instead.
		 * @param WP_Query              $query       The search.
		 */
		$html = (string) apply_filters( 'ikes_fast_site_search_notice', self::sentence( $search ), $this->corrected->words(), $this->query );

		return $html === '' ? '' : "<p $attributes>$html</p>\n";
	}

	/**
	 * @param string $search As HTML. In a text from right to left it may be from left to right.
	 */
	private static function sentence( string $search ): string {
		/* translators: %s: what somebody has searched for, with the right words instead of the misspelled ones. */
		return sprintf( esc_html__( 'Showing results for %s', 'ikes-fast-site-search' ), "<bdi>$search</bdi>" );
	}
}
