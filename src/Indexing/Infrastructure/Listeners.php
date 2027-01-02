<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use ReflectionFunction;

/**
 * Finds out which plugins and themes have a say in something, by the hooks they listen to.
 */
final readonly class Listeners {

	/**
	 * @param string $hooks A regular expression for the names of the hooks.
	 *
	 * @return list<string> The names of their folders or files, sorted.
	 */
	public static function to( string $hooks ): array {
		$found = array();

		foreach ( $GLOBALS['wp_filter'] as $hook => $listeners ) {
			if ( ! preg_match( $hooks, (string) $hook ) ) {
				continue;
			}

			foreach ( array_merge( ...array_values( $listeners->callbacks ) ) as $listener ) {
				$function = $listener['function'];
				$file     = is_callable( $function ) ? wp_normalize_path( (string) ( new ReflectionFunction( Closure::fromCallable( $function ) ) )->getFileName() ) : '';

				// This plugin's own only puts the line with the corrected words above the results.
				if ( self::is_in( dirname( __DIR__, 2 ), $file ) ) {
					continue;
				}

				// WordPress's own hide nothing that PrintedNames doesn't notice. Only __return_empty_string() and the like can, and
				// they are in this file.
				if ( ! self::is_in( ABSPATH . WPINC, $file ) || str_ends_with( $file, '/functions.php' ) ) {
					$theme   = array_filter( array( get_stylesheet_directory(), get_template_directory() ), fn ( string $folder ) => self::is_in( $folder, $file ) );
					$found[] = $theme ? basename( reset( $theme ) ) : explode( '/', plugin_basename( $file ) )[0];
				}
			}
		}

		$found = array_values( array_unique( $found ) );
		sort( $found );

		return $found;
	}

	/**
	 * Some hosts have one WordPress for all sites, and each site only has links to it. PHP says where a file really is.
	 */
	private static function is_in( string $folder, string $file ): bool {
		foreach ( array( $folder, realpath( $folder ) ) as $place ) {
			if ( $place && str_starts_with( $file, trailingslashit( wp_normalize_path( $place ) ) ) ) {
				return true;
			}
		}

		return false;
	}
}
