<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Infrastructure\ChangeNotes;
use IkesFastSiteSearch\Indexing\Infrastructure\PostPrinter;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use WP_Post;

/**
 * Has posts read again when something changes that they show but don't contain: a pattern, a table of TablePress, or a saved template of
 * Elementor.
 *
 * To find these posts, somebody has to go through the text of all posts, so that is done in the background.
 */
final readonly class SharedTextWatcher {

	/** So many of them are looked for one by one. When more wait, as after an import, one look for all is less work. */
	private const int ONE_BY_ONE = 10;

	/** Explicit cron payload instructing find() to retry previously quarantined unprinted posts. */
	private const string RETRY_UNPRINTED = 'unprinted';

	/**
	 * @param Closure(): ChangeNotes $notes For the current site.
	 */
	public function __construct(
		private Closure $notes,
		private Worker $worker,
	) {}

	public function boot(): void {
		add_action( 'save_post_wp_block', $this->pattern_changed( ... ), 10, 2 );
		add_action( 'deleted_post', $this->pattern_changed( ... ), 10, 2 );
		// The patterns of a theme are in its files.
		add_action( 'switch_theme', fn () => self::find_later( array( '<!-- wp:pattern ' ) ) );

		foreach ( array( 'elementor_library', 'elementor_component' ) as $type ) {
			add_action( "save_post_$type", $this->template_changed( ... ) );
		}

		foreach ( array( 'saved_table', 'added_table', 'copied_table', 'deleted_table', 'changed_table_id' ) as $event ) {
			add_action( "tablepress_event_$event", $this->tables_changed( ... ), 10, 2 );
		}

		// Otherwise TablePress has no shortcode in WP-Cron, and there posts are printed.
		add_filter( 'tablepress_exit_early', fn ( mixed $exits ) => $exits && ! wp_doing_cron() );

		add_action( Worker::FIND, $this->find( ... ), 10, 2 );
	}

	/**
	 * How many changes wait for somebody to find the posts that show them.
	 */
	public static function waiting(): int {
		return array_sum( array_map( count( ... ), array_column( _get_cron_array(), Worker::FIND ) ) );
	}

	/**
	 * Schedules a background retry of posts that previously crashed PHP while printing (for example after a plugin or theme update).
	 */
	public static function retry_unprinted_later(): void {
		wp_schedule_single_event( time(), Worker::FIND, array( self::RETRY_UNPRINTED ) );
	}

	/**
	 * Has the posts read again that have one of these texts.
	 *
	 * @param list<string> $texts
	 * @param list<string> $of_all One of these is in every post that shows anything of the same kind.
	 */
	public static function find_later( array $texts, array $of_all = array() ): void {
		// Something that saves itself whenever it is printed would be printed for ever.
		if ( PostPrinter::is_printing() ) {
			return;
		}

		if ( $of_all && self::waiting() >= self::ONE_BY_ONE ) {
			self::unschedule_individual_finds( $of_all );
			$texts = $of_all;
		}

		// WordPress leaves out an event that waits already.
		wp_schedule_single_event( time(), Worker::FIND, array( $texts ) );
	}

	/**
	 * Removes queued individual pattern or table scans when coalescing to a single broad scan so we do not run both.
	 *
	 * @param list<string> $of_all
	 */
	private static function unschedule_individual_finds( array $of_all ): void {
		$cron = _get_cron_array();

		if ( ! is_array( $cron ) ) {
			return;
		}

		$is_pattern = in_array( '<!-- wp:block ', $of_all, true );
		$is_table   = in_array( '<!-- wp:tablepress/', $of_all, true );

		foreach ( $cron as $time => $hooks ) {
			if ( ! is_array( $hooks ) || empty( $hooks[ Worker::FIND ] ) ) {
				continue;
			}

			foreach ( $hooks[ Worker::FIND ] as $event ) {
				$args  = $event['args'] ?? array();
				$items = $args[0] ?? null;

				if ( ! is_array( $items ) || $items === array() || $items === $of_all ) {
					continue;
				}

				$first = (string) ( $items[0] ?? '' );

				if ( ( $is_pattern && str_starts_with( $first, '"ref":' ) ) || ( $is_table && str_starts_with( $first, 'id=' ) ) ) {
					wp_unschedule_event( (int) $time, Worker::FIND, $args );
				}
			}
		}
	}

	private function pattern_changed( int $post_id, ?WP_Post $post = null ): void {
		if ( $post?->post_type === 'wp_block' ) {
			self::find_later( ChangeNotes::of_pattern( $post_id ), array( '<!-- wp:block ' ) );
		}
	}

	private function template_changed( int $post_id ): void {
		if ( ! PostPrinter::is_printing() ) {
			wp_schedule_single_event( time(), Worker::FIND, array( $post_id ) );
		}
	}

	private function tables_changed( string ...$table_ids ): void {
		$shortcode = apply_filters( 'tablepress_table_shortcode', 'table' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- With this one of TablePress a site gives it another name.

		foreach ( $table_ids as $id ) {
			// With line breaks, or with the quotes of a text that somebody has copied, it works as well. What only begins like this
			// number is read again for nothing.
			$texts = array( "id=$id", "id = $id", "id=\"$id\"", "id = \"$id\"", "id='$id'", "id=“{$id}”", "id=”{$id}", "\"id\":\"$id\"" );
			self::find_later( $texts, array( "[$shortcode", '<!-- wp:tablepress/' ) );
		}
	}

	/**
	 * @param list<string>|string|int $texts What the posts have in their text. Or RETRY_UNPRINTED (or nothing, as it once was) after a
	 *     plugin or theme has changed. Or the template that they show.
	 * @param mixed                   $known When another process has begun to print such posts again: what it was looking for.
	 */
	private function find( array|string|int $texts, mixed $known = null ): void {
		$failure  = '';
		$is_retry = $texts === self::RETRY_UNPRINTED || $texts === array();
		$event    = $is_retry ? array( self::RETRY_UNPRINTED, $known ) : array( $texts, 'killed' );

		try {
			$notes = ( $this->notes )();

			if ( $is_retry ) {
				// Once these posts are printed again, nobody knows any more what the others have to be looked through for.
				$of_these = $notes->texts_of_unprinted();
				$texts    = array_values( array_unique( array_merge( (array) $known, $of_these ?? array() ) ) );
				$event    = array( self::RETRY_UNPRINTED, $texts );
			}

			if ( $texts || isset( $of_these ) ) {
				// Some servers kill a process without a word, and the event that has started it is gone by then.
				wp_schedule_single_event( time() + Worker::KILLED, Worker::FIND, $event );

				if ( $is_retry ) {
					$notes->retry_unprinted();
				}

				is_int( $texts ) ? $notes->with_template( $texts ) : $notes->with_text( $texts );
			}
		} catch ( DatabaseError $error ) {
			$failure = $error->getMessage();
		}

		// On a large site this has taken seconds. With each event WordPress writes the list of all, as it was when it read it.
		// So without a new look at it, those that somebody has added since then would be lost, such as a post for tomorrow.
		$this->worker->free_memory();
		wp_clear_scheduled_hook( Worker::FIND, $event );

		if ( $failure !== '' ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, Worker::FIND, $is_retry ? $event : array( $texts ) );
			wp_trigger_error( __CLASS__, $failure, E_USER_WARNING );
		} elseif ( self::waiting() ) {
			// So that a post is printed once, and not again for each of them.
			$this->worker->continue_later();
		} else {
			$this->worker->work();
		}
	}
}
