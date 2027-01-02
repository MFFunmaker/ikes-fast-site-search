<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use Closure;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * A plugin that keeps posts for members. Its own function decides which. But most of these functions need several queries
 * for a post, so first one query finds the posts that can have a rule at all.
 */
abstract class MembershipPlugin {

	/** Each statement that changes a rule has one of these words in it. They are names of custom fields, options and tables. */
	public const array RULES = array();

	final public function __construct(
		protected readonly Database $db,
		protected readonly wpdb $wpdb,
	) {}

	/**
	 * Nobody is logged in while this is asked.
	 *
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return list<int> Those of them that only members may read.
	 */
	abstract public function among( array $post_ids ): array;

	/**
	 * Asks the plugin about each of some posts.
	 *
	 * @param list<int>           $post_ids
	 * @param Closure(int): bool  $is_members_only
	 * @param bool                $has_fields      Whether the plugin looks at custom fields. All of them are loaded then.
	 *
	 * @return list<int>
	 */
	final protected function ask( array $post_ids, Closure $is_members_only, bool $has_fields = true ): array {
		$post_ids = array_values( array_unique( $post_ids ) );

		_prime_post_caches( $post_ids, true, $has_fields );

		return array_values( array_filter( $post_ids, $is_members_only ) );
	}

	/**
	 * Whether other code uses one of the plugin's filters. Then it can keep any post for members, whatever the data says.
	 */
	final protected function is_filtered( string ...$filters ): bool {
		return (bool) array_filter( $filters, has_filter( ... ) );
	}

	/**
	 * The same for a filter that the plugin itself uses once.
	 */
	final protected function is_filtered_by_others( string $filter ): bool {
		return count( array_merge( ...array_values( $GLOBALS['wp_filter'][ $filter ]->callbacks ?? array() ) ) ) > 1;
	}

	/**
	 * @param non-empty-list<int>    $post_ids
	 * @param non-empty-list<string> $keys
	 *
	 * @return list<int> Those of the posts that have one of these custom fields, or a term that has.
	 */
	final protected function with_fields( array $post_ids, array $keys ): array {
		$posts = Database::marks( $post_ids, '%d' );
		$names = Database::marks( $keys, '%s' );

		return $this->posts(
			"SELECT post_id FROM %i WHERE post_id IN ($posts) AND meta_key IN ($names)
			UNION SELECT r.object_id FROM %i r JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id JOIN %i m ON m.term_id = x.term_id
			WHERE r.object_id IN ($posts) AND m.meta_key IN ($names)",
			array( $this->wpdb->postmeta, ...$post_ids, ...$keys, $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $this->wpdb->termmeta, ...$post_ids, ...$keys )
		);
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 * @param list<string>        $types
	 *
	 * @return list<int> Those of the posts that have one of these types.
	 */
	final protected function of_types( array $post_ids, array $types ): array {
		return $types ? $this->posts(
			'SELECT ID FROM %i WHERE ID IN (' . Database::marks( $post_ids, '%d' ) . ') AND post_type IN (' . Database::marks( $types, '%s' ) . ')',
			array( $this->wpdb->posts, ...$post_ids, ...$types )
		) : array();
	}

	/**
	 * @param string           $sql  A statement that gives posts.
	 * @param list<int|string> $args
	 *
	 * @return list<int>
	 */
	final protected function posts( string $sql, array $args ): array {
		return array_map( intval( ... ), $this->db->column( $sql, $args ) );
	}

	/**
	 * For a plugin that looks at WordPress's current post, whichever post it is asked about.
	 *
	 * @param Closure(): bool $ask
	 */
	final protected function while_current( int $post_id, Closure $ask ): bool {
		$before          = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- It is put back below.

		try {
			return $ask();
		} finally {
			$GLOBALS['post'] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This puts it back.
		}
	}
}
