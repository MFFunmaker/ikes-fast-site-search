<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\PassageUse;

/**
 * The site's own page of results as the settings page shows it in a frame: always with marks, and with the passages that are
 * chosen there but not saved yet.
 *
 * The address counts only for the person whom the settings page gave it to, and only as long as he may change the settings. So
 * nobody else can open it, or be sent there by a link. They get an ordinary page of results.
 */
final class FramedResults {

	/** The parameter in the address. */
	public const string NAME = 'ikes_fast_site_search_framed';

	/** And the one that says which results show a passage. */
	public const string PASSAGE = 'ikes_fast_site_search_passage';

	/** What the theme shows of the results: "excerpts", "texts", or nothing. */
	private string $shown = '';

	public static function url(): string {
		return add_query_arg( self::NAME, wp_create_nonce( self::NAME ), home_url( '/' ) );
	}

	/**
	 * @param Marks $saved As visitors see them now.
	 *
	 * @return Marks|null As this page shows them, or null when it is an ordinary one.
	 */
	public function marks( Marks $saved ): ?Marks {
		if ( ! current_user_can( 'manage_options' ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET[ self::NAME ] ?? '' ) ), self::NAME ) ) {
			return null;
		}

		$this->boot();

		return new Marks( true, $saved->look, $saved->color, PassageUse::tryFrom( sanitize_key( wp_unslash( $_GET[ self::PASSAGE ] ?? '' ) ) ) ?? $saved->passage );
	}

	private function boot(): void {
		self::keep_out_of_caches();
		add_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX );
		// From the first byte on nothing in it can be used. Later it could already have taken the keyboard away from the settings.
		add_filter( 'language_attributes', fn ( mixed $attributes ): string => "$attributes inert" );

		// The settings page can't see why there are no marks: a theme may show whole texts of the results, or only their titles.
		add_filter( 'get_the_excerpt', fn ( mixed $excerpt ): mixed => $this->note( $excerpt, 'excerpts' ) );
		add_filter( 'the_content', fn ( mixed $content ): mixed => $this->note( $content, 'texts' ) );
		add_action( 'wp_footer', fn () => printf( '<meta name="%s" content="%s">', esc_attr( self::NAME ), esc_attr( $this->shown ) ) );
	}

	/**
	 * WordPress also asks for the text to make an excerpt of it, so an excerpt counts more.
	 */
	private function note( mixed $text, string $what ): mixed {
		if ( in_the_loop() && $this->shown !== 'excerpts' ) {
			$this->shown = $what;
		}

		return $text;
	}

	private static function keep_out_of_caches(): void {
		nocache_headers();

		// Nearly all plugins that cache pages look at this one.
		defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache public API hook.
		do_action( 'litespeed_control_set_nocache', 'Fast Site Search settings' );

		if ( function_exists( 'batcache_cancel' ) ) {
			batcache_cancel();
		}
	}
}
