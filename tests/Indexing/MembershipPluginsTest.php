<?php

/**
 * Owners read in the documents which membership plugins this one knows, and the code has to know the same ones.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\MembersOnly;

/**
 * @return array<string, mixed>
 */
function plugins_in_code( string $constant ): array {
	return ( new ReflectionClassConstant( MembersOnly::class, $constant ) )->getValue();
}

/**
 * The names in a list such as "Members, WP-Members (now Gold) and Kit from version 3 on", without spaces and the like.
 *
 * @return list<string>
 */
function plugins_named( string $list ): array {
	$list  = (string) preg_replace( '/ \(now [^)]+\)| from version [\d.]+ on|(?<=and )the posts that /', '', $list );

	return array_map( fn ( string $name ) => (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $name ) ), (array) preg_split( '/, (?:and )?| and | or /', $list ) );
}

it( 'names the membership plugins that it knows, and those that it does not', function ( string $file, string $known, string $unknown ) {
	$text  = (string) file_get_contents( __DIR__ . "/../../$file" );
	$parts = array();

	foreach ( array( $known, $unknown ) as $pattern ) {
		expect( preg_match( $pattern, (string) preg_replace( '/\s+/', ' ', $text ), $found ) )->toBe( 1 );
		$parts[] = $found[1];
	}

	$classes = array_map( fn ( string $plugin ) => strtolower( basename( strtr( $plugin, '\\', '/' ) ) ), array_unique( plugins_in_code( 'KNOWN' ) ) );

	expect( plugins_named( $parts[0] ) )->toEqualCanonicalizing( array_values( $classes ) )
		->and( plugins_named( $parts[1] ) )->toEqualCanonicalizing( plugins_named( implode( ', ', array_diff( plugins_in_code( 'UNKNOWN' ), array( 'WP Fusion Lite' ) ) ) ) );

	// The oldest version of each that it can ask.
	foreach ( plugins_in_code( 'KNOWN_SINCE' ) as [ $sign, $name, $version ] ) {
		expect( $parts[0] )->toContain( "$name from version " . preg_replace( '/\.0$/', '', $version ) . ' on' )
			->and( plugins_in_code( 'KNOWN' ) )->toHaveKey( $sign );
	}
} )->with( array(
	'README.md'  => array( 'README.md', '/ It knows (.+?) keep for subscribers\./', '/It does \*\*not\*\* know (.+?), and nobody has tried/' ),
	'readme.txt' => array( 'readme.txt', '/Not with these plugins: (.+?) keep for subscribers\./', '/(MemberPress, [^.]+?) are not supported/' ),
) );
