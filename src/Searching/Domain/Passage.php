<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * A piece of a text that shows where the words of a search stand in it. It is plain text and no HTML.
 */
final readonly class Passage {

	/**
	 * @param list<array{string, bool}> $parts            The text in pieces, each with whether it is one of the words.
	 * @param bool                      $is_from_start    Whether the text begins with it.
	 * @param bool                      $is_to_end        Whether the text ends with it.
	 * @param bool                      $begins_in_middle Whether it begins in the middle of a sentence.
	 */
	private function __construct(
		public array $parts,
		public bool $is_from_start,
		public bool $is_to_end,
		public bool $begins_in_middle,
	) {}

	/**
	 * @param list<array{int, int, int}> $places           Of the words, in order. See SearchedWords.
	 * @param int                        $start            Where it begins in the text, in bytes.
	 * @param int                        $end              Where it ends.
	 * @param bool                       $begins_in_middle Whether that is in the middle of a sentence.
	 */
	public static function of( string $text, array $places, int $start, int $end, bool $begins_in_middle = false ): self {
		$parts = array();
		$at    = $start;

		foreach ( self::together( $places ) as [ $from, $to ] ) {
			$from = max( $from, $at );
			$to   = min( $to, $end );

			if ( $from >= $to ) {
				continue;
			}

			if ( $from > $at ) {
				$parts[] = array( substr( $text, $at, $from - $at ), false );
			}

			$parts[] = array( substr( $text, $from, $to - $from ), true );
			$at      = $to;
		}

		if ( $end > $at ) {
			$parts[] = array( substr( $text, $at, $end - $at ), false );
		}

		return new self( $parts, $start === 0, $end === strlen( $text ), $begins_in_middle );
	}

	public function text(): string {
		return implode( '', array_column( $this->parts, 0 ) );
	}

	/**
	 * Without spaces between words, two characters in a row are looked for, and the next two begin with the last one of them.
	 *
	 * @param list<array{int, int, int}> $places
	 *
	 * @return list<array{int, int}> Where a marked piece begins and ends. None of them touches the next one.
	 */
	public static function together( array $places ): array {
		$together = array();
		$last     = -1;

		foreach ( $places as [ $start, $end ] ) {
			if ( $last >= 0 && $start <= $together[ $last ][1] ) {
				$together[ $last ][1] = max( $together[ $last ][1], $end );
			} else {
				$together[] = array( $start, $end );
				++$last;
			}
		}

		return $together;
	}
}
