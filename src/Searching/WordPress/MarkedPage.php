<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;
use Throwable;

/**
 * Marks words in a page whose theme takes all tags out of its excerpts, or shows them as text.
 *
 * Until the page is finished, two characters that nobody sees stand around each word. Only then they become tags. What a theme
 * has put into an attribute, a script or the like only loses them, and so does what it has cut in the middle. If the finished
 * page never gets here, nobody sees that there was something.
 */
final class MarkedPage {

	/** Two invisible signs for formulas. Nothing takes them out, and no text has them. */
	private const string BEGIN = "\u{2063}";
	private const string END   = "\u{2064}";

	/** What is left of one of them when a theme has cut a text after so many bytes. */
	private const string HALF = '\xE2(?:\x81)?(?![\x80-\xBF])';

	/** Both, also as they are written in JSON, in an address and in HTML. */
	private const string ANY = '~\xE2\x81[\xA3\xA4]|\\\\u206[34]|%E2%81%A[34]|&\#(?:829[12]|x206[34]);|&(?:ic|InvisibleComma);|' . self::HALF . '~i';

	/** Where no tag may stand. Each one goes up to its end, or where that is missing only to the end of its first tag. */
	private const string NO_TAGS = 'script|style|title|textarea|select|svg|math|iframe|noembed|noframes|xmp';

	private readonly RunningTemplate $template;

	private bool $is_utf8 = false;

	private bool $has_marks = false;

	public function __construct( private readonly Marks $marks ) {}

	/**
	 * @param string $template The file that WordPress is about to load for the page.
	 */
	public function boot( string $template ): void {
		if ( function_exists( 'wp_start_template_enhancement_output_buffer' ) ) {
			add_filter( 'wp_template_enhancement_output_buffer', fn ( mixed $page ): mixed => is_string( $page ) ? $this->finished( $page ) : $page );
		} else {
			// Before WordPress 6.9 there is none. This one can't be sent in parts either, because the style comes before the words.
			ob_start( $this->finish( ... ), 0, PHP_OUTPUT_HANDLER_STDFLAGS ^ PHP_OUTPUT_HANDLER_FLUSHABLE );
		}

		$this->template = new RunningTemplate( $template );
		$this->is_utf8  = preg_match( '/^utf-?8$/i', (string) get_option( 'blog_charset' ) ) === 1;

		add_filter( 'esc_html', $this->escape_whole( ... ), 10, 2 );
		add_filter( 'attribute_escape', $this->escape_whole( ... ), 10, 2 );
	}

	/**
	 * Whether what is printed now can have marks.
	 */
	public function can_have_marks(): bool {
		return $this->is_utf8 && $this->template->is_in_page() && ! wp_is_json_request();
	}

	/**
	 * @param string $word Plain text or HTML.
	 */
	public function marked( string $word ): string {
		$this->has_marks = true;

		return self::BEGIN . $word . self::END;
	}

	/**
	 * A text in which none of these characters stands for a mark yet.
	 */
	public static function without_marks( string $text ): string {
		return str_replace( array( self::BEGIN, self::END ), '', $text );
	}

	/**
	 * What WordPress escapes is empty when it has half a character in it, and then the theme would show nothing of this text.
	 */
	private function escape_whole( mixed $escaped, mixed $text = '' ): mixed {
		if ( $escaped !== '' || ! $this->has_marks || ! is_string( $text ) || $text === '' ) {
			return $escaped;
		}

		$whole = preg_replace( '~' . self::HALF . '~', '', $text );

		return $whole === $text ? $escaped : esc_html( (string) $whole );
	}

	/**
	 * @param int $phase Why PHP asks for it.
	 */
	private function finish( string $page, int $phase ): string {
		// Somebody throws it away, most likely to show an error instead.
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			return $page;
		}

		try {
			return $this->finished( $page, self::is_html() );
		} catch ( Throwable ) {
			return $page;
		}
	}

	private function finished( string $page, bool $is_html = true ): string {
		if ( ! $this->has_marks ) {
			return $page;
		}

		$this->has_marks = false;
		$marked          = $is_html ? $this->with_tags( $page ) : $page;

		return preg_replace( self::ANY, '', $marked ) ?? $marked;
	}

	private function with_tags( string $page ): string {
		$attributes = sprintf( InlineTags::ATTRIBUTES, '<>' );
		$no_text    = '(?:<!--[^-]*+(?:-(?!->)[^-]*+)*+-->'
			. '|<(' . self::NO_TAGS . ")\\b$attributes>[^<]*+(?:<(?!/\\1\\b)[^<]*+)*+</\\1\\b[^>]*+>"
			. "|</?+[a-z]$attributes>)(*SKIP)(*FAIL)";
		$marked     = preg_replace( "~$no_text|" . self::BEGIN . '([^<]*?)' . self::END . '~i', '<mark class="' . MarkStyle::HTML_CLASS . '">$2</mark>', $page, -1, $count );

		if ( $marked === null || ! $count ) {
			return $page;
		}

		$style = '<style id="' . MarkStyle::HTML_CLASS . 's">' . MarkStyle::css( $this->marks ) . "</style>\n";

		return preg_replace_callback( "~(?=</head\\s*+>)|$no_text~i", fn () => $style, $marked, 1 ) ?? $marked;
	}

	/**
	 * Whether a browser takes what is sent for a page.
	 */
	private static function is_html(): bool {
		$type = (string) ini_get( 'default_mimetype' );

		foreach ( headers_list() as $header ) {
			if ( stripos( $header, 'content-type:' ) === 0 ) {
				$type = substr( $header, 13 );
				break;
			}
		}

		return preg_match( '~^\s*(?:text/html|application/xhtml\+xml)\s*(?:;|$)~i', $type ) === 1;
	}
}
