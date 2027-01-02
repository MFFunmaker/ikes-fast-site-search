<?php

namespace IkesFastSiteSearch\Searching\Domain;

use InvalidArgumentException;

/**
 * One thing that a post should have: a typed word, or a part of one such as the "wi" of "wi-fi". A post meets it in any
 * of its readings, and the best one counts.
 */
final readonly class Clause {

	/** @var non-empty-array<int|string, KnownTerm> The terms that tell how common it is. */
	private array $typical_terms;

	/**
	 * @param string                  $word     The tokenized term, such as "wi" for "Wi-Fi".
	 * @param non-empty-list<Reading> $readings None of them empty.
	 * @param float                   $share    How much of a whole word it is.
	 */
	public function __construct(
		public string $word,
		public array $readings,
		public float $share = 1,
	) {
		if ( ! $readings ) {
			throw new InvalidArgumentException( 'A clause needs at least one reading.' );
		}

		$certain = array_replace( ...array_map( fn ( Reading $reading ) => $reading->certain_terms(), $readings ) );

		// A guess may be a very common word, and tells nothing about the one that was typed.
		$this->typical_terms = $certain ? $certain : $this->all_terms();
	}

	/**
	 * In how many posts it is at most.
	 */
	public function most_posts(): int {
		return array_sum( array_map( fn ( KnownTerm $term ) => $term->posts, $this->typical_terms ) );
	}

	/**
	 * How much it says about a post that it meets this: a rare word says more than a common one. This is BM25's inverse
	 * document frequency.
	 *
	 * @param int $all How many posts there are.
	 */
	public function rarity( int $all ): float {
		$with = min( $this->most_posts(), $all );

		return $this->share * log( 1 + ( $all - $with + 0.5 ) / ( $with + 0.5 ) );
	}

	/**
	 * @return list<string>
	 */
	public function terms(): array {
		return array_map( strval( ... ), array_keys( $this->all_terms() ) );
	}

	/**
	 * @return list<string> What to look for in a text to show where it meets this. See Reading.
	 */
	public function patterns(): array {
		return array_values( array_unique( array_merge( ...array_map( fn ( Reading $reading ) => $reading->patterns( $this->word ), $this->readings ) ) ) );
	}

	/**
	 * @return list<string> What was probably meant, when the word is misspelled.
	 */
	public function corrections(): array {
		$guesses = array_replace( ...array_map( fn ( Reading $reading ) => $reading->corrections(), $this->readings ) );

		return count( $guesses ) === count( $this->all_terms() ) ? array_map( strval( ... ), array_keys( $guesses ) ) : array();
	}

	/**
	 * @return non-empty-array<int|string, KnownTerm>
	 */
	private function all_terms(): array {
		return array_replace( ...array_map( fn ( Reading $reading ) => $reading->terms(), $this->readings ) );
	}
}
