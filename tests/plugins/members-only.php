<?php
/**
 * Tries the real membership plugins: nobody may find a post by a word that its page keeps from visitors.
 *
 *     wp eval-file tests/plugins/members-only.php
 *
 * For a throwaway site that is open at its own address, with Fast Site Search and at least one of the plugins below: it makes
 * posts and rules and takes them away again, also some rules that were there before. Each rule is set and taken back with the
 * plugin's own functions, in a process of its own. Then the site's background work runs, and the page and the search are looked
 * at as a visitor sees them.
 */

PHP_SAPI === 'cli' || exit;

/** @var list<string> $args */

$cc_rule = function ( bool $on, string $name, array $options ): void {
	foreach ( get_posts( array( 'post_type' => 'cc_restriction', 'numberposts' => -1, 'fields' => 'ids' ) ) as $rule ) {
		wp_delete_post( $rule, true );
	}

	if ( $on ) {
		$rule = wp_insert_post( array( 'post_type' => 'cc_restriction', 'post_status' => 'publish', 'post_title' => 'Members only' ) );
		update_post_meta(
			$rule,
			'restriction_settings',
			array(
				'userStatus'       => 'logged_in',
				'protectionMethod' => 'replace',
				'conditions'       => array(
					'logicalOperator' => 'or',
					'items'           => array( array( 'id' => 'a', 'type' => 'rule', 'name' => $name, 'options' => $options, 'notOperand' => false ) ),
				),
			)
		);
	}
};

$ppress_rule = function ( bool $on, string $condition, array $value ): void {
	$sql = \ProfilePress\Core\Classes\PROFILEPRESS_sql::class;

	foreach ( (array) $sql::get_meta_data_by_key( 'content_restrict_data' ) as $rule ) {
		if ( $rule ) {
			$sql::delete_meta_data( $rule['id'] );
		}
	}

	if ( $on ) {
		$sql::add_meta_data(
			'content_restrict_data',
			array(
				'title'            => 'Members only',
				'is_active'        => 'true',
				'is_new'           => 'true',
				'content'          => array( 'a' => array( 'b' => array( 'condition' => $condition, 'value' => $value ) ) ),
				'exempt'           => array(),
				'access_condition' => array( 'who_can_access' => 'login', 'noaccess_action' => 'message', 'noaccess_action_message_type' => 'global' ),
			)
		);
	}
};

$um_rule = function ( bool $on, string $kind, int $id ): void {
	$options                                       = (array) get_option( 'um_options', array() );
	$options['restricted_access_post_metabox']     = array( 'post' => 1, 'page' => 1 );
	$options['restricted_access_taxonomy_metabox'] = array( 'category' => 1, 'post_tag' => 1 );
	update_option( 'um_options', $options );
	$on ? update_metadata( $kind, $id, 'um_content_restriction', array( '_um_custom_access_settings' => '1', '_um_accessible' => '2', '_um_access_roles' => array(), '_um_access_hide_from_queries' => '0', '_um_noaccess_action' => '0', '_um_restrict_by_custom_message' => '0' ) ) : delete_metadata( $kind, $id, 'um_content_restriction' );
};

$pmpro_level = function (): int {
	global $wpdb;
	$level = (int) $wpdb->get_var( "SELECT id FROM $wpdb->pmpro_membership_levels ORDER BY id LIMIT 1" );

	if ( ! $level ) {
		$wpdb->insert( $wpdb->pmpro_membership_levels, array( 'name' => 'Gold', 'description' => '', 'confirmation' => '', 'allow_signups' => 1 ) );
		$level = (int) $wpdb->insert_id;
	}

	return $level;
};

$uam_rule = function ( bool $on, string $type, int $id ): void {
	global $userAccessManager;
	$groups = $userAccessManager->getUserGroupHandler();
	$group  = array_values( $groups->getUserGroups() )[0] ?? null;

	if ( ! $group ) {
		$group = $userAccessManager->getUserGroupFactory()->createUserGroup();
		$group->setName( 'Members' );
		$group->setDescription( '' );
		$group->setIpRange( '' );
		$group->save();
	}

	$on ? $group->addObject( $type, $id ) : $group->removeObject( $type, $id );
};

$s2_rule = function ( bool $on, string $kind, string $value ): void {
	// Without a page where people sign up it protects nothing.
	$options = array( 'membership_options_page' => (string) get_page_by_path( 'sample-page' )->ID, "level1_$kind" => $on ? $value : '' );
	update_option( 'ws_plugin__s2member_options', array_merge( (array) get_option( 'ws_plugin__s2member_options' ), $options ) );
};

$aam_rule = function ( bool $on, int $post, Closure $set ): void {
	$rules = AAM::api()->posts( 'visitor' );
	$on ? $set( $rules ) : $rules->reset( $post );
};

/*
 * For each plugin: is it here, and its rules. The rule "post" is for one post, "category" for the posts of a category, "type"
 * for all pages, "parent" for a page whose parent page is protected, and "course" for a course. Any other is for one post too.
 */
$plugins = array(
	'Members'                  => array(
		'here'   => fn (): bool => function_exists( 'members_set_post_roles' ),
		'post'   => fn ( bool $on, int $post ) => $on ? members_set_post_roles( $post, array( 'editor' ) ) : members_delete_post_roles( $post ),
		'parent' => fn ( bool $on, int $post ) => $on ? members_set_post_roles( $post, array( 'editor' ) ) : members_delete_post_roles( $post ),
	),
	'Ultimate Member'          => array(
		'here'     => fn (): bool => function_exists( 'UM' ),
		'post'     => fn ( bool $on, int $post ) => $um_rule( $on, 'post', $post ),
		'category' => fn ( bool $on, int $post, int $category ) => $um_rule( $on, 'term', $category ),
	),
	'Paid Memberships Pro'     => array(
		'here'     => fn (): bool => function_exists( 'pmpro_has_membership_access' ),
		'post'     => function ( bool $on, int $post ) use ( $pmpro_level ): void {
			wp_set_current_user( 1 );
			$request = new WP_REST_Request( 'POST', '/pmpro/v1/post_restrictions' );
			$request->set_body_params( array( 'post_id' => $post, 'level_ids' => $on ? array( $pmpro_level() ) : array() ) );
			rest_do_request( $request );
		},
		'category' => function ( bool $on, int $post, int $category ) use ( $pmpro_level ): void {
			pmpro_updateMembershipCategories( $pmpro_level(), $on ? array( $category ) : array() );
			do_action( 'pmpro_save_membership_level', $pmpro_level() );
		},
	),
	'Simple Membership'        => array(
		'here'     => fn (): bool => class_exists( 'SwpmProtection', false ),
		'post'     => fn ( bool $on, int $post ) => $on ? SwpmProtection::apply_protection_to_post( $post ) : SwpmProtection::get_instance()->remove( array( $post ), 'post' )->save(),
		'category' => fn ( bool $on, int $post, int $category ) => ( $on ? SwpmProtection::get_instance()->apply( array( $category ), 'category' ) : SwpmProtection::get_instance()->remove( array( $category ), 'category' ) )->save(),
	),
	'WP-Members'               => array(
		'here' => fn (): bool => function_exists( 'wpmem_is_blocked' ),
		'post' => fn ( bool $on, int $post ) => update_post_meta( $post, '_wpmem_block', $on ? '1' : '0' ),
		'type' => function ( bool $on ): void {
			$settings                  = get_option( 'wpmembers_settings' );
			$settings['block']['page'] = $on ? 1 : 0;
			update_option( 'wpmembers_settings', $settings );
		},
	),
	'Restrict Content'         => array(
		'here'     => fn (): bool => function_exists( 'rcp_is_restricted_content' ),
		'post'     => fn ( bool $on, int $post ) => $on ? update_post_meta( $post, 'rcp_user_level', array( 'subscriber' ) ) : delete_post_meta( $post, 'rcp_user_level' ),
		'category' => fn ( bool $on, int $post, int $category ) => $on ? update_term_meta( $category, 'rcp_restricted_meta', array( 'access_level' => '2' ) ) : delete_term_meta( $category, 'rcp_restricted_meta' ),
		'type'     => fn ( bool $on ) => $on ? update_option( 'rcp_restricted_post_types', array( 'page' => array( 'user_level' => array( 'all' ) ) ) ) : delete_option( 'rcp_restricted_post_types' ),
	),
	// The plugin still has its old version in it, and uses that one on sites that already did.
	'Restrict Content, old'    => array(
		'here' => fn (): bool => function_exists( 'rcMetaDisplayNone' ),
		'post' => fn ( bool $on, int $post ) => update_post_meta( $post, 'rcp_user_level', $on ? 'Subscriber' : 'None' ),
	),
	'Groups'                   => array(
		'here' => fn (): bool => class_exists( 'Groups_Post_Access', false ),
		'post' => function ( bool $on, int $post ): void {
			$group = Groups_Group::read_by_name( 'Premium' );
			$group = $group ? $group->group_id : Groups_Group::create( array( 'name' => 'Premium' ) );
			Groups_Post_Access::update( array( 'post_id' => $post, 'groups_read' => $on ? array( $group ) : array() ) );
		},
	),
	'Paid Member Subscriptions' => array(
		'here'     => fn (): bool => function_exists( 'pms_is_post_restricted' ),
		'post'     => fn ( bool $on, int $post ) => $on ? update_post_meta( $post, 'pms-content-restrict-user-status', 'loggedin' ) : delete_post_meta( $post, 'pms-content-restrict-user-status' ),
		'category' => fn ( bool $on, int $post, int $category ) => $on ? update_term_meta( $category, 'pms-content-restrict-user-status', 'loggedin' ) : delete_term_meta( $category, 'pms-content-restrict-user-status' ),
	),
	'ProfilePress'             => array(
		'here'     => fn (): bool => defined( 'PPRESS_VERSION_NUMBER' ),
		'post'     => fn ( bool $on, int $post ) => $ppress_rule( $on, 'post_selected', array( (string) $post ) ),
		'category' => fn ( bool $on, int $post, int $category ) => $ppress_rule( $on, 'post_w_category', array( (string) $category ) ),
		'type'     => fn ( bool $on ) => $ppress_rule( $on, 'page_all', array() ),
	),
	'Content Control'          => array(
		'here'     => fn (): bool => function_exists( 'ContentControl\content_is_restricted' ),
		'post'     => fn ( bool $on, int $post ) => $cc_rule( $on, 'content_is_selected_post', array( 'selected' => array( $post ) ) ),
		'category' => fn ( bool $on, int $post, int $category ) => $cc_rule( $on, 'content_is_post_with_category', array( 'selected' => array( $category ) ) ),
		'type'     => fn ( bool $on ) => $cc_rule( $on, 'content_is_page', array() ),
	),
	'User Access Manager'      => array(
		'here'     => fn (): bool => isset( $GLOBALS['userAccessManager'] ),
		'post'     => fn ( bool $on, int $post ) => $uam_rule( $on, 'post', $post ),
		'category' => fn ( bool $on, int $post, int $category ) => $uam_rule( $on, 'category', $category ),
		'parent'   => fn ( bool $on, int $post ) => $uam_rule( $on, 'page', $post ),
	),
	'Advanced Access Manager'  => array(
		'here'     => fn (): bool => class_exists( 'AAM', false ),
		'post'     => fn ( bool $on, int $post ) => $aam_rule( $on, $post, fn ( $rules ) => $rules->deny( $post, 'read' ) ),
		'redirect' => fn ( bool $on, int $post ) => $aam_rule( $on, $post, fn ( $rules ) => $rules->set_redirect( $post, array( 'type' => 'url_redirect', 'redirect_url' => home_url( '/?sign-up' ) ) ) ),
		'teaser'   => fn ( bool $on, int $post ) => $aam_rule( $on, $post, fn ( $rules ) => $rules->set_teaser_message( $post, 'Only for members.' ) ),
		'password' => fn ( bool $on, int $post ) => $aam_rule( $on, $post, fn ( $rules ) => $rules->set_password( $post, 'open' ) ),
		'address'  => fn ( bool $on, int $post ) => $on ? AAM::api()->urls( 'visitor' )->deny( wp_make_link_relative( get_permalink( $post ) ) ) : AAM::api()->urls( 'visitor' )->reset(),
	),
	'Profile Builder'          => array(
		'here'     => fn (): bool => function_exists( 'wppb_content_restriction_is_post_restricted' ),
		'post'     => fn ( bool $on, int $post ) => $on ? update_post_meta( $post, 'wppb-content-restrict-user-status', 'loggedin' ) : delete_post_meta( $post, 'wppb-content-restrict-user-status' ),
		'category' => fn ( bool $on, int $post, int $category ) => $on ? update_term_meta( $category, 'wppb-content-restrict-user-status', 'loggedin' ) : delete_term_meta( $category, 'wppb-content-restrict-user-status' ),
	),
	'LifterLMS'                => array(
		'here'   => fn (): bool => function_exists( 'llms_is_post_restricted_by_membership' ),
		'post'   => function ( bool $on, int $post ): void {
			$level = get_posts( array( 'post_type' => 'llms_membership', 'fields' => 'ids' ) )[0] ?? wp_insert_post( array( 'post_type' => 'llms_membership', 'post_status' => 'publish', 'post_title' => 'Gold' ) );
			update_post_meta( $post, '_llms_is_restricted', $on ? 'yes' : 'no' );
			update_post_meta( $post, '_llms_restricted_levels', $on ? array( $level ) : array() );
		},
		// Visitors see its excerpt in place of its text.
		'course' => fn ( bool $on, int $post ) => wp_update_post( array( 'ID' => $post, 'post_excerpt' => $on ? 'Come and learn with us.' : '' ) ),
	),
	's2Member'                 => array(
		'here'     => fn (): bool => function_exists( 'is_permitted_by_s2member' ),
		'post'     => fn ( bool $on, int $post ) => $s2_rule( $on, 'posts', (string) $post ),
		'category' => fn ( bool $on, int $post, int $category ) => $s2_rule( $on, 'catgs', (string) $category ),
		'type'     => fn ( bool $on ) => $s2_rule( $on, 'posts', 'all-pages' ),
	),
	'Kit'                      => array(
		'here' => fn (): bool => function_exists( 'WP_ConvertKit' ),
		'post' => fn ( bool $on, int $post ) => update_post_meta( $post, '_wp_convertkit_post_meta', array( 'form' => '-1', 'landing_page' => '', 'tag' => '', 'restrict_content' => $on ? 'product_12' : '' ) ),
	),
	// Only a site that is connected to WordPress.com has the newsletter, or one that says so.
	'Jetpack'                  => array(
		'here' => fn (): bool => function_exists( 'jetpack_subscriptions_load' ),
		'post' => fn ( bool $on, int $post ) => $on ? update_post_meta( $post, '_jetpack_newsletter_access', 'subscribers' ) : delete_post_meta( $post, '_jetpack_newsletter_access' ),
	),
);

// The steps that have a process of their own: "set <plugin> <rule> <on or off> <post> <category>" and "find <word>".
if ( isset( $args[4] ) ) {
	$plugins[ $args[0] ][ $args[1] ]( $args[2] === 'on', (int) $args[3], (int) $args[4] );

	return;
}

if ( isset( $args[0] ) ) {
	wp_set_current_user( 1 );
	echo 'found: ' . implode( ', ', wp_list_pluck( get_posts( array( 's' => $args[0], 'post_type' => post_type_exists( 'course' ) ? array( 'post', 'page', 'course' ) : array( 'post', 'page' ), 'suppress_filters' => false ) ), 'post_title' ) );

	return;
}

$run  = fn ( string $command ) => WP_CLI::runcommand( $command, array( 'return' => 'all', 'exit_error' => false ) );
$word = fn (): string => implode( '', array_map( fn (): string => array( 'ba', 'de', 'fi', 'go', 'ku', 'la', 'me', 'ni', 'po', 'ru' )[ wp_rand( 0, 9 ) ], range( 1, 5 ) ) );
$look = function ( string $address ): string {
	$page = wp_remote_get( $address, array( 'timeout' => 30, 'redirection' => 0 ) );

	// A page that doesn't come has no secret on it either.
	if ( ! wp_remote_retrieve_response_code( $page ) || wp_remote_retrieve_response_code( $page ) >= 500 ) {
		WP_CLI::error( "$address has to be open, but gives: " . ( is_wp_error( $page ) ? $page->get_error_message() : wp_remote_retrieve_response_code( $page ) ) );
	}

	return wp_remote_retrieve_body( $page );
};

$failed = 0;
$check  = function ( string $what, bool $is_right ) use ( &$failed ): void {
	$failed += $is_right ? 0 : 1;
	WP_CLI::log( ( $is_right ? '  ok      ' : '  FAILED  ' ) . $what );
};

// The clock of a virtual machine may be put back by most of a second, and then an event of just now is not due yet.
$background = function () use ( $run ): void {
	sleep( 1 );
	$run( 'cron event run --due-now' );
};

// Most themes show an excerpt of each result, and this site's theme shows the whole text. So "?excerpts=1" gives a page with them.
$page = WPMU_PLUGIN_DIR . '/excerpts.php';
is_dir( WPMU_PLUGIN_DIR ) || wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	$page,
	'<?php if ( ! did_action( "template_redirect" ) ) { add_filter( "template_include", fn ( $file ) => isset( $_GET["excerpts"] ) ? __FILE__ : $file ); return; } ?>'
	. '<!DOCTYPE html><html><head><?php wp_head(); ?></head><body><?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); echo "<p>", get_the_excerpt(), "</p>"; } wp_footer(); ?></body></html>'
);

// WordPress's own excerpt ends before the secret, and next to that stands a word of the title.
$before_secret = str_repeat( 'Nobody needs to know more about it than what stands here. ', 8 );

$category = (int) ( term_exists( 'Lounge', 'category' )['term_id'] ?? wp_insert_term( 'Lounge', 'category' )['term_id'] );
$tried    = 0;

// Some plugins end PHP in an event of theirs, and then the others wait for the next time.
$background();
$background();

foreach ( $plugins as $plugin => $rules ) {
	if ( ! $rules['here']() ) {
		continue;
	}

	unset( $rules['here'] );

	foreach ( $rules as $rule => $set ) {
		// Words of their own for each rule, so that nothing left over from before is taken for the post. If they were nearly the
		// same, a search for the secret would take it for a mistyped name, and rightly find the post by its title.
		$secret = $word();
		do {
			$name = $word();
		} while ( levenshtein( $name, $secret ) < 5 );
		$create = function ( string $title, int $parent = 0, string $more = '' ) use ( $run, $rule, $secret, $before_secret ): int {
			$type = array( 'type' => 'page', 'parent' => 'page', 'course' => 'course' )[ $rule ] ?? 'post';
			$made = $run( "post create --porcelain --post_status=publish --post_type=$type --post_parent=$parent --post_title='$title' --post_content='{$before_secret}This handbook says that the code of the door is $secret.' $more" );

			// PHP's own notices about WP-CLI may stand before the number.
			return (int) preg_replace( '/^.*\D/s', '', trim( $made->stdout ) );
		};
		$parent = $rule === 'parent' ? $create( 'Parent' ) : 0;
		$post   = $create( "Handbook $name", $parent, $rule === 'category' ? "--post_category=$category" : '' );
		$step   = fn ( string $on ) => $run( sprintf( 'eval-file %s %s %s %s %d %d', escapeshellarg( __FILE__ ), escapeshellarg( $plugin ), $rule, $on, $parent ? $parent : $post, $category ) );

		$is_shown = fn (): bool => str_contains( $look( get_permalink( $post ) ), $secret );
		$by_admin = function ( string $words ) use ( $run, $name ): bool {
			$done = $run( sprintf( 'eval-file %s %s', escapeshellarg( __FILE__ ), $words ) );

			if ( ! str_contains( $done->stdout, 'found:' ) ) {
				WP_CLI::error( "The search for $words ended with: $done->stdout $done->stderr" );
			}

			return str_contains( $done->stdout, "found: Handbook $name" );
		};
		$results  = fn ( string $words, array $more = array() ): string => $look( add_query_arg( array( 's' => rawurlencode( $words ) ) + $more, home_url( '/' ) ) );
		$is_found = fn ( string $words, array $more = array() ): bool => str_contains( $results( $words, $more ), "Handbook $name" );
		$typo     = fn ( string $of ): string => substr_replace( $of, 'x', 5, 1 );
		// WP-Members only keeps the word from the page of the post itself. A theme can still print it in any list.
		$line     = fn ( string $words ): string => preg_match( '~<p class="ikes-fast-site-search-notice.*?</p>~s', $results( $words ), $found ) ? $found[0] : '';
		$excerpt  = fn (): string => $results( "handbook $name", array( 'excerpts' => 1 ) );
		$phrase   = "\"door is $secret\"";
		$feed     = array( 'feed' => 'rss2', 'withcomments' => 1 );

		WP_CLI::log( "$plugin, rule for a $rule" );

		$run( "comment create --comment_post_ID=$post --comment_author=Reader --comment_content='Thank you.' --comment_approved=1" );
		// WP-Members keeps all posts for members until somebody decides otherwise.
		$step( 'off' );
		$background();
		$check( 'open: the page shows the word, and a search finds it', $is_shown() && $is_found( $secret ) && $is_found( $phrase ) && $is_found( $secret, $feed ) );

		$check( 'open: after a typo, a line above the results names the word', str_contains( $line( $typo( $secret ) ), $secret ) );

		$shown = $excerpt();
		$check( 'open: an excerpt shows the passage, with its words marked', str_contains( $shown, '>handbook</mark> says that the code of the door is ' ) && str_contains( $shown, $secret ) );

		$step( 'on' );
		// The index has not read it again yet.
		$check( 'protected just now: no excerpt shows the word', ! str_contains( $excerpt(), $secret ) );
		$background();
		$check( 'protected: the page keeps the word', ! $is_shown() );
		$check( 'protected: no excerpt shows the word', ! str_contains( $excerpt(), $secret ) );
		$check( 'protected: a search doesn\'t find the word', ! $is_found( $secret ) );
		$check( 'protected: the index has the title, whoever asks', $by_admin( $name ) );
		$check( 'protected: and not the word', ! $by_admin( $secret ) );
		$check( 'protected: nor with a typo', ! $is_found( $typo( $secret ) ) );
		$check( 'protected: and no line names the word', ! str_contains( $line( $typo( $secret ) ) . $line( "$name {$typo( $secret )}" ), $secret ) );
		// Some plugins leave the post out of the results, and some show another title.
		$after_typo = $results( $typo( $name ) );
		$check( 'protected: nor a word of its title, unless that is shown', str_contains( $after_typo, "Handbook $name" ) || ! str_contains( $after_typo, $name ) );
		$check( 'protected: nor in quotes, where WordPress itself searches', ! $is_found( $phrase ) );
		$check( 'protected: nor does a feed of comments show it', ! $is_found( $secret, $feed ) );
		WP_CLI::log( '          the title ' . ( $is_found( $name ) ? 'is still found' : 'isn\'t found either: the plugin leaves the post out of searches' ) );

		$step( 'off' );
		$background();
		$check( 'open again: the page shows the word, and a search finds it', $is_shown() && $is_found( $secret ) );

		$run( "post delete --force $post " . ( $parent ? $parent : '' ) );

		++$tried;
	}
}

wp_delete_file( $page );

$tried ? null : WP_CLI::error( 'None of the plugins is active here.' );
$failed ? WP_CLI::error( "$failed failed" ) : WP_CLI::success( 'All right' );
