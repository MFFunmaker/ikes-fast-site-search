<?php

namespace IkesFastSiteSearch\Searching\Domain;

use IkesFastSiteSearch\Language\Domain\Word;

/**
 * One way to understand a typed word: the terms that may stand for it, and how near each one is.
 */
final readonly class Reading {

	/** "A4" and "42" are words and sizes more often than parts of a product number. */
	private const int SHORTEST_CODE = 3;

	/**
	 * @param array<int|string, KnownTerm> $terms     By text.
	 * @param array<int|string, Closeness> $closeness By text.
	 * @param bool                         $is_code   Whether what was typed looks like a product number.
	 * @param bool                         $is_whole  Whether it takes the parts of a word together.
	 */
	private function __construct(
		private array $terms = array(),
		private array $closeness = array(),
		private bool $is_code = false,
		private bool $is_whole = false,
	) {}

	public static function empty(): self {
		return new self();
	}

	/**
	 * An empty one.
	 *
	 * @param Word $word     The word as it was typed, with all of its parts: the "bag" of "bag-104" is no plain word.
	 * @param bool $is_whole Whether it takes these parts together: "wifi" for "wi-fi".
	 */
	public static function of( Word $word, bool $is_whole = false ): self {
		$written = $word->whole ?? implode( '', $word->terms );

		return new self(
			is_code: $word->is_in_number || ( mb_strlen( $written ) >= self::SHORTEST_CODE && preg_match( '/\p{N}/u', $written ) === 1 ),
			is_whole: $is_whole
		);
	}

	/**
	 * Returns a reading with this term included, unless it is there already as a nearer one.
	 */
	public function with( KnownTerm $term, Closeness $closeness ): self {
		if ( isset( $this->terms[ $term->text ] ) && $closeness->weight() <= $this->closeness[ $term->text ]->weight() ) {
			return $this;
		}

		$terms                 = $this->terms;
		$levels                = $this->closeness;
		$terms[ $term->text ]  = $term;
		$levels[ $term->text ] = $closeness;

		return new self( $terms, $levels, $this->is_code, $this->is_whole );
	}

	/**
	 * Returns a reading with all given terms included at this closeness, keeping any nearer closeness already present.
	 *
	 * @param iterable<KnownTerm> $terms
	 */
	public function with_all( iterable $terms, Closeness $closeness ): self {
		$all     = $this->terms;
		$levels  = $this->closeness;
		$changed = false;

		foreach ( $terms as $term ) {
			if ( ! isset( $all[ $term->text ] ) || $closeness->weight() > $levels[ $term->text ]->weight() ) {
				$all[ $term->text ]    = $term;
				$levels[ $term->text ] = $closeness;
				$changed               = true;
			}
		}

		return $changed ? new self( $all, $levels, $this->is_code, $this->is_whole ) : $this;
	}

	public function is_empty(): bool {
		return ! $this->terms;
	}

	/**
	 * @return array<int|string, KnownTerm> By text.
	 */
	public function terms(): array {
		return $this->terms;
	}

	/**
	 * @return array<int|string, KnownTerm> Those that surely mean the word, by text.
	 */
	public function certain_terms(): array {
		return array_filter( $this->terms, fn ( KnownTerm $term ) => $this->closeness[ $term->text ]->is_certain() );
	}

	/**
	 * @return array<int|string, KnownTerm> Those that are spelled alike, by text.
	 */
	public function corrections(): array {
		return array_filter( $this->terms, fn ( KnownTerm $term ) => $this->closeness[ $term->text ] === Closeness::MISSPELLED );
	}

	/**
	 * Whether a term is a plain word, which says little about a post that has it in a product number. Without any digit, only
	 * exactly what was typed in parts can be such a number: "woo-hoodie".
	 */
	public function is_plain_word( string $term ): bool {
		return ! $this->is_code && ! ( $this->is_whole && ( $this->closeness[ $term ] ?? null ) === Closeness::SAME );
	}

	/**
	 * What to look for in a text to show where it meets this.
	 *
	 * @param string $typed The term that was typed.
	 *
	 * @return list<string> The terms. Those that only go on where the typed one ends are one together: "remi*".
	 */
	public function patterns( string $typed ): array {
		$patterns = array();

		foreach ( $this->closeness as $term => $closeness ) {
			// "wif" is the beginning of "wifi", but its part "wi" begins much more.
			$goes_on = ! $this->is_whole && (string) $term !== $typed && in_array( $closeness, array( Closeness::BEGINNING, Closeness::SAME ), true );

			$patterns[ $goes_on ? "$typed*" : $term ] = true;
		}

		return array_map( strval( ... ), array_keys( $patterns ) );
	}

	/**
	 * @return array<int|string, float> The weight of each term.
	 */
	public function weights(): array {
		return array_map( fn ( Closeness $closeness ) => $closeness->weight(), $this->closeness );
	}
}
