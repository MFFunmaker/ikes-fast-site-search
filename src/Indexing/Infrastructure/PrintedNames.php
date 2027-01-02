<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use ReflectionFunction;
use WP_Block_Type;
use WP_Block_Type_Registry;

/**
 * Decides by their names which blocks and shortcodes are printed for the index. "acme/box" is a block, "box" a shortcode.
 */
final class PrintedNames {

	/** What these shortcodes show of the post is stored in it, and none of them hides anything. */
	public const array STORED = array( 'audio', 'caption', 'embed', 'video', 'wp_caption' );

	/** Of the blocks of WordPress and WooCommerce, only these print text of the post that is not stored in it. */
	private const array PRINTED = array( 'core/block', 'core/footnotes', 'core/pattern', 'core/playlist', 'core/playlist-track' );

	/** Words in the names of what shows something else than the post's own content: other posts, a form, a cart. */
	private const string OTHER_THINGS = 'accounts?|archives?|authors?|avatars?|basket|billing|blog|breadcrumbs?|calendars?|cancel|cart|categor(?:y|ies)|checkout|child-?pages|cloud|comments?|confirmation|'
		. 'courses?|dashboard|director(?:y|ies)|downloads|events?|facets?|feeds?|filters?|(?:fluent|gravity|happy|ninja|quiz|we|wp)?forms?|forums?|instructors?|invoices?|jobs?|latest|lessons?|listings?|'
		. 'log-?(?:in|out)|loginout|loop|lost|members?-?list|menus?|messages|nav|navigation|notices|notifications|orders?|page-?list|pages|pagination|password|payments?|popular|posts?|products?|profiles?|'
		. 'purchases?|query|quiz(?:zes)?|random|ratings?|receipt|recent|reg|register|registration|related|reset|reviews?|rss|search|searchform|share|sharing|siblings|sidebars?|sign-?(?:in|up)|sitemap|social|'
		. 'subpages|subscribe|subscriptions?|switcher|table-?of-?contents|tags?|taxonom(?:y|ies)|tickets?|toc|topics?|tracking|trending|upload|venues?|votes?|widgets?|wishlist|'
		// Some well-known ones have no such word in their name.
		. 'ajax-load-more|ajaxsearch(?:lite|pro)|bbp|catlist|cfdb|download-history|ess-grid|facetwp|fibosearch|formidable|maxmegamenu|pt-view|rpwe|searchandfilter|slimstat|starbox|starrater|the-grid|'
		. 'ultimatemember|vc-(?:basic|masonry)-grid|watupro|woof|wpp|wpstatistics|wpv-view';

	/** Our own blocks show nothing of a post, and some requests don't have them. So none of them is a change of the site. */
	private const string OURS = 'ikes-fast-site-search/';

	/** These plugins change how a block looks, but not whether it is there. */
	private const array HARMLESS = array( 'advanced-custom-fields', 'learnpress', 'polylang', 'tutor', 'woocommerce', 'wordpress-seo', 'wp-seopress' );

	/** Counted up when the same post gives another text than before, so that all posts are read again. */
	private const string VERSION = '2';

	/** The influences on an index that come from here start with this. */
	private const string INFLUENCE = 'content:';

	/** And they end with this when a plugin can hide blocks. */
	private const string HIDES = ':hides';

	/** Finds whatever has to be printed. */
	private readonly string $pattern;

	/** @var list<string> The plugins that can hide any block. */
	private readonly array $hiders;

	/** @var array<string, bool> */
	private array $decided = array();

	/**
	 * It knows the names that are there at this moment. Some plugins have theirs only in some kinds of requests.
	 */
	public function __construct() {
		$shortcodes = array_diff( array_map( strval( ... ), array_keys( $GLOBALS['shortcode_tags'] ?? array() ) ), self::STORED );
		$blocks     = array_keys( array_filter( WP_Block_Type_Registry::get_instance()->get_all_registered(), fn ( WP_Block_Type $type ) => $type->is_dynamic() && ! str_starts_with( $type->name, self::OURS ) ) );
		sort( $shortcodes );
		sort( $blocks );

		$is_printed    = fn ( string $name ) => $this->prints( $name );
		$printed       = array_filter( $blocks, $is_printed );
		$this->hiders  = self::plugins_that_change_blocks();
		$this->pattern = '~"(?:bindings|blockVisibility)":'
			. self::any_of( array_filter( $shortcodes, $is_printed ), '|\[(?:%s)(?![\w-])' )
			. self::any_of( $printed, '|<!-- wp:(?:core/)?(?:%s)\s' )
			// Text between two tags belongs to the post, whatever the name is. But who may read it only shows when it is printed.
			. self::any_of( $shortcodes, '|\[/(?:%s)\]' )
			. self::any_of( array_filter( array_diff( $blocks, $printed ), fn ( string $name ) => ! self::is_stored( $name ) ), '|<!-- /wp:(?:%s)\s' )
			. '~';
	}

	/**
	 * Whether it is a block of WordPress or WooCommerce. What these show of the post is stored in it, except for a few.
	 */
	public static function is_stored( string $name ): bool {
		return str_starts_with( $name, 'core/' ) || str_starts_with( $name, 'woocommerce/' );
	}

	/**
	 * @param bool $encloses Whether there is text of the post inside of it.
	 */
	public function prints( string $name, bool $encloses = false ): bool {
		return $this->decided[ $encloses ? "$name " : $name ] ??= self::decide( $name, ( $encloses && ! self::is_stored( $name ) ) || self::is_of_the_post( $name ) );
	}

	/**
	 * Whether it is printed even though it has turned out to show other posts.
	 */
	public function prints_other_posts( string $name ): bool {
		return self::decide( $name, false );
	}

	/**
	 * Whether something in some HTML has to be printed before all of its text is known.
	 */
	public function are_in( string $html ): bool {
		// When the HTML is too much for PHP to look through, it is safer to print it.
		return ( str_contains( $html, '<!-- wp:' ) || str_contains( $html, '[' ) ) && preg_match( $this->pattern, $html ) !== 0;
	}

	/**
	 * Whether some HTML has a name that this process doesn't know, and another one may.
	 */
	public function are_missing_in( string $html ): bool {
		preg_match_all( '~\[/?([a-z][^\s\[\]<>&/="\']*)~i', $html, $shortcodes );
		preg_match_all( '~<!-- wp:([a-z][a-z0-9_-]*/[a-z][a-z0-9_-]*)\s~', $html, $blocks );

		return array_filter( $shortcodes[1], fn ( string $name ) => ! shortcode_exists( $name ) )
			|| array_filter( $blocks[1], fn ( string $name ) => ! str_starts_with( $name, self::OURS ) && ! WP_Block_Type_Registry::get_instance()->is_registered( $name ) );
	}

	/**
	 * Whether a plugin can hide any block from visitors.
	 *
	 * @param list<string> $influences On the present index. In this process the plugin may do nothing.
	 */
	public function can_hide_blocks( array $influences ): bool {
		return $this->hiders || array_filter( self::known( $influences ), fn ( string $influence ) => str_ends_with( $influence, self::HIDES ) );
	}

	/**
	 * What is known here, as influences on an index. All posts are read again when it changes, for example because a plugin
	 * with a shortcode was turned on.
	 *
	 * WP-Cron and WP-CLI may know other names, because some plugins do less in one of them. So each of the two compares with
	 * what it knew itself. Otherwise they would make the index anew by turns, for ever.
	 *
	 * @param list<string> $influences On the present index.
	 * @param string       $channel    Execution channel ('cli' or 'cron').
	 *
	 * @return list<string>
	 */
	public function influences( array $influences, string $channel = 'cron' ): array {
		$known = self::known( $influences );
		$here  = self::VERSION . '-' . md5( $this->pattern . implode( ' ', $this->hiders ) ) . ( $this->hiders ? self::HIDES : '' );
		$kind  = self::INFLUENCE . $channel . ':';

		if ( array_filter( $known, fn ( string $influence ) => str_ends_with( $influence, ":$here" ) ) ) {
			return $known;
		}

		$has_changed = array_filter( $known, fn ( string $influence ) => str_starts_with( $influence, $kind ) );

		return array( ...( $has_changed ? array() : $known ), $kind . $here );
	}

	/**
	 * Those of the influences on an index that come from here.
	 *
	 * @param list<string> $influences
	 *
	 * @return list<string>
	 */
	public static function known( array $influences ): array {
		return array_values( array_filter( $influences, fn ( string $influence ) => str_starts_with( $influence, self::INFLUENCE ) ) );
	}

	private static function decide( string $name, bool $prints ): bool {
		/**
		 * Filters whether the index has what a block or a shortcode prints. Say no when that is not the post's own content.
		 * After a change all posts are read again.
		 *
		 * @param bool   $prints By default no when a word in the name tells of something else, such as "posts", "login" or
		 *     "cart", unless there is text of the post inside of it. If it turns out to show other posts, you are asked
		 *     once more, with false.
		 * @param string $name   "acme/box" for a block, "box" for a shortcode.
		 */
		return (bool) apply_filters( 'ikes_fast_site_search_prints', $prints, $name );
	}

	private static function is_of_the_post( string $name ): bool {
		if ( self::is_stored( $name ) ) {
			return in_array( $name, self::PRINTED, true );
		}

		// "wcBreadcrumb" is two words, and so is "wp_form".
		$words = strtolower( (string) preg_replace( '/(?<=[a-z])(?=[A-Z])|_/', '-', $name ) );

		// A player has no text.
		return ! in_array( $name, array( 'audio', 'embed', 'video' ), true ) && ! preg_match( '~(?<![a-z])(?:' . self::OTHER_THINGS . ')(?![a-z])~', $words );
	}

	/**
	 * @param array<string> $names
	 * @param string        $pattern For sprintf().
	 */
	private static function any_of( array $names, string $pattern ): string {
		$names = array_map( fn ( string $name ) => preg_quote( strip_core_block_namespace( $name ), '~' ), $names );

		return $names ? sprintf( $pattern, implode( '|', $names ) ) : '';
	}

	/**
	 * The plugins and themes that have a say when any block is shown, and so may keep some from visitors.
	 *
	 * @return list<string> The names of their folders or files.
	 */
	public static function plugins_that_change_blocks(): array {
		$found = array();

		foreach ( $GLOBALS['wp_filter'] as $hook => $listeners ) {
			if ( $hook !== 'pre_render_block' && ! str_starts_with( (string) $hook, 'render_block' ) ) {
				continue;
			}

			foreach ( array_merge( ...array_values( $listeners->callbacks ) ) as $listener ) {
				$function = $listener['function'];
				$file     = is_callable( $function ) ? wp_normalize_path( (string) ( new ReflectionFunction( Closure::fromCallable( $function ) ) )->getFileName() ) : '';

				// This plugin's own only puts the line with the corrected words above the results.
				if ( self::is_in( dirname( __DIR__, 2 ), $file ) ) {
					continue;
				}

				// WordPress's own hide nothing that are_in() doesn't notice. Only __return_empty_string() can, and it is in this file.
				if ( ! self::is_in( ABSPATH . WPINC, $file ) || str_ends_with( $file, '/functions.php' ) ) {
					$theme   = array_filter( array( get_stylesheet_directory(), get_template_directory() ), fn ( string $folder ) => self::is_in( $folder, $file ) );
					$found[] = $theme ? basename( reset( $theme ) ) : explode( '/', plugin_basename( $file ) )[0];
				}
			}
		}

		$found = array_values( array_diff( array_unique( $found ), self::HARMLESS ) );
		sort( $found );

		return $found;
	}

	/**
	 * Some hosts have one WordPress for all sites, and each site only has links to it. PHP says where a file really is.
	 */
	private static function is_in( string $folder, string $file ): bool {
		foreach ( array( $folder, realpath( $folder ) ) as $place ) {
			if ( $place && str_starts_with( $file, trailingslashit( wp_normalize_path( $place ) ) ) ) {
				return true;
			}
		}

		return false;
	}
}
