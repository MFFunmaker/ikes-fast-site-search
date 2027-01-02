<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;
use wpdb;

/**
 * Knows in which posts some parts of a page builder's layout may be hidden from somebody, and what visitors see of these posts.
 *
 * A page builder keeps the text of all parts in the post's content, for searches, feeds and excerpts, also of those that only
 * members see. Who may see a part is decided when the builder prints it.
 */
final readonly class PageBuilders {

	/**
	 * By a class that is there when the builder is turned on: its name in SIGNS, the custom fields that have the layout of a post, and the
	 * hooks with which others can hide a part of it. Most builders that are missing here keep shortcodes or blocks, which are printed
	 * anyway.
	 */
	private const array ALL = array(
		'Elementor\Plugin'  => array(
			'elementor',
			array( '_elementor_data', '_elementor_page_settings' ),
			'~^elementor/(?:frontend/(?:.+/)?(?:should_render|after_render|the_content|builder_content_data)|widget/render_content)$~',
		),
		'FLBuilder'         => array( 'beaver-builder', array( '_fl_builder_data' ), '~^fl_builder_is_node_visible$~' ),
		'SiteOrigin_Panels' => array( 'siteorigin-panels', array( 'panels_data' ), '~^siteorigin_panels_(?:data|layout_data|output_row|output_widget|the_widget_html|render)$~' ),
	);

	/** It makes excerpts from the post's content too. The others print the layout for them, as this visitor may see it. */
	private const string EXCERPTS_SHOW_ALL = 'Elementor\Plugin';

	/** So many layouts are read at once. Some have a megabyte. */
	private const int AT_ONCE = 5;

	/**
	 * What stands in a layout where one of these plugins may hide a part, by its folder, as regular expressions. Nothing when it only
	 * changes how parts look. Any other plugin may hide something in each layout, because nobody knows what it does.
	 *
	 * The builders themselves put into the content what a widget shows to whoever saves the page, and that is mostly somebody who may see
	 * everything. Only the widgets that are named here show the same to all, or are stored as they are. Any other one may show a saved
	 * template with a part for members, or a text for those who are logged in.
	 */
	private const array SIGNS = array(
		'beaver-builder'                      => array(
			// It leaves hidden parts out of the content, but not those in a column inside of another one.
			'"visibility_display";s:(?:9:"logged_in|5:"logic|1:"0)"',
			'"type";s:\d+:"(?!(?:row|column|column-group|module|audio|box|button|button-group|callout|cta|heading|html|icon|menu|numbers|photo|rich-text|sidebar|star-rating|video|widget)?")',
		),
		'dynamic-visibility-for-elementor'    => array( 'enabled_visibility"' ),
		'elementor'                           => array(
			'"widgetType":"(?!(?:accordion|alert|audio|button|contact-buttons|counter|divider|floating-bars-var-1|google_maps|heading|html|icon|icon-box|icon-list|image|image-box|image-carousel|image-gallery|'
				. 'inner-section|link-in-bio|menu-anchor|nested-accordion|nested-tabs|progress|rating|read-more|shortcode|sidebar|social-icons|spacer|star-rating|tabs|testimonial|text-editor|text-path|toggle|video|'
				. 'wp-widget-[^"]*+|e-(?!component")[^"]*+)?")',
			// What a shortcode in an accordion, in tabs or in a toggle has shown.
			'"tab_content":"(?:[^"\\\\]|\\\\.)*?\[[\\\\/]*+[a-z]',
		),
		// Tried by nobody, because it has to be bought. WPML, which works with it, reads the same setting.
		'elementor-pro'                       => array( '"e_display_conditions"' ),
		'elementskit-lite'                    => array(),
		'essential-addons-for-elementor-lite' => array(),
		'filter-everything'                   => array(),
		'lifterlms'                           => array( '"visibility_display";s:13:"llms_enrolled"', '"visibility_display";s:17:"llms_not_enrolled"' ),
		'paid-member-subscriptions'           => array( '"pms_restriction_' ),
		'paid-memberships-pro'                => array( '"pmpro_require_membership"', '"pmpro_enable";s:3:"yes"' ),
		'powerpack-lite-for-elementor'        => array( '"pp_display_conditions_enable"' ),
		'premium-addons-for-elementor'        => array( '"pa_display_conditions_switcher"' ),
		'profile-builder'                     => array( '"wppb_restriction_' ),
		'royal-elementor-addons'              => array( '"wpr_dc_enabled"' ),
		'siteorigin-panels'                   => array( '"class";s:\d+:"(?!(?:SiteOrigin_Widget_\w++|WP_Widget_(?!Block")\w++)?")', '\[/?[a-z]' ),
		'so-widgets-bundle'                   => array(),
		'translatepress-multilingual'         => array( '"trp_language_restriction"', '"trp_exclude_handler"' ),
		'user-registration'                   => array( '"urcr_restrict_section"' ),
		'visibility-logic-elementor'          => array( '"stax_visibility_', '"ecl_enabled"' ),
		'widget-options'                      => array( '"widgetopts_', '"extended_widget_opts"' ),
		'wp-user-avatar'                      => array( '"ppress_visibility"' ),
		'wp-user-manager'                     => array( '"wpum_restrict_' ),
	);

	/**
	 * @param list<string> $hiders The plugins that can hide parts, as hiders() gives them.
	 */
	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private array $hiders,
	) {}

	/**
	 * @return list<string> The plugins that can hide parts of a layout, as far as this process has them. None without a page builder.
	 */
	public static function hiders(): array {
		$found = array();

		foreach ( self::here() as [ $name, , $hooks ] ) {
			array_push( $found, $name, ...array_filter( Listeners::to( $hooks ), fn ( string $plugin ) => ( self::SIGNS[ $plugin ] ?? null ) !== array() ) );
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return array<int, Closure(string): string> Those of the posts that may have hidden parts, by ID. Each makes of the post's content
	 *     what visitors see of it. That may only be done where posts can be printed as visitors see them.
	 */
	public function hiding_among( array $post_ids ): array {
		$found = array();

		foreach ( self::here() as $builder => [ , $fields ] ) {
			foreach ( $this->with_hidden_parts( $post_ids, $fields ) as $post_id ) {
				$found[ $post_id ] = function ( string $content ) use ( $builder, $post_id ): string {
					$printed = self::printed( $builder, $post_id );

					return $printed === null ? $content : self::seen( $content, $printed );
				};
			}
		}

		return $found;
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Those of the posts of which an excerpt may show a part that is hidden from somebody.
	 */
	public function shown_in_excerpts_among( array $post_ids ): array {
		$builder = self::here()[ self::EXCERPTS_SHOW_ALL ] ?? null;

		return $builder ? $this->with_hidden_parts( $post_ids, $builder[1] ) : array();
	}

	/**
	 * @return array<string, array{string, list<string>, string}> The page builders that are turned on.
	 */
	private static function here(): array {
		return array_filter( self::ALL, fn ( string $sign ) => class_exists( $sign, false ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * @param list<int>    $post_ids
	 * @param list<string> $fields   The custom fields with a layout.
	 *
	 * @return list<int>
	 */
	private function with_hidden_parts( array $post_ids, array $fields ): array {
		if ( ! $post_ids || ! $this->hiders ) {
			return array();
		}

		$of    = fn ( array $posts ): string => 'FROM %i WHERE post_id IN (' . Database::marks( $posts, '%d' ) . ') AND meta_key IN (' . Database::marks( $fields, '%s' ) . ')';
		$built = array_map( intval( ... ), $this->db->column( "SELECT DISTINCT post_id {$of( $post_ids )}", array( $this->wpdb->postmeta, ...$post_ids, ...$fields ) ) );
		$signs = array_merge( ...array_map( fn ( string $plugin ) => self::SIGNS[ $plugin ] ?? array( '' ), $this->hiders ) );

		if ( in_array( '', $signs, true ) ) {
			return $built;
		}

		$found = array();

		foreach ( array_chunk( $built, self::AT_ONCE ) as $some ) {
			foreach ( $this->db->rows( "SELECT post_id, meta_value {$of( $some )}", array( $this->wpdb->postmeta, ...$some, ...$fields ) ) as $layout ) {
				// When it is too much for PHP to look through, nobody knows what is in it.
				if ( preg_match( '~' . implode( '|', $signs ) . '~i', (string) $layout['meta_value'] ) !== 0 ) {
					$found[ (int) $layout['post_id'] ] = true;
				}
			}
		}

		return array_keys( $found );
	}

	/**
	 * @return string|null The layout as HTML, without what this visitor may not see. Null when he sees the post's content instead.
	 */
	private static function printed( string $builder, int $post_id ): ?string {
		if ( $builder === 'FLBuilder' ) {
			if ( ! \FLBuilderModel::is_builder_enabled( $post_id ) ) {
				return null;
			}

			ob_start();
			\FLBuilder::render_content_by_id( $post_id );

			return (string) ob_get_clean();
		}

		if ( $builder === 'SiteOrigin_Panels' ) {
			$html = (string) \SiteOrigin_Panels::renderer()->render( $post_id, false );
		} else {
			$frontend = \Elementor\Plugin::$instance->frontend;
			$key      = wp_generate_uuid4();
			$same_key = fn (): string => $key;

			// It prints a widget as a shortcode with a key first, and then only those with the right one. It makes this key with the first
			// page that it ever shows. Here it couldn't save one and would take another each time, so the page would be empty.
			add_filter( 'default_option__elementor_element_cache_unique_id', $same_key );
			// For an excerpt it makes no files with the styles of the page.
			$frontend->start_excerpt_flag( '' );

			try {
				$html = (string) $frontend->get_builder_content( $post_id );
			} finally {
				$frontend->end_excerpt_flag( '' );
				remove_filter( 'default_option__elementor_element_cache_unique_id', $same_key );
			}
		}

		// Both leave the content as it is then, for example when somebody has gone back to WordPress's own editor.
		return $html === '' ? null : $html;
	}

	/**
	 * Leaves out of a post's content each line that isn't in the printed layout. The layout has more, such as menus and lists of other
	 * posts, and that is not the post's own text.
	 */
	private static function seen( string $content, string $printed ): string {
		$text = new PostText( array() );
		// Only letters and digits, because WordPress changes quotation marks and the like when it prints a text, and the "x" in "3x4" and
		// the "p" in its own name.
		$words = fn ( string $html ): string => ' ' . trim( (string) preg_replace( '/[^\p{L}\p{M}\p{N}]++/u', ' ', mb_strtolower( str_replace( '×', 'x', $text->of( $html ) ) ) ) ) . ' ';
		$seen  = $words( $printed );

		return implode( "\n", array_filter( (array) preg_split( '~[\r\n]|<[^>]*+>~', InlineTags::taken_out( $content ) ), fn ( string $line ) => str_contains( $seen, $words( $line ) ) ) );
	}
}
