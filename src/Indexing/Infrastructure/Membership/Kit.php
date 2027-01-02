<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use ConvertKit_Post;

/**
 * Kit, which was called ConvertKit. It keeps posts for the subscribers of a newsletter, or for those who have bought something.
 */
final class Kit extends MembershipPlugin {

	public const array RULES = array( '_wp_convertkit_post_meta' );

	public function among( array $post_ids ): array {
		return $this->ask( $this->with_fields( $post_ids, self::RULES ), fn ( int $post_id ) => ( new ConvertKit_Post( $post_id ) )->restrict_content_enabled() );
	}
}
