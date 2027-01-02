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

	/**
	 * At most this much stands before the first word: a third of the passage, or half of it at the end of a text, but not more than so many
	 * words or characters. Themes that cut an excerpt once more keep only its beginning.
	 */
	private const int MOST_WORDS_BEFORE      = 12;
	private const int MOST_CHARACTERS_BEFORE = 40;

	/** Some themes ask for as much as PHP can count, to get the whole text. No text has more than this. */
	private const int LONGEST = 1_000_000;

	/** What is written without spaces, with its punctuation. It can be cut after each character. */
	private const string UNSPACED = '[' . Tokenizer::UNSPACED . '\x{3001}-\x{303F}\x{30FB}\x{30FC}\x{FF01}-\x{FF0F}\x{FF1A}-\x{FF20}]';

	/**
	 * Where a sentence or a paragraph ends. A dot after one or two letters is more likely an abbreviation, and after a sentence comes
	 * no small letter.
	 */
	private const string SENTENCE_END = '/\n|(?:[!?…؟।]|(?<=[\p{L}\p{N}]{3}|[)\]”’"»%])\.)["\'”’»)\]]*+ (?!\p{Ll})|[。！？][」』）”]*+/u';

	/** So far back the beginning of a sentence is looked for, in bytes. */
	private const int MOST_READ_BACK = 2000;

	/** At least so many bytes are read at once. */
	private const int READ_AT_ONCE = 600;

	/** How much fits into the passage. See size(). */
	private int $room;

	/** How much may stand before the first word, and how much when not enough comes behind it. */
	private int $before;
	private int $before_at_end;

	/**
	 * @param int  $length        Of the passage, in words or in characters.
	 * @param bool $in_characters Whether it is in characters. WordPress counts these in some languages.
	 */
	public function __construct(
		private SearchedWords $words,
		int $length,
		private bool $in_characters = false,
	) {
		$length              = max( 1, min( self::LONGEST, $length ) );
		$most                = $in_characters ? self::MOST_CHARACTERS_BEFORE : 2 * self::MOST_WORDS_BEFORE;
		$this->room          = $in_characters ? $length : 2 * $length - 1;
		$this->before        = min( intdiv( $this->room, 3 ), $most );
		$this->before_at_end = min( intdiv( $this->room, 2 ), $most );
	}

	/**
	 * @param string $text Plain text in valid UTF-8, with single spaces. A line break is the end of a paragraph, a heading, an item of
	 *     a list or the like.
	 *
	 * @return Passage|null Null when none of the words is in it.
	 */
	public function in( string $text ): ?Passage {
		$words       = $this->words->in_pieces_of( $text );
		$is_unspaced = preg_match( '/' . self::UNSPACED . '/u', $text ) === 1;
		$best        = $this->best( $words, $text, $is_unspaced );

		if ( ! $best ) {
			return null;
		}

		[ $first, $least ]     = $best;
		[ $start, $in_middle ] = $this->start( $text, $first, $is_unspaced );
		// Before such a beginning stands a sign for what is left out.
		$room = $in_middle && $this->in_characters ? $this->room - 1 : $this->room;
		$end  = $this->end( $text, $start, $least, $room, $is_unspaced );

		// A word can begin before it and end behind it.
		$before = substr( $text, 0, $start );
		$from   = max( (int) strrpos( $before, ' ' ), (int) strrpos( $before, "\n" ) );
		$places = $this->places( $words, $is_unspaced, substr( $text, $from, $end + strcspn( $text, " \n", $end ) - $from ), $from );

		// Half of a marked word says less than none.
		foreach ( Passage::together( $places ) as [ $from, $to ] ) {
			if ( $from > $first && $from < $end && $to > $end ) {
				$end = strlen( rtrim( substr( $text, 0, $from ) ) );
			}
		}

		foreach ( $places as [ $from, $to ] ) {
			$start = $from < $start && $to > $start ? $to + strspn( $text, " \n", $to ) : $start;
		}

		return Passage::of( $text, $places, $start, $end, $in_middle );
	}

	/**
	 * The place that the passage is made for, which is the first one that it shows. Only those pieces of the text are read in which
	 * there may be a better one than before: in a list of a thousand product numbers, each has parts and takes its time.
	 *
	 * @return array{int, int}|null Where it begins and ends. Null when none of the words is in the text.
	 */
	private function best( SearchedWords $words, string $text, bool $is_unspaced ): ?array {
		$pieces = $this->in_pieces( $text, $is_unspaced );
		$may_be = array();
		$places = array();
		$score  = self::score( 0, 0 );
		$best   = null;

		foreach ( $pieces as $i => [ $piece, , $size ] ) {
			$may_be[ $i ] = $words->may_be_in( $piece );
			$possible     = $may_be[ $i ] | ( $may_be[ $i - 1 ] ?? 0 );

			if ( ( self::score( $possible, 0 ) <=> $score ) <= 0 ) {
				continue;
			}

			// With only a space between them already, they can't be nearer to each other than in "red/oak".
			if ( $possible === $score[1] && $score[2] >= -2 && ! $words->may_be_joined_in( $piece, $possible ) ) {
				continue;
			}

			foreach ( array( $i - 1, $i ) as $which ) {
				$places[ $which ] ??= empty( $may_be[ $which ] ) ? array() : $this->places( $words, $is_unspaced, ...$pieces[ $which ] );
			}

			[ $score_here, $start, $end ] = $this->best_of( array( ...$places[ $i - 1 ], ...$places[ $i ] ), $size );

			if ( ( $score_here <=> $score ) > 0 ) {
				$score = $score_here;
				$best  = array( $start, $end );
			}

			if ( $score === self::score( $words->all, 0 ) ) {
				break;
			}
		}

		return $best;
	}

	/**
	 * @return list<array{string, int, int}> The text in pieces, each with where it begins and how much is before it. Each of them holds
	 *     more than a passage, so what one shows is never in more than two.
	 */
	private function in_pieces( string $text, bool $is_unspaced ): array {
		$pieces = array();
		$length = self::READ_AT_ONCE;
		$to     = strlen( $text );
		$at     = 0;
		$before = 0;

		while ( $at < $to ) {
			$end   = min( $to, $at + $length );
			$piece = substr( $text, $at, $end - $at + strcspn( $text, " \n", $end ) + 1 );
			$size  = $this->size( $piece, $is_unspaced );

			if ( $size < $this->room && $at + strlen( $piece ) < $to ) {
				$length *= 2;
				continue;
			}

			$pieces[] = array( $piece, $at, $before );
			$at      += strlen( $piece );
			$before  += $size;
		}

		return $pieces;
	}

	/**
	 * @param int $at     Where a piece begins in the text.
	 * @param int $before How much is before it.
	 *
	 * @return list<array{int, int, int, int, int}> Where each of the words in this piece begins and ends in the text, which one it is, and
	 *     how much of the text is before it and with it.
	 */
	private function places( SearchedWords $words, bool $is_unspaced, string $piece, int $at, int $before = 0 ): array {
		$places = array();
		$last   = 0;

		foreach ( $words->in( $piece ) as [ $start, $end, $which ] ) {
			$before  += $this->size( substr( $piece, $last, $start - $last ), $is_unspaced );
			$places[] = array( $at + $start, $at + $end, $which, $before, $before + $this->size( substr( $piece, $start, $end - $start ), $is_unspaced ) );
			$last     = $start;
		}

		return $places;
	}

	/**
	 * @param list<array{int, int, int, int, int}> $places See places().
	 * @param int                                  $known  Up to here the text was looked at before, but without what comes then.
	 *
	 * @return array{array{int, int, int}, int, int} The score of the best one, and where it begins and ends.
	 */
	private function best_of( array $places, int $known ): array {
		$all   = array_reduce( $places, fn ( int $all, array $place ) => $all | $place[2], 0 );
		$reach = $this->room - $this->before - 1;
		$best  = array( self::score( 0, 0 ), 0, 0 );

		foreach ( $places as $i => [ $start, $end, $found, $size ] ) {
			if ( $known - $size > $reach ) {
				continue;
			}

			$far = 0;

			// In data without a space nothing is far from anything else. So each place counts as a step, or this would never end.
			for ( $j = $i + 1; $found !== $all && isset( $places[ $j ] ) && $places[ $j ][4] - $size <= $reach && $j - $i <= $reach; $j++ ) {
				if ( $found !== ( $found | $places[ $j ][2] ) ) {
					$found |= $places[ $j ][2];
					$far    = $places[ $j ][3] - $size;
				}
			}

			$score = self::score( $found, $far );

			if ( ( $score <=> $best[0] ) > 0 ) {
				$best = array( $score, $start, $end );
			}

			// Nothing can be better than all of them in one place.
			if ( $found === $all && $far === 0 ) {
				break;
			}
		}

		return $best;
	}

	/**
	 * @param int $found Which words stand near to each other.
	 * @param int $far   How much is between the first and the last of them.
	 *
	 * @return array{int, int, int} More is better.
	 */
	private static function score( int $found, int $far ): array {
		return array( substr_count( decbin( $found ), '1' ), $found, -$far );
	}

	/**
	 * @param int $first Where the first word of the passage is.
	 *
	 * @return array{int, bool} Where the passage begins, and whether that is in the middle of a sentence.
	 */
	private function start( string $text, int $first, bool $is_unspaced ): array {
		$before = $this->size( substr( $text, 0, $first ), $is_unspaced );
		$rest   = $this->size( substr( $text, $first ), $is_unspaced );
		$most   = max( $this->before, min( $this->before_at_end, $this->room - $rest ) );

		if ( $before <= $most || $before + $rest <= $this->room ) {
			return array( 0, false );
		}

		$from = max( 0, $first - self::MOST_READ_BACK );

		// This may be in the middle of a character.
		while ( $from < $first && ( ord( $text[ $from ] ) & 0xC0 ) === 0x80 ) {
			++$from;
		}

		$back  = substr( $text, $from, $first - $from );
		$start = null;
		preg_match_all( self::SENTENCE_END, $back, $ends, PREG_OFFSET_CAPTURE );

		// The nearest one from which there is more to show than a few words.
		foreach ( $ends[0] as [ $end, $at ] ) {
			$at    += strlen( $end );
			$before = $this->size( substr( $back, $at ), $is_unspaced );
			$start  = $before <= $most && 2 * ( $before + $rest ) >= $most ? $at : $start;
		}

		if ( $start !== null ) {
			return array( $from + $start, false );
		}

		// In the middle of a sentence a few words are enough to see what it is about.
		$most  = $rest < $most ? $most : intdiv( 2 * $most, 3 );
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
