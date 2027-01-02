<?php

namespace IkesFastSiteSearch\Administration;

use IkesFastSiteSearch\Administration\Infrastructure\CustomFields;
use IkesFastSiteSearch\Administration\Infrastructure\TermsAndPages;
use IkesFastSiteSearch\Administration\WordPress\FieldNames;
use IkesFastSiteSearch\Administration\WordPress\LeaveOutCheckbox;
use IkesFastSiteSearch\Administration\WordPress\LeftOutList;
use IkesFastSiteSearch\Administration\WordPress\SettingsPage;
use IkesFastSiteSearch\Administration\WordPress\SettingsRoutes;
use IkesFastSiteSearch\Administration\WordPress\SiteSettings;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use IkesFastSiteSearch\Indexing\IndexingModule;
use IkesFastSiteSearch\Language\LanguageModule;
use IkesFastSiteSearch\Searching\Application\Contracts\SearchTuning;
use IkesFastSiteSearch\Searching\SearchingModule;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * The screen on which an owner sets their search, and the checkbox that leaves a single post out of it: brings together what the
 * other contexts let an owner do, and judges which custom fields are worth searching.
 */
final readonly class AdministrationModule {

	public function __construct(
		private LanguageModule $language,
		private IndexingModule $indexing,
		private SearchingModule $searching,
	) {}

	public function boot( string $file ): void {
		$left_out = fn ( ?IndexManagement $index = null ) => new LeftOutList(
			$this->searching->left_out(),
			new TermsAndPages( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'] ),
			array_keys( ( $index ?? $this->indexing->management() )->types() ),
		);
		$settings = function ( ?IndexManagement $index = null, ?SearchTuning $tuning = null ) use ( $left_out ): SiteSettings {
			$index ??= $this->indexing->management();

			return new SiteSettings( $index, $tuning ?? $this->searching->tuning(), new FieldNames(), $left_out( $index ), $this->searching->marks(), $this->language->site_locale() );
		};

		$checkbox = fn () => new LeaveOutCheckbox( $file, $this->searching->left_out( ... ), $this->indexing->searchable_types( ... ) );

		if ( is_admin() ) {
			( new SettingsPage( $file, fn () => $settings() ) )->boot();
			$checkbox()->boot();
		}

		add_action( 'rest_api_init', fn () => $checkbox()->register() );

		add_action(
			'rest_api_init',
			fn () => ( new SettingsRoutes(
				$settings,
				$this->indexing->management( ... ),
				$this->searching->tuning( ... ),
				$this->searching->marks( ... ),
				fn () => new CustomFields( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb']->posts, $GLOBALS['wpdb']->postmeta ),
				$left_out,
			) )->register()
		);
	}
}
