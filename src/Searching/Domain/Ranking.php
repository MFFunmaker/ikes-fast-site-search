<?php

namespace IkesFastSiteSearch\Searching\Domain;

/**
 * The posts that a search finds, with their scores.
 */
final readonly class Ranking {

	/**
	 * @param array<int, float> $scores      By post, in any order.
	 * @param list<Clause>      $clauses     What was looked for, first what a post is asked to have.
	 * @param int               $needed      How many of the clauses that are.
	 * @param int               $leading     How many of those bring in posts that meet no other one.
	 * @param list<float>       $rarities    How much each clause says about a post.
	 * @param int|null          $exact_total How many posts there are, when only the best ones are here.
	 * @param list<string>      $nowhere     Terms the search asked for that only ineligible posts contain.
	 */
	public function __construct(
		private array $scores,
		public array $clauses = array(),
		public int $needed = 0,
		public int $leading = 0,
		public array $rarities = array(),
		private ?int $exact_total = null,
		public array $nowhere = array(),
	) {}

	/**
	 * @return list<string> Every term that a post could be found by.
	 */
	public function terms(): array {
		return array_values( array_unique( array_merge( ...array_map( fn ( Clause $clause ) => $clause->terms(), $this->clauses ) ) ) );
	}

	/**
	 * A word that a post can do without, such as "with", is not one that somebody has misspelled.
	 *
	 * @return array<int|string, list<string>> By typed word that the site doesn't have: the words that were looked for
	 *     instead.
	 */
	public function corrections(): array {
		$corrections = array();

		foreach ( array_slice( $this->clauses, 0, $this->needed ) as $clause ) {
			$found = $clause->corrections();

			if ( $found ) {
				$corrections[ $clause->word ] = $found;
			}
		}

		return $corrections;
	}

	/**
	 * What to look for in a text to show why a post was found. A word that a post can do without is not among them.
	 *
	 * @return list<list<string>> For each word its patterns, and the word first that says most about a post. See Reading.
	 */
	public function patterns(): array {
		$rarities = array_slice( $this->rarities, 0, $this->needed );
		$patterns = array();
		arsort( $rarities );

		foreach ( array_keys( $rarities ) as $i ) {
			$of_word = $this->clauses[ $i ]->patterns();

			// Somebody may have typed the same word twice.
			$patterns[ implode( ' ', $of_word ) ] = $of_word;
		}

		return array_values( $patterns );
	}

	public function total(): int {
		return $this->exact_total ?? count( $this->scores );
	}

	/**
	 * How many posts are here. That is all of them, or as many of the best ones as were wanted.
	 */
	public function kept(): int {
		return count( $this->scores );
	}

	/**
	 * @return list<int> All posts, in no order.
	 */
	public function posts(): array {
		return array_keys( $this->scores );
	}

	/**
	 * The best posts first. Of posts with the same score the newer one, which has the higher ID, comes first.
	 *
	 * @param int      $skipped How many to leave out from the start.
	 * @param int|null $count   How many to give, or null for all others.
	 *
	 * @return list<int>
	 */
	public function best( int $skipped, ?int $count ): array {
		$total   = count( $this->scores );
		$skipped = max( 0, $skipped );

		if ( $count === 0 || $skipped >= $total ) {
			return array();
		}

		$wanted = $count === null ? $total : min( $total, $skipped + min( max( 0, $count ), $total ) );

		return array_slice( array_keys( self::top( $this->scores, $wanted ) ), $skipped, $count );
	}

	/**
	 * The same from the other end: the last post first.
	 *
	 * @return list<int>
	 */
	public function last( int $skipped, ?int $count ): array {
		$turned = array();

		foreach ( $this->scores as $post_id => $score ) {
			$turned[ -$post_id ] = -$score;
		}

		return array_map( fn ( int $post_id ) => -$post_id, ( new self( $turned ) )->best( $skipped, $count ) );
	}

	/**
	 * Only the posts after one of them and before another one, where these are given. When such a post is not found any more
	 * nobody can say what comes after it, so there are none.
	 */
	public function between( ?int $after, ?int $before ): self {
		$highest = $after === null ? INF : $this->scores[ $after ] ?? null;
		$lowest  = $before === null ? -INF : $this->scores[ $before ] ?? null;
		$between = array();

		if ( $highest === null || $lowest === null ) {
			return new self( array() );
		}

		foreach ( $this->scores as $post_id => $score ) {
			$is_after  = $score < $highest || ( $score === $highest && $post_id < $after );
			$is_before = $score > $lowest || ( $score === $lowest && $post_id > $before );

			if ( $is_after && $is_before ) {
				$between[ $post_id ] = $score;
			}
		}

		return new self( $between );
	}

	/**
	 * The best of some posts, in the same order. Sorting a hundred thousand to show ten takes longer than everything else.
	 *
	 * @param array<int, float> $scores By post.
	 *
	 * @return array<int, float>
	 */
	public static function top( array $scores, int $count ): array {
		if ( $count >= count( $scores ) / 4 ) {
			return array_slice( self::sorted( $scores ), 0, $count, true );
		}

		$top      = array();
		$least    = -INF;
		$least_id = PHP_INT_MIN;

		foreach ( $scores as $post_id => $score ) {
			$value = (float) $score;

			if ( $value > $least || ( $value === $least && $post_id > $least_id ) ) {
				$top[ $post_id ] = $score;

				if ( count( $top ) >= 4 * $count + 100 ) {
					$top      = array_slice( self::sorted( $top ), 0, $count, true );
					$least    = (float) end( $top );
					$least_id = (int) array_key_last( $top );
				}
			}
		}

		return array_slice( self::sorted( $top ), 0, $count, true );
	}

	/**
	 * Sorts by descending score, breaking equal-score ties by descending post ID in a single arsort() plus linear tie pass.
	 *
	 * @param array<int, float> $scores
	 *
	 * @return array<int, float>
	 */
	private static function sorted( array $scores ): array {
		if ( count( $scores ) < 2 ) {
			return $scores;
		}

		arsort( $scores );

		// Fast linear check: if no equal-score tie has an ascending post ID, skip tie-group re-sorting completely.
		$has_inversion = false;
		$prev_score    = null;
		$prev_id       = PHP_INT_MAX;

		foreach ( $scores as $post_id => $score ) {
			if ( $score === $prev_score && $post_id > $prev_id ) {
				$has_inversion = true;
				break;
			}

			$prev_score = $score;
			$prev_id    = $post_id;
		}

		if ( ! $has_inversion ) {
			return $scores;
		}

		$sorted    = array();
		$tie_group = array();
		$group_val = null;

		foreach ( $scores as $post_id => $score ) {
			if ( $tie_group && $score !== $group_val ) {
				if ( count( $tie_group ) > 1 ) {
					krsort( $tie_group );
				}

				$sorted   += $tie_group;
				$tie_group = array();
			}

			$group_val             = $score;
			$tie_group[ $post_id ] = $score;
		}

		if ( $tie_group ) {
			if ( count( $tie_group ) > 1 ) {
				krsort( $tie_group );
			}

			$sorted += $tie_group;
		}

		return $sorted;
	}
}
