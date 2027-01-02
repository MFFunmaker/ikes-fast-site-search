<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Infrastructure\Membership\AdvancedAccessManager;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\ContentControl;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\Groups;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\Jetpack;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\Kit;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\LifterLms;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\Members;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\MembershipPlugin;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\PaidMemberSubscriptions;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\PaidMembershipsPro;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\ProfileBuilder;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\ProfilePress;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\RestrictContent;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\S2Member;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\SimpleMembership;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\UltimateMember;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\UserAccessManager;
use IkesFastSiteSearch\Indexing\Infrastructure\Membership\WpMembers;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use Throwable;
use WP_Query;
use wpdb;

/**
 * Finds the posts that only members may read. All requests have to come to the same answer. So whoever is logged in and
 * whatever page is shown now, it always asks for a visitor who isn't logged in, and without a page.
 */
final readonly class MembersOnly {

	private const string FILTER = 'ikes_fast_site_search_members_only';

	/** With this one of WordPress a plugin can ask for a password, or for whatever it wants instead of one. Others only listen. */
	private const string PASSWORD = 'post_password_required';

	/** So many posts are asked about at once. A membership plugin may load everything that WordPress has of them. */
	private const int BATCH = 50;

	/** The plugins that it knows, by a function or class that is there when the plugin is turned on. */
	private const array KNOWN = array(
		'members_can_user_view_post'                  => Members::class,
		'UM'                                          => UltimateMember::class,
		'pmpro_has_membership_access'                 => PaidMembershipsPro::class,
		'SwpmProtection'                              => SimpleMembership::class,
		'wpmem_is_blocked'                            => WpMembers::class,
		'rcp_user_can_access'                         => RestrictContent::class,
		// The old version of Restrict Content, which the new one still has in it.
		'rcMetaDisplayNone'                           => RestrictContent::class,
		'Groups_Post_Access'                          => Groups::class,
		'pms_is_post_restricted'                      => PaidMemberSubscriptions::class,
		'ProfilePress\Core\ContentProtection\Init'    => ProfilePress::class,
		'ContentControl\post_record_is_restricted'    => ContentControl::class,
		'initUam'                                     => UserAccessManager::class,
		'wppb_content_restriction_is_post_restricted' => ProfileBuilder::class,
		'llms_is_post_restricted_by_membership'       => LifterLms::class,
		'is_permitted_by_s2member'                    => S2Member::class,
		'AAM_Framework_Utility_AccessLevels'          => AdvancedAccessManager::class,
		'WP_ConvertKit'                               => Kit::class,
		// Only when its newsletter is turned on.
		'jetpack_subscriptions_load'                  => Jetpack::class,
	);

	/** These keep posts for members too, but it can't tell which ones. By their folders. */
	private const array UNKNOWN = array(
		'contentprotector'        => 'ContentProtector',
		'memberful-wp'            => 'Memberful',
		'memberpress'             => 'MemberPress',
		'patreon-connect'         => 'Patreon WordPress',
		'restrict-user-access'    => 'Restrict User Access',
		'woocommerce-memberships' => 'WooCommerce Memberships',
		'wp-fusion'               => 'WP Fusion',
		'wp-fusion-lite'          => 'WP Fusion Lite',
	);

	/** Of these it knows only newer versions. By their folders: the one of KNOWN, the name, and the first version that has it. */
	private const array KNOWN_SINCE = array(
		'advanced-access-manager' => array( 'AAM_Framework_Utility_AccessLevels', 'Advanced Access Manager', '7.0' ),
		'content-control'         => array( 'ContentControl\post_record_is_restricted', 'Content Control', '2.7.5' ),
	);

	/** @var list<MembershipPlugin> */
	private array $plugins;

	public function __construct( Database $db, wpdb $wpdb ) {
		$this->plugins = array_map( fn ( string $plugin ) => new $plugin( $db, $wpdb ), self::known_here() );
	}

	/**
	 * @return list<string> Words of which each statement has one that changes a rule of a membership plugin on this site.
	 */
	public static function rules(): array {
		return array_merge( ...array_map( fn ( string $plugin ) => $plugin::RULES, self::known_here() ) );
	}

	/**
	 * @return list<string> The names of the membership plugins on this site whose posts everybody finds by the words of their
	 *     text, because nothing says which ones they protect.
	 */
	public static function unknown_here(): array {
		if ( has_filter( self::FILTER ) ) {
			return array();
		}

		$active = array( ...(array) get_option( 'active_plugins' ), ...( is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins' ) ) : array() ) );
		$here   = array_flip( array_map( dirname( ... ), array_filter( $active, is_string( ... ) ) ) );
		$old    = array_filter( array_intersect_key( self::KNOWN_SINCE, $here ), fn ( array $plugin ) => ! self::is_here( $plugin[0] ) );

		return array(
			...array_values( array_intersect_key( self::UNKNOWN, $here ) ),
			/* translators: 1: a plugin, 2: a version, such as "7.0" */
			...array_values( array_map( fn ( array $plugin ) => sprintf( __( '%1$s before version %2$s', 'ikes-fast-site-search' ), $plugin[1], $plugin[2] ), $old ) ),
		);
	}

	/**
	 * Whether any known membership plugin, custom members-only filter, or post_password_required filter is active on this site.
	 */
	public static function is_active(): bool {
		return self::known_here() !== array() || has_filter( self::FILTER ) || has_filter( self::PASSWORD );
	}

	/**
	 * Whether anything on this site says who may read a post.
	 */
	public function has_anyone_to_ask(): bool {
		return $this->plugins || has_filter( self::FILTER ) || has_filter( self::PASSWORD );
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Those of them that only members may read.
	 */
	public function among( array $post_ids ): array {
		if ( ! $post_ids || ! $this->has_anyone_to_ask() ) {
			return array();
		}

		$user        = get_current_user_id();
		$cookies     = $_COOKIE;
		$request     = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Temporarily saved and cleared to evaluate anonymous visibility.
		$has_header  = array_key_exists( 'HTTP_COOKIE', $_SERVER );
		$http_cookie = $has_header ? $_SERVER['HTTP_COOKIE'] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only kept, to be put back as it was.
		$running     = $GLOBALS['wp_current_filter'];
		$query       = new WP_Query();
		$page        = self::show_page( $query, $query, null );
		$found       = array();

		try {
			// Clear cookies and request globals so access checks always run as an anonymous visitor.
			$_COOKIE  = array();
			$_REQUEST = array();
			unset( $_SERVER['HTTP_COOKIE'] );
			wp_set_current_user( 0 );

			foreach ( array_chunk( $post_ids, self::BATCH ) as $batch ) {
				array_push( $found, ...$this->ask( $batch ) );

				if ( count( $post_ids ) > self::BATCH ) {
					PostPrinter::flush_post_runtime_cache();
				}
			}
		} finally {
			// A filter that ends with an error stays on this list, and then the rest of the page would think that others still run.
			$GLOBALS['wp_current_filter'] = $running; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- It is put back.

			$_COOKIE  = $cookies;
			$_REQUEST = $request;

			if ( $has_header ) {
				$_SERVER['HTTP_COOKIE'] = $http_cookie;
			} else {
				unset( $_SERVER['HTTP_COOKIE'] );
			}

			wp_set_current_user( $user );
			self::show_page( ...$page );
		}

		return $found;
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return list<int>
	 */
	private function ask( array $post_ids ): array {
		try {
			return $this->answer( $post_ids );
		} catch ( DatabaseError $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
		}

		// Only on its own does it show for which post nobody can say it. Then its text is not for everybody.
		return array_values(
			array_filter(
				$post_ids,
				function ( int $post_id ): bool {
					try {
						return (bool) $this->answer( array( $post_id ) );
					} catch ( Throwable ) {
						return true;
					}
				}
			)
		);
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return list<int>
	 */
	private function answer( array $post_ids ): array {
		$found = array_merge( ...array_map( fn ( MembershipPlugin $plugin ) => $plugin->among( $post_ids ), $this->plugins ) );

		if ( has_filter( self::PASSWORD ) ) {
			_prime_post_caches( $post_ids, false, false );
			array_push( $found, ...array_filter( $post_ids, fn ( int $post_id ) => get_post( $post_id ) && post_password_required( $post_id ) ) );
		}

		/**
		 * Filters which of some posts only members may read. Of these the index has only the title, the terms and the
		 * author, which everybody sees, so nobody finds them by a word of their text. Nobody is logged in while this is
		 * asked and no page is shown, whoever saves a post and wherever.
		 *
		 * Answer in every request, because any of them may work on the index, and because a page of results asks before it shows
		 * the passages where the searched words stand. When your answer changes, do_action(
		 * 'ikes_fast_site_search_reindex', $post_ids ) has the posts read again soon. Without it that takes up to an hour.
		 *
		 * @param list<int> $members_only The posts that a membership plugin keeps for its members, if it is one that this
		 *     plugin knows.
		 * @param list<int> $post_ids     All posts that are asked about.
		 */
		$answer = apply_filters( 'ikes_fast_site_search_members_only', $found, $post_ids );

		return array_values( array_intersect( $post_ids, array_filter( is_array( $answer ) ? $answer : $found, is_numeric( ... ) ) ) );
	}

	/**
	 * @param mixed $query The query that templates ask about the page.
	 * @param mixed $main  The one that WordPress made for the request.
	 * @param mixed $post  The current post.
	 *
	 * @return array{mixed, mixed, mixed} What they were.
	 */
	private static function show_page( mixed $query, mixed $main, mixed $post ): array {
		global $wp_query, $wp_the_query;
		$was = array( $wp_query, $wp_the_query, $GLOBALS['post'] ?? null );

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- They are put back.
		$wp_query        = $query;
		$wp_the_query    = $main;
		$GLOBALS['post'] = $post;
		// phpcs:enable

		return $was;
	}

	/**
	 * @return list<class-string<MembershipPlugin>>
	 */
	private static function known_here(): array {
		return array_values( array_unique( array_filter( self::KNOWN, self::is_here( ... ), ARRAY_FILTER_USE_KEY ) ) );
	}

	/**
	 * @param string $sign A function or a class.
	 */
	private static function is_here( string $sign ): bool {
		return function_exists( $sign ) || class_exists( $sign, false );
	}
}
