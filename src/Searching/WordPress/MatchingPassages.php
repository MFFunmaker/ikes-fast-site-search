<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use IkesFastSiteSearch\Searching\Domain\Passage;
use IkesFastSiteSearch\Searching\Domain\PassageFinder;
use IkesFastSiteSearch\Searching\Domain\PassageUse;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;
use WP_Post;
use WP_Query;

/**
 * Shows of each result the passage where the searched words stand, in place of the first lines of the post.
 *
 * WordPress makes an excerpt itself when a post has none of its own, out of the text that all plugins let this visitor read. The
 * passage is cut from exactly that text, before WordPress cuts off all but its beginning. So it can't show more than the page
 * of the post would. This is only made for a page of results, so that all other pages load nothing of it.
 */
final class MatchingPassages {

	/** So much of a text is read, in bytes of its HTML. That is a small book. */
	private const int LONGEST_READ = 300_000;

	/** So many posts are asked about at once, whether only members may read them. Few pages show more. */
	private const int BATCH = 20;

	/** The post whose excerpt WordPress is making right now. */
	private ?WP_Post $post = null;

	/** Whether that may be a passage. */
	private bool $shows_passage = false;

	/** Its own excerpt, when that has none of the words but the text has one. */
	private string $own = '';

	/** What the filter "the_content" has given last. */
	private ?string $content = null;

	/** The passage that was made for it, and the text that is from. */
	private string $passage = '';
	private string $source  = '';

	/** @var array{string, string} The last excerpt that a theme got, and the text to cut it from once more. */
	private array $given = array( '', '' );

	/** @var array<int, bool> By ID: whether only members may read it. */
	private array $is_protected = array();

	/** What marks the words in a text that stays as it is. Null when the owner wants no marks. */
	private readonly ?MarkedHtml $marked;

	private readonly Closure $remember_content;

	/**
	 * @param WP_Query                         $query           That of the page, after it has run.
	 * @param MarkedPage|null                  $page            What marks the words, or null when the owner wants no marks.
	 * @param PassageUse                       $passage_use     Which results show a passage.
	 * @param Closure(list<int>): list<int>    $members_only    Which of some posts only members may read, or all of them when nobody can tell.
	 * @param Closure(WP_Post): bool           $may_hide_parts  Whether some of what WordPress takes for an excerpt of a post may be hidden on
	 *     its page.
	 */
	public function __construct(
		private readonly WP_Query $query,
		private readonly SearchedWords $words,
		private readonly ?MarkedPage $page,
		private readonly PassageUse $passage_use,
		private readonly Closure $members_only,
		private readonly Closure $may_hide_parts,
	) {
		$this->marked           = $page ? new MarkedHtml( $words, $page ) : null;
		$this->remember_content = function ( mixed $content ): mixed {
			$this->content = is_string( $content ) ? $content : null;

			return $content;
		};
	}

	public function boot( RunningTemplate $template ): void {
		$this->page?->boot( $template );

		add_filter( 'get_the_excerpt', $this->begin( ... ), PHP_INT_MIN, 2 );
		add_filter( 'wp_trim_words', $this->cut( ... ), PHP_INT_MIN, 4 );
		add_filter( 'get_the_excerpt', $this->end( ... ), PHP_INT_MAX );

		if ( $this->marked ) {
			add_filter( 'the_content', $this->mark_whole_text( ... ), PHP_INT_MAX );
		}
	}

	/**
	 * Some themes show the whole text of each result and no excerpt. With marks it shows nobody more than without.
	 */
	private function mark_whole_text( mixed $html ): mixed {
		$post = get_post();

		// WordPress runs the same filter for an excerpt, and blocks may run it for a part of the text.
		$is_shown = $post && ! doing_filter( 'get_the_excerpt' ) && ! self::is_nested( 'the_content' ) && $this->is_result( $post );

		return $is_shown && is_string( $html ) ? $this->marked->of( $html ) : $html;
	}

	private function begin( mixed $excerpt, mixed $post = null ): mixed {
		if ( ! $post instanceof WP_Post || self::is_nested() || ! $this->is_result( $post ) ) {
			return $excerpt;
		}

		$this->post          = $post;
		$this->shows_passage = $this->shows_passage_of( $post );
		$this->own           = '';
		$this->content       = null;
		$this->passage       = '';
		$this->source        = '';

		// Behind all others that are there by now.
		add_filter( 'the_content', $this->remember_content, PHP_INT_MAX );

		if ( is_string( $excerpt ) && trim( $excerpt ) !== '' && $this->shows_passage && ! $this->words->in( self::text( $excerpt ) ) && $this->has_words( $post ) ) {
			$this->own = $excerpt;

			// Now WordPress makes one, and all other plugins do what they do when a post has none.
			return '';
		}

		return $excerpt;
	}

	/**
	 * @param mixed $trimmed  What WordPress has left of the text.
	 * @param mixed $length   How much that should be.
	 * @param mixed $more     What stands behind it then, as HTML.
	 * @param mixed $original The whole text, as HTML.
	 */
	private function cut( mixed $trimmed, mixed $length = 0, mixed $more = '', mixed $original = '' ): mixed {
		if ( (int) $length < 1 || ! is_string( $original ) || $original === '' ) {
			return $trimmed;
		}

		if ( ! $this->post ) {
			// Many themes cut the excerpt once more, and so does the block "Excerpt".
			return $original === $this->given[0] && $this->given[1] !== '' ? $this->passage_from( $this->given[1], (int) $length, (string) $more ) ?? $trimmed : $trimmed;
		}

		// A theme may make its excerpt in another way, out of a text that the other plugins have not seen.
		if ( self::is_nested() || $this->content === null || $original !== str_replace( ']]>', ']]&gt;', $this->content ) || ! $this->shows_passage ) {
			return $trimmed;
		}

		$text = self::text( $original );
		// Behind an excerpt that the owner has written, WordPress puts no link, and themes that want one add it themselves.
		$passage = $this->passage_from( $text, (int) $length, $this->own === '' ? (string) $more : '…' );

		if ( $passage === null ) {
			return $trimmed;
		}

		$this->passage = $passage;
		$this->source  = $text;

		return $passage;
	}

	private function end( mixed $excerpt ): mixed {
		if ( ! $this->post || self::is_nested() ) {
			return $excerpt;
		}

		remove_filter( 'the_content', $this->remember_content, PHP_INT_MAX );

		// Another plugin may have put something else in place of the passage, because this visitor may not read it.
		$is_passage = $this->passage !== '' && is_string( $excerpt ) && str_contains( $excerpt, $this->passage );

		if ( $this->own !== '' && ! $is_passage ) {
			// None of the words is in what this visitor may read, so he gets what the owner has written.
			$excerpt = apply_filters( 'get_the_excerpt', $this->own, $this->post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		}

		if ( is_string( $excerpt ) ) {
			$source      = $is_passage ? $this->source : self::text( $excerpt );
			$excerpt     = $is_passage || ! $this->marked ? $excerpt : $this->marked->of( $excerpt );
			$this->given = array( $excerpt, $this->shows_passage ? $source : '' );
		}

		$this->post = null;

		return $excerpt;
	}

	/**
	 * Whether an excerpt or a text is asked for while another one is being made, for example by a list of posts in a text.
	 */
	private static function is_nested( string $filter = 'get_the_excerpt' ): bool {
		return count( array_keys( $GLOBALS['wp_current_filter'], $filter, true ) ) > 1;
	}

	/**
	 * Whether it is the post that the page's own list shows right now. In the head of the page, plugins take excerpts for search
	 * engines.
	 */
	private function is_result( WP_Post $post ): bool {
		return $this->query->in_the_loop && ( $this->query->post->ID ?? 0 ) === $post->ID && ! doing_action( 'wp_head' );
	}

	private function shows_passage_of( WP_Post $post ): bool {
		// An excerpt that somebody has written may be all of the text that people should see in a list.
		$shows_passage = $this->passage_use === PassageUse::ALWAYS || ( $this->passage_use === PassageUse::AUTOMATIC && trim( $post->post_excerpt ) === '' );

		/**
		 * Filters whether a result shows the passage where the searched words stand. Otherwise it shows the excerpt that the theme
		 * would show without this plugin, for example the one that the owner of the site has written. The words are marked in both.
		 *
		 * There is never a passage of a post that only members may read, or that has a part which may be hidden from some people.
		 *
		 * @param bool    $shows_passage Whether it does, as the owner of the site has chosen.
		 * @param WP_Post $post          The post.
		 */
		$shows_passage = (bool) apply_filters( 'ikes_fast_site_search_shows_passage', $shows_passage, $post );

		// With a passage for every word that somebody types, he could read a whole text piece by piece.
		return $shows_passage && ! $this->is_for_members( $post ) && ! ( $this->may_hide_parts )( $post );
	}

	private function is_for_members( WP_Post $post ): bool {
		if ( ! isset( $this->is_protected[ $post->ID ] ) ) {
			// Together with the next ones.
			$results = array_map( fn ( mixed $result ) => (int) ( $result->ID ?? $result ), array_slice( $this->query->posts, max( 0, $this->query->current_post ), self::BATCH ) );
			$asked   = array_values( array_unique( array( $post->ID, ...$results ) ) );

			$this->is_protected = array_fill_keys( ( $this->members_only )( $asked ), true ) + array_fill_keys( $asked, false ) + $this->is_protected;
		}

		return $this->is_protected[ $post->ID ];
	}

	/**
	 * Whether it is worth it to let WordPress make an excerpt, which ends where the owner has put a "Read more".
	 */
	private function has_words( WP_Post $post ): bool {
		return (bool) $this->words->in( self::text( preg_split( '/<!--more/', $post->post_content, 2 )[0] ) );
	}

	/**
	 * @return string|null As HTML. Null when none of the words is in the text.
	 */
	private function passage_from( string $text, int $length, string $more ): ?string {
		// WordPress cuts after so many characters in languages without spaces, and after so many words in all others.
		$passage = ( new PassageFinder( $this->words, $length, str_starts_with( wp_get_word_count_type(), 'characters' ) ) )->in( $text );

		if ( ! $passage ) {
			return null;
		}

		// A theme's link to the post stands there, too.
		$has_more = ! $passage->is_to_end || ( ! $passage->is_from_start && str_contains( $more, '<a ' ) );

		return ( $passage->begins_in_middle ? '…' : '' ) . str_replace( "\n", ' ', $this->html( $passage ) ) . ( $has_more ? $more : '' );
	}

	private function html( Passage $passage ): string {
		$has_marks = (bool) $this->page?->can_have_marks();
		$text      = implode( '', array_map( fn ( array $part ) => $part[1] && $has_marks ? $this->page->marked( $part[0] ) : $part[0], $passage->parts ) );
		// Quotes stay as they are. Some themes escape once more, and then everything that is escaped here can be read on the page.
		$html = htmlspecialchars( $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' );

		// What the text only writes about must not become a shortcode, as some themes run them in excerpts. A marked one doesn't.
		return (string) preg_replace_callback( '~\[(?=/*+([^\s/\[\]<>&="\']++))~', fn ( array $found ) => shortcode_exists( $found[1] ) ? '&#91;' : '[', $html );
	}

	/**
	 * What people read of it, with a line break wherever a paragraph, a heading, an item of a list or the like ends.
	 */
	private static function text( string $html ): string {
		if ( strlen( $html ) > self::LONGEST_READ ) {
			// Not in the middle of a word or a tag.
			$html = substr( $html, 0, self::LONGEST_READ );
			$html = substr( $html, 0, max( (int) strrpos( $html, ' ' ), (int) strrpos( $html, '<' ) ) );
		}

		$html = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', mb_scrub( $html ) );
		$html = strtr( InlineTags::taken_out( $html ), "\r\n\t\f\v", '     ' );
		$text = self::decoded( wp_strip_all_tags( (string) preg_replace( '~<(?=[a-z/!?])~i', "\n<", $html ) ) );

		// A text has thousands of single spaces, and they can stay.
		return trim( (string) preg_replace( array( '/[^\S\n ][^\S\n]*+| [^\S\n]++/u', '/ ?\n[\n ]*+/' ), array( ' ', "\n" ), MarkedPage::without_marks( $text ) ) );
	}

	private static function decoded( string $html ): string {
		return html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
