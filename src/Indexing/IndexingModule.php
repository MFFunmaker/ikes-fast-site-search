<?php

namespace IkesFastSiteSearch\Indexing;

use Closure;
use IkesFastSiteSearch\Indexing\Application\CheckIndex;
use IkesFastSiteSearch\Indexing\Application\Contracts\AddedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Indexing\Application\DescribeIndex;
use IkesFastSiteSearch\Indexing\Application\IndexChanges;
use IkesFastSiteSearch\Indexing\Application\KeepIndex;
use IkesFastSiteSearch\Indexing\Application\RebuildIndex;
use IkesFastSiteSearch\Indexing\Application\SelectContent;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\IndexStates;
use IkesFastSiteSearch\Indexing\Domain\Storage;
use IkesFastSiteSearch\Indexing\Infrastructure\AddedFields;
use IkesFastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use IkesFastSiteSearch\Indexing\Infrastructure\HiddenBlocks;
use IkesFastSiteSearch\Indexing\Infrastructure\MembersOnly;
use IkesFastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use IkesFastSiteSearch\Indexing\Infrastructure\OptionSelections;
use IkesFastSiteSearch\Indexing\Infrastructure\PageBuilders;
use IkesFastSiteSearch\Indexing\Infrastructure\PrintedNames;
use IkesFastSiteSearch\Indexing\Infrastructure\Tables;
use IkesFastSiteSearch\Indexing\Infrastructure\WordPressCorpus;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbIndexReader;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use IkesFastSiteSearch\Indexing\WordPress\ChangeWatcher;
use IkesFastSiteSearch\Indexing\WordPress\IndexCommand;
use IkesFastSiteSearch\Indexing\WordPress\RuleWatcher;
use IkesFastSiteSearch\Indexing\WordPress\SharedTextWatcher;
use IkesFastSiteSearch\Indexing\WordPress\SiteIndex;
use IkesFastSiteSearch\Indexing\WordPress\Worker;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Language\Domain\Tokenizer;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;
use Throwable;
use WeakMap;
use WP_Post;
use wpdb;

/**
 * Keeps an index of the posts that every visitor may read.
 *
 * Services are made when they are needed and for the site that is current then, because a request may switch between the
 * sites of a network.
 */
final class IndexingModule {

	private const string LOCK_OPTION = 'ikes_fast_site_search_lock';

	/** What hosts, WordPress and the settings page write into the address that starts WP-Cron. */
	private const array STARTS_WP_CRON = array( 'doing_wp_cron', 'server_triggered_cronjob', Worker::WORK );

	/** @var array<string, Lock> By site. Whoever writes to an index has to hold the same one as the worker. */
	private array $locks = array();

	/** @var array<string, WpdbIndexReader> The last ones of this request, by what they read. */
	private array $readers = array();

	/** @var array<string, int> By the prefix of a site's tables: the number of the index that was last read. */
	private array $read = array();

	/** @var WeakMap<wpdb, Database> One write wrapper per connection so locks and transactions share transaction state. */
	private WeakMap $write_databases;

	/** Whether this request carried cookies, auth headers, an active session, or a logged-in user before boot(). */
	private bool $had_credentials_at_boot = false;

	/** Whether the address of this request had more in it than what starts WP-Cron. */
	private bool $was_asked_for_more = false;

	public function __construct(
		private readonly LanguageModule $language,
	) {
		$this->write_databases = new WeakMap();
	}

	public function boot(): void {
		$this->had_credentials_at_boot = self::request_has_credentials();
		$this->was_asked_for_more      = $_POST !== array() || (bool) array_diff_key( $_GET, array_flip( self::STARTS_WP_CRON ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Only checks whether unexpected request parameters are present.
		$worker                        = $this->worker();

		$worker->boot();
		( new ChangeWatcher( $this->notes( ... ), $worker, $this->has_membership_protection( ... ) ) )->boot();
		( new SharedTextWatcher( $this->notes( ... ), $worker ) )->boot();

		$is_cli = defined( 'WP_CLI' ) && \WP_CLI;

		// Nobody changes who may read posts on a visitor's page, so there this does nothing. Elsewhere it begins as soon as
		// all membership plugins are there.
		add_action(
			is_admin() || $is_cli ? 'after_setup_theme' : 'rest_api_init',
			function () use ( $worker ): void {
				$rules = MembersOnly::rules();

				if ( $rules ) {
					( new RuleWatcher( $rules, $worker ) )->boot();
				}
			},
			PHP_INT_MAX
		);

		// When a site is deleted from a network, WordPress drops the tables that it finds here.
		add_filter( 'wpmu_drop_tables', fn ( array $tables, int $site_id ) => array( ...$tables, ...Tables::all( $this->read_database(), $GLOBALS['wpdb']->get_blog_prefix( $site_id ) ) ), 10, 2 );

		if ( $is_cli ) {
			\WP_CLI::add_command( 'ikes-fast-site-search', new IndexCommand( $this->describe_index( ... ), $worker ) );
		}
	}

	/**
	 * What other contexts read the current site's index with, or null as long as there is none.
	 *
	 * @param bool $retain_postings Keep loaded posting blobs in memory across repeated rankings (for previews).
	 */
	public function reader( bool $retain_postings = true ): ?IndexReader {
		$db     = $this->read_database();
		$states = new OptionIndexStates( $db, $GLOBALS['wpdb']->options );

		try {
			return $this->reader_of( $states->current()->searchable(), $db, $retain_postings );
		} catch ( DatabaseError ) {
			// The tables are gone when there is a new index, but an object cache has not heard of it.
			return $this->reader_of( $states->latest()->searchable(), $db, $retain_postings );
		}
	}

	private function reader_of( ?Generation $live, Database $db, bool $retain_postings ): ?IndexReader {
		if ( ! $live || ! $this->matches_analysis( $live->blueprint ) ) {
			return null;
		}

		$this->read[ $GLOBALS['wpdb']->prefix ] = $live->number;

		$reader = new WpdbIndexReader( $db, new Tables( $db, $GLOBALS['wpdb']->prefix, $live->number ), $live->blueprint, $retain_postings );
		// This asks the database, so a reader that has read something before is used again only as long as the index is the same.
		$key = $reader->revision() . ':' . $live->blueprint->analysis . ':' . ( $retain_postings ? '1' : '0' );

		if ( ! isset( $this->readers[ $key ] ) ) {
			$this->readers = array( $key => $reader ) + array_slice( $this->readers, 0, 3, true );
		}

		return $this->readers[ $key ];
	}

	/**
	 * @return list<string> The post types that can be searched, also those that the owner has left out. Asks the database nothing.
	 */
	public function searchable_types(): array {
		return WordPressCorpus::searchable_types();
	}

	/**
	 * @return list<AddedField> The fields that other plugins add to posts.
	 */
	public function added_fields(): array {
		return AddedFields::all();
	}

	/**
	 * Whether any known membership plugin or custom members-only filter is active on this site.
	 */
	public function has_membership_protection(): bool {
		return MembersOnly::is_active();
	}

	/**
	 * Asks the membership plugins themselves, because the index may not have heard of a new rule yet.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Those of them that only members may read, or all of them when nobody can tell.
	 */
	public function members_only_among( array $post_ids ): array {
		if ( MembersOnly::unknown_here() ) {
			return $post_ids;
		}

		if ( ! MembersOnly::is_active() ) {
			return array();
		}

		try {
			return ( new MembersOnly( $this->database(), $GLOBALS['wpdb'] ) )->among( $post_ids );
		} catch ( DatabaseError ) {
			return $post_ids;
		}
	}

	/**
	 * Whether a part of a post may be kept from some visitors that WordPress still puts into its excerpts.
	 */
	public function may_hide_parts_of( WP_Post $post ): bool {
		return HiddenBlocks::may_surround_text_in( $post->post_content );
	}

	/**
	 * Elementor lets WordPress make excerpts from a text that has all parts of its layout, also those that only some people see.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return list<int> Those of them of which an excerpt may show such a part, or all of them when nobody can tell.
	 */
	public function with_hidden_parts_among( array $post_ids ): array {
		try {
			return ( new PageBuilders( $this->read_database(), $GLOBALS['wpdb'], PageBuilders::hiders() ) )->shown_in_excerpts_among( $post_ids );
		} catch ( DatabaseError ) {
			return $post_ids;
		}
	}

	/**
	 * Has somebody look soon whether the current site needs another index, because its code has changed, and whether others
	 * may read its posts than before. Otherwise that happens every hour.
	 *
	 * This does nothing but ask for events. After an update of this very plugin, the request has its old classes, and any
	 * other one would come from the new files.
	 */
	public function look_soon(): void {
		$this->worker()->continue_later();
		$this->worker()->compare_later_for_sure();
		// What ended PHP may be repaired now.
		SharedTextWatcher::retry_unprinted_later();
	}

	/**
	 * Has a new index made if this is what a search failed for. Until then WordPress answers.
	 */
	public function notice( Throwable $error ): void {
		if ( ! $error instanceof DamagedIndex ) {
			return;
		}

		try {
			$live = $this->states()->latest()->live();
		} catch ( DatabaseError ) {
			// Whoever searches gets an answer of WordPress all the same, and the next search notices it again.
			return;
		}

		// The search may still have read the one before, and another process has replaced that in the meantime.
		if ( $live && $live->number === ( $this->read[ $GLOBALS['wpdb']->prefix ] ?? 0 ) ) {
			$this->worker()->replace_damaged_later( $live->number );
		}
	}

	/**
	 * What the owner of the current site looks after its index with.
	 */
	public function management(): IndexManagement {
		$selections = new OptionSelections();

		return new SiteIndex( $this->describe_index( ... ), $this->reader( ... ), $selections, new SelectContent( $selections ), $this->worker() );
	}

	/**
	 * Prepares the current site for a time in which nobody watches its posts change.
	 */
	public function stop(): void {
		$this->worker()->stop( $this->states( ... ) );
	}

	/**
	 * Leaves nothing behind on the current site.
	 */
	public function uninstall(): void {
		$this->worker()->unschedule();
		$this->printing()->forget();
		Tables::drop_all( $this->database(), $GLOBALS['wpdb']->prefix );
		array_map( delete_option( ... ), array( OptionIndexStates::OPTION, OptionSelections::OPTION, Worker::CHECKED_OPTION, Worker::UNCOMPARED_OPTION, self::LOCK_OPTION ) );
	}

	private function worker(): Worker {
		return new Worker(
			fn () => $this->lock(),
			fn () => $this->wanted( $this->printed_names() ),
			fn () => new KeepIndex( $this->states(), $this->storage( $this->is_for_visitors() ? fn () => $this->worker()->recover_after_crash() : null ), $this->tokenizer( ... ), 500, Worker::seconds_at_once(), Worker::memory_left() ),
			fn () => new CheckIndex( $this->states(), $this->storage() ),
			fn () => new RebuildIndex( $this->states(), $this->storage() ),
			$this->index_changes( ... ),
			fn ( int $after ) => $this->notes()->opened_and_protected( $after, new MembersOnly( $this->database(), $GLOBALS['wpdb'] ), array_filter( $this->states()->latest()->kept(), $this->storage()->has( ... ) ) ),
		);
	}

	/**
	 * What the current site's index has to be like now.
	 *
	 * @param list<string> $printed What decides which blocks and shortcodes are printed.
	 */
	private function wanted( array $printed ): Blueprint {
		$locale = $this->language->site_locale();
		$corpus = new WordPressCorpus( ( new OptionSelections() )->current(), $printed );

		return new Blueprint( Tables::LAYOUT, $locale, $this->language->analysis( $locale )->signature(), $corpus->current() );
	}

	private function describe_index(): DescribeIndex {
		$db = $this->read_database();

		return new DescribeIndex(
			new OptionIndexStates( $db, $GLOBALS['wpdb']->options ),
			new WpdbStorage( $db, $GLOBALS['wpdb'], $this->lock(), $this->stemmer( ... ) ),
			SharedTextWatcher::waiting(),
			( new WordPressCorpus( ( new OptionSelections() )->current() ) )->current(),
			fn ( Generation $generation ) => $this->matches_analysis( $generation->blueprint ),
		);
	}

	/**
	 * Null while the index is not what it has to be, for example because an add-on is off for a moment. That one may know what
	 * has to stay out of the index, so changed posts wait for the background then. Blocks and shortcodes are printed there in
	 * any case, so it doesn't matter which of them this process has.
	 */
	private function index_changes(): ?IndexChanges {
		$live = $this->states()->latest()->searchable();

		if ( ! $live || ! $live->blueprint->equals( $this->wanted( PrintedNames::known( $live->blueprint->corpus->influences ) ) ) ) {
			return null;
		}

		return new IndexChanges( $this->storage()->changes( $live ), $this->storage()->documents( $live ), $this->storage()->index( $live ), $this->tokenizer( $live->blueprint->locale ) );
	}

	/**
	 * Whether this process sees posts as visitors do. Plugins may show more to somebody who is logged in, and in the admin
	 * they may not even have their blocks and shortcodes. With ALTERNATE_WP_CRON the request of a visitor does the work, and
	 * if it has cookies, plugins may have unlocked something for it long before a post is printed.
	 */
	private function is_for_visitors(): bool {
		return ! $this->had_credentials_at_boot
			&& ! is_admin()
			&& ! is_user_logged_in()
			&& ! isset( $_SERVER['HTTP_COOKIE'] )
			&& ! isset( $_SERVER['HTTP_AUTHORIZATION'] )
			&& ! isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
	}

	/**
	 * Captures at boot, before forget_sender() can strip superglobals, whether any earlier plugin could have observed
	 * HTTP cookie/authorization headers, a client certificate, an active PHP session, or an already-authenticated user.
	 */
	private static function request_has_credentials(): bool {
		foreach ( array( 'HTTP_COOKIE', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $header ) {
			if ( isset( $_SERVER[ $header ] ) && $_SERVER[ $header ] !== '' ) {
				return true;
			}
		}

		if ( isset( $_SERVER['SSL_CLIENT_VERIFY'] ) && ! in_array( strtoupper( (string) $_SERVER['SSL_CLIENT_VERIFY'] ), array( '', 'NONE' ), true ) ) {
			return true;
		}

		if ( session_status() === PHP_SESSION_ACTIVE ) {
			return true;
		}

		return isset( $GLOBALS['current_user'] ) && $GLOBALS['current_user'] instanceof \WP_User && $GLOBALS['current_user']->ID > 0;
	}

	/**
	 * Some plugins leave shortcodes out when something else is in the address, and anybody can write that into the address of
	 * WP-Cron. So such a request goes by what is known already, or each of them could have the whole index made anew.
	 *
	 * @return list<string> What decides which blocks and shortcodes are printed, as influences on the index.
	 */
	private function printed_names(): array {
		$state   = $this->states()->latest();
		$known   = PrintedNames::known( ( $state->next() ?? $state->live() )?->blueprint->corpus->influences ?? array() );
		$channel = defined( 'WP_CLI' ) && \WP_CLI ? 'cli' : 'cron';

		return $known && ( $this->was_asked_for_more || ! $this->is_for_visitors() ) ? $known : ( new PrintedNames() )->influences( $known, $channel );
	}

	private function matches_analysis( Blueprint $blueprint ): bool {
		return $blueprint->analysis === $this->language->analysis( $blueprint->locale )->signature();
	}

	private function tokenizer( string $locale ): Tokenizer {
		return $this->language->analysis( $locale )->tokenizer;
	}

	private function stemmer( string $locale ): Stemmer {
		return $this->language->analysis( $locale )->stemmer;
	}

	private function read_database(): Database {
		return new Database( $GLOBALS['wpdb'] );
	}

	private function database(): Database {
		$wpdb = $GLOBALS['wpdb'];

		return $this->write_databases[ $wpdb ] ??= Database::for_writing( $wpdb );
	}

	private function lock(): Lock {
		$options = $GLOBALS['wpdb']->options;

		return $this->locks[ $options ] ??= new Lock( $this->database(), $options, self::LOCK_OPTION );
	}

	private function states(): IndexStates {
		return new OptionIndexStates( $this->database(), $GLOBALS['wpdb']->options );
	}

	/**
	 * @param Closure(): void|null $after_death What to do when a post has ended PHP while it was printed. Null if none is.
	 */
	private function storage( ?Closure $after_death = null ): Storage {
		return new WpdbStorage( $this->database(), $GLOBALS['wpdb'], $this->lock(), $this->stemmer( ... ), $after_death );
	}

	private function notes(): ChangeNotes {
		return new ChangeNotes( $this->database(), $GLOBALS['wpdb'], $this->states(), $this->printing() );
	}

	private function printing(): RiskyWork {
		return WpdbStorage::printing( $this->database(), $GLOBALS['wpdb'] );
	}
}
