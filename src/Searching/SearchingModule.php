<?php

namespace IkesFastSiteSearch\Searching;

use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Indexing\IndexingModule;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Searching\Application\Contracts\LeftOut;
use IkesFastSiteSearch\Searching\Application\Contracts\ResultMarks;
use IkesFastSiteSearch\Searching\Application\Contracts\SearchTuning;
use IkesFastSiteSearch\Searching\Application\CountPosts;
use IkesFastSiteSearch\Searching\Application\FindContenders;
use IkesFastSiteSearch\Searching\Application\PreviewSearch;
use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Application\TuneSearch;
use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\Rule;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Searching\Infrastructure\IndexDictionary;
use IkesFastSiteSearch\Searching\Infrastructure\IndexOccurrences;
use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;
use IkesFastSiteSearch\Searching\Infrastructure\OptionTunings;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Searching\WordPress\CorrectionNotice;
use IkesFastSiteSearch\Searching\WordPress\FramedResults;
use IkesFastSiteSearch\Searching\WordPress\MarkedPage;
use IkesFastSiteSearch\Searching\WordPress\MatchingPassages;
use IkesFastSiteSearch\Searching\WordPress\SearchReplacement;
use IkesFastSiteSearch\Searching\WordPress\SiteEngine;
use IkesFastSiteSearch\Searching\WordPress\SiteLeftOut;
use IkesFastSiteSearch\Searching\WordPress\SiteMarks;
use IkesFastSiteSearch\Searching\WordPress\SiteSearch;
use IkesFastSiteSearch\Searching\WordPress\SiteTuning;
use IkesFastSiteSearch\Searching\WordPress\TablePressSearch;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use WeakMap;
use WP_Query;
use WP_Screen;
use wpdb;

/**
 * Answers searches from the index.
 */
final class SearchingModule {

	/** @var array{object, mixed, string, SiteSearch}|null Memoized request-local SiteSearch for the active index and tuning. */
	private ?array $cached_site = null;

	/** @var WeakMap<wpdb, Database> Reused per connection so capability probes (takes_long_ones, max_packet) run at most once per request. */
	private WeakMap $databases;

	/** How the page in the frame on the settings page is marked. Null on all other pages. */
	private ?Marks $framed = null;

	public function __construct(
		private readonly LanguageModule $language,
		private readonly IndexingModule $indexing,
	) {
		$this->databases = new WeakMap();
	}

	public function boot(): void {
		$tables = new TablePressSearch();

		$tables->boot();
		( new SearchReplacement( $this->site( ... ), $this->database( ... ), $tables, fn () => $this->posts_left_out( OptionTunings::rules() ), $this->indexing->has_membership_protection( ... ), $this->indexing->notice( ... ), $this->passages( ... ) ) )->boot();

		add_action( 'current_screen', $this->offer_notice( ... ) );
		add_action( 'rest_api_init', $this->draw_notice( ... ) );
		// Before WordPress decides whether there is an admin bar.
		add_action( 'template_redirect', $this->notice_frame( ... ), PHP_INT_MIN );
	}

	private function notice_frame(): void {
		// The name is FramedResults::NAME, but all other pages shouldn't load that class.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- FramedResults does that.
		$this->framed = isset( $_GET['ikes_fast_site_search_framed'] ) ? ( new FramedResults() )->marks( OptionMarks::current() ) : null;
	}

	private function passages( WP_Query $query, SearchedWords $words ): MatchingPassages {
		$marks      = $this->framed ?? OptionMarks::current();
		$no_passage = fn ( array $post_ids ): array => array( ...$this->indexing->members_only_among( $post_ids ), ...$this->indexing->with_hidden_parts_among( $post_ids ) );

		return new MatchingPassages( $query, $words, $marks->is_on ? new MarkedPage( $marks ) : null, $marks->passage, $no_passage, $this->indexing->may_hide_parts_of( ... ) );
	}

	/**
	 * Has the block with the corrected words in all editors that can use it.
	 */
	private function offer_notice( WP_Screen $screen ): void {
		if ( in_array( $screen->base, array( 'site-editor', 'post', 'widgets', 'customize' ), true ) ) {
			CorrectionNotice::register_example();
		}
	}

	/**
	 * An editor asks here for the picture of a block. In every other answer of the REST API the block stays empty.
	 */
	private function draw_notice(): void {
		if ( str_starts_with( (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ), '/wp/v2/block-renderer/' . CorrectionNotice::BLOCK ) ) {
			CorrectionNotice::register_example();
		}
	}

	private function database(): Database {
		$wpdb = $GLOBALS['wpdb'];

		return $this->databases[ $wpdb ] ??= new Database( $wpdb );
	}

	/**
	 * @return SiteSearch|null Null as long as the current site has no index.
	 */
	private function site(): ?SiteSearch {
		$index = $this->indexing->reader( retain_postings: false );

		if ( ! $index ) {
			return null;
		}

		// A search has to be read by the same rules as the posts were, also right after the site's language has changed.
		$analysis       = $this->language->analysis( $index->locale() );
		$saved_tuning   = get_option( OptionTunings::OPTION );
		$has_addon_hook = has_filter( 'ikes_fast_site_search_added_fields' );

		if (
			! $has_addon_hook
			&& $this->cached_site !== null
			&& $this->cached_site[0] === $index
			&& $this->cached_site[1] === $saved_tuning
			&& $this->cached_site[2] === $analysis->signature()
		) {
			return $this->cached_site[3];
		}

		$site = new SiteSearch( $index, new SearchPosts( $analysis, new IndexDictionary( $index ), new IndexOccurrences( $index ) ), $analysis, new SiteEngine( $this->tunings()->current(), $this->code_fields() ) );

		if ( ! $has_addon_hook ) {
			$this->cached_site = array( $index, $saved_tuning, $analysis->signature(), $site );
		}

		return $site;
	}

	private function tunings(): OptionTunings {
		return new OptionTunings( array_column( $this->indexing->added_fields(), 'usual_weight', 'name' ) );
	}

	/**
	 * @param list<Rule> $rules
	 */
	private function posts_left_out( array $rules, bool $has_single_posts = true ): PostsLeftOut {
		return new PostsLeftOut( $this->database(), $GLOBALS['wpdb'], $rules, current_datetime(), $has_single_posts );
	}

	/**
	 * What the owner of the current site has left out of its search.
	 */
	public function left_out(): LeftOut {
		return new SiteLeftOut( $this->posts_left_out( ... ) );
	}

	/**
	 * What the results of the current site show of a text, and how the searched words are marked in it.
	 */
	public function marks(): ResultMarks {
		return new SiteMarks();
	}

	/**
	 * @return list<string> The fields with product numbers.
	 */
	private function code_fields(): array {
		return array( Field::SKU, ...array_map( strval( ... ), array_keys( array_filter( array_column( $this->indexing->added_fields(), 'is_code', 'name' ) ) ) ) );
	}

	/**
	 * The settings of the current site's search.
	 */
	public function tuning(): SearchTuning {
		$tunings = $this->tunings();
		$ready   = null;
		$setup   = function () use ( &$ready ): array {
			if ( $ready !== null ) {
				return $ready;
			}

			try {
				$index = $this->indexing->reader();
				$types = $index?->post_types();
			} catch ( DatabaseError ) {
				// The index is damaged, or a copy of the site came without it. There will be a new one.
				$index = null;
				$types = array();
			}

			if ( ! $index ) {
				$ready = array( $this->language->analysis( $this->language->site_locale() ), null, null, array() );

				return $ready;
			}

			$analysis     = $this->language->analysis( $index->locale() );
			$dictionary   = new IndexDictionary( $index );
			$occurrences  = new IndexOccurrences( $index );
			$search_posts = new SearchPosts( $analysis, $dictionary, $occurrences );
			$ready        = array(
				$analysis,
				new PreviewSearch( $search_posts, new FindContenders( $search_posts ), $occurrences ),
				new CountPosts( $analysis, $dictionary, $occurrences ),
				$types,
			);

			return $ready;
		};

		return new SiteTuning(
			$tunings,
			fn () => $setup()[0],
			fn () => new TuneSearch( $tunings, $setup()[0]->tokenizer ),
			fn () => $setup()[1],
			fn () => $setup()[2],
			fn () => $setup()[3],
			$this->posts_left_out( ... ),
			$this->code_fields(),
		);
	}

	/**
	 * Leaves nothing behind on the current site.
	 */
	public function uninstall(): void {
		delete_option( OptionTunings::OPTION );
		delete_option( OptionMarks::OPTION );
		delete_post_meta_by_key( PostsLeftOut::SINGLE );
	}
}
