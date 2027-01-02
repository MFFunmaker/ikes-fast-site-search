<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Searching\Domain\MarkLook;
use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\PassageUse;

/**
 * Keeps how words are marked in an option of its own: an array with "on", "look", "color", with "text" and "share" what the
 * settings page has measured in the theme, and with "passage" which results show the passage with the words.
 */
final readonly class OptionMarks {

	public const string OPTION = 'ikes_fast_site_search_marks';

	/**
	 * What is missing there or can't be read is as it was after installing.
	 */
	public static function current(): Marks {
		// WordPress loads it with all others, so it must be saved that way. For one that isn't there it would ask the database on each
		// page of results.
		$saved = isset( wp_load_alloptions()[ self::OPTION ] ) ? get_option( self::OPTION ) : null;
		$saved = is_array( $saved ) ? $saved : array();
		$text  = fn ( string $key ): ?string => is_string( $saved[ $key ] ?? null ) ? $saved[ $key ] : null;

		return new Marks(
			(bool) ( $saved['on'] ?? true ),
			MarkLook::tryFrom( $text( 'look' ) ?? '' ) ?? MarkLook::COLOR,
			$text( 'color' ),
			$text( 'text' ),
			is_numeric( $saved['share'] ?? null ) ? (int) $saved['share'] : null,
			PassageUse::tryFrom( $text( 'passage' ) ?? '' ) ?? PassageUse::AUTOMATIC
		);
	}
}
