<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use AAM;

/**
 * On the page of a post it refuses visitors, sends them elsewhere, or shows them another text or a form for a password.
 * Elsewhere, such as in a list of posts, it does not.
 */
final class AdvancedAccessManager extends MembershipPlugin {

	/** Its rules, its settings and its policies. */
	public const array RULES = array( 'aam_settings', 'aam_config', 'aam_policy' );

	public function among( array $post_ids ): array {
		$rules     = AAM::api()->posts( 'visitor' );
		$addresses = AAM::api()->urls( 'visitor' );

		return $this->ask(
			$post_ids,
			fn ( int $post_id ) => $rules->is_restricted( $post_id ) || $rules->is_redirected( $post_id ) || $rules->is_teaser_message_set( $post_id ) || $rules->is_password_protected( $post_id )
				|| $addresses->is_denied( (string) get_permalink( $post_id ) ),
			false
		);
	}
}
