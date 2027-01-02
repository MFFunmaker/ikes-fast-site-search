<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\Document;
use IkesFastSiteSearch\Indexing\Domain\Documents;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;
use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;
use Throwable;
use wpdb;

/**
 * Reads many posts with a few queries, and without filling WordPress's object cache.
 */
final class WpdbDocuments implements Documents {

	/** So much text is read at once at most, or a few very long posts would take all memory. */
	private const int MOST_BYTES = 2_000_000;

	/** Maximum user or taxonomy rows cached in memory during bulk builds to avoid repeated JOINs. */
	private const int MAX_CACHED_USERS = 2000;
	private const int MAX_CACHED_TERMS = 5000;

	/** Maximum bytes of content and excerpt prefetched directly inside after() to avoid a second wp_posts read. */
	private const int INLINE_CONTENT_BYTES = 8192;

	/** So much of a custom field is read. */
	private const int MOST_OF_FIELD = 2_000_000;

	private const string SIZE = 'LENGTH( p.post_content ) + LENGTH( p.post_excerpt )';

	/** Nobody has written more. But a post with pictures inside of its text can have more than PHP has memory. */
	private const string CONTENT = 'LEFT( p.post_content, 10000000 ) AS post_content';

	private readonly SearchablePosts $searchable;

	/** Whether after() has been called, indicating a multi-batch bulk read where upfront table caching pays off. */
	private bool $bulk_mode = false;

	/** Whether to read all posts as if only members may read them. */
	private bool $only_open = false;

	/** @var array<int, array<string, string|null>> Prefetched wp_posts rows from after(). Of a long post, content and excerpt are null. */
	private array $prefetched = array();

	/** @var list<string>|null Meta keys from the corpus that actually exist in postmeta; null until probed. */
	private ?array $present_meta_keys = null;

	/** @var array<int, string>|false|null Author display names by user ID; false when too many users to cache. */
	private array|false|null $authors = null;

	/** @var array<int, array{string, string, int}>|false|null [taxonomy, name, term_id] by term_taxonomy_id; false when too many. */
	private array|false|null $term_map = null;

	public function __construct(
		private readonly Database $db,
		private readonly wpdb $wpdb,
		private readonly Corpus $corpus,
		private readonly ShownText $text,
		private readonly RiskyWork $printing,
		private readonly MembersOnly $members_only,
		private readonly PageBuilders $builders,
	) {
		$this->searchable = new SearchablePosts( $corpus );
	}

	public function read( array $post_ids, bool $only_open = false ): iterable {
		$this->only_open = $only_open;

		try {
			yield from $this->read_as_wanted( $post_ids );
		} catch ( Throwable $error ) {
			// The index keeps what it has of a post that fails. Of one that only members may read now, that may be from the
			// time when everybody could. So such a post never fails on its own: it is read again without other plugins.
			if ( $error instanceof DatabaseError || count( $post_ids ) > 1 || ! $this->members_only->among( $post_ids ) ) {
				throw $error;
			}

			wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );
			$rows = $this->rows_of( $post_ids );

			try {
				$left_out = $this->left_out_of( $rows );
			} catch ( Throwable ) {
				// Nobody can say whether it may be found at all.
				$left_out = $rows;
			}

			if ( $rows ) {
				yield from $this->read_together( $post_ids, $left_out, false );
			}
		}
	}

	/**
	 * Reads the posts with the text that other plugins want in the index.
	 *
	 * @param list<int> $post_ids
	 *
	 * @return iterable<Document>
	 */
	private function read_as_wanted( array $post_ids ): iterable {
		$rows     = $this->rows_of( $post_ids );
		$left_out = $this->left_out_of( $rows );
		$fields   = count( $rows ) > 1 || $this->bulk_mode ? $this->sizes_of_meta( array_keys( array_diff_key( $rows, $left_out ) ) ) : array();
		$group    = array();
		$size     = 0;

		foreach ( $rows as $post_id => $row ) {
			$bytes = isset( $left_out[ $post_id ] ) ? 0 : (int) $row['size'] + ( $fields[ $post_id ] ?? 0 );
			// A new index has the words of many posts in memory. There a long one could end PHP, and nobody would know which it was.
			$is_postponed = $this->bulk_mode && $bytes > ShownText::LONG;

			if ( $group && ( $is_postponed || $size + $bytes > self::MOST_BYTES ) ) {
				yield from $this->read_together( $group, $left_out );
				$group = array();
				$size  = 0;
			}

			if ( $is_postponed ) {
				yield new Document( $post_id, (string) $row['post_type'], (string) $row['post_status'], (string) $row['post_modified'], array(), is_postponed: true );
				continue;
			}

			$group[] = $post_id;
			$size   += $bytes;
		}

		if ( $group ) {
			yield from $this->read_together( $group, $left_out );
		}

		$this->prefetched = array();
	}

	/**
	 * @param array<int, array<string, string|null>> $rows By post ID.
	 *
	 * @return array<int, array<string, string|null>> Those of the posts that another plugin keeps out of the index. It has
	 *     none of their words. But WordPress may still find them, so it does know which of them are for members.
	 */
	private function left_out_of( array $rows ): array {
		if ( ! $rows ) {
			return array();
		}

		/**
		 * Filters which of some posts are indexed. Leave out those that no search should find.
		 *
		 * A post is only looked at again when it changes. If something else decides this, do_action(
		 * 'ikes_fast_site_search_reindex', $post_ids ) has the posts looked at.
		 *
		 * @param list<int> $post_ids Posts that every visitor may read, of the types that are indexed.
		 */
		$wanted = (array) apply_filters( 'ikes_fast_site_search_post_ids', array_keys( $rows ) );

		return array_diff_key( $rows, array_flip( array_map( intval( ... ), $wanted ) ) );
	}

	public function after( int $post_id, int $limit ): array {
		$this->bulk_mode  = true;
		$this->prefetched = array();

		$rows = $this->db->rows(
			'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, p.post_author,
				' . self::SIZE . ' AS size,
				CASE WHEN ' . self::SIZE . ' <= %d THEN p.post_content ELSE NULL END AS post_content,
				CASE WHEN ' . self::SIZE . ' <= %d THEN p.post_excerpt ELSE NULL END AS post_excerpt
			FROM %i p FORCE INDEX (PRIMARY)
			WHERE p.ID > %d AND ' . $this->searchable->condition . ' ORDER BY p.ID LIMIT %d',
			array( self::INLINE_CONTENT_BYTES, self::INLINE_CONTENT_BYTES, $this->wpdb->posts, $post_id, ...$this->searchable->values, $limit )
		);

		$ids = array();

		foreach ( $rows as $row ) {
			$id                      = (int) $row['ID'];
			$ids[]                   = $id;
			$this->prefetched[ $id ] = $row;
		}

		return $ids;
	}

	public function count(): int {
		return (int) $this->db->value( "SELECT COUNT(*) FROM %i p WHERE {$this->searchable->rough_condition}", array( $this->wpdb->posts, ...$this->searchable->values ) );
	}

	public function unprinted(): array {
		return PostPrinter::reasons( $this->printing->given_up() );
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return array<int, array<string, string|null>> Those of the posts that every visitor may read, by ID and in that order:
	 *     what kind they are, when they were changed, and how long their content is.
	 */
	private function rows_of( array $post_ids ): array {
		$known = array_intersect_key( $this->prefetched, array_flip( $post_ids ) );

		// Those that after() has just read, or none.
		if ( count( $known ) === count( $post_ids ) ) {
			return $known;
		}

		return array_column(
			$this->db->rows(
				'SELECT p.ID, p.post_type, p.post_status, p.post_modified, ' . self::SIZE . ' AS size FROM %i p WHERE p.ID IN (' . Database::marks( $post_ids, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
				array( $this->wpdb->posts, ...$post_ids, ...$this->searchable->values )
			),
			null,
			'ID'
		);
	}

	/**
	 * @param non-empty-list<int>                    $post_ids
	 * @param array<int, array<string, string|null>> $left_out    The posts of which the index gets no words, by ID.
	 * @param bool                                   $asks_others Whether other plugins may change what is indexed.
	 *
	 * @return iterable<Document>
	 */
	private function read_together( array $post_ids, array $left_out, bool $asks_others = true ): iterable {
		$authors   = $this->bulk_mode ? $this->author_map() : false;
		$posts     = array_intersect_key( $left_out, array_flip( $post_ids ) );
		$wanted    = array_values( array_diff( $post_ids, array_keys( $posts ) ) );
		$need_full = array();
		$need_body = array();

		foreach ( $wanted as $id ) {
			if ( isset( $this->prefetched[ $id ] ) ) {
				$row = $this->prefetched[ $id ];
				unset( $this->prefetched[ $id ] );
				$posts[ $id ] = $row;

				if ( $row['post_content'] === null ) {
					$need_body[] = $id;
				}
			} else {
				$need_full[] = $id;
			}
		}

		if ( $need_body ) {
			foreach (
				$this->db->rows(
					'SELECT ID, ' . self::CONTENT . ', p.post_excerpt FROM %i p WHERE ID IN (' . Database::marks( $need_body, '%d' ) . ')',
					array( $this->wpdb->posts, ...$need_body )
				) as $row
			) {
				$posts[ (int) $row['ID'] ]['post_content'] = (string) $row['post_content'];
				$posts[ (int) $row['ID'] ]['post_excerpt'] = (string) $row['post_excerpt'];
			}
		}

		if ( $need_full ) {
			$fetched = $authors !== false
				? $this->db->rows(
					'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, ' . self::CONTENT . ', p.post_excerpt, p.post_author
					FROM %i p
					WHERE p.ID IN (' . Database::marks( $need_full, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
					array( $this->wpdb->posts, ...$need_full, ...$this->searchable->values )
				)
				: $this->db->rows(
					'SELECT p.ID, p.post_type, p.post_status, p.post_modified, p.post_title, ' . self::CONTENT . ', p.post_excerpt, p.post_author, u.display_name
					FROM %i p LEFT JOIN %i u ON u.ID = p.post_author
					WHERE p.ID IN (' . Database::marks( $need_full, '%d' ) . ") AND {$this->searchable->condition} ORDER BY p.ID",
					array( $this->wpdb->posts, $this->wpdb->users, ...$need_full, ...$this->searchable->values )
				);

			foreach ( $fetched as $row ) {
				$posts[ (int) $row['ID'] ] = $row;
			}
		}

		ksort( $posts, SORT_NUMERIC );

		// When prefetched rows exist on a site with > MAX_CACHED_USERS, fetch only this batch's author names once.
		$batch_authors = array();

		if ( $authors === false ) {
			$author_ids = array();

			foreach ( $posts as $post ) {
				if ( ! array_key_exists( 'display_name', $post ) ) {
					$uid = (int) ( $post['post_author'] ?? 0 );

					if ( $uid > 0 ) {
						$author_ids[ $uid ] = $uid;
					}
				}
			}

			if ( $author_ids ) {
				$ids = array_values( $author_ids );

				foreach (
					$this->db->rows(
						'SELECT ID, display_name FROM %i WHERE ID IN (' . Database::marks( $ids, '%d' ) . ')',
						array( $this->wpdb->users, ...$ids )
					) as $row
				) {
					$batch_authors[ (int) $row['ID'] ] = (string) $row['display_name'];
				}
			}
		}

		$members_only = array_fill_keys( $this->only_open ? $post_ids : $this->members_only->among( $post_ids ), true );
		$open_wanted  = array_values( array_diff( $wanted, array_keys( $members_only ) ) );
		$fields       = $wanted ? array_replace_recursive( array_fill_keys( $wanted, array() ), $this->taxonomy_terms( $wanted ), $open_wanted ? $this->meta( $open_wanted ) : array() ) : array();

		/**
		 * Filters text to index beside what WordPress has of some posts. With this a plugin can load its own data for all
		 * of them at once.
		 *
		 * @param array<int, array<string, string>> $fields   HTML or plain text by post ID and field name.
		 * @param list<int>                         $post_ids The posts.
		 */
		$fields = $asks_others && $wanted ? (array) apply_filters( 'ikes_fast_site_search_batch_fields', $fields, $wanted ) : $fields;
		$texts  = array();

		foreach ( $posts as $id => $post ) {
			if ( isset( $left_out[ $id ] ) ) {
				$texts[ $id ] = array();
				continue;
			}

			$is_restricted = isset( $members_only[ $id ] );
			$author        = $authors !== false
				? ( $authors[ (int) $post['post_author'] ] ?? '' )
				: ( array_key_exists( 'display_name', $post ) ? (string) $post['display_name'] : ( $batch_authors[ (int) ( $post['post_author'] ?? 0 ) ] ?? '' ) );
			$post_fields   = $is_restricted
				? array_filter( (array) ( $fields[ $id ] ?? array() ), fn ( int|string $field ) => Field::is_open( (string) $field ), ARRAY_FILTER_USE_KEY )
				: (array) ( $fields[ $id ] ?? array() );
			$text          = array_replace(
				array(
					Field::TITLE   => (string) $post['post_title'],
					Field::CONTENT => $is_restricted ? '' : (string) $post['post_content'],
					Field::EXCERPT => $is_restricted ? '' : (string) $post['post_excerpt'],
					Field::AUTHOR  => $author,
				),
				$post_fields
			);

			/**
			 * Filters the text to index for a post. Add a field of your own, or change what a field holds.
			 *
			 * @param array<string, string> $text    HTML or plain text by field name: title, content, excerpt, author,
			 *     meta:<key> and taxonomy:<name>.
			 * @param int                   $post_id The post.
			 */
			$text = $asks_others ? array_filter( (array) apply_filters( 'ikes_fast_site_search_fields', $text, $id ), is_scalar( ... ) ) : $text;

			// Of a post for members only what everybody sees, so its blocks and shortcodes are not printed either.
			$texts[ $id ] = $is_restricted ? array_filter( $text, fn ( int|string $field ) => Field::is_open( (string) $field ), ARRAY_FILTER_USE_KEY ) : $text;
		}

		foreach ( $this->text->of( $texts, $this->builders->hiding_among( $open_wanted ) ) as $id => [ $text, $is_complete ] ) {
			$post = $posts[ $id ];

			yield new Document( $id, (string) $post['post_type'], (string) $post['post_status'], (string) $post['post_modified'], $text, isset( $members_only[ $id ] ), $is_complete && ! $this->only_open, is_kept_out: isset( $left_out[ $id ] ) );
		}
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Term names by post and field.
	 */
	private function taxonomy_terms( array $post_ids ): array {
		if ( ! $this->corpus->taxonomies ) {
			return array();
		}

		$term_map = $this->bulk_mode ? $this->taxonomy_map() : false;

		if ( $term_map !== false ) {
			if ( ! $term_map ) {
				return array();
			}

			$rows = $this->db->rows(
				'SELECT object_id AS post_id, term_taxonomy_id, term_order FROM %i WHERE object_id IN (' . Database::marks( $post_ids, '%d' ) . ') ORDER BY object_id, term_order',
				array( $this->wpdb->term_relationships, ...$post_ids )
			);

			$grouped = array();

			foreach ( $rows as $row ) {
				$tt_id = (int) $row['term_taxonomy_id'];

				if ( ! isset( $term_map[ $tt_id ] ) ) {
					continue;
				}

				[ $taxonomy, $name, $term_id ] = $term_map[ $tt_id ];
				$field_name                    = Field::taxonomy( $taxonomy );

				$grouped[ (int) $row['post_id'] ][ $field_name ][] = array( (int) $row['term_order'], $term_id, $name );
			}

			$fields = array();

			foreach ( $grouped as $post_id => $of_post ) {
				foreach ( $of_post as $field_name => $items ) {
					if ( count( $items ) > 1 ) {
						usort(
							$items,
							static function ( array $a, array $b ): int {
								$by_order = $a[0] <=> $b[0];

								return $by_order !== 0 ? $by_order : ( $a[1] <=> $b[1] );
							}
						);
					}

					$fields[ $post_id ][ $field_name ] = implode( ' ', array_column( $items, 2 ) );
				}
			}

			return $fields;
		}

		return self::joined(
			$this->db->rows(
				'SELECT r.object_id AS post_id, x.taxonomy AS name, t.name AS text FROM %i r
				JOIN %i x ON x.term_taxonomy_id = r.term_taxonomy_id
				JOIN %i t ON t.term_id = x.term_id
				WHERE r.object_id IN (' . Database::marks( $post_ids, '%d' ) . ') AND x.taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')
				ORDER BY r.object_id, r.term_order, t.term_id',
				array( $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $this->wpdb->terms, ...$post_ids, ...$this->corpus->taxonomies )
			),
			Field::taxonomy( ... )
		);
	}

	/**
	 * @param non-empty-list<int> $post_ids
	 *
	 * @return array<int, array<string, string>> Custom fields by post and field.
	 */
	private function meta( array $post_ids ): array {
		$rows = $this->meta_rows( 'post_id, meta_key AS name, LEFT( meta_value, ' . self::MOST_OF_FIELD . ' ) AS text', $post_ids, 'ORDER BY meta_id' );

		// A serialized value is data for a program. Use non-strict check when LEFT() truncated a huge serialized blob.
		return self::joined( array_filter( $rows, fn ( array $row ) => ! is_serialized( $row['text'], mb_strlen( $row['text'] ) < self::MOST_OF_FIELD ) ), Field::meta( ... ) );
	}

	/**
	 * @param list<int> $post_ids
	 *
	 * @return array<int, int> About how many bytes of custom fields will be read, by post. Those without any are left out.
	 */
	private function sizes_of_meta( array $post_ids ): array {
		$sizes = array();

		foreach ( $this->meta_rows( 'post_id, SUM( LEAST( LENGTH( meta_value ), ' . self::MOST_OF_FIELD . ' ) ) AS size', $post_ids, 'GROUP BY post_id' ) as $row ) {
			$sizes[ (int) $row['post_id'] ] = ( $sizes[ (int) $row['post_id'] ] ?? 0 ) + (int) $row['size'];
		}

		return $sizes;
	}

	/**
	 * @param string    $columns Of the custom fields that the index has.
	 * @param list<int> $post_ids
	 * @param string    $end     Of the statement.
	 *
	 * @return list<array<string, string|null>>
	 */
	private function meta_rows( string $columns, array $post_ids, string $end ): array {
		if ( ! $this->corpus->meta_keys || ! $post_ids ) {
			return array();
		}

		$keys = $this->bulk_mode ? $this->existing_meta_keys() : $this->corpus->meta_keys;
		$rows = array();

		foreach ( $keys ? array_chunk( $post_ids, 200 ) : array() as $id_chunk ) {
			foreach ( Database::portions( $keys, 12 ) as $portion ) {
				array_push(
					$rows,
					...$this->db->rows(
						"SELECT $columns FROM %i WHERE post_id IN (" . Database::marks( $id_chunk, '%d' ) . ') AND meta_key IN (' . Database::marks( $portion, '%s' ) . ") $end",
						array( $this->wpdb->postmeta, ...$id_chunk, ...$portion )
					)
				);
			}
		}

		return $rows;
	}

	/**
	 * Probes each configured meta key with LIMIT 1 so WordPress's prefix index meta_key(191) touches at most one row per
	 * key instead of scanning every matching row in wp_postmeta into a DISTINCT temp table.
	 *
	 * @return list<string>
	 */
	private function existing_meta_keys(): array {
		if ( $this->present_meta_keys === null ) {
			$found = array();

			foreach ( Database::portions( array_map( fn ( string $key ) => array( $key, $key ), $this->corpus->meta_keys ), 75 + strlen( $this->wpdb->postmeta ) ) as $chunk ) {
				$branches = array();
				$args     = array();

				foreach ( $chunk as [ $key ] ) {
					$branches[] = '(SELECT %s AS meta_key FROM %i WHERE meta_key = %s LIMIT 1)';
					array_push( $args, $key, $this->wpdb->postmeta, $key );
				}

				$sql = count( $branches ) === 1 ? substr( $branches[0], 1, -1 ) : implode( ' UNION ALL ', $branches );

				foreach ( $this->db->column( $sql, $args ) as $present ) {
					if ( is_string( $present ) ) {
						$found[] = $present;
					}
				}
			}

			$this->present_meta_keys = $found;
		}

		return $this->present_meta_keys;
	}

	/**
	 * @return array<int, string>|false
	 */
	private function author_map(): array|false {
		if ( $this->authors !== null ) {
			return $this->authors;
		}

		$count = (int) $this->db->value( 'SELECT COUNT(*) FROM %i', array( $this->wpdb->users ) );

		if ( $count > self::MAX_CACHED_USERS ) {
			$this->authors = false;

			return false;
		}

		$this->authors = array();

		foreach ( $this->db->rows( 'SELECT ID, display_name FROM %i', array( $this->wpdb->users ) ) as $row ) {
			$this->authors[ (int) $row['ID'] ] = (string) $row['display_name'];
		}

		return $this->authors;
	}

	/**
	 * @return array<int, array{string, string, int}>|false
	 */
	private function taxonomy_map(): array|false {
		if ( $this->term_map !== null ) {
			return $this->term_map;
		}

		$count = (int) $this->db->value(
			'SELECT COUNT(*) FROM %i WHERE taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')',
			array( $this->wpdb->term_taxonomy, ...$this->corpus->taxonomies )
		);

		if ( $count > self::MAX_CACHED_TERMS ) {
			$this->term_map = false;

			return false;
		}

		$this->term_map = array();

		if ( $count === 0 ) {
			return $this->term_map;
		}

		$rows = $this->db->rows(
			'SELECT x.term_taxonomy_id, x.taxonomy, t.name, t.term_id FROM %i x
			JOIN %i t ON t.term_id = x.term_id
			WHERE x.taxonomy IN (' . Database::marks( $this->corpus->taxonomies, '%s' ) . ')',
			array( $this->wpdb->term_taxonomy, $this->wpdb->terms, ...$this->corpus->taxonomies )
		);

		foreach ( $rows as $row ) {
			$this->term_map[ (int) $row['term_taxonomy_id'] ] = array( (string) $row['taxonomy'], (string) $row['name'], (int) $row['term_id'] );
		}

		return $this->term_map;
	}

	/**
	 * @param array<array{post_id: string, name: string, text: string|null}> $rows
	 * @param callable(string): string                                       $field Makes the field's name.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function joined( array $rows, callable $field ): array {
		$fields = array();

		foreach ( $rows as $row ) {
			$fields[ (int) $row['post_id'] ][ $field( $row['name'] ) ][] = $row['text'];
		}

		return array_map( fn ( array $of_post ) => array_map( fn ( array $texts ) => implode( ' ', $texts ), $of_post ), $fields );
	}
}
