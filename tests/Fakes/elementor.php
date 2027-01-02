<?php

/**
 * Elementor as far as the index asks it: it prints the parts of a page's layout that its hook lets through.
 */

namespace Elementor;

use RuntimeException;

final class Plugin {

	public static Plugin $instance;

	public object $frontend;

	public function __construct() {
		$this->frontend = new class() {
			private bool $is_excerpt = false;

			public function start_excerpt_flag( string $excerpt ): string {
				$this->is_excerpt = true;

				return $excerpt;
			}

			public function end_excerpt_flag( string $excerpt ): string {
				$this->is_excerpt = false;

				return $excerpt;
			}

			public function get_builder_content( int $post_id ): string {
				if ( ! $this->is_excerpt ) {
					throw new RuntimeException( 'Now it would write a file with styles.' );
				}

				$html = '';

				foreach ( (array) json_decode( (string) get_post_meta( $post_id, '_elementor_data', true ), true ) as $part ) {
					// First as a shortcode with this key, and then it runs those that have it.
					if ( $this->key() === $this->key() && apply_filters( 'elementor/frontend/container/should_render', true, $part ) ) {
						$html .= '<div><p>' . capital_P_dangit( wptexturize( $part['text'] ) ) . '</p></div>';
					}
				}

				// As a menu, or a list of other posts.
				return $html === '' ? '' : "$html<div><a href=\"/\">Basswood</a></div>";
			}

			/**
			 * It makes one with the first page that it shows.
			 */
			private function key(): string {
				$key = get_option( '_elementor_element_cache_unique_id' );

				if ( ! $key ) {
					$key = uniqid( '', true );
					update_option( '_elementor_element_cache_unique_id', $key );
				}

				return $key;
			}
		};
	}
}

Plugin::$instance = new Plugin();
