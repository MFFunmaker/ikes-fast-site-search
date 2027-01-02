<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

final class PaidMemberSubscriptions extends MembershipPlugin {

	public const array RULES = array( 'pms-content-restrict-user-status', 'pms-content-restrict-subscription-plan', 'pms-content-restrict-all-subscription-plans' );

	public function among( array $post_ids ): array {
		if ( ! $this->is_filtered_by_others( 'pms_post_restricted_check' ) ) {
			$post_ids = $this->with_fields( $post_ids, self::RULES );
		}

		// Save and restore its request-level restriction caches so the caller's user view is preserved.
		$had_posts   = array_key_exists( 'pms_is_post_restricted_arr', $GLOBALS );
		$had_terms   = array_key_exists( 'pms_is_term_restricted_arr', $GLOBALS );
		$prior_posts = $GLOBALS['pms_is_post_restricted_arr'] ?? null;
		$prior_terms = $GLOBALS['pms_is_term_restricted_arr'] ?? null;

		$GLOBALS['pms_is_post_restricted_arr'] = array(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- It is that plugin's.
		$GLOBALS['pms_is_term_restricted_arr'] = array(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- It is that plugin's.

		try {
			return $this->ask( $post_ids, fn ( int $post_id ) => pms_is_post_restricted( $post_id ) );
		} finally {
			if ( $had_posts ) {
				$GLOBALS['pms_is_post_restricted_arr'] = $prior_posts; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring that plugin's cache.
			} else {
				unset( $GLOBALS['pms_is_post_restricted_arr'] );
			}

			if ( $had_terms ) {
				$GLOBALS['pms_is_term_restricted_arr'] = $prior_terms; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring that plugin's cache.
			} else {
				unset( $GLOBALS['pms_is_term_restricted_arr'] );
			}
		}
	}
}
