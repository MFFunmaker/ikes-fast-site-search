<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final class S2Member extends MembershipPlugin {

	public const array RULES = array( 'ws_plugin__s2member_options', 's2member_ccaps_req' );

	public function among( array $post_ids ): array {
		// A rule can be about anything, such as a part of the address.
		return $this->ask( $post_ids, fn ( int $post_id ) => ! is_permitted_by_s2member( $post_id, 'singular' ) );
	}
}
