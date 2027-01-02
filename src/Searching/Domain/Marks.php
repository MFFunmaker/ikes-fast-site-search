<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * What a result shows of the text, and whether and how the searched words are marked in it, as the owner of the site wants it.
 */
final readonly class Marks {

	private const string HEX = '/^#[0-9a-f]{6}$/i';

	/** The color behind or under the word, such as "#ffd54f". Null for the one that suits the theme's text. */
	public ?string $color;

	/** The word's own color on top of that: black or white, so that it can be read whatever the theme has there, also at night. */
	public ?string $text;

	/**
	 * @param string|null $color   What is no color in six digits counts as none.
	 * @param PassageUse  $passage Which results show the passage with the words, also when these are not marked.
	 */
	public function __construct(
		public bool $is_on = true,
		public MarkLook $look = MarkLook::COLOR,
		?string $color = null,
		public PassageUse $passage = PassageUse::AUTOMATIC,
	) {
		$this->color = $color !== null && preg_match( self::HEX, $color ) ? strtolower( $color ) : null;
		$this->text  = $this->color === null ? null : self::stronger_on( $this->color );
	}

	/**
	 * Black or white, whichever has more contrast to this color. That is always at least 4.5 to 1, which WCAG asks for.
	 */
	private static function stronger_on( string $color ): string {
		$light = 0.0;

		// How bright it is, as WCAG counts it.
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$value  = hexdec( substr( $color, 1 + 2 * $i, 2 ) ) / 255;
			$light += $weight * ( $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4 );
		}

		return ( $light + 0.05 ) / 0.05 >= 1.05 / ( $light + 0.05 ) ? '#000000' : '#ffffff';
	}
}
