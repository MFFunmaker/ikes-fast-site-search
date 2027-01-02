<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use Jetpack_Memberships;

/**
 * The newsletter of Jetpack, which can keep posts for its subscribers.
 */
final class Jetpack extends MembershipPlugin {

	public const array RULES = array( '_jetpack_newsletter_access', '_jetpack_memberships_contains_paywalled_content', 'jetpack_paywall_rules', 'jetpack_active_modules' );

	/** This puts the paywall where the text of a post would be. Without it everybody reads all posts. */
	private const string PAYWALL = 'Automattic\Jetpack\Extensions\Subscriptions\add_paywall';

	public function among( array $post_ids ): array {
		return has_filter( 'the_content', self::PAYWALL ) ? $this->ask( $post_ids, fn ( int $post_id ) => Jetpack_Memberships::get_post_access_level( $post_id ) !== 'everybody' ) : array();
	}
}
