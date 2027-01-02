<?php

namespace IkesFastSiteSearch\Language\Domain;

/**
 * Splits text into terms: lowercase, without accents and punctuation. Posts and searches go through the same rules, or
 * they could never match.
 */
final readonly class Tokenizer {

	/** Longer strings are encoded data, not words. */
	public const int LONGEST = 64;

	/** As many as an ISBN has. "a-b-c-d-e-f" is a list or an address, not a word with several spellings. */
	private const int MOST_PARTS = 5;

	/** "3006" is another way to write "30-06", but "32" is not one of "3-2". */
	private const int SHORTEST_JOINED_NUMBER = 4;

	/** Scripts written without spaces between words, to be put into a class of characters. */
	public const string UNSPACED = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

	/** Articles and pronouns that lose their vowel before another: "l'homme" is "le homme". */
	private const array ELISIONS = array(
		'fr' => '[cdjlmnst]|qu|jusqu|lorsqu|puisqu|quoiqu',
		'it' => '[cdlmnstv]|un|gl|all|coll|dall|dell|nell|sull|quell|quest',
		'ca' => '[dlmnst]',
	);

	/** Common UTF-8 punctuation from HTML entities and editors folded to ASCII before re-checking the ASCII fast path. */
	private const array ASCII_PUNCTUATION = array(
		"\xC2\xA0" => ' ',
		'’'        => "'",
		'ʼ'        => "'",
		'‘'        => ' ',
		'“'        => ' ',
		'”'        => ' ',
		'—'        => ' ',
		'–'        => ' ',
		'…'        => ' ',
		'‐'        => '-',
		'‑'        => '-',
	);

	/** Letters that many people write in either of two ways. */
	private const array SAME_LETTERS = array(
		'ά' => 'α',
		'έ' => 'ε',
		'ή' => 'η',
		'ί' => 'ι',
		'ϊ' => 'ι',
		'ΐ' => 'ι',
		'ό' => 'ο',
		'ύ' => 'υ',
		'ϋ' => 'υ',
		'ΰ' => 'υ',
		'ώ' => 'ω',
		'ς' => 'σ',
		'أ' => 'ا',
		'إ' => 'ا',
		'آ' => 'ا',
		'ى' => 'ي',
		'ة' => 'ه',
		'‐' => '-',
		'‑' => '-',
	);

	/**
	 * Accents and vowel signs that are often left out, in Latin, Greek, Cyrillic, Hebrew and Arabic, and characters that
	 * are not seen. In other scripts the signs are part of the word.
	 */
	private const string UNWRITTEN = '/[\x{0300}-\x{036F}\x{0591}-\x{05BD}\x{05BF}\x{05C1}\x{05C2}\x{05C4}\x{05C5}\x{05C7}\x{0640}\x{064B}-\x{065F}\x{0670}\x{00AD}\x{200C}\x{200D}\x{2060}\x{FEFF}]/u';

	/** @var array<string, string> Regular expressions and what to put in place of what they find. */
	private array $rules;

	/** @var array<string, string> Faster non-Unicode rules for pure ASCII text. */
	private array $ascii_rules;

	public function __construct(
		private AccentFolder $accents,
		string $locale = 'en_US',
	) {
		$elisions = self::ELISIONS[ substr( $locale, 0, 2 ) ] ?? null;

		$this->rules = array(
			...( $elisions ? array( "/(?<![\p{L}\p{N}])(?:$elisions)['’ʼ](?=\p{L})/u" => ' ' ) : array() ),
			// "Browning's" is "browning", and "don't" is "dont".
			"/(?<=[\p{L}\p{N}])['’ʼ]s\b/u" => '',
			"/(?<=\p{L})['’ʼ](?=\p{L})/u"  => '',
			// "1,500" is "1500".
			'/(?<=\d),(?=\d{3}(?!\d))/'    => '',
		);

		$this->ascii_rules = array(
			...( $elisions ? array( "/(?<![a-z0-9])(?:$elisions)'(?=[a-z])/" => ' ' ) : array() ),
			"/(?<=[a-z0-9])'s\b/"       => '',
			"/(?<=[a-z])'(?=[a-z])/"    => '',
			'/(?<=\d),(?=\d{3}(?!\d))/' => '',
		);
	}

	/**
	 * Names these exact rules. An index made with other rules has other terms, and has to be made again.
	 */
	public function name(): string {
		return 'words-3';
	}

	/**
	 * Every term under which a text can be found.
	 */
	public function count( string $text ): TermCounts {
		$counts = array();
		$length = 0;

		foreach ( array_count_values( $this->written_words( $text ) ) as $written => $occurrences ) {
			$word_str = (string) $written;

			// Most words are plain lowercase ASCII and need no splitting.
			if ( strspn( $word_str, 'abcdefghijklmnopqrstuvwxyz0123456789' ) === strlen( $word_str ) ) {
				if ( strlen( $word_str ) <= self::LONGEST ) {
					$counts[ $word_str ] = ( $counts[ $word_str ] ?? 0 ) + $occurrences;
					$length             += $occurrences;
				}

				continue;
			}

			foreach ( $this->split( $word_str, false ) as $word ) {
				foreach ( $word->terms as $term ) {
					if ( $this->is_word_length( $term ) ) {
						$counts[ $term ] = ( $counts[ $term ] ?? 0 ) + $occurrences;
						$length         += $occurrences;
					}
				}

				if ( $word->whole !== null && $this->is_word_length( $word->whole ) ) {
					$counts[ $word->whole ] = ( $counts[ $word->whole ] ?? 0 ) + $occurrences;
				}
			}
		}

		return new TermCounts( $counts, $length );
	}

	/**
	 * What to look for when this is searched.
	 *
	 * @return list<Word>
	 */
	public function words( string $text ): array {
		$words = array();

		foreach ( $this->written_words( $text ) as $written ) {
			// Fast path for plain ASCII query words (avoids preg_split + Unicode CJK regexes per word).
			if ( strspn( $written, 'abcdefghijklmnopqrstuvwxyz0123456789' ) === strlen( $written ) ) {
				if ( strlen( $written ) <= self::LONGEST ) {
					$words[] = new Word( array( $written ) );
				}

				continue;
			}

			$split        = $this->split( $written, true );
			$is_in_number = count( $split ) > 1 && preg_match( '/\p{N}/u', $written ) === 1;

			foreach ( $split as $word ) {
				$terms = array_values( array_filter( $word->terms, $this->is_word_length( ... ) ) );

				if ( ! $terms ) {
					continue;
				}

				$whole   = $word->whole !== null && $this->is_word_length( $word->whole ) ? $word->whole : null;
				$words[] = $terms === $word->terms && $whole === $word->whole && ! $is_in_number
					? $word
					: new Word( $terms, $whole, $word->is_number && $whole !== null, $word->is_start, $is_in_number );
			}
		}

		return $words;
	}

	/**
	 * A text with its letters as the terms have them: small, without accents, and without what nobody sees. All words stay in
	 * their places.
	 */
	public function folded( string $text ): string {
		if ( ! preg_match( '/[\x80-\xFF]/', $text ) ) {
			return strtolower( $text );
		}

		$folded = strtr( $text, self::ASCII_PUNCTUATION );

		if ( ! preg_match( '/[\x80-\xFF]/', $folded ) ) {
			return strtolower( $folded );
		}

		$text = mb_strtolower( $this->accents->fold( mb_scrub( $text ) ) );

		if ( preg_match( '/[\x80-\xFF]/', $text ) ) {
			$text = strtr( preg_replace( self::UNWRITTEN, '', $text ) ?? $text, self::SAME_LETTERS );
		}

		return $text;
	}

	/**
	 * @return list<string> Letters and digits, with single - _ . / between them.
	 */
	private function written_words( string $text ): array {
		$text = $this->folded( $text );

		// Most texts are plain ASCII by now, where everything is faster.
		if ( ! preg_match( '/[\x80-\xFF]/', $text ) ) {
			if ( strpbrk( $text, "'," ) !== false ) {
				$text = preg_replace( array_keys( $this->ascii_rules ), array_values( $this->ascii_rules ), $text ) ?? $text;
			}

			preg_match_all( '~[a-z0-9]++(?:[-_./][a-z0-9]++)*+~', $text, $matches );

			return $matches[0];
		}

		if ( strpbrk( $text, "'’ʼ," ) !== false ) {
			$text = preg_replace( array_keys( $this->rules ), array_values( $this->rules ), $text ) ?? $text;
		}

		preg_match_all( '~[\p{L}\p{N}\p{M}]++(?:[-_./][\p{L}\p{N}\p{M}]++)*+~u', $text, $matches );

		return $matches[0];
	}

	/**
	 * @return list<Word> More than one when the punctuation separates words: "and/or".
	 */
	private function split( string $written, bool $is_search ): array {
		$parts = preg_split( '/[-_]/', $written );
		$words = array();

		foreach ( $parts as $part ) {
			array_push( $words, ...$this->split_part( $part, $is_search ) );
		}

		$is_one_word = count( $parts ) > 1 && count( $parts ) <= self::MOST_PARTS && count( $words ) === count( $parts )
			&& ! preg_match( '~[./]|[' . self::UNSPACED . ']~u', $written );

		if ( ! $is_one_word ) {
			return $words;
		}

		$whole  = implode( '', $parts );
		$number = strlen( $whole ) < self::SHORTEST_JOINED_NUMBER && ! preg_match( '/\D/', $whole );

		return array( new Word( $parts, $number ? $written : $whole, $number ) );
	}

	/**
	 * @return list<Word>
	 */
	private function split_part( string $part, bool $is_search ): array {
		// "3.5" and "3.5mm" have one meaning, and neither 3 nor 5 is part of it.
		if ( preg_match( '~^\d+\.\d+\p{L}*$~u', $part ) ) {
			return array( new Word( array( $part ) ) );
		}

		// "5.56/223" are two numbers, and the first one has a decimal point.
		$pieces = preg_split( preg_match( '~^\d+(?:\.\d+)?(?:/\d+(?:\.\d+)?)+$~', $part ) ? '~/~' : '~[./]~', $part );

		// "12/70" and "2.0.1" are one thing with parts, but "end.next" and "example.com/2026" are separate words.
		if ( count( $pieces ) > 1 && count( $pieces ) <= self::MOST_PARTS && ! preg_match( '~(?<!\d)[./]|[./](?!\d)~', $part ) ) {
			return array( new Word( $pieces, $part, true ) );
		}

		$words = array();

		foreach ( $pieces as $piece ) {
			array_push( $words, ...$this->split_unspaced( $piece, $is_search ) );
		}

		return $words;
	}

	/**
	 * Without spaces nothing shows where a word ends, so such text becomes every two characters in a row. The last one is
	 * also indexed alone, so that every character starts some term and can be found by itself.
	 *
	 * @return list<Word>
	 */
	private function split_unspaced( string $piece, bool $is_search ): array {
		if ( ! preg_match( '/[' . self::UNSPACED . ']/u', $piece ) ) {
			return array( new Word( array( $piece ) ) );
		}

		preg_match_all( '/[' . self::UNSPACED . '\p{M}]+|[^' . self::UNSPACED . ']+/u', $piece, $runs );
		$words = array();

		foreach ( $runs[0] as $run ) {
			if ( ! preg_match( '/^[' . self::UNSPACED . '\p{M}]/u', $run ) ) {
				$words[] = new Word( array( $run ) );
				continue;
			}

			// With its vowel and tone marks, a letter is one character to its readers.
			preg_match_all( '/\X/u', $run, $matches );
			$characters = $matches[0];
			$last       = count( $characters ) - 1;

			if ( $is_search && $last === 0 ) {
				$words[] = new Word( $characters, is_start: true );
				continue;
			}

			// A search needs only as many pairs as cover all of it.
			for ( $i = 0; $i < $last; $i += $is_search ? 2 : 1 ) {
				$words[] = new Word( array( $characters[ $i ] . $characters[ $i + 1 ] ) );
			}

			if ( ! $is_search ) {
				$words[] = new Word( array( $characters[ $last ] ) );
			} elseif ( $last % 2 === 0 ) {
				$words[] = new Word( array( $characters[ $last - 1 ] . $characters[ $last ] ) );
			}
		}

		return $words;
	}

	private function is_word_length( string $term ): bool {
		return strlen( $term ) <= self::LONGEST || mb_strlen( $term ) <= self::LONGEST;
	}
}
