<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use Error;
use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;
use Throwable;
use WP_Block_Patterns_Registry;
use WP_Block_Type_Registry;
use WP_Post;

/**
 * Prints posts as somebody sees them who is not logged in.
 *
 * Delegates WordPress environment isolation to WordPressSandbox and crash/repeat-offender tracking to PrintQuarantine,
 * focusing here on guarded block/shortcode execution and suppressing cross-post bleed.
 */
final class PostPrinter {

	/** The post that is printed at this moment, in whichever printer. */
	private static ?WP_Post $post = null;

	/** @var array<string, int> How often an error has come out of a pattern, by its ID or name. */
	private static array $unfinished = array();

	/** @var list<string> The blocks and shortcodes that run at this moment, each inside of the one before it. */
	private array $running = array();

	/** @var array<int, true> Which of them, by position, have shown another post. */
	private array $listing = array();

	/** @var Closure(): void Leaves the world of the post that is being printed. */
	private Closure $leave;

	private readonly WordPressSandbox $sandbox;

	private readonly PrintQuarantine $quarantine;

	/**
	 * @param list<string>    $types       The post types that the index has.
	 * @param RiskyWork       $work        Notes which posts are being printed.
	 * @param Closure(): void $after_death Is called when a post has ended PHP, as the last thing that this process does.
	 */
	public function __construct(
		private readonly PrintedNames $names,
		private readonly array $types,
		RiskyWork $work,
		private readonly Closure $after_death,
		?WordPressSandbox $sandbox = null,
	) {
		$this->sandbox    = $sandbox ?? new WordPressSandbox();
		$this->quarantine = new PrintQuarantine( $work );
	}

	/**
	 * Whether what happens at this moment is only done to print a post for the index.
	 */
	public static function is_printing(): bool {
		return self::$post !== null;
	}

	/**
	 * Makes this request one of nobody in particular.
	 */
	public static function forget_sender(): void {
		WordPressSandbox::forget_sender();
	}

	/**
	 * Frees cached posts, post meta, and terms without wiping alloptions when no external object cache is active.
	 */
	public static function flush_post_runtime_cache(): void {
		WordPressSandbox::flush_post_runtime_cache();
	}

	/**
	 * Whether a SQL statement is strictly read-only while printing a post.
	 */
	public static function is_read_only_sql( string $sql ): bool {
		return WordPressSandbox::is_read_only_sql( $sql );
	}

	/**
	 * @param array<int, array{cause: string, reason: string, is_final: bool}> $given_up Posts that have ended PHP, as RiskyWork has them.
	 *
	 * @return list<string> The names of blocks and shortcodes that are printed in no post any more.
	 */
	public static function dangerous( array $given_up ): array {
		return PrintQuarantine::dangerous( $given_up );
	}

	/**
	 * @param array<int, array{cause: string, reason: string, is_final: bool}> $given_up Posts that have ended PHP, as RiskyWork has them.
	 *
	 * @return array<int, string> Why they are not printed, for the owner of the site.
	 */
	public static function reasons( array $given_up ): array {
		return PrintQuarantine::reasons( $given_up );
	}

	/**
	 * Has to be called before some posts are read that may end PHP, and finish() after that.
	 *
	 * @param non-empty-array<int, bool> $posts      Whether each of them is printed, by post ID.
	 * @param bool                       $one_by_one Whether each may end PHP for a reason of its own.
	 */
	public function prepare( array $posts, bool $one_by_one ): void {
		$this->quarantine->prepare( $posts, $one_by_one );

		WordPressSandbox::flush_post_runtime_cache();

		// Without their custom fields. A post of a page builder can have megabytes in there, and few blocks ask for any.
		_prime_post_caches( array_keys( array_filter( $posts ) ), false, false );
	}

	/**
	 * Has to be called before each of these posts is read, and went_well() after that.
	 *
	 * @return bool Whether its text may be read at all.
	 */
	public function begin( int $post_id ): bool {
		if ( $this->quarantine->is_unreadable( $post_id ) ) {
			return false;
		}

		$this->quarantine->begin_post( $post_id );

		return true;
	}

	/**
	 * @param array<string, string>           $fields  HTML by field name.
	 * @param Closure(string): string|null    $visible Leaves out of the content what the post's page builder hides.
	 *
	 * @return array<string, string>|null The same, printed. Null when that is not possible with this post.
	 */
	public function print( int $post_id, array $fields, ?Closure $visible = null ): ?array {
		$post = $this->quarantine->is_quarantined( $post_id ) ? null : get_post( $post_id );

		if ( ! $post ) {
			return null;
		}

		$this->leave = $this->sandbox->remember(
			function (): void {
				self::$post    = null;
				$this->running = array();
				$this->listing = array();
			}
		);

		try {
			$this->enter( $post );

			$printed = array_map( fn ( string $html ) => (string) apply_filters( 'the_content', $html ), $fields ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.

			return $visible ? array_replace( $printed, array( Field::CONTENT => $visible( $printed[ Field::CONTENT ] ) ) ) : $printed;
		} catch ( Throwable $error ) {
			// Not one of its blocks or shortcodes, but what a plugin does with each of them.
			self::complain( 'A filter', $error );

			return null;
		} finally {
			( $this->leave )();
		}
	}

	/**
	 * Has to be called when somebody has worked with the text of a post, and PHP still runs.
	 */
	public function went_well(): void {
		$this->quarantine->went_well();
	}

	/**
	 * Has to be called after the last post, or when nobody wants the rest of them.
	 */
	public function finish(): void {
		$this->quarantine->finish();
	}

	/**
	 * Enters the sandbox for one post and wires block/shortcode execution guards and cross-post filters.
	 */
	private function enter( WP_Post $post ): void {
		self::$post = $post;
		$this->sandbox->enter( $post, $this->refuse( ... ) );

		add_filter( 'pre_do_shortcode_tag', $this->shortcode( ... ), PHP_INT_MAX, 4 );
		add_action( 'the_post', $this->note_listing( ... ) );
		add_filter( 'the_title', $this->without_others( ... ), PHP_INT_MAX, 2 );
		add_filter( 'get_the_excerpt', $this->without_others( ... ), PHP_INT_MAX, 2 );
		add_action( 'shutdown', $this->ended( ... ), PHP_INT_MIN, 0 );

		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( $type->is_dynamic() ) {
				$type->render_callback = $this->guarded( (string) $name, $type->render_callback );
			}
		}
	}

	/**
	 * What a shortcode gives instead of what WordPress would make of it.
	 *
	 * @param mixed                $given False, unless another plugin has something to give already.
	 * @param array<string>|string $attributes
	 * @param array<int, string>   $found What WordPress's regular expression has found.
	 */
	private function shortcode( mixed $given, string $name, array|string $attributes, array $found ): mixed {
		if ( $given !== false ) {
			return $given;
		}

		$content = $found[5] ?? null;
		$run     = function () use ( $name, $attributes, $content, $found ): mixed {
			$output = $found[1] . call_user_func( $GLOBALS['shortcode_tags'][ $name ], $attributes, $content, $name ) . $found[6];

			/** This filter is documented in wp-includes/shortcodes.php */
			return apply_filters( 'do_shortcode_tag', $output, $name, $attributes, $found ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		};

		// Its attributes are read as they are in posts that nothing has to be printed for. When it fails, it may be because it
		// keeps them from visitors.
		return $this->prints( $name, self::has_text( $content ) ) ? $this->run( $name, $run ) ?? ' ' : ' ' . PostText::shown_attributes( $found[3] ) . ' ';
	}

	/**
	 * What a block is printed with instead of its own function.
	 *
	 * @return Closure(mixed=, mixed=, mixed=): string|null Null for a block that is shown as it is stored.
	 */
	private function guarded( string $name, callable $callback ): ?Closure {
		if ( PrintedNames::is_stored( $name ) && ! $this->prints( $name ) ) {
			return null;
		}

		return function ( mixed $attributes = array(), mixed $content = '', mixed $block = null ) use ( $name, $callback ): string {
			// The patterns of WooCommerce are about its cart, and it has them in WP-CLI but not in WP-Cron.
			$is_of_a_shop = str_starts_with( (string) ( $attributes['slug'] ?? '' ), 'woocommerce/' );
			$is_a_pattern = $name === 'core/block' || $name === 'core/pattern';
			$run          = fn () => $is_a_pattern ? self::pattern( $callback, $attributes, $content, $block ) : call_user_func( $callback, $attributes, $content, $block );
			$text         = ! $is_of_a_shop && $this->prints( $name, self::has_text( $content ) ) ? $this->run( $name, $run ) : null;

			// Nobody knows whether visitors see what is stored in it.
			return $text ?? '';
		};
	}

	/**
	 * WordPress notes which patterns it is in the middle of, so that none shows itself. When an error comes out of one, that note
	 * stays, and all later posts would be without this pattern. So from then on WordPress gets it by another name.
	 *
	 * @param callable             $callback   WordPress's function.
	 * @param array<string, mixed> $attributes Of the block that shows the pattern.
	 */
	private static function pattern( callable $callback, array $attributes, mixed $content, mixed $block ): mixed {
		$name  = (string) ( $attributes['ref'] ?? $attributes['slug'] ?? '' );
		$times = self::$unfinished[ $name ] ?? 0;

		if ( $times && isset( $attributes['ref'] ) ) {
			// To WordPress "12.1" is the post 12.
			$attributes['ref'] = "$name.$times";
		} elseif ( $times ) {
			$attributes['slug'] = "$name.$times";
			register_block_pattern( $attributes['slug'], (array) WP_Block_Patterns_Registry::get_instance()->get_registered( $name ) );
		}

		try {
			return $callback( $attributes, $content, $block );
		} catch ( Throwable $error ) {
			self::$unfinished[ $name ] = $times + 1;
			throw $error;
		}
	}

	private function prints( string $name, bool $encloses = false ): bool {
		return ! $this->quarantine->is_dangerous( $name ) && $this->names->prints( $name, $encloses );
	}

	/**
	 * Runs the code of a block or shortcode.
	 *
	 * @param Closure(): mixed $code
	 *
	 * @return string|null What it prints, or null when it fails or only shows other posts.
	 */
	private function run( string $name, Closure $code ): ?string {
		$position                   = count( $this->running );
		$this->running[ $position ] = $name;
		$hooks                      = $GLOBALS['wp_current_filter'];
		$buffers                    = ob_get_level();
		$text                       = null;
		ob_start();

		try {
			$given = (string) $code();

			// It may have left some open.
			for ( $i = ob_get_level(); $i > $buffers + 1; $i-- ) {
				ob_end_flush();
			}

			$text = ( ob_get_level() > $buffers ? ob_get_contents() : '' ) . $given;
		} catch ( Throwable $error ) {
			self::complain( self::shown( $name ), $error );
		}

		WordPressSandbox::back_to_buffer( $buffers );
		$is_listing                   = isset( $this->listing[ $position ] );
		$this->running                = array_slice( $this->running, 0, $position );
		$this->listing                = array_filter( $this->listing, fn ( int $at ) => $at < $position, ARRAY_FILTER_USE_KEY );
		$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress doesn't leave its filters when an error comes through them.

		return $is_listing && ! $this->names->prints_other_posts( $name ) ? null : $text;
	}

	/**
	 * A block or shortcode goes through some posts. The index has them on their own, so their text is not that of this one.
	 */
	private function note_listing( mixed $post ): void {
		if ( $this->running && $this->is_another( $post ) ) {
			$this->listing[ array_key_last( $this->running ) ] = true;
		}
	}

	/**
	 * The title or excerpt of another post may stand next to text of this one, as in the layouts of page builders.
	 */
	private function without_others( mixed $text, mixed $post = null ): mixed {
		// Not empty, because many then show something like "no title" instead.
		return $this->running && $post && $this->is_another( get_post( $post ) ) && ! $this->names->prints_other_posts( end( $this->running ) ) ? ' ' : $text;
	}

	/**
	 * Whether it is a post that the index has on its own.
	 */
	private function is_another( mixed $post ): bool {
		return $post instanceof WP_Post && $post->ID !== self::$post?->ID && in_array( $post->post_type, $this->types, true );
	}

	/**
	 * Something has ended PHP while a post was printed. This is the first thing that WordPress does then.
	 */
	private function ended(): void {
		$post_id = (int) self::$post?->ID;
		$name    = (string) end( $this->running );
		$reason  = rtrim( strtok( self::fatal_error() ?? __( 'It stopped WordPress.', 'ikes-fast-site-search' ), "\n" ), '.' ) . '.';
		( $this->leave )();

		$this->quarantine->record_crash( $post_id, $name === '' ? $reason : self::shown( $name ) . ": $reason", $name );
		( $this->after_death )();
	}

	/**
	 * Ends what wants to send a mail, to ask another server, to go to another page or to show nothing but a message.
	 *
	 * @param array<mixed> $given What the filter gets.
	 */
	private function refuse( string $hook, array $given ): mixed {
		// Now it is WordPress that shows a message after a fatal error. Only die handlers pass through on fatal errors.
		if ( str_starts_with( $hook, 'wp_die_' ) && self::fatal_error() !== null ) {
			$this->ended();

			return apply_filters( $hook, ...$given ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's own.
		}

		// Not an exception: code that is prepared for one could keep a wrong answer, and show it to visitors later.
		throw new Error( "$hook doesn't work while a post is printed for the index." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- It is one of the known refused hook names.
	}

	/**
	 * @return string|null Its message, when one has ended PHP.
	 */
	private static function fatal_error(): ?string {
		$error = error_get_last();

		return $error && ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ? $error['message'] : null;
	}

	/**
	 * Tells developers, who have WP_DEBUG on, why a text is missing.
	 */
	private static function complain( string $what, Throwable $error ): void {
		try {
			wp_trigger_error( __CLASS__, sprintf( '%s in post %d: %s', $what, self::$post?->ID, $error->getMessage() ) );
		} catch ( Throwable ) {
			// Some code makes an error of each warning. The index has to go on nevertheless.
			return;
		}
	}

	private static function has_text( mixed $html ): bool {
		return trim( wp_strip_all_tags( (string) $html ) ) !== '';
	}

	/**
	 * The name as people know it.
	 */
	private static function shown( string $name ): string {
		return str_contains( $name, '/' ) ? $name : "[$name]";
	}
}
