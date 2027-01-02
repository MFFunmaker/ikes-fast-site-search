<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Application\Contracts\ResultMarks;
use IkesFastSiteSearch\Searching\Domain\MarkLook;
use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\PassageUse;
use IkesFastSiteSearch\Searching\Infrastructure\OptionMarks;
use RuntimeException;

/**
 * What the results of the current site show of a text, and how the searched words are marked in it.
 */
final readonly class SiteMarks implements ResultMarks {

	public function current(): array {
		return OptionMarks::written( OptionMarks::current() );
	}

	public function save( array $choices ): void {
		$marks = new Marks( $choices['on'], MarkLook::from( $choices['look'] ), $choices['color'], PassageUse::from( $choices['passage'] ) );

		OptionMarks::save( $marks );

		// WordPress says the same when the database has refused to store something as when nothing was new.
		if ( OptionMarks::current() != $marks ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Two objects with the same in them.
			throw new RuntimeException( 'The database has not stored how words are marked' );
		}
	}

	public function styles(): array {
		$styles = array();

		foreach ( MarkLook::cases() as $look ) {
			// Any color will do to find out where it goes.
			$marks = new Marks( look: $look, color: '#010203' );

			$styles[ $look->value ] = array(
				'auto' => MarkStyle::css( new Marks( look: $look ) ),
				'own'  => str_replace( array( $marks->color, $marks->text ), array( '{color}', '{text}' ), MarkStyle::css( $marks ) ),
			);
		}

		return $styles;
	}

	public function page(): array {
		return array(
			'url'     => FramedResults::url(),
			'words'   => 's',
			'passage' => FramedResults::PASSAGE,
		);
	}
}
