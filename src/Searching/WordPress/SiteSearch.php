<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Searching\Infrastructure\PostOrder;
use IkesFastSiteSearch\Searching\Infrastructure\QueryEligibility;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use WP_Query;

/**
 * Searches the current site's index as a query of WordPress asks for it.
 */
final readonly class SiteSearch {

	/** No page with more posts than this is kept in an object cache. */
	private const int MOST_KEPT = 1000;

	/** So many posts more than the page has are ranked, in case that some have been deleted or hidden a moment ago. */
	private const int SPARE = 20;

	/** In so many posts of a page the words are looked for that were meant by misspelled ones. */
	private const int MOST_CORRECTED = 100;

	public function __construct(
		private IndexReader $index,
		private SearchPosts $search_posts,
		private Analysis $analysis,
		private SiteEngine $engine,
	) {}

	/**
	 * Whether the index has all posts that the query asks for.
	 *
	 * A query that names a type or a status which is not in the index gets it from WordPress. One that names none means
	 * everything that a visitor can search, and what that is the site has decided for the index. To those who may read
	 * them WordPress would also show private posts and posts with a password, but the index has only what everybody may
	 * read.
	 */
	public function covers( WP_Query $query, QueryEligibility $eligibility ): bool {
		if ( $query->get( 'has_password', null ) !== null || $query->get( 'post_password', null ) !== null ) {
			return false;
		}

		$types    = array( ...$this->index->post_types(), ...$this->left_out_types( $query ) );
		$statuses = $this->index->post_statuses();

		if ( ! $query->get( 'post_status' ) ) {
			array_push( $statuses, ...array_values( get_post_stati( array( 'private' => true ) ) ) );
		}

		$type_set   = array_fill_keys( array_map( strtolower( ... ), $types ), true );
		$status_set = array_fill_keys( array_map( strtolower( ... ), $statuses ), true );

		// O(|AST|) fast path: avoids calling get_post_types()/get_post_stati() and evaluating 200+ pairs on normal searches.
		if ( $eligibility->allows_only( $type_set, $status_set ) ) {
			return true;
		}

		$all_stati = get_post_stati();

		foreach ( get_post_types() as $type ) {
			$type_ok = isset( $type_set[ strtolower( $type ) ] );

			foreach ( $all_stati as $status ) {
				if ( ( ! $type_ok || ! isset( $status_set[ strtolower( $status ) ] ) ) && $eligibility->allows( $type, $status ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @return list<string> The post types that are not in the index, but that a query asks for when it names no type.
	 */
	public function left_out_types( WP_Query $query ): array {
		$wanted = array_filter( (array) $query->get( 'post_type' ) );

		return ! $wanted || in_array( 'any', $wanted, true )
			? array_values( array_diff( get_post_types( array( 'exclude_from_search' => false ) ), $this->index->post_types() ) )
			: array();
	}

	/**
	 * @return list<string>
	 */
	public function indexed_types(): array {
		return $this->index->post_types();
	}

	/**
	 * @return list<int> The posts that only members may read.
	 */
	public function members_only(): array {
		return $this->index->members_only();
	}

	/**
	 * @return string|null A SELECT of the posts that another plugin keeps out of the index, or null when there are none.
	 */
	public function kept_out(): ?string {
		return $this->index->kept_out();
	}

	public function is_members_only( int $post_id ): bool {
		return $this->index->is_members_only( $post_id );
	}

	/**
	 * All posts that a search finds, for WordPress to do with them what the index can't.
	 *
	 * @return array{list<int>, array<mixed>, list<list<string>>}|null The posts, and what corrections() and words() need. Null when
	 *     the search has no words.
	 */
	public function all( WP_Query $query, WordPressSearch $search, QueryEligibility $eligibility ): ?array {
		$engine  = $this->engine( $query, $search );
		$ranking = ( $this->search_posts )( (string) $query->get( 's' ), $engine, $eligibility, Breadth::OTHER_ORDER );

		return $ranking ? array( $ranking->posts(), $this->search_posts->corrections( $ranking, $ranking->posts(), $engine ), $ranking->patterns() ) : null;
	}

	/**
	 * @param int|null         $count   How many posts are on the page; null for all.
	 * @param PostOrder|null   $order   Null for the best first.
	 * @param GraphQLPage|null $graphql Where the page is, when WPGraphQL asks for it.
	 *
	 * @return array{list<int>, int, array<mixed>, list<list<string>>}|null The posts of the page, how many there are on all pages,
	 *     and what corrections() and words() need. Null when WordPress has to answer.
	 */
	public function page( WP_Query $query, WordPressSearch $search, QueryEligibility $eligibility, int $skipped, ?int $count, ?PostOrder $order = null, ?GraphQLPage $graphql = null ): ?array {
		$engine  = $this->engine( $query, $search );
		$version = $eligibility->version( $order?->sql() ?? '' );
		$key     = $this->can_cache( $query, $eligibility, $order )
			? $this->cache_key( $query, $version, array( (string) $query->get( 's' ), $engine->signature(), $eligibility->sql(), $skipped, $count, $order?->sql(), $graphql ) )
			: null;
		$cached  = $key === null ? false : wp_cache_get( $key, Cache::GROUP );

		$can_prime = in_array( $query->get( 'fields' ), array( '', 'all', 'id=>parent' ), true ) && $eligibility->can_prime_posts();

		// Somebody may have hidden one of these posts while this plugin was not there to notice.
		if ( is_array( $cached ) && self::still_there( $cached[0], $eligibility, $can_prime ) === $cached[0] ) {
			return $cached;
		}

		$is_cut  = $graphql && ! $order && ! $graphql->is_first();
		$most    = $order || $is_cut || $count === null ? null : $skipped + $count + self::SPARE;
		$ranking = ( $this->search_posts )( (string) $query->get( 's' ), $engine, $eligibility, $order ? Breadth::OTHER_ORDER : Breadth::BEST_FIRST, $most );

		if ( ! $ranking ) {
			return null;
		}

		$all = $ranking;

		if ( $is_cut ) {
			$ranking = $ranking->between( $graphql->after, $graphql->before );
		}

		$total = $ranking->total();
		$page  = array();
		$tries = 0;

		// A post may have been deleted or hidden a moment ago, and the index not know it yet. Then the next ones move up.
		do {
			$needed = $count === null ? null : $count - count( $page );

			// So many posts are gone that even the spare ones are not enough.
			if ( $most !== null && $needed !== null && $skipped + $needed > $ranking->kept() && $ranking->kept() >= $most ) {
				$ranking = ( $this->search_posts )( (string) $query->get( 's' ), $engine, $eligibility, Breadth::BEST_FIRST );

				if ( ! $ranking ) {
					return null;
				}

				$most = null;
			}

			$next = match ( true ) {
				$order !== null                       => $order->slice( $ranking->posts(), $skipped, $needed ),
				$graphql && $graphql->is_from_the_end => $ranking->last( $skipped, $needed ),
				default                               => $ranking->best( $skipped, $needed ),
			};

			if ( $next === null ) {
				return null;
			}

			$now     = self::still_there( $next, $eligibility, $can_prime );
			$missing = count( $next ) - count( $now );

			// PostOrder queries wp_posts directly, so already-deleted posts are absent from $next rather than $now.
			if ( $order && $needed !== null && count( $next ) < $needed ) {
				$total = min( $total, $skipped + count( $now ) );
			} else {
				$total = max( 0, $total - $missing );
			}

			$skipped += count( $next );
			array_push( $page, ...$now );
			++$tries;
			$is_short = $missing > 0 && $count !== null && count( $page ) < $count && $tries < 5;
		} while ( $is_short );

		$page  = $count === null ? $page : array_slice( $page, 0, $count );
		$found = array( $page, $total, $this->search_posts->corrections( $all, array_slice( $page, 0, self::MOST_CORRECTED ), $engine ), $all->patterns() );

		if ( $key !== null && count( $found[0] ) <= self::MOST_KEPT && Cache::may_keep( $version ) ) {
			wp_cache_set( $key, $found, Cache::GROUP, HOUR_IN_SECONDS );
		}

		return $found;
	}

	/**
	 * @param array<mixed> $found As page() and all() give it.
	 */
	public function corrections( array $found ): ?Corrections {
		return $found ? new Corrections( $found, $this->analysis ) : null;
	}

	/**
	 * @param list<list<string>> $patterns As page() and all() give them.
	 * @param string             $search   What was typed.
	 */
	public function words( array $patterns, string $search ): ?SearchedWords {
		return $patterns ? new SearchedWords( $patterns, $this->analysis->tokenizer, $search ) : null;
	}

	/**
	 * @param list<int> $post_ids
	 * @param bool      $will_be_read Whether WordPress needs these posts right after this. Then it finds in its cache what this has read.
	 *
	 * @return list<int> Those that meet the conditions of the query at this moment, in the same order.
	 */
	private static function still_there( array $post_ids, QueryEligibility $eligibility, bool $will_be_read ): array {
		if ( ! $post_ids ) {
			return array();
		}

		// Only posts that WordPress would read from the database too. Somebody may be saving one right now, and what was read a moment
		// before would stay in an object cache as the post's text.
		$unread = $will_be_read && count( $post_ids ) <= 100 ? _get_non_cached_ids( $post_ids, 'posts' ) : array();

		if ( ! $unread ) {
			return $eligibility->among( $post_ids );
		}

		$rows = $eligibility->among_with_rows( $post_ids );
		$read = array_values( array_intersect_key( $rows, array_flip( $unread ) ) );
		update_post_cache( $read );

		return array_keys( $rows );
	}

	private function engine( WP_Query $query, WordPressSearch $search ): Engine {
		return $search->limit( $this->engine->for( $query, $this->analysis ) );
	}

	/**
	 * Only queries touching tracked core tables (posts and taxonomy tables) are cached by default, avoiding stale pages
	 * when postmeta, WooCommerce lookup tables, or other custom tables change without triggering post/term hooks.
	 */
	private function can_cache( WP_Query $query, QueryEligibility $eligibility, ?PostOrder $order ): bool {
		if ( ! $query->get( 'cache_results' ) || $order?->is_random() ) {
			return false;
		}

		global $wpdb;

		$allowed   = array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms );
		$can_cache = $eligibility->uses_only_tables( $allowed, $order?->sql() ?? '' );

		/**
		 * Filters whether Ike's Fast Site Search caches the page of results for a search query.
		 *
		 * @param bool     $can_cache True by default for non-random queries touching only core posts/taxonomy tables.
		 * @param WP_Query $query     The search query.
		 */
		return (bool) apply_filters( 'ikes_fast_site_search_cache_query', $can_cache, $query );
	}

	/**
	 * Works in both persistent object caches and WordPress's intra-request memory cache.
	 *
	 * @param string       $version See QueryEligibility.
	 * @param array<mixed> $request Scalar request fingerprint.
	 */
	private function cache_key( WP_Query $query, string $version, array $request ): ?string {
		if ( ! $query->get( 'cache_results' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_get_last_changed' ) ) {
			return null;
		}

		// WordPress writes "%" in another way in every request.
		$request = $GLOBALS['wpdb']->remove_placeholder_escape( (string) wp_json_encode( $request ) );

		return 'found:' . md5( "$request\0{$this->index->revision()}\0$version" );
	}
}
