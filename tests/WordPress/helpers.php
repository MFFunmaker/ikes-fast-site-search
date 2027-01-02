<?php

use IkesFastSiteSearch\Indexing\Application\Contracts\IndexDescription;
use IkesFastSiteSearch\Indexing\Application\DescribeIndex;
use IkesFastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Plugin;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use IkesFastSiteSearch\Searching\WordPress\CorrectionNotice;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;

const A_CLASSIC_THEME = '<!DOCTYPE html><html><head><?php wp_head(); ?></head><body><main><h1>Results</h1><div><?php while ( have_posts() ) { the_post(); the_title( "<h2>", "</h2>" ); } ?></div></main><?php wp_footer(); ?></body></html>';
const THE_RESULTS     = '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';
const A_BLOCK_THEME   = '<!-- wp:group {"tagName":"main"} --><main class="wp-block-group"><!-- wp:query-title {"type":"search"} /-->' . THE_RESULTS . '</main><!-- /wp:group -->';

/**
 * An empty site with an empty index that is ready.
 */
function empty_site(): void {
	global $wpdb;

	foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->comments, $wpdb->commentmeta ) as $table ) {
		$wpdb->query( "DELETE FROM $table" );
	}

	$wpdb->query( "DELETE t, x FROM $wpdb->terms t JOIN $wpdb->term_taxonomy x USING ( term_id ) WHERE t.slug <> 'uncategorized'" );
	$wpdb->query( "DELETE FROM $wpdb->users WHERE user_login <> 'admin'" );
	// A test that failed may still have these.
	$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name = 'ikes_fast_site_search_lock' OR option_name LIKE 'ikes\\_fast\\_site\\_search\\_printing%'" );
	wp_cache_flush();
	wp_set_current_user( 0 );
	_set_cron_array( array() );
	array_map( delete_option( ... ), array( 'ikes_fast_site_search_tuning', 'ikes_fast_site_search_selection', 'ikes_fast_site_search_marks' ) );
	new_request();
	check_everything();

	// The test before this one may have left a half-made index, which is finished first and compared with the site next time.
	if ( index()->posts > 0 ) {
		check_everything();
	}

	if ( ! index()->is_searchable || index()->posts > 0 || index()->waiting > 0 || index()->stage !== null ) {
		throw new RuntimeException( 'The index did not get ready: ' . wp_json_encode( index() ) );
	}

	$wpdb->last_error = '';
}

/**
 * The plugin as it is at the start of a request: it remembers nothing of the one before.
 */
function new_request(): void {
	take_plugin_away();
	( new Plugin() )->boot( WP_PLUGIN_DIR . '/ikes-fast-site-search/ikes-fast-site-search.php' );
}

/**
 * From here on it is as if the plugin was not there.
 */
function take_plugin_away(): void {
	foreach ( $GLOBALS['wp_filter'] as $hook => $listeners ) {
		foreach ( $listeners->callbacks as $priority => $callbacks ) {
			foreach ( array_column( $callbacks, 'function' ) as $callback ) {
				if (
					( $callback instanceof Closure && str_starts_with( (string) ( new ReflectionFunction( $callback ) )->getClosureScopeClass()?->getName(), 'IkesFastSiteSearch\\' ) )
					|| ( is_array( $callback ) && isset( $callback[0] ) && is_object( $callback[0] ) && str_starts_with( get_class( $callback[0] ), 'IkesFastSiteSearch\\' ) )
				) {
					remove_filter( $hook, $callback, $priority );
				}
			}
		}
	}
}

/**
 * What happens when a request is over: the plugin indexes what the request changed.
 */
function end_request(): void {
	do_action( 'shutdown' );
	new_request();
}

/**
 * The work that was left for the background, in a request of its own.
 */
function background_work(): void {
	expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse();
	wp_clear_scheduled_hook( 'ikes_fast_site_search_work' );
	new_request();
	do_action( 'ikes_fast_site_search_work' );
}

/**
 * Runs the events that are due, as WP-Cron does, each in a request of its own. Also those of the next second, because the clock
 * of a virtual machine may have been put back a little since somebody asked for them.
 */
function run_events(): void {
	foreach ( _get_cron_array() as $time => $hooks ) {
		foreach ( $time > time() + 1 ? array() : $hooks as $hook => $events ) {
			foreach ( str_starts_with( $hook, 'ikes_fast_site_search' ) && $hook !== 'ikes_fast_site_search_check' ? $events : array() as $event ) {
				wp_unschedule_event( $time, $hook, $event['args'] );
				new_request();
				do_action_ref_array( $hook, $event['args'] );
			}
		}
	}
}

/**
 * What happens every hour.
 */
function hourly_check(): void {
	new_request();
	do_action( 'ikes_fast_site_search_check' );
}

/**
 * What happens once a day: every post is compared with the index.
 */
function check_everything(): void {
	delete_option( 'ikes_fast_site_search_last_check_time' );
	hourly_check();
}

function index(): IndexDescription {
	$db = new Database( $GLOBALS['wpdb'] );

	return ( new DescribeIndex(
		new OptionIndexStates( $db, $GLOBALS['wpdb']->options ),
		new WpdbStorage( $db, $GLOBALS['wpdb'], index_lock( $db ), fn () => new EnglishStemmer() )
	) )();
}

/**
 * Notes that a post has ended PHP when it was printed.
 *
 * @param string $name Of the block or shortcode that did it.
 */
function give_up_on( int $post_id, string $name = 'map' ): void {
	WpdbStorage::printing( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'] )->give_up( $post_id, "[$name]: No such key", $name );
}

/**
 * The lock that whoever works on the index has to have.
 */
function index_lock( ?Database $db = null ): Lock {
	return new Lock( $db ?? new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb']->options, 'ikes_fast_site_search_lock' );
}

/**
 * Another process, with a connection of its own.
 */
function another_connection(): wpdb {
	$wpdb = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$wpdb->set_prefix( $GLOBALS['wpdb']->base_prefix );
	$wpdb->set_blog_id( get_current_blog_id() );

	return $wpdb;
}

/**
 * Somebody else asks WordPress for an event in an hour. This process doesn't hear of that.
 */
function ask_elsewhere_for_event( wpdb $wpdb, string $hook ): void {
	$events = unserialize( $wpdb->get_var( "SELECT option_value FROM $wpdb->options WHERE option_name = 'cron'" ) );

	$events[ time() + HOUR_IN_SECONDS ][ $hook ][ md5( serialize( array() ) ) ] = array( 'schedule' => false, 'args' => array() );
	$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $events ) ), array( 'option_name' => 'cron' ) );

	// Redis belongs to all requests, so whoever changes an option says so there.
	if ( wp_using_ext_object_cache() ) {
		( new WP_Object_Cache() )->delete( 'alloptions', 'options' );
	}
}

/**
 * Does something while a filter is there.
 *
 * @template T
 *
 * @param Closure(): T $work
 *
 * @return T
 */
function with_filter( string $hook, callable $filter, Closure $work, int $priority = 10 ): mixed {
	add_filter( $hook, $filter, $priority, 4 );

	try {
		return $work();
	} finally {
		remove_filter( $hook, $filter, $priority );
	}
}

/**
 * Does something while long SELECTs don't get to the database, as on WP Engine. There WordPress gives the rows of the statement
 * before, or an error when a remark was added to what is left.
 *
 * @return array{mixed, list<string>} What the work gives, and the statements that were thrown away.
 */
function without_long_selects( Closure $work, string $remark = '' ): array {
	$thrown_away = array();
	$throw_away  = function ( string $sql ) use ( &$thrown_away, $remark ): string {
		if ( strlen( $sql ) > 16384 && preg_match( '/^\s*SELECT/i', $sql ) ) {
			// The plugin tries one of its own, which reads nothing.
			if ( ! str_starts_with( $sql, 'SELECT 1 /*' ) ) {
				$thrown_away[] = substr( $sql, 0, 300 );
			}

			return $remark;
		}

		return "$sql $remark";
	};

	$result = with_filter( 'query', $throw_away, $work );

	return array( $result, $thrown_away );
}

/**
 * Does something while the statements that match fail, as those on a damaged table would.
 */
function while_failing( string $pattern, Closure $work ): void {
	$errors   = $GLOBALS['wpdb']->suppress_errors();
	$is_tried = false;
	$break    = function ( string $sql ) use ( $pattern, &$is_tried ) {
		$fails    = (bool) preg_match( $pattern, $sql );
		$is_tried = $is_tried || $fails;

		return $fails ? 'SELECT nothing FROM no_such_table' : $sql;
	};

	try {
		with_filter( 'query', $break, fn () => warnings_of( $work ) );
	} finally {
		$GLOBALS['wpdb']->suppress_errors( $errors );
	}

	expect( $is_tried )->toBeTrue( "Nothing like $pattern was asked." );
}

/**
 * Does something that makes the plugin warn.
 *
 * @return list<string> The warnings.
 */
function warnings_of( Closure $work, int $level = E_USER_WARNING ): array {
	$warnings = array();

	set_error_handler(
		function ( int $level, string $message ) use ( &$warnings ) {
			$warnings[] = $message;
			return true;
		},
		$level
	);

	try {
		$work();
	} finally {
		restore_error_handler();
	}

	return $warnings;
}

/**
 * @return list<string> The tables of the index that have this word somewhere.
 */
function tables_with_word( string $word ): array {
	global $wpdb;
	$found = array();

	foreach ( $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}ikes\\_fast\\_site\\_search\\_%'" ) as $table ) {
		foreach ( $wpdb->get_results( "SELECT * FROM $table", ARRAY_A ) as $row ) {
			foreach ( $row as $value ) {
				$raw      = (string) $value;
				$tag      = $raw[0] ?? '';
				$unpacked = ( $tag === '1' || $tag === '2' ) ? (string) @gzinflate( substr( $raw, 1 ) ) : '';

				if ( str_contains( "$raw $unpacked", $word ) ) {
					$found[] = $table;
					continue 3;
				}
			}
		}
	}

	return $found;
}

/**
 * A post that is indexed, as if another request had saved it.
 */
function a_post( string $title, string $content = '', array $more = array() ): int {
	$id = wp_insert_post(
		wp_slash(
			$more + array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_date'    => '2020-01-01 00:00:00',
			)
		),
		true
	);

	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}

	end_request();

	return $id;
}

function rename_post( int $id, string $title ): void {
	wp_update_post( array( 'ID' => $id, 'post_title' => $title ) );
	end_request();
}

/**
 * Makes 4,000 categories below one, with very long numbers.
 *
 * @return int The last of them.
 */
function a_very_large_category( int $above ): int {
	global $wpdb;
	$first = (int) $wpdb->get_var( "SELECT MAX( term_id ) FROM $wpdb->terms" ) + 10_000_000;

	foreach ( array_chunk( range( $first, $first + 3999 ), 1000 ) as $ids ) {
		$wpdb->query( "INSERT INTO $wpdb->terms ( term_id, name, slug ) VALUES " . implode( ',', array_map( fn ( int $id ) => "( $id, 'T$id', 't$id' )", $ids ) ) );
		$wpdb->query( "INSERT INTO $wpdb->term_taxonomy ( term_taxonomy_id, term_id, taxonomy, description, parent ) VALUES " . implode( ',', array_map( fn ( int $id ) => "( $id, $id, 'category', '', $above )", $ids ) ) );
	}

	clean_taxonomy_cache( 'category' );
	wp_cache_flush();

	return $first + 3999;
}

/**
 * @return list<int> Post IDs in order.
 */
function found( string $search, array $more = array() ): array {
	return array_map(
		intval( ... ),
		( new WP_Query(
			$more + array(
				's'              => $search,
				'fields'         => 'ids',
				'posts_per_page' => 100,
			)
		) )->posts
	);
}

/**
 * What the page of results or a feed shows for an address.
 *
 * @param array<string, string> $address
 */
function page_of_results( array $address ): WP_Query {
	$before                   = $GLOBALS['wp_the_query'] ?? null;
	$GLOBALS['wp_the_query'] = new WP_Query();

	try {
		$GLOBALS['wp_the_query']->query( $address );

		return $GLOBALS['wp_the_query'];
	} finally {
		$GLOBALS['wp_the_query'] = $before;
	}
}

function forget_notice_block(): void {
	if ( WP_Block_Type_Registry::get_instance()->is_registered( CorrectionNotice::BLOCK ) ) {
		unregister_block_type( CorrectionNotice::BLOCK );
	}
}

/**
 * The page that a visitor gets, from the first byte to the last.
 *
 * @param array<string, mixed> $query
 * @param string               $template That of the theme: PHP, or HTML with blocks.
 */
function visited( array $query, string $template = A_CLASSIC_THEME ): string {
	new_request();
	forget_notice_block();

	$is_of_blocks = ! str_contains( $template, '<?php' );
	$file         = $is_of_blocks ? ABSPATH . WPINC . '/template-canvas.php' : get_temp_dir() . uniqid( 'theme-' ) . '.php';
	$canonical    = has_action( 'template_redirect', 'redirect_canonical' );

	// In place of the template that WordPress has found, if the site has a theme.
	$choose = function () use ( $file, $is_of_blocks, $template ): string {
		$GLOBALS['_wp_current_template_content'] = $is_of_blocks ? $template : null;

		return $file;
	};

	$is_of_blocks || file_put_contents( $file, $template );
	$canonical === false || remove_action( 'template_redirect', 'redirect_canonical', $canonical );

	$_SERVER += array( 'REQUEST_METHOD' => 'GET', 'SERVER_NAME' => 'example.test' );
	unset( $GLOBALS['wp_actions']['wp_head'] );
	ob_start();
	$level = ob_get_level();

	try {
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'] = new WP_Query();
		$GLOBALS['wp_the_query']->query( $query );

		with_filter( 'wp_using_themes', '__return_true', fn () => with_filter( 'template_include', $choose, fn () => require ABSPATH . WPINC . '/template-loader.php' ) );

		while ( ob_get_level() > $level ) {
			ob_end_flush();
		}

		return (string) ob_get_contents();
	} finally {
		while ( ob_get_level() >= $level ) {
			ob_end_clean();
		}

		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['SERVER_NAME'] );
		$is_of_blocks || unlink( $file );
		$canonical === false || add_action( 'template_redirect', 'redirect_canonical', $canonical );
	}
}

/**
 * What a request of its own prints, for which nothing was loaded before.
 */
function another_request( string $code ): string {
	$code = '$_SERVER["HTTP_HOST"] = "example.test"; $_SERVER["REQUEST_URI"] = "/"; define( "DISABLE_WP_CRON", true ); require getenv( "WP_TESTS_PATH" ) . "/wp-load.php"; ' . $code;
	exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=256M -d display_errors=1 -d error_reporting=8191 -r ' . escapeshellarg( $code ) . ' 2>&1', $output );

	return implode( "\n", $output );
}

/**
 * The same, answered by WordPress itself.
 *
 * @template T
 *
 * @param Closure(): T $work
 *
 * @return T
 */
function by_wordpress( Closure $work ): mixed {
	return with_filter( 'ikes_fast_site_search_answers', '__return_false', $work );
}

/**
 * @return list<int>
 */
function found_by_wordpress( string $search, array $more = array() ): array {
	return by_wordpress( fn () => found( $search, $more ) );
}

/**
 * Whether the index answers this query, and not WordPress.
 */
function is_answered( array $query ): bool {
	$is_answered = false;

	with_filter(
		'ikes_fast_site_search_answers',
		function ( bool $answers ) use ( &$is_answered ) {
			return $is_answered = $answers;
		},
		fn () => found( $query['s'] ?? 'cabinet', $query ),
		PHP_INT_MAX
	);

	return $is_answered;
}

/**
 * How many statements something takes. WordPress doesn't count those that the plugin sends to the database itself, unless somebody listens.
 */
function statements( Closure $work ): int {
	$count  = 0;
	$listen = function ( string $sql ) use ( &$count ) {
		++$count;

		return $sql;
	};

	with_filter( 'query', $listen, $work );

	return $count;
}

/**
 * @return list<string> The statements about the index that something needs.
 */
function own_statements( Closure $work ): array {
	$statements = array();
	$listen     = function ( string $sql ) use ( &$statements ) {
		// A post that was left out by itself has a custom field of this plugin, which is not in the index.
		if ( str_contains( $sql, 'ikes_fast_site_search' ) && ! str_contains( $sql, PostsLeftOut::SINGLE ) ) {
			$statements[] = $sql;
		}

		return $sql;
	};

	with_filter( 'query', $listen, $work );

	return $statements;
}
