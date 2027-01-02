<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use IkesFastSiteSearch\Searching\Domain\MarkLook;
use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\PassageUse;

/**
 * Keeps how words are marked in an option of its own: an array with "on", "look", "color", and with "passage" which results show
 * the passage with the words.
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
			PassageUse::tryFrom( $text( 'passage' ) ?? '' ) ?? PassageUse::AUTOMATIC
		);
	}

	public static function save( Marks $marks ): void {
		update_option( self::OPTION, self::written( $marks ), true );
		// Somebody may have turned this off, and with the same value WordPress doesn't look at it.
		wp_set_option_autoload( self::OPTION, true );
	}

	/**
	 * @return array{on: bool, look: string, color: string, passage: string}
	 */
	public static function written( Marks $marks ): array {
		return array(
			'on'      => $marks->is_on,
			'look'    => $marks->look->value,
			'color'   => $marks->color ?? 'auto',
			'passage' => $marks->passage->value,
		);
	}
}
