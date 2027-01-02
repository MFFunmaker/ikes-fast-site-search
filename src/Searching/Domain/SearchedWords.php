<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Tokenizer;

/**
 * The words that a search has looked for, and where they stand in a text. It reads the text by the same rules as the index, or
 * the marked words would not be the ones that a post was found by.
 */
final class SearchedWords {

	/** What belongs to a word, with the characters that nobody sees. */
	private const string LETTER = '[\p{L}\p{M}\p{N}\x{AD}\x{200C}\x{200D}\x{2060}\x{FEFF}]';

	/** What can stand between two parts of a word: "wi-fi", "Browning's", "1,500". WordPress shows "2x4" as "2×4". */
	private const string JOINER = "[-_.\\/,'’ʼ‐‑×]";

	/** All that is gone when the parts of a word are written as one. */
	private const string BETWEEN = "/(?<=[\\p{L}\\p{N}])['’ʼ]s\\b|" . self::JOINER . '/u';

	/** Signs on the letter before. Behind one of two characters they would make another one of it. Some of Burmese stand alone. */
	private const string SIGN = '(?![\x{102B}\x{102C}\x{1038}\x{1062}-\x{1064}\x{1067}-\x{106D}\x{1083}\x{1087}-\x{108C}\x{108F}\x{109A}-\x{109C}\x{AA7B}\x{AA7D}])[\p{M}\x{E33}\x{EB3}]';

	/** With more parts, all of it is marked. To look for the parts that belong together would take too long. */
	private const int MOST_PARTS = 6;

	/** More words than this nobody can tell apart in a number. The others count as the last one. */
	private const int MOST_WORDS = 60;

	/** So many different written words are kept. That takes two megabytes. */
	private const int MOST_KNOWN = 20_000;

	/** @var array<int|string, int> By term: for which of the words it stands. */
	private array $terms = array();

	/** @var array<int|string, int> The same for the beginnings of terms. */
	private array $beginnings = array();

	/** @var array<int|string, int> The same for the letters that every text with one of these terms has somewhere. */
	private array $letters = array();

	/** @var array<int|string, int> The same for terms from scripts without spaces. They are looked for character by character. */
	private array $characters = array();

	/** @var array<string, array<int|string, int>> By what was typed in such a script without a space: those of its terms. */
	private array $typed = array();

	/** @var array<int|string, list<array{int, int, int}>> By word as it is written: what of it is looked for. See in_each(). */
	private array $known = array();

	/** All words together, as a number with a bit for each. */
	public readonly int $all;

	/**
	 * @param list<list<string>> $patterns For each word, and the one first that says most about a post. See Ranking.
	 * @param string             $search   What was typed.
	 */
	public function __construct( array $patterns, private readonly Tokenizer $tokenizer, string $search = '' ) {
		$last      = min( count( $patterns ), self::MOST_WORDS ) - 1;
		$this->all = ( 1 << ( $last + 1 ) ) - 1;

		foreach ( $patterns as $i => $of_word ) {
			$which = 1 << max( 0, $last - $i );

			foreach ( $of_word as $pattern ) {
				$is_beginning = str_ends_with( $pattern, '*' );
				$term         = $is_beginning ? substr( $pattern, 0, -1 ) : $pattern;

				if ( preg_match( '/[' . Tokenizer::UNSPACED . ']/u', $term ) ) {
					$this->characters[ $term ] = ( $this->characters[ $term ] ?? 0 ) | $which;
					continue;
				}

				$letters                   = (string) preg_replace( self::BETWEEN, '', $term );
				$this->letters[ $letters ] = ( $this->letters[ $letters ] ?? 0 ) | $which;

				if ( $is_beginning ) {
					$this->beginnings[ $term ] = ( $this->beginnings[ $term ] ?? 0 ) | $which;
				} else {
					$this->terms[ $term ] = ( $this->terms[ $term ] ?? 0 ) | $which;
				}
			}
		}

		if ( $this->characters ) {
			preg_match_all( '/(?:(?=[\p{L}\p{N}\p{M}])[' . Tokenizer::UNSPACED . '\p{M}])++/u', $tokenizer->folded( $search ), $typed );

			foreach ( $typed[0] as $piece ) {
				$terms                 = array_merge( ...array_column( $tokenizer->words( $piece ), 'terms' ) );
				$this->typed[ $piece ] = array_intersect_key( $this->characters, array_flip( $terms ) );
			}

			$this->typed = array_filter( $this->typed );
		}
	}

	/**
	 * The same words, as they are to be looked for in the pieces of this text. A search without spaces has looked for pairs of
	 * characters, and these are in many other words too: "กาแฟ" is coffee, and "กา" is in nearly every sentence. So where all
	 * that was typed stands together somewhere in the text, its pairs count nowhere else.
	 */
	public function in_pieces_of( string $text ): self {
		if ( ! $this->typed ) {
			return $this;
		}

		$together          = array_filter( $this->typed, fn ( string $piece ) => preg_match( self::any_of( array( $piece ) ), $text ) === 1, ARRAY_FILTER_USE_KEY );
		$words             = clone $this;
		$words->typed      = array();
		$words->characters = array_map( self::any_bit( ... ), $together )
			+ array_diff_key( $this->characters, ...array_values( $together ) )
			+ array_merge( ...array_values( array_diff_key( $this->typed, $together ) ) );

		return $words;
	}

	/**
	 * Which of the words may be in a text. That takes much less time than finding out where they stand. Some of them may not be there,
	 * such as "oak" in "soaked", but all others surely aren't.
	 *
	 * @return int A number with a bit for each of them, as in() has it.
	 */
	public function may_be_in( string $text ): int {
		$letters = $this->letters ? $this->letters_of( $text ) : '';
		// To look for each of these would take longer than finding them.
		$found = $this->characters && preg_match( '/[' . Tokenizer::UNSPACED . ']/u', $text ) ? self::any_bit( $this->characters ) : 0;

		foreach ( $this->letters as $some => $which ) {
			$found |= str_contains( $letters, (string) $some ) ? $which : 0;
		}

		return $found;
	}

	/**
	 * Whether all of some words may stand in a text with no space between them, as in "red/oak".
	 *
	 * @param int $words With a bit for each of them.
	 */
	public function may_be_joined_in( string $text, int $words ): bool {
		if ( $words & self::any_bit( $this->characters ) ) {
			return true;
		}

		$each = '';

		for ( $which = 1; $which <= $words; $which <<= 1 ) {
			$any   = array_map( fn ( int|string $some ) => preg_quote( (string) $some, '/' ), array_keys( array_filter( $this->letters, fn ( int $of ) => (bool) ( $of & $which ) ) ) );
			$each .= $words & $which ? '(?=[^ \n]*?(?:' . implode( '|', $any ) . '))' : '';
		}

		return preg_match( "/(?<![^ \n])$each/", $this->letters_of( $text ) ) !== 0;
	}

	/**
	 * @param string $text Plain text in valid UTF-8.
	 *
	 * @return list<array{int, int, int}> Where each one begins and ends, in bytes and in order, and which ones it is: a number
	 *     with a bit for each word. The word that says most about a post has the highest.
	 */
	public function in( string $text ): array {
		if ( $this->typed ) {
			return $this->in_pieces_of( $text )->in( $text );
		}

		$is_unspaced = preg_match( '/[' . Tokenizer::UNSPACED . ']/u', $text ) === 1;
		$places      = $this->in_words( $text, $is_unspaced );

		if ( $is_unspaced && $this->characters ) {
			array_push( $places, ...$this->in_characters( $text ) );
			sort( $places );
		}

		return $places;
	}

	/**
	 * @param bool $is_unspaced Whether some of the text is in a script without spaces.
	 *
	 * @return list<array{int, int, int}>
	 */
	private function in_words( string $text, bool $is_unspaced ): array {
		if ( ! $this->terms && ! $this->beginnings ) {
			return array();
		}

		$letter = $is_unspaced ? '(?:(?![' . Tokenizer::UNSPACED . '])' . self::LETTER . ')' : self::LETTER;
		preg_match_all( "/$letter++(?:" . self::JOINER . "$letter++)*+/u", $text, $written, PREG_OFFSET_CAPTURE );

		// The ten texts of a page have most of their words in common, and each needs only one look.
		$this->known = count( $this->known ) > self::MOST_KNOWN ? array() : $this->known;
		$new         = array_diff_key( array_column( $written[0] ?? array(), 1, 0 ), $this->known );
		$found       = $new ? $this->in_each( array_map( strval( ... ), array_keys( $new ) ) ) : array();
		$places      = array();

		foreach ( $new as $word => $at ) {
			$this->known[ $word ] = $found[ $word ] ?? array();
		}

		foreach ( $written[0] ?? array() as [ $word, $at ] ) {
			foreach ( $this->known[ $word ] as [ $start, $end, $which ] ) {
				$places[] = array( $at + $start, $at + $end, $which );
			}
		}

		return $places;
	}

	/**
	 * @param list<string> $words As they are written.
	 *
	 * @return array<int|string, list<array{int, int, int}>> By word: what of it is looked for. Only those with something.
	 */
	private function in_each( array $words ): array {
		$parted = preg_grep( '/' . self::JOINER . '/u', $words );
		$found  = array();

		foreach ( explode( "\n", $this->tokenizer->folded( implode( "\n", $words ) ) ) as $i => $term ) {
			$which = isset( $parted[ $i ] ) ? 0 : $this->which( $term );

			if ( $which ) {
				$found[ $words[ $i ] ] = array( array( 0, strlen( $words[ $i ] ), $which ) );
			}
		}

		if ( ! $parted ) {
			return $found;
		}

		// Of the words with several parts, only those need a closer look that have one of the terms somewhere.
		$parted = array_values( $parted );
		$any    = '/' . implode( '|', array_map( fn ( int|string $some ) => preg_quote( (string) $some, '/' ), array_keys( $this->letters ) ) ) . '/';

		foreach ( array_keys( preg_grep( $any, explode( "\n", $this->letters_of( implode( "\n", $parted ) ) ) ) ) as $i ) {
			$found[ $parted[ $i ] ] = $this->in_parts( $parted[ $i ] );
		}

		return array_filter( $found );
	}

	/**
	 * A text with its letters as the terms have them, and the parts of each word written as one.
	 */
	private function letters_of( string $text ): string {
		return (string) preg_replace( self::BETWEEN, '', strtr( $this->tokenizer->folded( $text ), array( '×' => 'x' ) ) );
	}

	/**
	 * @param string $word With several parts, such as "l'homme" or "wi-fi".
	 *
	 * @return list<array{int, int, int}>
	 */
	private function in_parts( string $word ): array {
		$wanted = $this->wanted_in( $word );

		if ( ! $wanted ) {
			return array();
		}

		$parts  = preg_split( '/' . self::JOINER . '/u', $word, -1, PREG_SPLIT_OFFSET_CAPTURE );
		$ends   = array_map( fn ( array $part ) => $part[1] + strlen( $part[0] ), $parts );
		$last   = count( $parts ) - 1;
		$places = array();

		// "fi" is a part of "wi-fi", and "wifi" is only found in both parts together.
		for ( $more = 0; $wanted && $more <= $last && $last < self::MOST_PARTS; $more++ ) {
			$found = array();

			for ( $i = 0; $i + $more <= $last; $i++ ) {
				$start = $parts[ $i ][1];
				$here  = array_intersect_key( $this->wanted_in( substr( $word, $start, $ends[ $i + $more ] - $start ) ), $wanted );

				if ( $here ) {
					$places[] = array( $start, $ends[ $i + $more ], self::any_bit( $here ) );
					$found   += $here;
				}
			}

			// A term is in every longer piece too.
			$wanted = array_diff_key( $wanted, $found );
		}

		if ( $wanted ) {
			return array( array( 0, strlen( $word ), self::any_bit( $wanted ) ) );
		}

		sort( $places );

		// With only a hyphen between them, two marked parts are one marked word.
		foreach ( $places as $i => [ , $end ] ) {
			$next = $places[ $i + 1 ][0] ?? 0;

			if ( $next > $end && preg_match( '/^' . self::JOINER . '$/u', substr( $word, $end, $next - $end ) ) ) {
				$places[ $i ][1] = $next;
			}
		}

		return $places;
	}

	/**
	 * @return array<int|string, int> The terms of a word that are looked for, and for which of the words each one stands.
	 */
	private function wanted_in( string $word ): array {
		$wanted = array();
		$counts = $this->tokenizer->count( $word )->counts;

		// In the index it stands as it was typed.
		if ( str_contains( $word, '×' ) ) {
			$counts += $this->tokenizer->count( (string) preg_replace( '/(?<=\d)×(?=\d)/', 'x', $word ) )->counts;
		}

		foreach ( $counts as $term => $count ) {
			$wanted[ $term ] = $this->which( (string) $term );
		}

		return array_filter( $wanted );
	}

	private function which( string $term ): int {
		$which = $this->terms[ $term ] ?? 0;

		foreach ( $this->beginnings as $beginning => $words ) {
			if ( str_starts_with( $term, (string) $beginning ) ) {
				$which |= $words;
			}
		}

		return $which;
	}

	/**
	 * @return list<array{int, int, int}>
	 */
	private function in_characters( string $text ): array {
		$terms = array_map( strval( ... ), array_keys( $this->characters ) );
		usort( $terms, fn ( string $a, string $b ) => strlen( $b ) <=> strlen( $a ) );
		preg_match_all( self::any_of( $terms ), $text, $found, PREG_OFFSET_CAPTURE );

		return array_map( fn ( array $term ) => array( $term[1], $term[1] + strlen( $term[0] ), $this->characters[ $term[0] ] ), $found[1] );
	}

	/**
	 * @param list<string> $terms From a script without spaces, the longest first.
	 *
	 * @return string What finds them. It takes no place, so that the next one can begin with the last character of the one before.
	 */
	private static function any_of( array $terms ): string {
		return '/(?=(' . implode( '|', array_map( fn ( string $term ) => preg_quote( $term, '/' ), $terms ) ) . ')(?!' . self::SIGN . '))/u';
	}

	/**
	 * @param array<int|string, int> $which
	 */
	private static function any_bit( array $which ): int {
		return array_reduce( $which, fn ( int $all, int $one ) => $all | $one, 0 );
	}
}
