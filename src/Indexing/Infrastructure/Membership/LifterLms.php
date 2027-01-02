<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final class LifterLms extends MembershipPlugin {

	public const array RULES = array( '_llms_is_restricted', '_llms_restricted_levels', '_llms_sales_page_content', 'lifterlms_membership_required' );

	public function among( array $post_ids ): array {
		// The whole site can be for members too.
		if ( ! get_option( 'lifterlms_membership_required' ) ) {
			$post_ids = array( ...$this->with_fields( $post_ids, array( '_llms_is_restricted' ) ), ...$this->of_types( $post_ids, get_post_types_by_support( 'llms-sales-page' ) ) );
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => llms_is_post_restricted_by_membership( $post_id ) || llms_is_post_restricted_by_sitewide_membership( $post_id ) || self::has_sales_page( $post_id ) );
	}

	/**
	 * Whether visitors see something else than the text of a course or membership: its excerpt, or another page.
	 */
	private static function has_sales_page( int $post_id ): bool {
		if ( ! post_type_supports( (string) get_post_type( $post_id ), 'llms-sales-page' ) ) {
			return false;
		}

		$kind = get_post_meta( $post_id, '_llms_sales_page_content_type', true );

		return in_array( $kind, array( '', 'content' ), true ) ? (string) get_post_field( 'post_excerpt', $post_id, 'raw' ) !== '' : llms_get_post( $post_id )->has_sales_page_redirect();
	}
}
