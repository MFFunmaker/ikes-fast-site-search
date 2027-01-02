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

	/** What can stand between two parts of a word: "wi-fi", "Browning's", "1,500". */
	private const string JOINER = "[-_.\\/,'’ʼ‐‑]";

	/** Signs on the letter before. Behind one of two characters they would make another one of it. Some of Burmese stand alone. */
	private const string SIGN = '(?![\x{102B}\x{102C}\x{1038}\x{1062}-\x{1064}\x{1067}-\x{106D}\x{1083}\x{1087}-\x{108C}\x{108F}\x{109A}-\x{109C}\x{AA7B}\x{AA7D}])[\p{M}\x{E33}\x{EB3}]';

	/** With more parts, all of it is marked. To look for the parts that belong together would take too long. */
	private const int MOST_PARTS = 6;

	/** So many words are looked up in a text at once. */
	private const int MOST_AT_ONCE = 200;

	/** More words than this nobody can tell apart in a number. The others count as the last one. */
	private const int MOST_WORDS = 60;

	/** @var array<int|string, int> By term: for which of the words it stands. */
	private array $terms = array();

	/** @var array<int|string, int> The same for the beginnings of terms. */
	private array $beginnings = array();

	/** @var array<int|string, int> The same for terms from scripts without spaces. They are looked for character by character. */
	private array $characters = array();

	/**
	 * @param list<list<string>> $patterns For each word, and the one first that says most about a post. See Ranking.
	 */
	public function __construct( array $patterns, private readonly Tokenizer $tokenizer ) {
		$last = min( count( $patterns ), self::MOST_WORDS ) - 1;

		foreach ( $patterns as $i => $of_word ) {
			$which = 1 << max( 0, $last - $i );

			foreach ( $of_word as $pattern ) {
				$is_beginning = str_ends_with( $pattern, '*' );
				$term         = $is_beginning ? substr( $pattern, 0, -1 ) : $pattern;

				if ( preg_match( '/[' . Tokenizer::UNSPACED . ']/u', $term ) ) {
					$this->characters[ $term ] = ( $this->characters[ $term ] ?? 0 ) | $which;
				} elseif ( $is_beginning ) {
					$this->beginnings[ $term ] = ( $this->beginnings[ $term ] ?? 0 ) | $which;
				} else {
					$this->terms[ $term ] = ( $this->terms[ $term ] ?? 0 ) | $which;
				}
			}
		}
	}

	/**
	 * @param string $text Plain text in valid UTF-8.
	 *
	 * @return list<array{int, int, int}> Where each one begins and ends, in bytes and in order, and which ones it is: a number
	 *     with a bit for each word. The word that says most about a post has the highest.
	 */
	public function in( string $text ): array {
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
		preg_match_all( "/$letter++(?:" . self::JOINER . "$letter++)*+/u", $text, $written );

		// A text has most of its words several times, and each needs only one look.
		$found  = empty( $written[0] ) ? array() : $this->in_each( array_map( strval( ... ), array_keys( array_flip( $written[0] ) ) ) );
		$places = array();

		// A regular expression can't have any number of them.
		foreach ( array_chunk( array_keys( $found ), self::MOST_AT_ONCE ) as $some ) {
			$any = implode( '|', array_map( fn ( int|string $word ) => preg_quote( (string) $word, '/' ), $some ) );
			preg_match_all( "/(?<!$letter)(?<!$letter" . self::JOINER . ")(?:$any)(?!$letter)(?!" . self::JOINER . "$letter)/u", $text, $here, PREG_OFFSET_CAPTURE );

			foreach ( $here[0] ?? array() as [ $word, $at ] ) {
				foreach ( $found[ $word ] as [ $start, $end, $which ] ) {
					$places[] = array( $at + $start, $at + $end, $which );
				}
			}
		}

		if ( count( $found ) > self::MOST_AT_ONCE ) {
			sort( $places );
		}

		return $places;
	}

	/**
	 * @param list<string> $words As they are written.
	 *
	 * @return array<int|string, list<array{int, int, int}>> By word: what of it is looked for. Only those with something.
	 */
	private function in_each( array $words ): array {
		$folded = explode( "\n", $this->tokenizer->folded( implode( "\n", $words ) ) );
		$parted = preg_grep( '/' . self::JOINER . '/u', $words );
		$found  = array();

		foreach ( $folded as $i => $term ) {
			$which = isset( $parted[ $i ] ) ? 0 : $this->which( $term );

			if ( $which ) {
				$found[ $words[ $i ] ] = array( array( 0, strlen( $words[ $i ] ), $which ) );
			}
		}

		// Of the words with several parts, only those need a closer look that have one of the terms somewhere.
		$joiners = "/(?<=[\\p{L}\\p{N}])['’ʼ]s\\b|" . self::JOINER . '/u';
		$terms   = array_map( fn ( int|string $term ) => preg_quote( (string) preg_replace( $joiners, '', (string) $term ), '/' ), array_keys( $this->terms + $this->beginnings ) );
		$parted  = preg_grep( '/' . implode( '|', $terms ) . '/', (array) preg_replace( $joiners, '', array_intersect_key( $folded, $parted ) ) );

		foreach ( array_keys( $parted ) as $i ) {
			$found[ $words[ $i ] ] = $this->in_parts( $words[ $i ] );
		}

		return array_filter( $found );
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
			for ( $i = 0; $wanted && $i + $more <= $last; $i++ ) {
				$start = $parts[ $i ][1];
				$here  = array_intersect_key( $this->wanted_in( substr( $word, $start, $ends[ $i + $more ] - $start ) ), $wanted );

				if ( $here ) {
					$places[] = array( $start, $ends[ $i + $more ], array_reduce( $here, fn ( int $all, int $which ) => $all | $which, 0 ) );
				}
			}

			// A term is in every longer piece too.
			foreach ( $places as [ $start, $end ] ) {
				$wanted = array_diff_key( $wanted, $this->wanted_in( substr( $word, $start, $end - $start ) ) );
			}
		}

		if ( $wanted ) {
			return array( array( 0, strlen( $word ), array_reduce( $wanted, fn ( int $all, int $which ) => $all | $which, 0 ) ) );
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

		foreach ( $this->tokenizer->count( $word )->counts as $term => $count ) {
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

		// What is found takes no place, so that the next one can begin with its last character.
		$pattern = '/(?=(' . implode( '|', array_map( fn ( string $term ) => preg_quote( $term, '/' ), $terms ) ) . ')(?!' . self::SIGN . '))/u';
		preg_match_all( $pattern, $text, $found, PREG_OFFSET_CAPTURE );

		return array_map( fn ( array $term ) => array( $term[1], $term[1] + strlen( $term[0] ), $this->characters[ $term[0] ] ), $found[1] );
	}
}
