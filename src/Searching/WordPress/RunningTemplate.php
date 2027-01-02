<?php

namespace IkesFastSiteSearch\Searching\WordPress;

/**
 * How far WordPress is with the template of a page. Some templates don't make a page at all, and some plugins read the posts
 * before it begins.
 */
final class RunningTemplate {

	/** How many output buffers there are when the template begins. */
	private int $buffers;

	/**
	 * @param string $file The file that WordPress is about to load for the page.
	 */
	public function __construct( private readonly string $file ) {
		$this->buffers = ob_get_level();

		// WordPress 6.9 and newer may begin one right before the template.
		add_action(
			'wp_before_include_template',
			function (): void {
				$this->buffers = ob_get_level();
			},
			PHP_INT_MAX
		);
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
}
