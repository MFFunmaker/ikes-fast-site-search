<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use IkesFastSiteSearch\Searching\Domain\CorrectedSearch;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Searching\Infrastructure\PostOrder;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Searching\Infrastructure\QueryEligibility;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use Throwable;
use WeakMap;
use WP_Query;

/**
 * Lets the index answer WordPress's searches.
 *
 * WP_Query first writes its SQL as always, and all other plugins change it as they like. Only then the conditions on the
 * words are taken out and answered from the index, for the posts that meet all the other conditions. Whenever something
 * is not as expected the SQL stays as it is, and WordPressFallback guards the fallback query.
 */
final class SearchReplacement {

	/** @var WeakMap<WP_Query, WordPressSearch> The searches that are being run. */
	private WeakMap $searches;

	private readonly WordPressFallback $fallback;

	/**
	 * @param Closure(): ?SiteSearch $site                      The current site's index, if it has one.
	 * @param Closure(): Database    $database
	 * @param TablePressSearch       $tables                    What is missing in the searches that WordPress answers.
	 * @param Closure(): PostsLeftOut $left_out                 What the owner has left out of the current site's search.
	 * @param Closure(): bool|null   $has_membership_protection Whether membership protection is active on this site.
	 * @param Closure(Throwable): void|null $notice             Is told when the index could not answer.
	 * @param Closure(WP_Query, SearchedWords): MatchingPassages|null $passages What shows where the words stand.
	 */
	public function __construct(
		private readonly Closure $site,
		private readonly Closure $database,
		private readonly TablePressSearch $tables,
		private readonly Closure $left_out,
		private readonly ?Closure $has_membership_protection = null,
		private readonly ?Closure $notice = null,
		private readonly ?Closure $passages = null,
	) {
		$this->searches = new WeakMap();
		$this->fallback = new WordPressFallback( $site, $database, $left_out, $has_membership_protection );
	}

	public function boot(): void {
		// These see what WordPress wrote, before any other plugin does.
		add_filter( 'posts_search', $this->remember_conditions( ... ), PHP_INT_MIN, 2 );
		add_filter( 'posts_search_orderby', $this->remember_order( ... ), PHP_INT_MIN, 2 );
		add_filter( 'posts_request', $this->remember_request( ... ), PHP_INT_MIN, 2 );

		// And this sees what all of them made of it.
		add_filter( 'posts_clauses_request', $this->replace( ... ), PHP_INT_MAX, 2 );
		add_filter( 'comment_feed_where', $this->limit_comments( ... ), PHP_INT_MAX, 2 );

		add_filter( 'posts_pre_query', $this->give_page( ... ), 10, 2 );
		add_filter( 'posts_pre_query', $this->forget_words( ... ), PHP_INT_MAX, 2 );
		add_filter( 'jetpack_search_should_handle_query', $this->without_jetpack_search( ... ), 10, 2 );
		add_filter( 'found_posts_query', $this->skip_found_posts_query( ... ), PHP_INT_MAX, 2 );
		add_filter( 'found_posts', $this->give_total( ... ), PHP_INT_MIN, 2 );
		// Keep GraphQLPage lazy so sites without WPGraphQL never autoload it.
		add_filter(
			'graphql_pre_post_cursor_node',
			fn ( mixed $post, int $post_id, mixed $cursor ): mixed => GraphQLPage::hide_text( $post, $post_id, $cursor, $this->site, $this->has_membership_protection ),
			PHP_INT_MAX,
			3
		);

		// Not a filter for others to change anything, but one that they ask.
		add_filter( 'ikes_fast_site_search_corrections', fn ( mixed $none, mixed $query = null ): mixed => $query instanceof WP_Query ? $this->corrected( $query )?->words() ?? $none : $none, 10, 2 );
		add_filter( 'template_include', $this->prepare_page( ... ), PHP_INT_MAX );
	}

	private function remember_conditions( mixed $conditions, WP_Query $query ): mixed {
		unset( $this->searches[ $query ] );

		if ( is_string( $conditions ) && trim( $conditions ) !== '' ) {
			$this->searches[ $query ] = new WordPressSearch( $conditions );
		}

		return $conditions;
	}

	private function remember_order( mixed $order, WP_Query $query ): mixed {
		if ( isset( $this->searches[ $query ] ) ) {
			$this->searches[ $query ]->order = trim( (string) $order );
		}

		return $order;
	}

	private function remember_request( mixed $request, WP_Query $query ): mixed {
		if ( isset( $this->searches[ $query ] ) ) {
			$this->searches[ $query ]->request = (string) $request;
		}

		return $request;
	}

	/**
	 * @param array<string, string> $clauses
	 *
	 * @return array<string, string>
	 */
	private function replace( array $clauses, WP_Query $query ): array {
		$search = $this->searches[ $query ] ?? null;

		if ( ! $search ) {
			return self::is_for_nothing( $query ) ? $this->fallback->apply( $clauses, $query, null ) : $clauses;
		}

		try {
			$graphql = isset( $query->query_vars['graphql_cursor_compare'] ) ? GraphQLPage::of( $query ) : null;

			// Nobody knows any more where the page is. WPGraphQL would start again from the first post, and whoever asks for page
			// after page would never come to an end.
			$answered = $graphql?->is_lost ? array( 'where' => ' AND 1 = 0' ) + $clauses : $this->answered( $clauses, $query, $search, $graphql );
		} catch ( Throwable $error ) {
			// Most likely the index was made anew at this very moment. WordPress still can answer.
			// Keep $this->searches[$query] intact (only clearing page/total) so limit_comments() stays masked.
			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );

			if ( $this->notice !== null ) {
				( $this->notice )( $error );
			}

			$search->page        = null;
			$search->total       = null;
			$search->corrections = null;
			$search->words       = null;
			$search->is_answered = false;
			$answered            = null;
		}

		if ( $answered !== null ) {
			$search->is_answered = true;
			self::prevent_stale_page_cache( $query );

			return $answered;
		}

		$this->ask_others( $query, $search );

		return $this->fallback->apply( $this->tables->searched( $clauses ), $query, $search );
	}

	private function limit_comments( mixed $where, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		if ( $search ) {
			$this->ask_others( $query, $search );
		}

		return $search || self::is_for_nothing( $query ) ? $this->fallback->limit_comments( $where, $query, $search ) : $where;
	}

	/**
	 * Who searches for nothing gets a page of results with everything, and so does who types more than WordPress takes. But a list
	 * that hands over what was typed is no search as long as that is nothing.
	 */
	private static function is_for_nothing( WP_Query $query ): bool {
		return $query->is_search() && $query->get( 's' ) === '' && ( $query->is_main_query() || ! empty( $query->query['s'] ) );
	}

	/**
	 * @param array<string, string> $clauses
	 *
	 * @return array<string, string>|null Null when WordPress has to answer.
	 */
	private function answered( array $clauses, WP_Query $query, WordPressSearch $search, ?GraphQLPage $graphql ): ?array {
		global $wpdb;

		$clauses += array_fill_keys( array( 'where', 'groupby', 'join', 'orderby', 'distinct', 'fields', 'limits' ), '' );
		$where    = explode( $search->conditions, $clauses['where'] );
		$site     = ( $this->site )();

		// Without these exact conditions another plugin has changed them, or this is not the search itself but the posts of
		// its comments. With other groups than single posts the results are not posts of the index.
		if ( ! $site || count( $where ) !== 2 || ! self::has_balanced_parens( $where[0] ) || ! in_array( trim( $clauses['groupby'] ), array( '', "$wpdb->posts.ID" ), true ) ) {
			return null;
		}

		$others  = implode( ' ', $where );
		$for_all = $graphql ? $graphql->conditions_for_all( $others ) : $others;

		if ( $for_all === null ) {
			return null;
		}

		$eligibility = new QueryEligibility(
			( $this->database )(),
			$wpdb->posts,
			$clauses['join'],
			$for_all,
			array( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms ),
			( $this->left_out )()
		);

		if ( ! $this->answers( $query, $search, $site, $eligibility ) ) {
			return null;
		}

		// What is found is on the lists of posts that the query has. In the statement these would only make it too long for some hosts.
		[ $where, $others, $for_all ] = array( array_map( $eligibility->without_lists( ... ), $where ), $eligibility->without_lists( $others ), $eligibility->without_lists( $for_all ) );

		// WPGraphQL turns the order round to go backwards.
		$relevance       = $graphql ? (string) preg_replace( '/ DESC$/', '', $search->order ) : $search->order;
		$is_by_relevance = $relevance !== '' && str_starts_with( trim( $clauses['orderby'] ), $relevance );
		$is_usual        = trim( $clauses['distinct'] ) === '' && in_array( trim( $clauses['fields'] ), array( "$wpdb->posts.*", "$wpdb->posts.ID", "$wpdb->posts.ID, $wpdb->posts.post_parent" ), true );
		$limits          = self::limits( $clauses['limits'] );

		// An order can be by something that another plugin has added to the fields.
		if ( ! $limits || ( ! $is_by_relevance && ! $is_usual ) ) {
			$found   = $site->all( $query, $search, $eligibility );
			$limited = $found ? $this->limited_to( $found[0], $clauses, $where ) : null;

			$search->corrections = $limited ? $site->corrections( $found[1] ) : null;
			$search->words       = $limited ? $site->words( $found[2], (string) $query->get( 's' ) ) : null;

			return $limited;
		}

		$order = $is_by_relevance ? null : new PostOrder( ( $this->database )(), $wpdb->posts, $clauses['join'], $others, $clauses['groupby'], $clauses['orderby'] );
		$found = $site->page( $query, $search, $eligibility, $limits[0], $limits[1], $order, $graphql );

		if ( ! $found ) {
			return null;
		}

		[ $search->page, $search->total, $corrections, $patterns ] = $found;

		$search->corrections = $site->corrections( $corrections );
		$search->words       = $site->words( $patterns, (string) $query->get( 's' ) );
		$search->has_limits  = trim( $clauses['limits'] ) !== '';

		$clauses = $this->only( $search, $clauses, $graphql ? array( $for_all, '' ) : $where );

		// When another plugin wants more than the posts, WordPress has to run the statement. Otherwise it need not, but this
		// still is what it would run, and the name under which it caches the posts. Under its own statement for the words it
		// would later take them for its own results.
		if ( ! $is_usual ) {
			if ( ! ( $this->database )()->accepts( $clauses['where'] . $clauses['orderby'] ) ) {
				$search->page        = null;
				$search->total       = null;
				$search->corrections = null;
				$search->words       = null;

				return null;
			}

			$search->page = null;
		}

		return $clauses;
	}

	/**
	 * @param WordPressSearch       $search  With its page and the total.
	 * @param array<string, string> $clauses
	 * @param array{string, string} $where   Around the conditions on the words.
	 *
	 * @return array<string, string>
	 */
	private function only( WordPressSearch $search, array $clauses, array $where ): array {
		$posts = $GLOBALS['wpdb']->posts;
		$ids   = implode( ',', (array) $search->page );
		// When WordPress runs this, it keeps the total with what it has found. With another one it has to be another statement.
		$search->only = ( $ids === '' ? 'AND 1 = 0' : "AND $posts.ID IN ($ids) AND $posts.post_password = ''" ) . " /* of $search->total */";

		if ( $ids === '' ) {
			return array( 'where' => "$where[0] $search->only $where[1]" ) + $clauses;
		}

		return array(
			'where'   => "$where[0] $search->only $where[1]",
			// WooCommerce asks for no order and takes the statement for its filters. To sort by a list of 50,000 products takes seconds.
			'orderby' => trim( $clauses['orderby'] ) === '' ? '' : "FIELD( $posts.ID, $ids )",
			'limits'  => $clauses['limits'] === '' ? '' : 'LIMIT 0, ' . count( (array) $search->page ),
		) + $clauses;
	}

	/**
	 * Leaves the order and the page to WordPress.
	 *
	 * @param list<int>             $post_ids
	 * @param array<string, string> $clauses
	 * @param array{string, string} $where    Around the conditions on the words.
	 *
	 * @return array<string, string>|null Null when there are more posts than the database takes in one statement.
	 */
	private function limited_to( array $post_ids, array $clauses, array $where ): ?array {
		$posts = $GLOBALS['wpdb']->posts;
		$ids   = implode( ',', $post_ids );

		// Someone may have given a post a password a moment ago.
		$condition = $post_ids ? "AND $posts.ID IN ($ids) AND $posts.post_password = ''" : 'AND 1 = 0';
		$limited   = array(
			'where'   => "$where[0] $condition $where[1]",
			'orderby' => PostOrder::of_only( $post_ids, $clauses['orderby'], $posts ),
		) + $clauses;

		return ( $this->database )()->accepts( implode( ' ', $limited ) ) ? $limited : null;
	}

	private function answers( WP_Query $query, WordPressSearch $search, SiteSearch $site, QueryEligibility $eligibility ): bool {
		if ( WordPressFallback::is_for_editors( $query ) || $search->needs_exact_text( $query ) || ! $site->covers( $query, $eligibility ) ) {
			return $this->ask_others( $query, $search );
		}

		/**
		 * Filters whether the index answers a search. Otherwise WordPress does. Say no, and it also finds the posts that
		 * ikes_fast_site_search_post_ids keeps out of the index. What the owner has left out is then only found by who works on
		 * the site.
		 *
		 * When the index can't answer a search, this runs twice: with true, to learn whether you would say no, and then with false.
		 *
		 * @param bool     $answers Whether it does.
		 * @param WP_Query $query   The search.
		 */
		$is_answered              = (bool) apply_filters( 'ikes_fast_site_search_answers', true, $query );
		$search->is_for_wordpress = ! $is_answered;

		return $is_answered;
	}

	/**
	 * When the index can't answer, nobody has to say no to it. Whether somebody would have said no is asked first, so that whoever
	 * listens hears the true answer last.
	 *
	 * @return bool Whether somebody wants the index to answer nevertheless.
	 */
	private function ask_others( WP_Query $query, WordPressSearch $search ): bool {
		if ( $search->is_for_wordpress !== null ) {
			return false;
		}

		/** This filter is documented in src/Searching/WordPress/SearchReplacement.php */
		$search->is_for_wordpress = ! apply_filters( 'ikes_fast_site_search_answers', true, $query );

		/** This filter is documented in src/Searching/WordPress/SearchReplacement.php */
		return (bool) apply_filters( 'ikes_fast_site_search_answers', false, $query );
	}

	private static function has_balanced_parens( string $sql ): bool {
		$cleaned = (string) preg_replace( "~'(?:[^'\\\\]++|\\\\.|'')*+'|\"(?:[^\"\\\\]++|\\\\.|\"\")*+\"|/\*.*?\*/|--(?:[ \t\r]|$)[^\n]*|#[^\n]*~s", '', $sql );
		$depth   = 0;

		for ( $i = 0, $end = strlen( $cleaned ); $i < $end; $i++ ) {
			if ( $cleaned[ $i ] === '(' ) {
				++$depth;
			} elseif ( $cleaned[ $i ] === ')' ) {
				--$depth;

				if ( $depth < 0 ) {
					return false;
				}
			}
		}

		return $depth === 0;
	}

	/**
	 * @return array{int, int|null}|null How many posts to skip and how many to show, or null when it is something else.
	 */
	private static function limits( string $sql ): ?array {
		if ( trim( $sql ) === '' ) {
			return array( 0, null );
		}

		// More than any site has posts, but few enough to add something to them.
		$number = fn ( string $digits ) => min( (int) $digits, PHP_INT_MAX >> 2 );

		return preg_match( '/^\s*LIMIT\s+(?:(\d+)\s*,\s*)?(\d+)\s*$/i', $sql, $found ) ? array( $number( $found[1] ), $number( $found[2] ) ) : null;
	}

	/**
	 * @param mixed $posts Null, unless another plugin has answered.
	 */
	private function give_page( mixed $posts, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		if ( $search && $posts !== null ) {
			// Even if these are the same posts, somebody else has found them.
			$search->total       = null;
			$search->corrections = null;
			$search->words       = null;
		}

		// If another plugin has changed the statement, it expects WordPress to run it.
		if ( $posts !== null || ! $search || $search->page === null || $search->request !== $query->request ) {
			return $posts;
		}

		$fields = $query->get( 'fields' );
		$limit  = (int) $query->get( 'posts_per_page' );

		if ( $fields === 'ids' ) {
			return $search->page;
		}

		_prime_post_caches( $search->page, $fields !== 'id=>parent' && $query->get( 'update_post_term_cache' ), $fields !== 'id=>parent' && $query->get( 'update_post_meta_cache' ) );
		$found = array_values( array_filter( array_map( get_post( ... ), $search->page ) ) );

		if ( $fields === 'id=>parent' ) {
			return array_map(
				fn ( $post ) => (object) array(
					'ID'          => $post->ID,
					'post_parent' => $post->post_parent,
				),
				$found
			);
		}

		if ( ! $query->get( 'no_found_rows' ) && $found ) {
			$total         = $search->total;
			$search->total = null;
			/** This filter is documented in wp-includes/class-wp-query.php */
			$query->found_posts   = max( 0, (int) apply_filters_ref_array( 'found_posts', array( $total, &$query ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress leaves this to whoever gives the posts.
			$query->max_num_pages = $search->has_limits && $limit > 0 && ! $query->get( 'nopaging' ) ? (int) ceil( $query->found_posts / $limit ) : 0;
		}

		return $found;
	}

	/**
	 * Nothing was corrected in results that somebody else has given, or that WordPress finds with another statement, and nobody knows
	 * by which words they were found.
	 */
	private function forget_words( mixed $posts, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		if ( $search?->words ) {
			$is_ours = $posts === null
				? $search->request === $query->request
				: $search->page === array_map( fn ( mixed $post ) => (int) ( $post->ID ?? $post ), array_values( (array) $posts ) );

			if ( ! $is_ours ) {
				$search->corrections = null;
				$search->words       = null;
			}
		}

		return $posts;
	}

	/**
	 * Skips WordPress's SELECT FOUND_ROWS() round-trip when the index already knows the exact total, letting give_total()
	 * supply it directly via the found_posts filter with zero SQL.
	 */
	private function skip_found_posts_query( mixed $sql, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		// WordPress has often made another statement of it that gives only the IDs, and plugins add remarks. But with these conditions
		// it can't count more than this page.
		$is_ours = $search && $search->only !== '' && str_contains( (string) $query->request, $search->only );

		if ( ! $is_ours || $search->total === null || $query->get( 'suppress_filters' ) || trim( (string) $sql ) !== 'SELECT FOUND_ROWS()' ) {
			return $sql;
		}

		$search->skipped_found_query = true;

		return '';
	}

	private function give_total( mixed $found_posts, WP_Query $query ): mixed {
		$search = $this->searches[ $query ] ?? null;

		if ( ! $search || ! $search->skipped_found_query || $search->total === null ) {
			return $found_posts;
		}

		$total                       = $search->total;
		$search->total               = null;
		$search->skipped_found_query = false;

		return $total;
	}

	/**
	 * Only pages that are made from a template get here. Feeds, the REST API and the admin area don't.
	 */
	private function prepare_page( mixed $template ): mixed {
		$query = $GLOBALS['wp_the_query'];
		$words = ( $this->searches[ $query ] ?? null )?->words;

		// First, because without WordPress's own buffer for the page this begins one, and the notice counts them.
		if ( $words && $query->posts && $this->passages ) {
			( $this->passages )( $query, $words )->boot( (string) $template );
		}

		$corrected = $this->corrected( $query );

		if ( $corrected ) {
			( new CorrectionNotice( $query, $corrected ) )->boot( (string) $template );
		} elseif ( str_contains( (string) ( $GLOBALS['_wp_current_template_content'] ?? '' ), 'wp:ikes-fast-site-search/' ) ) {
			// Only then, because all other pages load nothing of the notice.
			CorrectionNotice::leave_empty( (string) $template );
		}

		return $template;
	}

	/**
	 * What was typed, with the right words, when some of them were misspelled.
	 */
	private function corrected( WP_Query $query ): ?CorrectedSearch {
		return ( $this->searches[ $query ] ?? null )?->corrections?->in( $query );
	}

	/**
	 * Stops Jetpack Search from running a second search over a query that Fast Site Search has already answered.
	 */
	private function without_jetpack_search( mixed $should_handle, mixed $query ): mixed {
		if ( ! $should_handle || ! $query instanceof WP_Query ) {
			return $should_handle;
		}

		return ( $this->searches[ $query ]->is_answered ?? false ) ? false : $should_handle;
	}

	/**
	 * Keeps host page caches (LiteSpeed 7-day REST cache and WP Cloud Batcache) from serving stale search results,
	 * without disabling full-page caching on non-search pages that embed a secondary Query Loop block.
	 */
	private static function prevent_stale_page_cache( WP_Query $query ): void {
		$is_rest = wp_is_serving_rest_request();

		if ( $is_rest ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache public API hook.
			do_action( 'litespeed_control_set_nocache', 'Fast Site Search REST response' );
		}

		if ( ( $is_rest || $query->is_main_query() ) && function_exists( 'batcache_cancel' ) ) {
			batcache_cancel();
		}
	}
}
