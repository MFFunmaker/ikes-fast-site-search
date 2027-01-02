<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Domain\MarkLook;
use IkesFastSiteSearch\Searching\Domain\Marks;

/**
 * The few lines of CSS for marked words.
 */
final readonly class MarkStyle {

	public const string HTML_CLASS = 'ikes-fast-site-search-mark';

	/**
	 * How light the gray behind a word is, by how light the word itself is ("y"): light behind dark text, and dark behind light text.
	 * It is solid, because nobody has seen the page yet. So it doesn't matter what the theme has there.
	 */
	private const string GRAY = 'max(min(.045,.2183*y - .0391),min(.65,(.25 - y)*1e9))';

	/**
	 * How much of its light the word keeps. One that is not dark enough for the light gray gets a little darker. With these numbers a
	 * word has 4.5 to 1 or more, in each of the 16.7 million colors that a text can have.
	 */
	private const string KEPT = 'min(1,max(.1028/y,(y - .25)*1e9))';

	public static function css( Marks $marks ): string {
		$mark = 'mark.' . self::HTML_CLASS;
		$css  = "$mark{" . self::look( $marks ) . '}';

		if ( $marks->look === MarkLook::COLOR && $marks->color === null && $marks->share === null ) {
			// Older browsers don't know this and have a thin line under the word instead. In "color" Chromium would miss it when the
			// color of the text changes, as that of a link does under the pointer.
			$css .= "@supports (color:color(from currentcolor xyz-d65 x y z)){{$mark}{text-decoration-line:none;"
				. sprintf( '-webkit-text-fill-color:color(from currentcolor xyz-d65 calc(x*%1$s) calc(y*%1$s) calc(z*%1$s)/1);', self::KEPT )
				. self::behind( sprintf( 'color(from currentcolor xyz-d65 calc(.9505*%1$s) %1$s calc(1.0888*%1$s)/1)', self::GRAY ) ) . '}}';
		}

		// Who has chosen colors for all pages gets those for a marked word.
		return $css . "@media (forced-colors:active){{$mark}{background:Mark;color:MarkText}}";
	}

	private static function look( Marks $marks ): string {
		$color = $marks->color;

		return match ( true ) {
			$marks->look === MarkLook::BOLD => 'font-weight:700;color:inherit;background:none;padding:0',
			$marks->look === MarkLook::LINE => 'font-weight:600;color:inherit;background:none;padding:0;' . self::line( '2px', $color ?? 'currentcolor' ),
			$color !== null                 => 'font-weight:600;color:' . ( $marks->text ?? 'inherit' ) . ';' . self::behind( $color ),
			$marks->share !== null          => 'font-weight:600;color:inherit;' . self::behind( "color-mix(in srgb,currentcolor $marks->share%,transparent)" ),
			default                         => 'font-weight:600;color:inherit;background:none;padding:0;' . self::line( '1px', 'currentcolor' ),
		};
	}

	private static function line( string $thickness, string $color ): string {
		return "text-decoration-line:underline;text-decoration-thickness:$thickness;text-decoration-color:$color;text-underline-offset:.2em";
	}

	/**
	 * A little wider than the word, without moving the words next to it.
	 */
	private static function behind( string $color ): string {
		return "background:$color;padding:0 .12em;margin:0 -.12em;border-radius:.12em;-webkit-box-decoration-break:clone;box-decoration-break:clone";
	}
}
