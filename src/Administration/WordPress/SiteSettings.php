<?php

namespace IkesFastSiteSearch\Administration\WordPress;

use IkesFastSiteSearch\Administration\Domain\CustomField;
use IkesFastSiteSearch\Indexing\Application\Contracts\AddedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use IkesFastSiteSearch\Searching\Application\Contracts\Preview;
use IkesFastSiteSearch\Searching\Application\Contracts\PreviewedPost;
use IkesFastSiteSearch\Searching\Application\Contracts\ResultMarks;
use IkesFastSiteSearch\Searching\Application\Contracts\SearchTuning;
use IkesFastSiteSearch\Shared\Infrastructure\DatabaseError;

/**
 * The current site's settings in the words of its owner: "Categories" instead of "taxonomy:category".
 */
final class SiteSettings {

	/** German makes "oe" of an "ö", and Danish "aa" of an "å". */
	private const array LETTERS = array( 'ä', 'ö', 'ü', 'å', 'æ', 'ø', 'đ', 'ß' );

	/** How many searches to suggest. */
	private const int EXAMPLES = 5;

	/** @var list<AddedField>|null Memoized add-on field declarations for this request. */
	private ?array $added_fields = null;

	public function __construct(
		private readonly IndexManagement $index,
		private readonly SearchTuning $tuning,
		private readonly FieldNames $names,
		private readonly LeftOutList $left_out,
		private readonly ResultMarks $marks,
		private readonly string $locale,
	) {}

	/**
	 * Everything that the page shows.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$status   = $this->status();
		$fields   = $this->fields();
		$types    = $this->types();
		$synonyms = $this->tuning->synonyms();
		$searches = $this->examples( $types, $status['posts'] );
		$search   = $searches[0] ?? '';
		$found    = array_column( array_filter( $types, fn ( array $type ) => $type['is_found'] ), 'name' );
		// Here already, so that the page doesn't start with an empty space.
		$preview = $status['searchable'] && $search !== ''
			? $this->shown( $this->tuning->preview( $search, array_column( $fields, 'weight', 'name' ), $synonyms, $found, $this->tuning->rules() ) )
			: null;

		return array(
			'fields'              => $fields,
			'most'                => $this->tuning->most(),
			'letters'             => array_combine( self::LETTERS, array_map( fn ( string $letter ) => remove_accents( $letter, $this->locale ), self::LETTERS ) ),
			'synonyms'            => $synonyms,
			'types'               => $types,
			'rules'               => $this->left_out->rules( $this->tuning->rules() ),
			'single'              => $this->left_out->one_by_one(),
			'marks'               => $this->marks->current(),
			'mark_styles'         => $this->marks->styles(),
			'results_page'        => $this->marks->page(),
			'theme_colors'        => self::theme_colors(),
			'status'              => $status,
			'search'              => $search,
			'searches'            => $searches,
			'words'               => $this->posts_with( array_merge( ...$synonyms ) ),
			'preview'             => $preview,
			'has_other_weights'   => $this->tuning->has_other_influence(),
			'has_other_contents'  => $this->index->has_other_influence(),
			'unknown_memberships' => $this->index->unknown_memberships(),
		);
	}

	/**
	 * What can be changed on the page, as it is saved now.
	 *
	 * @return array{weights: array<string, float>, labels: array<string, string>, synonyms: list<list<string>>, left_out_types: list<string>, meta_keys: list<string>, rules: list<string>, marks: array<string, mixed>}
	 */
	public function saved(): array {
		$fields = $this->fields();

		return array(
			'weights'        => array_column( $fields, 'weight', 'name' ),
			'labels'         => array_column( $fields, 'label', 'name' ),
			'synonyms'       => $this->tuning->synonyms(),
			'left_out_types' => array_keys( $this->index->types(), false, true ),
			'meta_keys'      => array_map( Field::key( ... ), $this->custom_fields() ),
			'rules'          => $this->tuning->rules(),
			'marks'          => $this->marks->current(),
		);
	}

	/**
	 * @return list<string> Those that the theme offers in the editor, as far as they are written in six digits.
	 */
	private static function theme_colors(): array {
		$colors = array_column( (array) wp_get_global_settings( array( 'color', 'palette', 'theme' ) ), 'color' );

		return array_values( array_unique( array_map( strtolower( ... ), preg_grep( '/^#[0-9a-f]{6}$/i', $colors ) ) ) );
	}

	/**
	 * How the index is doing, only for who may change the settings, because it has the address that starts the work.
	 *
	 * @return array<string, mixed>
	 */
	public function status(): array {
		$index = $this->index->description();

		return array(
			'searchable' => $index->is_searchable,
			'posts'      => $index->posts,
			'waiting'    => $index->waiting,
			'outdated'   => $index->is_outdated,
			'stage'      => $index->stage,
			'read'       => $index->posts_read,
			'expected'   => $index->posts_expected,
			'held_up'    => $index->is_held_up,
			'failures'   => self::with_reasons( $index->failures ),
			'unprinted'  => self::with_reasons( $index->unprinted ),
			// Each one expires within minutes, and a large site takes longer.
			'cron'       => $this->index->cron_url(),
		);
	}

	/**
	 * @param array<int, string> $reasons By post ID.
	 *
	 * @return list<array{title: string, url: string, reason: string}>
	 */
	private static function with_reasons( array $reasons ): array {
		return array_map(
			fn ( int $id, string $reason ) => array(
				'title'  => self::title( $id ),
				'url'    => esc_url_raw( (string) get_edit_post_link( $id, 'raw' ), array( 'http', 'https' ) ),
				'reason' => $reason,
			),
			array_keys( $reasons ),
			$reasons
		);
	}

	/**
	 * In how many posts words are.
	 *
	 * @param list<string> $words
	 *
	 * @return object{}|null With the words as keys. Null as long as nobody knows.
	 */
	public function posts_with( array $words ): ?object {
		$posts = $this->tuning->posts_with( $words );

		return $posts === null ? null : (object) $posts;
	}

	/**
	 * Custom fields that could be searched, the most promising first.
	 *
	 * @param list<CustomField>  $fields
	 * @param array<string, int> $posts  By post type: how many posts were looked at.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function suggested( array $fields, array $posts ): array {
		_prime_post_caches( array_values( array_unique( array_filter( array_column( $fields, 'example' ) ) ) ), false, false );
		$labels = $this->labels( array( ...$this->field_names(), ...array_map( fn ( CustomField $field ) => Field::meta( $field->name ), $fields ) ) );

		return array_map(
			fn ( CustomField $field ) => array(
				'name'       => $field->name,
				'label'      => $labels[ Field::meta( $field->name ) ],
				'kind'       => $field->kind()->value,
				'is_useful'  => $field->kind()->is_searched_for(),
				'is_private' => $field->looks_private(),
				'samples'    => $field->samples,
				'posts'      => array_map(
					fn ( string $type, int $with ) => array(
						'type' => get_post_type_object( $type )->labels->name ?? $type,
						'with' => $with,
						'of'   => max( $with, $posts[ $type ] ?? 0 ),
					),
					array_map( strval( ... ), array_keys( $field->posts ) ),
					$field->posts
				),
				'example'    => $field->example === null ? null : self::benefit( $field->samples[0] ?? '', self::title( $field->example ) ),
			),
			CustomField::by_promise( $fields )
		);
	}

	/**
	 * A search that would start to find a post if its custom field was searched.
	 *
	 * @return array{search: string, title: string}|null Null when the title has all of it, so it is found already.
	 */
	private static function benefit( string $value, string $title ): ?array {
		preg_match_all( '/[\p{L}\d]+(?:[-.\/][\p{L}\d]+)*/u', $value, $words );
		$new = array_values( array_filter( $words[0], fn ( string $word ) => mb_strlen( $word ) > 2 && mb_stripos( $title, $word ) === false ) );

		return $new ? array(
			'search' => mb_strtolower( $new[0] ),
			'title'  => $title,
		) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function shown( ?Preview $preview ): ?array {
		if ( ! $preview ) {
			return null;
		}

		$ids = array_map( fn ( PreviewedPost $post ) => $post->id, $preview->posts );
		_prime_post_caches( $ids );
		_prime_post_caches( array_values( array_unique( array_filter( array_map( get_post_thumbnail_id( ... ), $ids ) ) ) ), false );

		return array(
			'total'        => $preview->total,
			'milliseconds' => round( $preview->milliseconds, 1 ),
			'corrections'  => array_map(
				fn ( int|string $typed, array $meant ) => array(
					'typed' => (string) $typed,
					'meant' => $meant,
				),
				array_keys( $preview->corrections ),
				$preview->corrections
			),
			'posts'        => array_map(
				fn ( PreviewedPost $post ) => array(
					'id'       => $post->id,
					'title'    => self::title( $post->id ),
					'url'      => esc_url_raw( (string) get_permalink( $post->id ), array( 'http', 'https' ) ),
					'image'    => esc_url_raw( (string) get_the_post_thumbnail_url( $post->id, 'thumbnail' ), array( 'http', 'https' ) ),
					'type'     => (string) get_post_type( $post->id ),
					'before'   => $post->before,
					'evidence' => $post->evidence,
				),
				$preview->posts
			),
			'terms'        => $preview->terms,
			'weights'      => (object) $preview->weights,
			'labels'       => (object) array_combine( array_keys( $preview->weights ), array_map( $this->label( ... ), array_map( strval( ... ), array_keys( $preview->weights ) ) ) ),
			'rarities'     => $preview->rarities,
			'needed'       => $preview->needed,
			'leading'      => $preview->leading,
			'saturation'   => $preview->saturation,
			'enough'       => $preview->enough,
			'has_all'      => $preview->has_all,
		);
	}

	/**
	 * @return list<array{name: string, label: string, weight: float, usual: float, is_custom: bool}>
	 */
	private function fields(): array {
		$names   = $this->field_names();
		$custom  = $this->custom_fields();
		$labels  = $this->labels( $names );
		$weights = $this->tuning->weights( $names );
		$usual   = $this->tuning->usual_weights( $names );

		return array_map(
			fn ( string $name ) => array(
				'name'      => $name,
				'label'     => $labels[ $name ],
				'weight'    => $weights[ $name ],
				'usual'     => $usual[ $name ],
				'is_custom' => in_array( $name, $custom, true ),
			),
			$names
		);
	}

	/**
	 * @return list<string> The custom fields that the owner has chosen.
	 */
	private function custom_fields(): array {
		$has_sku = post_type_exists( 'product' );

		return array_values(
			array_filter(
				array_map( Field::meta( ... ), $this->index->meta_keys() ),
				fn ( string $name ) => ! ( $has_sku && $name === Field::SKU )
			)
		);
	}

	/**
	 * What fields can be weighed: those of every post, the site's taxonomies, what other plugins add, and whatever else its
	 * posts have.
	 *
	 * @return list<string>
	 */
	private function field_names(): array {
		try {
			$present = $this->index->fields();
		} catch ( DatabaseError ) {
			// The index is damaged, or a copy of the site came without it. There will be a new one.
			$present = array();
		}

		$custom     = $this->custom_fields();
		$taxonomies = array_filter( $this->index->taxonomies(), fn ( string $name ) => (bool) ( get_taxonomy( $name )->show_ui ?? false ) );
		$others     = array_filter( $present, fn ( string $name ) => ! Field::is_taxonomy( $name ) && ! in_array( $name, $custom, true ) );
		$names      = array(
			Field::TITLE,
			// Also in a shop that is not indexed yet.
			...( post_type_exists( 'product' ) ? array( Field::SKU ) : array() ),
			...array_map( Field::taxonomy( ... ), $taxonomies ),
			Field::EXCERPT,
			Field::CONTENT,
			Field::AUTHOR,
			...array_column( $this->added_fields(), 'name' ),
			...$others,
			...$custom,
		);

		return array_values( array_unique( $names ) );
	}

	/**
	 * What fields are called. Where two are called the same, the key of a custom field or of a taxonomy tells them apart.
	 *
	 * @param list<string> $names
	 *
	 * @return array<string, string> By name.
	 */
	private function labels( array $names ): array {
		$names  = array_unique( $names );
		$plain  = array_combine( $names, array_map( $this->label( ... ), $names ) );
		$labels = $plain;

		// A custom field and a taxonomy can even have the same key.
		foreach ( array( Field::key( ... ), strval( ... ) ) as $more ) {
			$times = array_count_values( $labels );

			foreach ( $labels as $name => $label ) {
				if ( $times[ $label ] > 1 && Field::key( $name ) !== '' ) {
					// A browser shows many spaces as one.
					$labels[ $name ] = "$plain[$name] (" . preg_replace( '/(?<=\s)\s/u', '␣', $more( $name ) ) . ')';
				}
			}
		}

		return $labels;
	}

	private function label( string $field ): string {
		$name = Field::key( $field );

		return match ( true ) {
			$field === Field::TITLE   => __( 'Title', 'ikes-fast-site-search' ),
			$field === Field::CONTENT => __( 'Text', 'ikes-fast-site-search' ),
			$field === Field::EXCERPT => __( 'Excerpt', 'ikes-fast-site-search' ),
			$field === Field::AUTHOR  => __( 'Author', 'ikes-fast-site-search' ),
			$field === Field::SKU     => __( 'Product code (SKU)', 'ikes-fast-site-search' ),
			Field::is_taxonomy( $field ) => get_taxonomy( $name )->labels->name ?? $name,
			Field::is_meta( $field )  => $this->names->of( $name ),
			default                   => $this->label_of_added( $field ),
		};
	}

	/**
	 * What the plugin that adds a field calls it.
	 */
	private function label_of_added( string $name ): string {
		foreach ( $this->added_fields() as $field ) {
			if ( $field->name === $name ) {
				return $field->label();
			}
		}

		return $name;
	}

	/**
	 * @return list<AddedField>
	 */
	private function added_fields(): array {
		return $this->added_fields ??= $this->index->added_fields();
	}

	/**
	 * @return list<array{name: string, label: string, posts: int, is_found: bool}>
	 */
	private function types(): array {
		$types = $this->index->types();

		return array_map(
			fn ( string $name, bool $is_found ) => array(
				'name'     => $name,
				'label'    => get_post_type_object( $name )->labels->name ?? $name,
				'posts'    => (int) ( wp_count_posts( $name )->publish ?? 0 ),
				'is_found' => $is_found,
			),
			array_keys( $types ),
			$types
		);
	}

	/**
	 * Words from the site's own titles, so that the preview has something to show from the start. Those that more posts have
	 * come first, because with them there is more to rank.
	 *
	 * @param list<array{name: string, label: string, posts: int, is_found: bool}> $types
	 *
	 * @return list<string>
	 */
	private function examples( array $types, int $posts_in_index ): array {
		// What a site has most of is what people look for there: products in a shop.
		$counts = array_column( array_filter( $types, fn ( array $type ) => $type['is_found'] ), 'posts', 'name' );
		arsort( $counts );
		$posts = $counts ? $this->left_out->newest_others( (string) array_key_first( $counts ), 4 * self::EXAMPLES ) : array();
		_prime_post_caches( $posts, false, false );

		$words = array();

		foreach ( $posts as $post ) {
			preg_match_all( '/\p{L}{4,}/u', mb_strtolower( self::title( $post ) ), $of_title );
			array_push( $words, ...$of_title[0] );
		}

		$words = array_values( array_unique( $words ) );
		$found = $this->tuning->posts_with( $words ) ?? array_fill_keys( $words, 1 );
		// The index doesn't have the posts that another plugin keeps out of it.
		$words = array_filter( $words, fn ( string $word ) => $found[ $word ] > 0 );
		// Nobody looks for what is almost everywhere, such as "with".
		$telling = array_filter( $words, fn ( string $word ) => $found[ $word ] <= $posts_in_index / 2 );
		$words   = array_values( $telling ? $telling : $words );
		// Stable, so that of words that are equally common the newest comes first.
		usort( $words, fn ( string $a, string $b ) => $found[ $b ] <=> $found[ $a ] );

		return array_slice( $words, 0, self::EXAMPLES );
	}

	public static function title( int $post_id ): string {
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		/* translators: %d: number of a post that has no title */
		return $title === '' ? sprintf( __( 'Post %d, without a title', 'ikes-fast-site-search' ), $post_id ) : $title;
	}
}
