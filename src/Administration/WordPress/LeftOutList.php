<?php

namespace IkesFastSiteSearch\Administration\WordPress;

use IkesFastSiteSearch\Administration\Infrastructure\TermsAndPages;
use IkesFastSiteSearch\Searching\Application\Contracts\LeftOut;
use InvalidArgumentException;
use WP_Taxonomy;

/**
 * What the owner has left out of the current site's search, in their own words: "Everything in Trail Reports" instead of
 * "term:12". And what else they could leave out.
 */
final readonly class LeftOutList {

	/** So many single items are named. */
	private const int NAMED = 50;

	/**
	 * @param list<string> $types The post types that can be searched, also those that the owner has left out.
	 */
	public function __construct(
		private LeftOut $left_out,
		private TermsAndPages $names,
		private array $types,
	) {}

	/**
	 * @param list<string> $rules
	 *
	 * @return list<array{rule: string, label: string, posts: int}>
	 */
	public function rules( array $rules ): array {
		return array_map( $this->rule( ... ), $rules );
	}

	/**
	 * @return array{rule: string, label: string, posts: int} With how many posts it leaves out, or would.
	 *
	 * @throws InvalidArgumentException When this is no rule.
	 */
	public function rule( string $rule ): array {
		return array(
			'rule'  => $rule,
			// The one that counts also says whether it is a rule.
			'posts' => $this->left_out->by_rule( $rule, $this->types ),
			'label' => $this->label( $rule ),
		);
	}

	private function label( string $rule ): string {
		[ $kind, $number, $type ] = array( ...explode( ':', $rule ), '' );

		return match ( $kind ) {
			'term'  => $this->label_of_term( (int) $number ),
			'older' => self::label_of_age( (int) $number, self::label_of_type( $type ) ),
			default => $this->label_of_page( (int) $number ),
		};
	}

	private function label_of_term( int $id ): string {
		$term = $this->names->term( $id );

		if ( ! $term ) {
			return __( 'Everything in a category that no longer exists', 'ikes-fast-site-search' );
		}

		// A tag can have the same name as a category.
		$path = $term['kind'] === 'category' ? $term['path'] : self::label_of_taxonomy( $term['kind'] ) . " › $term[path]";

		/* translators: %s: name of a category, with those above it */
		return sprintf( __( 'Everything in %s', 'ikes-fast-site-search' ), $path );
	}

	private static function label_of_age( int $years, string $type ): string {
		return $years === 1
			/* translators: %s: a kind of content, such as "Posts" */
			? sprintf( __( '%s older than a year', 'ikes-fast-site-search' ), $type )
			/* translators: 1: a kind of content, such as "Posts", 2: number of years */
			: sprintf( _n( '%1$s older than %2$s year', '%1$s older than %2$s years', $years, 'ikes-fast-site-search' ), $type, number_format_i18n( $years ) );
	}

	private function label_of_page( int $id ): string {
		$page = $this->names->page( $id );

		if ( ! $page ) {
			return __( 'A page that no longer exists, and its subpages', 'ikes-fast-site-search' );
		}

		// A plugin can have pages of its own, with the same names.
		$path = $page['kind'] === 'page' ? $page['path'] : self::label_of_type( $page['kind'] ) . " › $page[path]";

		/* translators: %s: title of a page, with those above it */
		return sprintf( __( '%s and its subpages', 'ikes-fast-site-search' ), $path );
	}

	private static function label_of_type( string $name ): string {
		return get_post_type_object( $name )->labels->name ?? $name;
	}

	private static function label_of_taxonomy( string $name ): string {
		$taxonomy = get_taxonomy( $name );

		return $taxonomy instanceof WP_Taxonomy ? $taxonomy->labels->name : $name;
	}

	/**
	 * @return int How many posts were left out by themselves.
	 */
	public function one_by_one(): int {
		return $this->left_out->one_by_one( $this->types );
	}

	/**
	 * @return array{items: list<array{title: string, url: string}>, total: int} The newest of these, where each one is edited
	 *     if that can be done, and how many there are.
	 */
	public function single_items(): array {
		$ids = $this->left_out->newest_of_these( $this->types, self::NAMED );
		_prime_post_caches( $ids, false, false );

		return array(
			'items' => array_map(
				fn ( int $id ) => array(
					'title' => SiteSettings::title( $id ),
					'url'   => esc_url_raw( (string) get_edit_post_link( $id, 'raw' ), array( 'http', 'https' ) ),
				),
				$ids
			),
			'total' => $this->one_by_one(),
		);
	}

	/**
	 * @return list<int> The newest posts of a type that are not left out.
	 */
	public function newest_others( string $type, int $most ): array {
		return $this->left_out->newest_others( array( $type ), $most );
	}

	/**
	 * The rules that could be made about a term or a page.
	 *
	 * @param bool   $is_about_pages Or about terms.
	 * @param string $search         A part of the name, or an empty string for all.
	 *
	 * @return array{groups: list<array{label: string, choices: list<array{rule: string, label: string}>}>, has_more: bool}
	 */
	public function choices( bool $is_about_pages, string $search ): array {
		[ $all, $has_more ] = $is_about_pages
			? $this->names->pages( array_values( array_filter( $this->types, is_post_type_hierarchical( ... ) ) ), $search )
			: $this->names->terms( $this->taxonomies(), $search );
		$groups             = array();

		foreach ( $all as $one ) {
			$groups[ $one['kind'] ][] = array(
				'rule'  => ( $is_about_pages ? 'below:' : 'term:' ) . $one['id'],
				'label' => $one['path'],
			);
		}

		return array(
			'groups'   => array_map(
				fn ( string $kind, array $choices ) => array(
					'label'   => $is_about_pages ? self::label_of_type( $kind ) : self::label_of_taxonomy( $kind ),
					'choices' => $choices,
				),
				array_keys( $groups ),
				$groups
			),
			'has_more' => $has_more,
		);
	}

	/**
	 * @return list<string> Those that visitors and the owner can see.
	 */
	private function taxonomies(): array {
		$taxonomies = array_filter( get_object_taxonomies( $this->types, 'objects' ), fn ( WP_Taxonomy $taxonomy ) => $taxonomy->public && $taxonomy->show_ui );

		return array_map( strval( ... ), array_keys( $taxonomies ) );
	}
}
