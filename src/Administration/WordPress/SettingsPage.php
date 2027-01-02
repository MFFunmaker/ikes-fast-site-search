<?php

namespace IkesFastSiteSearch\Administration\WordPress;

use Closure;

/**
 * The page under Settings. Its scripts and styles are on no other page.
 */
final readonly class SettingsPage {

	private const string SLUG = 'ikes-fast-site-search';

	/** Each one is about one part of the page, and only needs those before it. The last one starts the page. */
	private const array SCRIPTS = array( 'text', 'motion', 'tabs', 'ranking', 'slider', 'fields', 'picker', 'words', 'rules', 'colors', 'marks', 'status', 'preview', 'page' );

	/**
	 * @param string                  $file     The plugin's main file.
	 * @param Closure(): SiteSettings $settings Of the current site.
	 */
	public function __construct(
		private string $file,
		private Closure $settings,
	) {}

	public function boot(): void {
		add_action( 'admin_menu', $this->add_to_menu( ... ) );
		add_filter( 'plugin_action_links_' . plugin_basename( $this->file ), $this->add_link( ... ) );
	}

	/**
	 * @return array<string, string> The tabs in their order: what each one is in the address, and what it is called. The sections
	 *     in settings-page.php say which one they are on.
	 */
	private static function tabs(): array {
		return array(
			'ranking' => __( 'Ranking', 'ikes-fast-site-search' ),
			'content' => __( 'Content', 'ikes-fast-site-search' ),
			'site'    => __( 'On your site', 'ikes-fast-site-search' ),
		);
	}

	private static function address( ?string $tab = null ): string {
		return admin_url( 'options-general.php?page=' . self::SLUG . ( $tab === null ? '' : "&tab=$tab" ) );
	}

	private function add_to_menu(): void {
		$page = add_options_page( __( "Ike's Fast Site Search", 'ikes-fast-site-search' ), __( 'Fast Site Search', 'ikes-fast-site-search' ), 'manage_options', self::SLUG, $this->show( ... ) );

		if ( $page ) {
			add_action( "admin_print_styles-$page", $this->add_assets( ... ) );
		}
	}

	/**
	 * @param array<string> $links Under the plugin's name on the Plugins screen.
	 *
	 * @return array<string>
	 */
	private function add_link( array $links ): array {
		return current_user_can( 'manage_options' )
			? array( 'settings' => sprintf( '<a href="%s">%s</a>', esc_url( self::address() ), esc_html__( 'Settings', 'ikes-fast-site-search' ) ) ) + $links
			: $links;
	}

	private function add_assets(): void {
		$path = plugin_dir_path( $this->file ) . 'assets/settings';
		$url  = plugins_url( 'assets/settings', $this->file );
		$last = array( 'wp-api-fetch', 'wp-i18n' );

		wp_enqueue_style( self::SLUG, "$url/page.css", array(), (string) filemtime( "$path/page.css" ) );

		foreach ( self::SCRIPTS as $script ) {
			$handle = self::SLUG . "-$script";

			wp_enqueue_script( $handle, "$url/$script.js", $last, (string) filemtime( "$path/$script.js" ), array( 'in_footer' => true ) );
			wp_set_script_translations( $handle, 'ikes-fast-site-search' );
			$last = array( $handle );
		}
	}

	private function show(): void {
		$settings = ( $this->settings )()->all();
		$tabs     = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- It only says what to show.
		$asked   = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
		$tab     = isset( $tabs[ $asked ] ) ? $asked : array_key_first( $tabs );
		$encoded = wp_json_encode( $settings, JSON_HEX_TAG | JSON_HEX_AMP );

		wp_add_inline_script( self::SLUG . '-page', 'window.ikesFastSiteSearch.start = ' . ( is_string( $encoded ) ? $encoded : 'null' ) . ';', 'before' );

		require __DIR__ . '/settings-page.php';
	}
}
