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
	 * How much of the text's own color can be behind it, by its lightness. Nobody has seen the page yet. But a theme with a text in
	 * middle gray has hardly more contrast than it needs, and nothing of that may be taken. With these numbers no text that had
	 * 4.5 to 1 had less with them, in 10,000 pairs of colors.
	 */
	private const string STRENGTH = 'max(.48 - l,l - .78)';

	public static function css( Marks $marks ): string {
		$mark = 'mark.' . self::HTML_CLASS;
		$css  = "$mark{" . self::look( $marks ) . '}';

		if ( $marks->look === MarkLook::COLOR && $marks->color === null && $marks->share === null ) {
			// Older browsers don't know this and have a thin line under the word instead. So has a text that is too weak for a color.
			$css .= "@supports (color:oklch(from currentcolor l c h)){{$mark}{"
				. self::behind( 'oklch(from currentcolor l c h/min(.18,' . self::STRENGTH . '))' )
				. ';text-decoration-color:oklch(from currentcolor l c h/calc(1 - 16*' . self::STRENGTH . '))}}';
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
