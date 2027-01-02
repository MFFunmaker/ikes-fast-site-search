<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use IkesFastSiteSearch\Indexing\Domain\Changes;
use IkesFastSiteSearch\Indexing\Domain\Documents;
use IkesFastSiteSearch\Indexing\Domain\Draft;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\Index;
use IkesFastSiteSearch\Indexing\Domain\Storage;
use IkesFastSiteSearch\Language\Domain\Stemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use IkesFastSiteSearch\Shared\Infrastructure\Lock;
use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;
use wpdb;

/**
 * Keeps each index in tables of its own.
 */
final readonly class WpdbStorage implements Storage {

	/**
	 * @param Closure(string): Stemmer $stemmer     Gives the one for a locale.
	 * @param Closure(): void|null     $after_death Is called when a block or shortcode of a post has ended PHP. Null when this
	 *     process can't print posts as a visitor sees them.
	 */
	public function __construct(
		private Database $db,
		private wpdb $wpdb,
		private Lock $lock,
		private Closure $stemmer,
		private ?Closure $after_death = null,
	) {}

	/**
	 * Notes which posts are being printed, and which ones have ended PHP.
	 */
	public static function printing( Database $db, wpdb $wpdb ): RiskyWork {
		return new RiskyWork( $db, $wpdb->options, 'ikes_fast_site_search_printing' );
	}

	public function create( Generation $generation ): void {
		// No transaction can hold these statements back when another process has taken over.
		$this->lock->renew();
		$this->tables( $generation )->create();
	}

	public function has( Generation $generation ): bool {
		$wanted = $this->tables( $generation )->names();

		// Some servers write the names of all tables in lowercase.
		return ! array_diff( array_map( strtolower( ... ), $wanted ), array_map( strtolower( ... ), Tables::all( $this->db, $this->wpdb->prefix ) ) );
	}

	public function highest(): int {
		return Tables::highest( $this->db, $this->wpdb->prefix );
	}

	public function clean_up( array $kept ): void {
		$this->lock->renew();
		Tables::drop_all( $this->db, $this->wpdb->prefix, array_map( fn ( Generation $generation ) => $generation->number, $kept ) );
	}

	public function changes( Generation $generation ): Changes {
		return new WpdbChanges( $this->db, $this->wpdb, $this->tables( $generation ), new SearchablePosts( $generation->blueprint->corpus ) );
	}

	public function documents( Generation $generation ): Documents {
		$corpus   = $generation->blueprint->corpus;
		$names    = new PrintedNames();
		$printing = self::printing( $this->db, $this->wpdb );
		$printer  = $this->after_death ? new PostPrinter( $names, $corpus->types, $printing, $this->after_death ) : null;
		$text     = new ShownText( $names, $printer, $names->can_hide_blocks( $corpus->influences ) );
		$builders = new PageBuilders( $this->db, $this->wpdb, $names->hiders_of_parts( $corpus->influences ) );

		return new WpdbDocuments( $this->db, $this->wpdb, $corpus, $text, $printing, new MembersOnly( $this->db, $this->wpdb ), $builders );
	}

	public function index( Generation $generation ): Index {
		return new WpdbIndex( $this->db, $this->tables( $generation ), new IndexTransaction( $this->db, $this->lock ), ( $this->stemmer )( $generation->blueprint->locale ) );
	}

	public function draft( Generation $generation ): Draft {
		return new WpdbDraft( $this->db, $this->tables( $generation ), new IndexTransaction( $this->db, $this->lock ), ( $this->stemmer )( $generation->blueprint->locale ) );
	}

	private function tables( Generation $generation ): Tables {
		return new Tables( $this->db, $this->wpdb->prefix, $generation->number );
	}
}
