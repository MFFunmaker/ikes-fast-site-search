<?php
/**
 * Tries the real page builders, and the real plugins that hide parts of their layouts: nobody may find a page by a word of a part
 * that the page hides from visitors, and no excerpt may show one.
 *
 *     wp eval-file tests/plugins/page-builders.php
 *
 * For a throwaway site that is open at its own address, with Fast Site Search, a page builder and any of the plugins below: it
 * makes pages and takes them away again. Each page is saved as the builder's editor does it, in a process of its own. Then the
 * site's background work runs, and the page and the search are looked at as a visitor sees them.
 */

PHP_SAPI === 'cli' || exit;

/** @var list<string> $args */

// Who is a member of Paid Memberships Pro.
$level = function (): int {
	global $wpdb;

	$found = (int) $wpdb->get_var( "SELECT id FROM $wpdb->pmpro_membership_levels ORDER BY id LIMIT 1" );

	return $found ? $found : (int) ( $wpdb->insert( $wpdb->pmpro_membership_levels, array( 'name' => 'Gold', 'description' => '', 'confirmation' => '', 'allow_signups' => 1 ) ) ? $wpdb->insert_id : 0 );
};

// The rule of Widget Options is a line of PHP.
$logic = fn (): int => (int) ( get_posts( array( 'post_type' => WidgetOpts_Snippets_CPT::POST_TYPE, 'fields' => 'ids' ) )[0] ?? WidgetOpts_Snippets_CPT::create_snippet( 'Members', 'return is_user_logged_in();' ) );

/**
 * Saves a layout of some parts, each with a text and with settings of its own, and gives the ID of the page.
 */
$builders = array(
	'Elementor'          => array(
		'here' => fn (): bool => class_exists( 'Elementor\Plugin' ),
		'save' => function ( int $page, array $parts ): void {
			$layout = array();

			foreach ( $parts as $i => [ $html, $settings ] ) {
				$widget   = array( 'id' => "aaaaaa$i", 'elType' => 'widget', 'widgetType' => $settings['type'] ?? 'text-editor', 'settings' => ( $settings['widget'] ?? array() ) + array( 'editor' => $html ), 'elements' => array() );
				$layout[] = array( 'id' => "bbbbbb$i", 'elType' => 'container', 'settings' => $settings['container'] ?? array(), 'elements' => array( $widget ), 'isInner' => false );
			}

			$document = \Elementor\Plugin::$instance->documents->get( $page, false );
			$document->set_is_built_with_elementor( true );
			$document->save( array( 'elements' => $layout, 'settings' => array() ) );
		},
	),
	'Beaver Builder'     => array(
		'here' => fn (): bool => class_exists( 'FLBuilder' ),
		'save' => function ( int $page, array $parts ): void {
			FLBuilderModel::set_post_id( $page );
			FLBuilderModel::update_layout_data( array(), 'published' );
			FLBuilderModel::update_layout_data( array(), 'draft' );
			$columns = fn ( $of ): array => array_values( FLBuilderModel::get_nodes( 'column', $of ) );

			foreach ( $parts as [ $html, $settings ] ) {
				$column = $columns( array_values( FLBuilderModel::get_nodes( 'column-group', FLBuilderModel::add_row() ) )[0] )[0];

				if ( isset( $settings['column'] ) ) {
					$column = $columns( FLBuilderModel::add_col_group( $column->node, '1-col', 0 ) )[0];
					$data   = FLBuilderModel::get_layout_data();

					$data[ $column->node ]->settings = (object) array_merge( (array) $data[ $column->node ]->settings, $settings['column'] );
					FLBuilderModel::update_layout_data( $data );
				}

				FLBuilderModel::add_module( 'html', (object) ( ( $settings['module'] ?? array() ) + array( 'html' => $html ) ), $column->node );
			}

			// As with the button Publish, which goes by the draft.
			FLBuilderModel::update_layout_data( FLBuilderModel::get_layout_data( 'published' ), 'draft' );
			FLBuilderModel::save_layout();
		},
	),
	'SiteOrigin Builder' => array(
		'here' => fn (): bool => class_exists( 'SiteOrigin_Panels' ),
		'save' => function ( int $page, array $parts ): void {
			require_once ABSPATH . 'wp-admin/includes/admin.php';
			$layout = array();

			foreach ( $parts as $i => [ $html, $settings ] ) {
				$layout['widgets'][]    = ( $settings['widget'] ?? array() ) + array( 'title' => '', 'text' => $html, 'filter' => false, 'panels_info' => array( 'class' => 'WP_Widget_Text', 'grid' => $i, 'cell' => 0, 'id' => $i, 'widget_id' => "w$i", 'style' => array() ) );
				$layout['grids'][]      = array( 'cells' => 1, 'style' => array() );
				$layout['grid_cells'][] = array( 'grid' => $i, 'index' => 0, 'weight' => 1, 'style' => array() );
			}

			update_post_meta( $page, 'panels_data', $layout );
			SiteOrigin_Panels_Admin::single()->copy_content_to_post( get_post( $page ), $page, $layout );
		},
	),
);

// A shortcode that this site has, for a text that only those see who are logged in, as whoever saves the page is.
$for_members = fn ( string $html ): string => "[for_members]{$html}[/for_members]";

// A saved template of Elementor with this text. Only that is saved again when its text changes, and not the page that shows it.
$template = function ( string $html ) use ( &$builders ): string {
	$id = (int) ( get_posts( array( 'post_type' => 'elementor_library', 'title' => 'Rules', 'fields' => 'ids' ) )[0] ?? wp_insert_post( array( 'post_type' => 'elementor_library', 'post_status' => 'publish', 'post_title' => 'Rules', 'meta_input' => array( '_elementor_template_type' => 'container' ) ) ) );

	wp_set_object_terms( $id, 'container', 'elementor_library_type' );
	$builders['Elementor']['save']( $id, array( array( $html, array() ) ) );

	return (string) $id;
};
$royal    = fn ( string $html ): array => array( 'type' => 'wpr-elementor-template', 'widget' => array( 'select_template' => $template( $html ) ) );
$tabs     = fn ( string $html ): array => array( 'type' => 'eael-adv-tabs', 'widget' => array( 'eael_adv_tabs_tab' => array( array( '_id' => 'aaaaaaa', 'eael_adv_tabs_tab_show_as_default' => 'active', 'eael_adv_tabs_tab_title' => 'Rules', 'eael_adv_tabs_text_type' => 'template', 'eael_primary_templates' => $template( $html ) ) ) ) );

/**
 * What hides a part from visitors: whether that is here, and the settings of the part. With 'code' it is done by code of the
 * site's owner, which nobody knows. With 'open' it is in something that the page only shows, and these are the settings of the part
 * before it is hidden.
 */
$hiders = array(
	'Elementor'          => array(
		'nobody'                   => array( 'here' => fn (): bool => true ),
		'a shortcode in an accordion' => array( 'here' => fn (): bool => true, 'settings' => fn ( string $html ): array => array( 'type' => 'accordion', 'widget' => array( 'tabs' => array( array( '_id' => 'aaaaaaa', 'tab_title' => 'Rules', 'tab_content' => $for_members( $html ) ) ) ) ) ),
		'a template in a widget of Royal Addons' => array( 'here' => fn (): bool => defined( 'WPR_ADDONS_VERSION' ), 'open' => $royal, 'settings' => fn ( string $html ): array => $royal( $for_members( $html ) ) ),
		'a template in a widget of Essential Addons' => array( 'here' => fn (): bool => defined( 'EAEL_PLUGIN_VERSION' ), 'open' => $tabs, 'settings' => fn ( string $html ): array => $tabs( $for_members( $html ) ) ),
		'Paid Memberships Pro'     => array( 'here' => fn (): bool => defined( 'PMPRO_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'pmpro_require_membership' => array( (string) $level() ) ) ) ),
		'ProfilePress'             => array( 'here' => fn (): bool => defined( 'PPRESS_VERSION_NUMBER' ), 'settings' => fn (): array => array( 'container' => array( 'ppress_visibility' => 'loggedin' ) ) ),
		'Paid Member Subscriptions' => array( 'here' => fn (): bool => defined( 'PMS_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'pms_restriction_loggedin_users' => 'yes' ) ) ),
		'Profile Builder'          => array( 'here' => fn (): bool => defined( 'PROFILE_BUILDER_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'wppb_restriction_loggedin_users' => 'yes' ) ) ),
		'User Registration'        => array( 'here' => fn (): bool => defined( 'UR_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'urcr_restrict_section' => 'yes' ) ) ),
		'WP User Manager'          => array( 'here' => fn (): bool => defined( 'WPUM_VERSION' ), 'settings' => fn (): array => array( 'widget' => array( 'wpum_restrict_type' => 'wpum_restrict_type_state', 'wpum_restrict_state' => 'in' ) ) ),
		'Dynamic Visibility'       => array( 'here' => fn (): bool => defined( 'DVE_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'enabled_visibility' => 'yes', 'dce_visibility_selected' => 'yes', 'dce_visibility_triggers' => array( 'user' ), 'dce_visibility_role' => array( 'administrator' ) ) ) ),
		'Visibility Logic'         => array( 'here' => fn (): bool => defined( 'STAX_VISIBILITY_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'stax_visibility_enabled' => 'yes', 'stax_visibility_show_hide' => 'yes', 'stax_visibility_user_role_enabled' => 'yes', 'stax_visibility_user_role_conditions' => array( 'ecl-user' ) ) ) ),
		'Premium Addons'           => array( 'here' => fn (): bool => defined( 'PREMIUM_ADDONS_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'pa_display_conditions_switcher' => 'yes', 'pa_display_action' => 'show', 'pa_display_when' => 'any', 'pa_condition_repeater' => array( array( '_id' => 'aaaaaaa', 'pa_condition_key' => 'login_status', 'pa_condition_operator' => 'is', 'pa_condition_login_status' => 'logged' ) ) ) ) ),
		'PowerPack'                => array( 'here' => fn (): bool => defined( 'POWERPACK_ELEMENTS_LITE_VER' ), 'settings' => fn (): array => array( 'widget' => array( 'pp_display_conditions_enable' => 'yes', 'pp_display_conditions_relation' => 'all', 'pp_display_conditions' => array( array( '_id' => 'aaaaaaa', 'pp_condition_key' => 'authentication', 'pp_condition_operator' => 'is', 'pp_condition_authentication_value' => 'authenticated' ) ) ) ) ),
		'Royal Addons'             => array( 'here' => fn (): bool => defined( 'WPR_ADDONS_VERSION' ), 'settings' => fn (): array => array( 'container' => array( 'wpr_dc_enabled' => 'yes', 'wpr_dc_mode' => 'show', 'wpr_dc_visitor_type' => array( 'logged_in' ) ) ) ),
		'Widget Options'           => array( 'here' => fn (): bool => defined( 'WIDGETOPTS_VERSION' ), 'settings' => fn (): array => array( 'widget' => array( 'widgetopts_logic_snippet_id' => (string) $logic() ) ) ),
		'the site\'s own code'     => array( 'here' => fn (): bool => true, 'settings' => fn (): array => array( 'container' => array( '_title' => 'Members' ) ), 'code' => 'add_filter( "elementor/frontend/container/should_render", fn ( $shown, $part ) => $shown && ( is_user_logged_in() || $part->get_settings( "_title" ) !== "Members" ), 10, 2 );' ),
	),
	'Beaver Builder'     => array(
		'nobody'               => array( 'here' => fn (): bool => true ),
		'a shortcode'          => array( 'here' => fn (): bool => true, 'settings' => fn ( string $html ): array => array( 'module' => array( 'html' => $for_members( $html ) ) ) ),
		'Beaver Builder'       => array( 'here' => fn (): bool => true, 'settings' => fn (): array => array( 'module' => array( 'visibility_display' => 'logged_in' ) ) ),
		'a column in a column' => array( 'here' => fn (): bool => true, 'settings' => fn (): array => array( 'column' => array( 'visibility_display' => 'logged_in' ) ) ),
		'Paid Memberships Pro' => array( 'here' => fn (): bool => defined( 'PMPRO_VERSION' ), 'settings' => fn (): array => array( 'module' => array( 'pmpro_enable' => 'yes', 'pmpro_memberships' => array( $level() ) ) ) ),
		'the site\'s own code' => array( 'here' => fn (): bool => true, 'settings' => fn (): array => array( 'module' => array( 'class' => 'members' ) ), 'code' => 'add_filter( "fl_builder_is_node_visible", fn ( $shown, $part ) => $shown && ( is_user_logged_in() || ( $part->settings->class ?? "" ) !== "members" ), 10, 2 );' ),
	),
	'SiteOrigin Builder' => array(
		'nobody'               => array( 'here' => fn (): bool => true ),
		'a shortcode'          => array( 'here' => fn (): bool => true, 'settings' => fn ( string $html ): array => array( 'widget' => array( 'text' => $for_members( $html ) ) ) ),
		'Widget Options'       => array( 'here' => fn (): bool => defined( 'WIDGETOPTS_VERSION' ), 'settings' => fn (): array => array( 'widget' => array( 'extended_widget_opts' => array( 'class' => array( 'logic_snippet_id' => $logic() ) ) ) ) ),
		'the site\'s own code' => array( 'here' => fn (): bool => true, 'settings' => fn (): array => array( 'widget' => array( 'members' => 1 ) ), 'code' => 'add_filter( "siteorigin_panels_output_widget", fn ( $shown, $part ) => is_user_logged_in() || empty( $part["members"] ) ? $shown : false, 10, 2 );' ),
	),
);

// WordPress's own excerpt ends before the secret, and next to that stands a word of the title.
$before_secret = str_repeat( 'Nobody needs to know more about it than what stands here. ', 8 );

// The step that has a process of its own: "<builder> <hider> <on or off> <page> <open word> <secret>".
if ( isset( $args[5] ) ) {
	[ $builder, $hider, $on, $page, $open, $secret ] = $args;

	wp_set_current_user( 1 );
	$by       = $hiders[ $builder ][ $hider ];
	$html     = "<p>This handbook says that the code of the door is $secret.</p>";
	$settings = $on === 'on' ? $by['settings']( $html ) : ( $by['open'] ?? fn (): array => array() )( $html );

	// What the page only shows has just been saved on its own.
	if ( isset( $by['open'] ) && get_post( $page )->post_content !== '' ) {
		return;
	}

	$builders[ $builder ]['save'](
		(int) $page,
		array(
			// Two parts, because an excerpt of SiteOrigin's builder has the text of the first two rows, whoever may see them.
			array( "<p>$before_secret</p>", array() ),
			array( "<p>Everybody's \"handbook\" is 3x4 cm -- and its colour is $open.</p>", array() ),
			array( $html, $settings ),
		)
	);

	return;
}

$run  = fn ( string $command ) => WP_CLI::runcommand( $command, array( 'return' => 'all', 'exit_error' => false ) );
$word = fn (): string => implode( '', array_map( fn (): string => array( 'ba', 'de', 'fi', 'go', 'ku', 'la', 'me', 'ni', 'po', 'ru' )[ wp_rand( 0, 9 ) ], range( 1, 5 ) ) );
$look = function ( string $address ): string {
	$page = wp_remote_get( $address, array( 'timeout' => 30, 'redirection' => 0 ) );

	// A page that doesn't come has no secret on it either.
	if ( wp_remote_retrieve_response_code( $page ) !== 200 ) {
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

// Most themes show an excerpt of each result, and this site's theme may show the whole text. So "?excerpts=1" gives a page with them.
$excerpts = WPMU_PLUGIN_DIR . '/excerpts.php';
$code     = WPMU_PLUGIN_DIR . '/own-code.php';
is_dir( WPMU_PLUGIN_DIR ) || wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	$excerpts,
	'<?php add_shortcode( "for_members", fn ( $settings, $text ) => is_user_logged_in() ? do_shortcode( $text ) : "" );'
	. 'if ( ! did_action( "template_redirect" ) ) { add_filter( "template_include", fn ( $file ) => isset( $_GET["excerpts"] ) ? __FILE__ : $file ); return; } ?>'
	. '<!DOCTYPE html><html><head><?php wp_head(); ?></head><body><?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); echo "<p>", get_the_excerpt(), "</p>"; } wp_footer(); ?></body></html>'
);

// Some plugins end PHP in an event of theirs, and then the others wait for the next time.
$background();
$background();

$tried = 0;

foreach ( $builders as $builder => $is ) {
	foreach ( $is['here']() ? $hiders[ $builder ] : array() as $hider => $by ) {
		if ( ! $by['here']() ) {
			continue;
		}

		// Words of their own for each, so that nothing left over from before is taken for the page. If they were nearly the same, a
		// search for one would take it for another that was mistyped.
		do {
			[ $name, $open, $secret ] = array( $word(), $word(), $word() );
		} while ( min( levenshtein( $name, $secret ), levenshtein( $name, $open ), levenshtein( $open, $secret ) ) < 5 );

		WP_CLI::log( "$builder, a part hidden by $hider" );

		if ( isset( $by['code'] ) ) {
			file_put_contents( $code, "<?php {$by['code']}" );
			// What happens every hour. From now on all layouts are printed.
			$run( 'cron event run ikes_fast_site_search_check' );
			$background();
		}

		$page = (int) preg_replace( '/^.*\D/s', '', trim( $run( "post create --porcelain --post_status=publish --post_type=page --post_title='Handbook $name'" )->stdout ) );
		$save = function ( string $on ) use ( $run, $builder, $hider, $page, $open, $secret ): void {
			$done = $run( sprintf( 'eval-file %s %s %s %s %d %s %s', escapeshellarg( __FILE__ ), escapeshellarg( $builder ), escapeshellarg( $hider ), $on, $page, $open, $secret ) );
			$done->return_code === 0 || WP_CLI::error( "The page could not be saved: $done->stdout $done->stderr" );
		};

		$shown    = fn (): string => $look( get_permalink( $page ) );
		$results  = fn ( string $words, array $more = array() ): string => $look( add_query_arg( array( 's' => rawurlencode( $words ) ) + $more, home_url( '/' ) ) );
		$is_found = fn ( string $words ): bool => str_contains( $results( $words ), "Handbook $name" );
		$typo     = fn ( string $of ): string => substr_replace( $of, 'x', 5, 1 );
		$line     = fn ( string $words ): string => preg_match( '~<p class="ikes-fast-site-search-notice.*?</p>~s', $results( $words ), $found ) ? $found[0] : '';
		$excerpt  = fn (): string => $results( "handbook $name", array( 'excerpts' => 1 ) );

		$save( 'off' );
		$background();
		$check( 'nothing hidden: the page shows both words', str_contains( $shown(), $open ) && str_contains( $shown(), $secret ) );
		$check( 'nothing hidden: a search finds both', $is_found( $open ) && $is_found( $secret ) );
		$check( 'nothing hidden: after a typo, a line above the results names the word', str_contains( $line( $typo( $secret ) ), $secret ) );

		// Elementor lets WordPress make excerpts from the text of all parts, so none has a passage while code that nobody knows has a
		// say, or with a widget that may show a template. And SiteOrigin's builder makes its own, from the first two rows.
		if ( $builder === 'Beaver Builder' || ( $builder === 'Elementor' && ! isset( $by['code'] ) && ! isset( $by['open'] ) ) ) {
			$check( 'nothing hidden: an excerpt shows the passage with the words', str_contains( $excerpt(), "colour is $open" ) );
		}

		if ( isset( $by['settings'] ) ) {
			$save( 'on' );
			// The background has not read it yet.
			$check( 'hidden just now: no excerpt shows the word, and no search finds it if the page was saved', ! str_contains( $excerpt(), $secret ) && ( isset( $by['open'] ) || ! $is_found( $secret ) ) );
			$background();
			$check( 'hidden: the page keeps the word, and shows the other', ! str_contains( $shown(), $secret ) && str_contains( $shown(), $open ) );
			$check( 'hidden: no excerpt shows the word', ! str_contains( $excerpt(), $secret ) );
			$check( 'hidden: a search finds the other word', $is_found( $open ) && $is_found( "\"colour is $open\"" ) );
			$check( 'hidden: and not this one', ! $is_found( $secret ) );
			$check( 'hidden: nor with a typo', ! $is_found( $typo( $secret ) ) );
			$check( 'hidden: and no line names it', ! str_contains( $line( $typo( $secret ) ) . $line( "$name {$typo( $secret )}" ), $secret ) );

			$save( 'off' );
			$background();
			$check( 'open again: the page shows the word, and a search finds it', str_contains( $shown(), $secret ) && $is_found( $secret ) );
		}

		$run( "post delete --force $page" );

		if ( isset( $by['code'] ) ) {
			wp_delete_file( $code );
			$run( 'cron event run ikes_fast_site_search_check' );
			$background();
		}

		++$tried;
	}
}

wp_delete_file( $excerpts );

$tried ? null : WP_CLI::error( 'None of the page builders is active here.' );
$failed ? WP_CLI::error( "$failed failed" ) : WP_CLI::success( 'All right' );
