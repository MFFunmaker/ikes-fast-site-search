<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;

/**
 * Marks words in a page whose theme takes all tags out of its texts, or shows them as text.
 *
 * Until the page is finished, two characters that nobody sees stand around each word. Only then they become tags. What a theme
 * has put into an attribute, a script or the like only loses them, and so does what it has cut in the middle. Where nobody can
 * change the finished page, there are none.
 */
final class MarkedPage {

	/**
	 * From here to the last one, Unicode has no characters, and browsers show nothing for them. So no text has any. Each page gets
	 * two others. Otherwise somebody could write them into the address of a search, and have that taken out of the page.
	 */
	private const int FIRST = 0xE01F0;
	private const int LAST  = 0xE0FFF;

	/** Where no tag may stand. */
	private const string NO_TAGS = 'script|style|title|textarea|select|svg|math|iframe|noembed|noframes|xmp';

	private readonly int $number;

	private readonly string $begin;

	private readonly string $end;

	private readonly RunningTemplate $template;

	private bool $is_utf8 = false;

	private bool $has_marks = false;

	public function __construct( private readonly Marks $marks ) {
		// An even number, so that both begin with the same three bytes.
		$this->number = 2 * random_int( intdiv( self::FIRST, 2 ), intdiv( self::LAST, 2 ) );
		$this->begin  = self::sign( $this->number );
		$this->end    = self::sign( $this->number + 1 );
	}

	public function boot( RunningTemplate $template ): void {
		$this->template = $template;
		$this->is_utf8  = preg_match( '/^utf-?8$/i', (string) get_option( 'blog_charset' ) ) === 1;

		$template->when_finished( fn ( string $page, bool $is_html ): string => $this->has_marks && $is_html ? $this->with_tags( $page ) : $page );
		// On its own, so that nothing of them is left if the other one fails.
		$template->when_finished( fn ( string $page ): string => $this->has_marks ? $this->without_rest( $page ) : $page );

		add_filter( 'esc_html', $this->escape_whole( ... ), 10, 2 );
		add_filter( 'attribute_escape', $this->escape_whole( ... ), 10, 2 );
	}

	/**
	 * Whether what is printed now can have marks.
	 */
	public function can_have_marks(): bool {
		return $this->is_utf8 && $this->template->is_held() && $this->template->is_in_page() && ! wp_is_json_request();
	}

	/**
	 * @param string $word Plain text, or HTML with tags that don't end a word.
	 */
	public function marked( string $word ): string {
		$this->has_marks = true;

		// A mark can't begin in one element and end in another.
		return $this->begin . preg_replace( InlineTags::pattern(), "$this->end\$0$this->begin", $word ) . $this->end;
	}

	/**
	 * A text in which none of these characters stands for a mark yet.
	 */
	public static function without_marks( string $text ): string {
		return (string) preg_replace( sprintf( '/[\x{%X}-\x{%X}]/u', self::FIRST, self::LAST ), '', $text );
	}

	/**
	 * What in a page is no text, for a pattern with "~i". It is stepped over, and ends where it ends for a browser. What has no end
	 * goes on to the end of the page.
	 *
	 * @param string $more Names of more elements of which nothing counts as text, such as "|form".
	 */
	public static function no_text( string $more = '' ): string {
		$name_ends = '(?=[\s/>])';
		// In a value with quotes around it, a ">" ends no tag.
		$attributes = '(?:[^=>]++|=\s*+(?:"[^"]*+(?:"|\z)|\'[^\']*+(?:\'|\z)|[^\s>]*+))*+';

		return '(?:<!--[^-]*+(?:-(?!->)[^-]*+)*+(?:-->|\z)'
			. '|<(' . self::NO_TAGS . $more . ")$name_ends$attributes>[^<]*+(?:<(?!/\\1$name_ends)[^<]*+)*+(?:</\\1[^>]*+>|\\z)"
			. "|</?+[a-z]$attributes>?+"
			// These are comments for a browser.
			. '|<[!?/][^>]*+>?+)(*SKIP)(*FAIL)';
	}

	/**
	 * What WordPress escapes is empty when it has half a character in it, and then the theme would show nothing of this text.
	 */
	private function escape_whole( mixed $escaped, mixed $text = '' ): mixed {
		if ( $escaped !== '' || ! $this->has_marks || ! is_string( $text ) || $text === '' ) {
			return $escaped;
		}

		$whole = preg_replace( '~' . $this->half() . '~', '', $text );

		return $whole === $text ? $escaped : esc_html( (string) $whole );
	}

	private function with_tags( string $page ): string {
		$no_text = self::no_text();
		$marked  = preg_replace( "~$no_text|$this->begin((?:(?!$this->begin|$this->end)[^<])++)$this->end~i", '<mark class="' . MarkStyle::HTML_CLASS . '">$2</mark>', $page, -1, $count );

		if ( $marked === null || ! $count ) {
			return $page;
		}

		$style = '<style id="' . MarkStyle::HTML_CLASS . 's">' . MarkStyle::css( $this->marks ) . "</style>\n";

		return preg_replace_callback( "~(?=</head\\s*+>)|$no_text~i", fn () => $style, $marked, 1 ) ?? $marked;
	}

	/**
	 * Takes out what has not become a tag, in every way in which a theme may have written it. What is left is to the last byte what
	 * the theme would have written without it.
	 */
	private function without_rest( string $page ): string {
		return preg_replace( '~' . self::written( $this->number ) . '|' . self::written( $this->number + 1 ) . '|' . $this->half() . '~i', '', $page )
			?? str_replace( array( $this->begin, $this->end ), '', $page );
	}

	/**
	 * Without mb_chr(), which Plugin Check takes for a function of WordPress 7.1.
	 */
	private static function sign( int $number ): string {
		return mb_convert_encoding( pack( 'N', $number ), 'UTF-8', 'UTF-32BE' );
	}

	/**
	 * @return string A pattern for one of them as it is, in JSON, in an address and as HTML.
	 */
	private static function written( int $number ): string {
		$sign  = self::sign( $number );
		$bytes = str_split( strtoupper( bin2hex( $sign ) ), 2 );
		// JSON has two for it: "\udb40\uddf0".
		[ , $first, $second ] = explode( '\\', trim( (string) wp_json_encode( $sign ), '"' ) );
		// An address in another one has "%25" for each "%".
		$written = $sign . '|(%(?:25)*+)' . implode( '\g{-1}', $bytes ) . sprintf( '|&(?:amp;)*+#(?:%1$d|x0*+%1$x);', $number );

		// In JSON as it is, in JSON in an address, and in one in another one.
		foreach ( array( '\\\\', '%5C', '%255C' ) as $slash ) {
			// Each time that JSON is put into other JSON there are twice as many backslashes, and as many before the first as before the
			// second. More before the first are of the text itself. These come in pairs, and none of them may be taken away: the one
			// that is left would take away the meaning of the quote that comes next.
			$written .= "|(?<!$slash)(?=(?:$slash)++$first((?:$slash)++)$second)(?:\\g{-1}\\g{-1})*+\\K\\g{-1}$first\\g{-1}$second";
		}

		return $written;
	}

	/**
	 * @return string A pattern for what is left of one of them when a theme has cut a text after so many bytes.
	 */
	private function half(): string {
		[ $first, $second, $third ] = str_split( $this->begin );

		return "$first(?:$second(?:$third)?)?(?![\\x80-\\xBF])";
	}
}
