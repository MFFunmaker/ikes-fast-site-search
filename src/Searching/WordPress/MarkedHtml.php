<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Searching\Domain\Passage;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;

/**
 * Marks the searched words in HTML that somebody has written: in an excerpt, or in the whole text of a post. All else in it stays as
 * it is, to the last byte.
 */
final readonly class MarkedHtml {

	/**
	 * Besides what the finished page can't have marks in: forms, what a script makes something of, such as a diagram in a <pre>, and
	 * what is only there for browsers without something.
	 */
	private const string NO_TEXT = '|form|button|datalist|pre|template|noscript|object|audio|video|canvas';

	/** In bytes. That is a small book, and a longer one stays without marks. */
	private const int LONGEST = 300_000;

	public function __construct(
		private SearchedWords $words,
		private MarkedPage $page,
	) {}

	public function of( string $html ): string {
		if ( strlen( $html ) > self::LONGEST || ! $this->page->can_have_marks() || ! mb_check_encoding( $html, 'UTF-8' ) ) {
			return $html;
		}

		// A theme may have a text run through the same filter twice.
		$html   = MarkedPage::without_marks( $html );
		$text   = '';
		$pieces = array();
		$end    = 0;

		preg_match_all( $this->text_in_html(), $html, $found, PREG_OFFSET_CAPTURE );

		foreach ( $found[0] ?? array() as [ $piece, $at ] ) {
			if ( $at > $end && InlineTags::taken_out( substr( $html, $end, $at - $end ) ) !== '' ) {
				// No word goes on behind the end of a paragraph, a cell and the like.
				$text .= "\n";
			}

			$end      = $at + strlen( $piece );
			$plain    = $piece[0] === '&' ? html_entity_decode( $piece, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $piece;
			$pieces[] = array( strlen( $text ), $at, $plain === $piece ? null : $end );
			$text    .= $plain;
		}

		return $this->with_marks( $html, $pieces, Passage::together( $this->words->in( $text ) ) );
	}

	/**
	 * @param list<array{int, int, int|null}> $pieces Where each piece of the text begins, in the text and in the HTML. And where it ends
	 *     there, if it is written in another way, such as "&oslash;".
	 * @param list<array{int, int}>           $places Where the words begin and end in the text.
	 */
	private function with_marks( string $html, array $pieces, array $places ): string {
		$marked = '';
		$done   = 0;
		$i      = 0;

		foreach ( $places as [ $from, $to ] ) {
			while ( isset( $pieces[ $i + 1 ] ) && $pieces[ $i + 1 ][0] <= $from ) {
				++$i;
			}

			$start = $pieces[ $i ][1] + ( $pieces[ $i ][2] === null ? $from - $pieces[ $i ][0] : 0 );

			while ( isset( $pieces[ $i + 1 ] ) && $pieces[ $i + 1 ][0] < $to ) {
				++$i;
			}

			$end     = $pieces[ $i ][2] ?? $pieces[ $i ][1] + $to - $pieces[ $i ][0];
			$marked .= substr( $html, $done, $start - $done ) . $this->page->marked( substr( $html, $start, $end - $start ) );
			$done    = $end;
		}

		return $marked . substr( $html, $done );
	}

	/**
	 * @return string A pattern for each piece of it that people read.
	 */
	private function text_in_html(): string {
		// A theme may run the shortcodes of an excerpt only after this, and a mark in one would change its settings.
		$shortcodes = implode( '|', array_map( fn ( int|string $name ) => preg_quote( (string) $name, '~' ), array_keys( $GLOBALS['shortcode_tags'] ?? array() ) ) );

		// For screen readers only, such as the title in a link "Continue reading". Nobody sees a mark there.
		return '~<span\b[^<>]*\bscreen-reader-text\b[^<>]*+>[^<]*+</span>(*SKIP)(*FAIL)|' . MarkedPage::no_text( self::NO_TEXT )
			. ( $shortcodes === '' ? '' : "|\\[/?+(?:$shortcodes)(?![\\w-])[^\\]]*+\\](*SKIP)(*FAIL)" )
			// What Vue and others have a browser compute.
			. '|\{\{[^{}]*+\}\}(*SKIP)(*FAIL)'
			. '|&(?:\#\d++|\#x[0-9a-f]++|[a-z][a-z0-9]*+);|[^<&\[{]++|[<&\[{]~i';
	}
}
