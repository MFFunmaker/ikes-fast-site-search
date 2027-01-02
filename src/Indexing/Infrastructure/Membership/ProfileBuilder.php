<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final class ProfileBuilder extends MembershipPlugin {

	public const array RULES = array( 'wppb-content-restrict-user-status', 'wppb-content-restrict-user-role', 'wppb_content_restriction_settings' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered_by_others( 'wppb_content_restriction_post_check' ) ) {
			$post_ids = $this->with_fields( $post_ids, array( 'wppb-content-restrict-user-status', 'wppb-content-restrict-user-role' ) );
		}

		return $this->ask( $post_ids, wppb_content_restriction_is_post_restricted( ... ) );
	}
}
