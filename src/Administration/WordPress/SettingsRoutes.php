<?php

namespace IkesFastSiteSearch\Administration\WordPress;

use Closure;
use IkesFastSiteSearch\Administration\Infrastructure\CustomFields;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use IkesFastSiteSearch\Searching\Application\Contracts\ResultMarks;
use IkesFastSiteSearch\Searching\Application\Contracts\SearchTuning;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;

/**
 * What the settings page asks the server for. Only who may change the site's settings gets an answer.
 */
final readonly class SettingsRoutes {

	private const string ROUTES = 'ikes-fast-site-search/v1';

	/** Seconds of work on the index in one request of the page, which then shows how far it is. */
	private const float AT_ONCE = 2;

	/**
	 * The services are for the current site.
	 *
	 * @param Closure(?IndexManagement=, ?SearchTuning=): SiteSettings $settings
	 * @param Closure(): IndexManagement                               $index
	 * @param Closure(): SearchTuning                                  $tuning
	 * @param Closure(): ResultMarks                                   $marks
	 * @param Closure(): CustomFields                                  $custom_fields
	 * @param Closure(): LeftOutList                                   $left_out
	 */
	public function __construct(
		private Closure $settings,
		private Closure $index,
		private Closure $tuning,
		private Closure $marks,
		private Closure $custom_fields,
		private Closure $left_out,
	) {}

	/**
	 * WordPress asks for this in every REST request, so it doesn't touch the services.
	 */
	public function register(): void {
		$names       = array(
			'type'     => 'array',
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'maxItems' => 200,
			'required' => true,
		);
		$meta_keys   = array(
			'type'     => 'array',
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 290,
			),
			'maxItems' => 200,
			'required' => true,
		);
		$synonym_set = array(
			'type'     => 'array',
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 100,
			),
			'maxItems' => 50,
			'required' => true,
		);
		// A page that was open while the plugin was updated knows nothing of rules. Then those that are saved stay.
		$rules   = array( 'required' => false ) + $names;
		$choices = array(
			'weights'        => array(
				'type'                 => 'object',
				// A shop can have hundreds of attributes, and each one has a slider.
				'maxProperties'        => 10000,
				'additionalProperties' => array( 'type' => 'number' ),
				'required'             => true,
			),
			'synonyms'       => array( 'items' => $synonym_set ) + $names,
			'left_out_types' => $names,
			'rules'          => $rules,
		);
		$one_of  = fn ( array $values ) => array(
			'type'     => 'string',
			'enum'     => $values,
			'required' => true,
		);
		$marks   = array(
			'type'                 => 'object',
			'properties'           => array(
				'on'      => array(
					'type'     => 'boolean',
					'required' => true,
				),
				'look'    => $one_of( ResultMarks::LOOKS ),
				'color'   => array(
					'type'     => 'string',
					'pattern'  => '^(?:auto|#[0-9a-f]{6})$',
					'required' => true,
				),
				'passage' => $one_of( ResultMarks::PASSAGES ),
			),
			'additionalProperties' => false,
		);

		$words = array(
			'type'      => 'string',
			'maxLength' => 500,
			'required'  => true,
		);

		$thorough = array(
			'type'    => 'boolean',
			'default' => false,
		);

		$this->route(
			'preview',
			'POST',
			$this->preview( ... ),
			array(
				'search'   => $words,
				'thorough' => $thorough,
			) + $choices
		);
		$this->route(
			'settings',
			'POST',
			$this->save( ... ),
			array_map(
				fn ( array $arg ) => array( 'required' => false ) + $arg,
				array(
					'meta_keys' => $meta_keys,
					'marks'     => $marks,
				) + $choices
			)
		);
		$this->route( 'index', 'GET', fn () => ( $this->settings )()->status() );
		$this->route( 'index/work', 'POST', $this->work( ... ) );
		$this->route( 'index/rebuild', 'POST', $this->rebuild( ... ) );
		$this->route( 'custom-fields', 'GET', $this->suggest_fields( ... ) );
		$this->route(
			'left-out',
			'GET',
			fn ( WP_REST_Request $request ) => ( $this->left_out )()->rule( $request['rule'] ),
			array(
				'rule' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
		$this->route(
			'left-out/choices',
			'GET',
			fn ( WP_REST_Request $request ) => ( $this->left_out )()->choices( $request['about'] === 'pages', trim( $request['search'] ) ),
			array(
				'about'  => array(
					'type'     => 'string',
					'enum'     => array( 'terms', 'pages' ),
					'required' => true,
				),
				'search' => array(
					'type'      => 'string',
					'maxLength' => 200,
					'default'   => '',
				),
			)
		);
		$this->route( 'left-out/single', 'GET', fn () => ( $this->left_out )()->single_items() );
		$this->route( 'words', 'POST', fn ( WP_REST_Request $request ) => ( $this->settings )()->posts_with( $request['words'] ), array( 'words' => array( 'maxItems' => 500 ) + $names ) );
	}

	/**
	 * @param Closure(WP_REST_Request): mixed $answer
	 * @param array<string, array<mixed>>     $args
	 */
	private function route( string $path, string $method, Closure $answer, array $args = array() ): void {
		register_rest_route(
			self::ROUTES,
			"/$path",
			array(
				'methods'             => $method,
				'permission_callback' => fn () => current_user_can( 'manage_options' ),
				'args'                => $args,
				'callback'            => function ( WP_REST_Request $request ) use ( $answer ): mixed {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache public API hook.
					do_action( 'litespeed_control_set_nocache', 'Fast Site Search settings' );

					if ( function_exists( 'batcache_cancel' ) ) {
						batcache_cancel();
					}

					try {
						return $answer( $request );
					} catch ( InvalidArgumentException $error ) {
						return new WP_Error( 'ikes_fast_site_search_failed', $error->getMessage(), array( 'status' => 400 ) );
					} catch ( Throwable $error ) {
						wp_trigger_error( __CLASS__, $error->getMessage(), E_USER_WARNING );

						return new WP_Error( 'ikes_fast_site_search_failed', __( "Ike's Fast Site Search could not complete the request.", 'ikes-fast-site-search' ), array( 'status' => 500 ) );
					}
				},
			)
		);
	}

	/**
	 * @return array<string, mixed>|null Null when WordPress answers this search.
	 */
	private function preview( WP_REST_Request $request ): ?array {
		$index  = ( $this->index )();
		$tuning = ( $this->tuning )();
		$types  = array_values( array_diff( array_keys( $index->types() ), $request['left_out_types'] ) );

		return ( $this->settings )( $index, $tuning )->shown( $tuning->preview( $request['search'], $request['weights'], $request['synonyms'], $types, $request['rules'] ?? $tuning->rules(), $request['thorough'] ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function suggest_fields(): array {
		$index         = ( $this->index )();
		$types         = array_keys( $index->types() );
		$custom_fields = ( $this->custom_fields )();

		return ( $this->settings )( $index )->suggested( $custom_fields->all( $types ), $custom_fields->posts( $types ) );
	}

	/**
	 * What is not sent was not changed on the page, so it stays as it is now. Somebody else may have changed it in the meantime.
	 *
	 * @return array<string, mixed>|WP_Error How the index is doing after it, and what is saved now.
	 */
	private function save( WP_REST_Request $request ): array|WP_Error {
		$index    = ( $this->index )();
		$tuning   = ( $this->tuning )();
		$left_out = $request['left_out_types'];

		if ( $left_out !== null && ! array_diff( array_keys( $index->types() ), $left_out ) ) {
			return new WP_Error( 'ikes_fast_site_search_nothing_found', __( 'Choose at least one kind of content.', 'ikes-fast-site-search' ), array( 'status' => 400 ) );
		}

		$unusable = $tuning->save( $request['weights'] ?? array(), $request['synonyms'] ?? $tuning->synonyms(), $request['rules'] ?? $tuning->rules() );

		if ( $unusable ) {
			return new WP_Error(
				'ikes_fast_site_search_unusable_words',
				__( 'Some synonyms are not single words.', 'ikes-fast-site-search' ),
				array(
					'status' => 400,
					'words'  => $unusable,
				)
			);
		}

		if ( $request['marks'] !== null ) {
			( $this->marks )()->save( $request['marks'] );
		}

		$left_out ??= array_keys( $index->types(), false, true );
		$meta_keys = $request['meta_keys'] ?? $index->meta_keys();
		$index->select( $left_out, $meta_keys );
		$types = $index->types();
		$now   = $index->meta_keys();

		// WordPress says the same when the database has refused to store something as when nothing was new.
		if ( array_keys( $types, false, true ) !== array_values( array_intersect( array_keys( $types ), $left_out ) ) || array_diff( $meta_keys, $now ) || array_diff( $now, $meta_keys ) ) {
			throw new RuntimeException( 'The database has not stored what is to be found' );
		}

		$settings = ( $this->settings )( $index, $tuning );

		return $settings->status() + array( 'saved' => $settings->saved() );
	}

	/**
	 * With this an index gets ready while the page is open, also on a site where WP-Cron doesn't run.
	 *
	 * @return array<string, mixed>
	 */
	private function work(): array {
		$index = ( $this->index )();
		$index->work( self::AT_ONCE );

		return ( $this->settings )( $index )->status();
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	private function rebuild(): array|WP_Error {
		$index = ( $this->index )();

		return $index->rebuild()
			? ( $this->settings )( $index )->status()
			: new WP_Error( 'ikes_fast_site_search_busy', __( 'Another process is working on the index right now. Try again in a minute.', 'ikes-fast-site-search' ), array( 'status' => 409 ) );
	}
}
