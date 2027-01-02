<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;

/**
 * What people read of the HTML of a post, for a passage of it.
 */
final readonly class PlainText {

	/** So much of a text is read, in bytes of its HTML. That is a small book. */
	private const int LONGEST_READ = 300_000;

	/**
	 * @return string With single spaces, and a line break wherever a paragraph, a heading, an item of a list or the like ends. What
	 *     stands in a row of a table stays together, and so does a term with its explanation.
	 */
	public static function of( string $html ): string {
		if ( strlen( $html ) > self::LONGEST_READ ) {
			// Not in the middle of a word or a tag.
			$html = substr( $html, 0, self::LONGEST_READ );
			$html = substr( $html, 0, max( (int) strrpos( $html, ' ' ), (int) strrpos( $html, '<' ) ) );
		}

		$html = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', mb_scrub( $html ) );
		$html = strtr( InlineTags::taken_out( $html ), "\r\n\t\f\v", '     ' );
		$text = wp_strip_all_tags( (string) preg_replace( '~<(?=[a-z/!?])~i', "\n<", self::without_cells( $html ) ) );
		$text = MarkedPage::without_marks( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		// A text has thousands of single spaces, and they can stay.
		return trim( (string) preg_replace( array( '/[^\S\n ][^\S\n]*+| [^\S\n]++/u', '/ ?\n[\n ]*+/' ), array( ' ', "\n" ), $text ) );
	}

	/**
	 * With a space between two cells, and no paragraph where one begins or ends. "9mm" alone says little when "Caliber" stands in
	 * the cell before it.
	 */
	private static function without_cells( string $html ): string {
		$attributes = sprintf( InlineTags::ATTRIBUTES, '<>' );

		return preg_replace( "~(?:</(?:p|div)>\s*+)?+<(?:/?+(?:td|th|dd)|/dt)\b$attributes>(?:\s*+<(?:p|div)\b$attributes>)?+~i", ' ', $html ) ?? $html;
	}
}
