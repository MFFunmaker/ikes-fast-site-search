<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Tokenizer;

/**
 * Finds the piece of a text that shows best why a search has found it: with as many of the words as possible, the rare ones
 * first, and near to each other.
 *
 * The first of them stands near the beginning, because many themes cut an excerpt once more.
 */
final readonly class PassageFinder {

	/** At most this much stands before the first word: a third of the passage, but not more than so many words or characters. */
	private const int MOST_WORDS_BEFORE      = 12;
	private const int MOST_CHARACTERS_BEFORE = 40;

	/** What is written without spaces, with its punctuation. It can be cut after each character. */
	private const string UNSPACED = '[' . Tokenizer::UNSPACED . '\x{3001}-\x{303F}\x{30FB}\x{30FC}\x{FF01}-\x{FF0F}\x{FF1A}-\x{FF20}]';

	/**
	 * Where a sentence or a paragraph ends. A dot after one or two letters is more likely an abbreviation, and after a sentence comes
	 * no small letter.
	 */
	private const string SENTENCE_END = '/\n|(?:[!?…؟।]|(?<=[\p{L}\p{N}]{3}|[)\]”’"»%])\.)["\'”’»)\]]*+ (?!\p{Ll})|[。！？][」』）”]*+/u';

	/** So far back the beginning of a sentence is looked for, in bytes. */
	private const int MOST_READ_BACK = 2000;

	/** How much fits into the passage. See size(). */
	private int $room;

	/** How much may stand before the first word. */
	private int $before;

	/**
	 * @param int  $length        Of the passage, in words or in characters.
	 * @param bool $in_characters Whether it is in characters. WordPress counts these in some languages.
	 */
	public function __construct(
		private SearchedWords $words,
		int $length,
		private bool $in_characters = false,
	) {
		$length       = max( 1, $length );
		$this->room   = $in_characters ? $length : 2 * $length - 1;
		$this->before = min( intdiv( $this->room, 3 ), $in_characters ? self::MOST_CHARACTERS_BEFORE : 2 * self::MOST_WORDS_BEFORE );
	}

	/**
	 * @param string $text Plain text in valid UTF-8, with single spaces. A line break is the end of a paragraph, a heading, an item of
	 *     a list or the like.
	 *
	 * @return Passage|null Null when none of the words is in it.
	 */
	public function in( string $text ): ?Passage {
		$places = $this->words->in( $text );

		if ( ! $places ) {
			return null;
		}

		$is_unspaced           = preg_match( '/' . self::UNSPACED . '/u', $text ) === 1;
		$sizes                 = $this->sizes( $text, $places, $is_unspaced );
		$best                  = $this->best( $places, $sizes );
		[ $start, $in_middle ] = $this->start( $text, $places[ $best ][0], $sizes[ $best ][0], $is_unspaced );
		// Before such a beginning stands a sign for what is left out.
		$room = $in_middle && $this->in_characters ? $this->room - 1 : $this->room;
		$end  = $this->end( $text, $start, $places[ $best ][1], $room, $is_unspaced );

		// Half of a marked word says less than none.
		foreach ( Passage::together( $places ) as [ $from, $to ] ) {
			if ( $from > $places[ $best ][0] && $from < $end && $to > $end ) {
				$end = strlen( rtrim( substr( $text, 0, $from ) ) );
			}
		}

		return Passage::of( $text, $places, $start, $end, $in_middle );
	}

	/**
	 * @param non-empty-list<array{int, int, int}> $places
	 *
	 * @return non-empty-list<array{int, int}> How much of the text is before each place, and how much with it.
	 */
	private function sizes( string $text, array $places, bool $is_unspaced ): array {
		$sizes = array();
		$size  = 0;
		$at    = 0;

		foreach ( $places as [ $start, $end ] ) {
			$size   += $this->size( substr( $text, $at, $start - $at ), $is_unspaced );
			$sizes[] = array( $size, $size + $this->size( substr( $text, $start, $end - $start ), $is_unspaced ) );
			$at      = $start;
		}

		return $sizes;
	}

	/**
	 * Which of the places the passage is made for: the first one that it shows.
	 *
	 * @param non-empty-list<array{int, int, int}> $places
	 * @param non-empty-list<array{int, int}>      $sizes  See sizes().
	 */
	private function best( array $places, array $sizes ): int {
		$all   = array_reduce( $places, fn ( int $all, array $place ) => $all | $place[2], 0 );
		$reach = $this->room - $this->before - 1;
		$best  = 0;
		$score = array( 0, 0, 0 );

		foreach ( $places as $i => [ , , $found ] ) {
			$far = 0;

			for ( $j = $i + 1; $found !== $all && isset( $places[ $j ] ) && $sizes[ $j ][1] - $sizes[ $i ][0] <= $reach; $j++ ) {
				if ( $found !== ( $found | $places[ $j ][2] ) ) {
					$found |= $places[ $j ][2];
					$far    = $sizes[ $j ][0] - $sizes[ $i ][0];
				}
			}

			$this_score = array( substr_count( decbin( $found ), '1' ), $found, -$far );

			if ( ( $this_score <=> $score ) > 0 ) {
				$score = $this_score;
				$best  = $i;
			}

			// Nothing can be better than all of them in one place.
			if ( $score[1] === $all && $score[2] === 0 ) {
				break;
			}
		}

		return $best;
	}

	/**
	 * @param int $first Where the first word of the passage is.
	 * @param int $size  How much is before it.
	 *
	 * @return array{int, bool} Where the passage begins, and whether that is in the middle of a sentence.
	 */
	private function start( string $text, int $first, int $size, bool $is_unspaced ): array {
		// What is missing behind it can stand before it, up to half of the passage.
		$rest     = $this->size( substr( $text, $first ), $is_unspaced );
		$is_short = $rest + $this->before < $this->room;
		$most     = $is_short ? min( $this->room - $rest, intdiv( $this->room, 2 ) ) : $this->before;

		if ( $size <= $most ) {
			return array( 0, false );
		}

		$from = max( 0, $first - self::MOST_READ_BACK );

		// This may be in the middle of a character.
		while ( $from < $first && ( ord( $text[ $from ] ) & 0xC0 ) === 0x80 ) {
			++$from;
		}

		$back      = substr( $text, $from, $first - $from );
		$sentences = array();
		preg_match_all( self::SENTENCE_END, $back, $ends, PREG_OFFSET_CAPTURE );

		foreach ( $ends[0] as [ $end, $at ] ) {
			$at += strlen( $end );

			if ( $this->size( substr( $back, $at ), $is_unspaced ) <= $most ) {
				$sentences[] = $at;
			}
		}

		if ( $sentences ) {
			return array( $from + ( $is_short ? $sentences[0] : $sentences[ count( $sentences ) - 1 ] ), false );
		}

		// In the middle of a sentence a few words are enough to see what it is about.
		$most  = $is_short ? $most : intdiv( 2 * $most, 3 );
		$start = strlen( $back );

		foreach ( array_reverse( self::pieces( $back, $is_unspaced ) ) as [ $piece, $at ] ) {
			if ( $this->size( substr( $back, $at ), $is_unspaced ) > $most ) {
				break;
			}

			// A comma is no good beginning.
			if ( preg_match( '/[\p{L}\p{N}\p{Ps}\p{Pi}]/u', $piece ) ) {
				$start = $at;
			}
		}

		return array( $from + $start, true );
	}

	/**
	 * @param int $least Where the first word of the passage ends.
	 * @param int $room  How much fits into it.
	 */
	private function end( string $text, int $start, int $least, int $room, bool $is_unspaced ): int {
		$rest   = substr( $text, $start );
		$read   = mb_strcut( $rest, 0, $least - $start + 64 * $room );
		$pieces = self::pieces( $read, $is_unspaced );
		$end    = $start;
		$size   = 0;

		// The last one may be only half a word.
		if ( $read !== $rest && count( $pieces ) > 1 ) {
			array_pop( $pieces );
		}

		foreach ( $pieces as [ $piece, $at ] ) {
			$size += $this->size( substr( $text, $end, $start + $at - $end ) . $piece, $is_unspaced );

			if ( $size > $room && $end >= $least ) {
				break;
			}

			$end = $start + $at + strlen( $piece );
		}

		return $end;
	}

	/**
	 * In words, a space is worth two, and each character one that is written without spaces. So a text with spaces and one without
	 * them get passages of about the same length.
	 */
	private function size( string $piece, bool $is_unspaced ): int {
		if ( $this->in_characters ) {
			return mb_strlen( $piece );
		}

		return 2 * ( substr_count( $piece, ' ' ) + substr_count( $piece, "\n" ) ) + ( $is_unspaced ? (int) preg_match_all( '/' . self::UNSPACED . '/u', $piece ) : 0 );
	}

	/**
	 * @return list<array{string, int}> What a text may be cut between, each with its place: words, and single characters of a script
	 *     without spaces, with all signs on them.
	 */
	private static function pieces( string $text, bool $is_unspaced ): array {
		preg_match_all( $is_unspaced ? '/(?=' . self::UNSPACED . ')\X|(?:(?!' . self::UNSPACED . ')\S)++/u' : '/\S++/u', $text, $pieces, PREG_OFFSET_CAPTURE );

		return $pieces[0];
	}
}
