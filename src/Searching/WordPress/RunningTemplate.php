<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use Throwable;

/**
 * How far WordPress is with the template of a page. Some templates don't make a page at all, and some plugins read the posts
 * before it begins.
 *
 * Whoever wants to change the page when it is finished has it held back here. WordPress 6.9 and newer can do that too. But any plugin
 * can turn it off there for all pages, as Elementor does, and then nobody learns of it. So this is a buffer of our own, inside of
 * WordPress's if there is one.
 */
final class RunningTemplate {

	/** How many output buffers there are when the template begins. */
	private int $buffers;

	/** Whether what is printed now comes to those who change the finished page. */
	private bool $is_held = false;

	/** How many there are with our own, when that is the last one. */
	private int $held_at = 0;

	/** @var list<Closure(string, bool): string> */
	private array $changes = array();

	/**
	 * @param string $file The file that WordPress is about to load for the page.
	 */
	public function __construct( public readonly string $file ) {
		$this->buffers = ob_get_level();

		// WordPress 6.9 and newer may begin one right before the template.
		add_action(
			'wp_before_include_template',
			function (): void {
				$this->hold();
				$this->buffers = ob_get_level();
			},
			PHP_INT_MAX
		);
	}

	/**
	 * Has somebody change the page when it is finished.
	 *
	 * @param Closure(string, bool): string $change Gets the page, and whether a browser takes it for one.
	 */
	public function when_finished( Closure $change ): void {
		$this->changes[] = $change;

		// Before WordPress 6.9 nobody says when the template begins. But this is the last moment before it.
		if ( ! function_exists( 'wp_start_template_enhancement_output_buffer' ) ) {
			$this->hold();
			$this->buffers = ob_get_level();
		}
	}

	/**
	 * Whether what is printed now will be changed. Otherwise it goes to the visitor as it is.
	 */
	public function is_held(): bool {
		return $this->is_held;
	}

	/**
	 * Whether all of it is made of blocks. Then they are rendered before the page begins.
	 */
	public static function is_of_blocks( string $file ): bool {
		return basename( $file ) === 'template-canvas.php';
	}

	/**
	 * Whether what a theme prints now comes into the page that people see.
	 */
	public function is_in_page(): bool {
		if ( did_action( 'wp_head' ) ) {
			return ! doing_action( 'wp_head' );
		}

		// A template without a head answers a script, mostly in JSON. But with Blade the head is made last, and what is made before is
		// held back in a buffer until then.
		return self::is_of_blocks( $this->file ) || ob_get_level() > $this->buffers;
	}

	private function hold(): void {
		if ( $this->changes && ! $this->is_held ) {
			// It can't be sent in parts, because a change may be about what comes before.
			$this->is_held = ob_start( $this->finish( ... ), 0, PHP_OUTPUT_HANDLER_STDFLAGS ^ PHP_OUTPUT_HANDLER_FLUSHABLE );
			$this->held_at = ob_get_level();

			// Other plugins end a buffer there that they have begun before ours. If ours were still open, they would take the page out of
			// ours instead, and PHP would throw away what we make of it.
			add_action( 'wp_footer', $this->let_go( ... ), PHP_INT_MIN );
			add_action( 'shutdown', $this->let_go( ... ), PHP_INT_MIN );
		}
	}

	private function let_go(): void {
		if ( $this->is_held && ob_get_level() === $this->held_at ) {
			ob_end_flush();
		}
	}

	/**
	 * @param int $phase Why PHP asks for it.
	 */
	private function finish( string $page, int $phase ): string {
		if ( $phase & PHP_OUTPUT_HANDLER_FINAL ) {
			$this->is_held = false;
		}

		// Somebody throws it away, most likely to show an error instead.
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			return $page;
		}

		// Some templates answer a script in JSON without saying so.
		$is_html = self::is_html() && ! preg_match( '~^\s*+[{\["]~', $page );

		foreach ( $this->changes as $change ) {
			try {
				$page = $change( $page, $is_html );
			} catch ( Throwable ) {
				// It is better without this change than without a page.
				continue;
			}
		}

		return $page;
	}

	/**
	 * Whether a browser takes what is sent for a page.
	 */
	private static function is_html(): bool {
		$type = (string) ini_get( 'default_mimetype' );

		foreach ( headers_list() as $header ) {
			if ( stripos( $header, 'content-type:' ) === 0 ) {
				$type = substr( $header, 13 );
				break;
			}
		}

		return preg_match( '~^\s*(?:text/html|application/xhtml\+xml)\s*(?:;|$)~i', $type ) === 1;
	}
}
