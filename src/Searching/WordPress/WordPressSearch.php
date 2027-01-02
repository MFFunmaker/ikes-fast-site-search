<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use WP_Query;

/**
 * A search that WP_Query is about to run: the parts of its SQL that ask for the words, so that they can be told from
 * the rest, and what is found instead.
 */
final class WordPressSearch {

	/**
	 * A text or comment in SQL, as a pattern. What somebody typed may look like SQL itself, and be 100 KB long there.
	 * WordPress puts it in single quotes, other plugins may use double ones, and plugins may inject SQL comments containing
	 * stray quotes that would otherwise desynchronize literal parsing.
	 */
	private const string LITERAL = "'(?:[^'\\\\]++|\\\\.|'')*+'" . '|"(?:[^"\\\\]++|\\\\.|"")*+"|/\*.*?\*/|--(?:[ \t\r]|$)[^\n]*|#[^\n]*';

	/** The conditions on the words, exactly as WordPress wrote them. */
	public readonly string $conditions;

	/** The order by relevance, or an empty string when the query has another. */
	public string $order = '';

	/** The whole statement, before other plugins see it. */
	public string $request = '';

	/** What is in the statement so that it only gives the posts of the page. Empty when it gives others. */
	public string $only = '';

	/** @var list<int>|null The posts of the page, when WordPress need not look for them any more. */
	public ?array $page = null;

	/** How many posts there are on all pages, when WordPress can't count them. */
	public ?int $total = null;

	/** Whether the original query had a LIMIT clause. */
	public bool $has_limits = false;

	/** Whether found_posts_query was short-circuited to avoid a database round-trip. */
	public bool $skipped_found_query = false;

	/** Whether Fast Site Search answered this query's clauses (preventing competing search plugins from overwriting it). */
	public bool $is_answered = false;

	/** Whether another plugin wants WordPress to answer. Then it finds what plugins keep out of the index, too. Null until somebody was asked. */
	public ?bool $is_for_wordpress = null;

	/** What the index has found instead of misspelled words. */
	public ?Corrections $corrections = null;

	/** What the index has looked for. Null when somebody else has found the posts. */
	public ?SearchedWords $words = null;

	/** Memoized SQL conditions with string literals and comments emptied. */
	private ?string $stripped = null;

	public function __construct( string $conditions ) {
		$this->conditions = $conditions;
	}

	/**
	 * Whether it asks for something that the index can't tell: words next to each other, or words that must not be there.
	 */
	public function needs_exact_text( WP_Query $query ): bool {
		if ( $query->get( 'exact' ) || $query->get( 'sentence' ) || str_contains( $this->without_literals(), ' NOT LIKE ' ) ) {
			return true;
		}

		// WordPress splits a search at its spaces, except inside quotation marks. When there is nothing worth looking for, or
		// more than nine words, it takes the whole search as one, but nobody has asked for that.
		foreach ( (array) $query->get( 'search_terms' ) as $term ) {
			if ( $term !== $query->get( 's' ) && preg_match( '/\S\s+\S/', $term ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>|null The fields that it is limited to, or null when it searches all that WordPress would.
	 */
	public function fields(): ?array {
		$sql     = $this->without_literals();
		$columns = array(
			Field::TITLE   => 'post_title',
			Field::EXCERPT => 'post_excerpt',
			Field::CONTENT => 'post_content',
		);
		$used    = array_keys( array_filter( $columns, fn ( string $column ) => str_contains( $sql, ".$column LIKE " ) ) );

		return count( $used ) === count( $columns ) ? null : $used;
	}

	/**
	 * @return Engine The same one, limited to these fields.
	 */
	public function limit( Engine $engine ): Engine {
		$fields = $this->fields();

		return $fields === null ? $engine : $engine->only( $fields );
	}

	/**
	 * The same statement, but of some posts it only gets to see the title, whatever other plugins have made of it.
	 *
	 * @param array<string, string> $clauses
	 * @param string                $which   A condition that is true for these posts.
	 *
	 * @return array<string, string>
	 */
	public function on_titles( array $clauses, string $which ): array {
		$title  = '( 1 = 1 ' . self::on_title( $this->conditions, '1 = 1' ) . ' )';
		$around = array_map( fn ( string $sql ) => self::on_title( $sql, $which ), explode( $this->conditions, $clauses['where'] ?? '' ) );

		// WordPress's own conditions are chosen as a whole, which is much quicker than one column after the other.
		$where = implode( " AND IF( $which, $title, ( 1 = 1 $this->conditions ) ) ", $around );

		return array(
			// Another plugin may have changed them, or look for the words elsewhere too, even with an OR outside of all parentheses.
			'where'   => " AND ( 1 = 1 $where ) AND IF( $which, $title, 1 = 1 )",
			'orderby' => self::on_title( $clauses['orderby'] ?? '', $which ),
		) + $clauses;
	}

	/**
	 * SQL for which the content and the excerpt of some posts are empty. What a full text index has of them counts as found.
	 */
	private static function on_title( string $sql, string $which ): string {
		$text   = self::LITERAL;
		$match  = '\bMATCH\b[^\'"]*?\bAGAINST\s*(\((?:(?:' . $text . ')|[^()\'"]|(?1))*+\))';
		$column = '(?:(?:\w+|`[^`]+`)\.)*`?\bpost_(?:content(?:_filtered)?|excerpt)\b`?';

		return preg_replace_callback(
			"~$text|$match|$column~is",
			fn ( array $found ) => match ( true ) {
				str_contains( '\'"/-#', $found[0][0] ) => $found[0],
				isset( $found[1] )                     => "IF( $which, 1, $found[0] )",
				default                                => "IF( $which, '', $found[0] )",
			},
			$sql
		) ?? ' AND 1 = 0'; // Rather nothing at all than a condition less.
	}

	/**
	 * Conditions with quoted literals and comments emptied so user search text or plugin comments can't mimic SQL fragments.
	 */
	private function without_literals(): string {
		return $this->stripped ??= (string) preg_replace( '~' . self::LITERAL . '~s', "''", $this->conditions );
	}
}
