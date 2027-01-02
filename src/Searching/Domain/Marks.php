<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * Whether and how the searched words are marked in the results, as the owner of the site wants it.
 */
final readonly class Marks {

	private const string HEX = '/^#[0-9a-f]{6}$/i';

	/** The color behind or under the word, such as "#ffd54f". Null for the one that the theme's text has there. */
	public ?string $color;

	/** The word's own color on top of that, or null when the theme's own is strong enough. */
	public ?string $text;

	/** How much of the text's color is behind the word, in percent. Null as long as nobody has measured how much the theme bears. */
	public ?int $share;

	/**
	 * @param string|null $color   What is no color in six digits counts as none.
	 * @param string|null $text    "inherit" when somebody has measured that the theme's own color can be read on it. Without that the word
	 *     gets black or white, and one of them can be read on every color.
	 * @param int|null    $share
	 * @param PassageUse  $passage Which results show the passage with the words, also when these are not marked.
	 */
	public function __construct(
		public bool $is_on = true,
		public MarkLook $look = MarkLook::COLOR,
		?string $color = null,
		?string $text = null,
		?int $share = null,
		public PassageUse $passage = PassageUse::AUTOMATIC,
	) {
		$this->color = self::hex( $color );
		$this->text  = $text === 'inherit' || $this->color === null ? null : self::hex( $text ) ?? self::stronger_on( $this->color );
		$this->share = $share === null ? null : max( 0, min( 100, $share ) );
	}

	private static function hex( ?string $color ): ?string {
		return $color !== null && preg_match( self::HEX, $color ) ? strtolower( $color ) : null;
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
