<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use WP_Block_Type_Registry;

/**
 * Tells which blocks may be kept from some visitors, by what is stored of them.
 */
final readonly class HiddenBlocks {

	/** Settings of blocks that keep nobody from seeing them. */
	private const array HARMLESS = array(
		'align'             => true,
		'alt'               => true,
		'aspectRatio'       => true,
		'backgroundColor'   => true,
		'borderColor'       => true,
		'categories'        => true,
		'columns'           => true,
		'dimRatio'          => true,
		'dropCap'           => true,
		'fontFamily'        => true,
		'fontSize'          => true,
		'gradient'          => true,
		'height'            => true,
		'id'                => true,
		'isStackedOnMobile' => true,
		'layout'            => true,
		'level'             => true,
		'linkDestination'   => true,
		'linkTo'            => true,
		'mediaId'           => true,
		'mediaLink'         => true,
		'mediaType'         => true,
		'metadata'          => true,
		'minHeight'         => true,
		'name'              => true,
		'ordered'           => true,
		'overlayColor'      => true,
		'patternName'       => true,
		'sizeSlug'          => true,
		'style'             => true,
		'tagName'           => true,
		'textAlign'         => true,
		'textColor'         => true,
		'url'               => true,
		'verticalAlignment' => true,
		'width'             => true,
	);

	/**
	 * @param array<string, mixed> $block       As parse_blocks() gives it.
	 * @param bool                 $others_hide Whether a plugin of the site can hide any block from visitors.
	 */
	public static function may_hide( array $block, bool $others_hide ): bool {
		$name     = (string) $block['blockName'];
		$settings = (array) $block['attrs'];
		$all      = $settings + (array) ( $settings['metadata'] ?? array() );
		// What stands between two blocks has no name.
		$is_of_a_plugin = $name !== '' && ! PrintedNames::is_stored( $name );

		if ( isset( $all['bindings'] ) || isset( $all['blockVisibility'] ) || ( $others_hide && ( $is_of_a_plugin || array_diff_key( $all, self::HARMLESS ) ) ) ) {
			return true;
		}

		$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );

		// Such a block may show what is inside of it to some visitors only. Some plugins don't tell the admin that they have one.
		return $is_of_a_plugin && ( $type ? $type->is_dynamic() : is_admin() );
	}

	/**
	 * Whether some of what stands inside of other blocks may be hidden. For an excerpt WordPress takes what is in a group, in columns
	 * and the like, and never asks the group itself whether it is shown.
	 *
	 * @param string $html As it is stored.
	 */
	public static function may_surround_text_in( string $html ): bool {
		if ( ! str_contains( $html, '<!-- wp:' ) ) {
			return false;
		}

		if ( preg_match( '~"(?:bindings|blockVisibility)"~', $html ) ) {
			return true;
		}

		$others_hide = PrintedNames::plugins_that_change_blocks() !== array();

		// Of the other ones, only what belongs to a plugin has a slash in its name.
		return ( $others_hide || preg_match( '~<!-- /wp:(?!woocommerce/)[\w-]+/~', $html ) ) && self::may_surround_others( parse_blocks( $html ), $others_hide );
	}

	/**
	 * @param array<array<string, mixed>> $blocks
	 */
	private static function may_surround_others( array $blocks, bool $others_hide ): bool {
		foreach ( $blocks as $block ) {
			if ( $block['innerBlocks'] && ( self::may_hide( $block, $others_hide ) || self::may_surround_others( $block['innerBlocks'], $others_hide ) ) ) {
				return true;
			}
		}

		return false;
	}
}
