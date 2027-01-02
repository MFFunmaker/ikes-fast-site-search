<?php

use IkesFastSiteSearch\Language\Domain\Word;

/**
 * @return list<string> Every term under which a text is found.
 */
function terms_in( string $text, string $locale = 'en_US' ): array {
	return array_map( strval( ... ), array_keys( analysis( $locale )->tokenizer->count( $text )->counts ) );
}

it( 'finds the terms of a text', function ( string $text, array $terms, string $locale = 'en_US' ) {
	expect( terms_in( $text, $locale ) )->toBe( $terms );
} )->with( array(
	'case and punctuation'               => array( 'Hello, World! (Again)', array( 'hello', 'world', 'again' ) ),
	'accents'                            => array( 'Café MÜNCHEN', array( 'cafe', 'munchen' ) ),
	'accents as signs of their own'      => array( "Cafe\u{301}", array( 'cafe' ) ),
	'Greek accents and endings'          => array( 'Οδός ΟΔΟΣ', array( 'οδοσ' ) ),
	'Arabic vowel signs'                 => array( 'كِتَاب كتاب', array( 'كتاب' ) ),
	'signs that are part of the word'    => array( 'हिन्दी', array( 'हिन्दी' ) ),
	'a soft hyphen'                      => array( "cab\u{AD}inet", array( 'cabinet' ) ),
	'possessives'                        => array( "Browning's Smith’s", array( 'browning', 'smith' ) ),
	'leading apostrophe s stays'         => array( "'s-Hertogenbosch 's'", array( 's', 'hertogenbosch', 'shertogenbosch' ) ),
	'contractions'                       => array( "don't", array( 'dont' ) ),
	'French elisions'                    => array( "l'homme d’aujourd'hui qu'il", array( 'homme', 'aujourdhui', 'il' ), 'fr_FR' ),
	'the same letters in English'        => array( "l'homme", array( 'lhomme' ) ),
	'a hyphenated word'                  => array( 'Wi-Fi', array( 'wi', 'fi', 'wifi' ) ),
	'a hyphen of another kind'           => array( "Wi\u{2011}Fi", array( 'wi', 'fi', 'wifi' ) ),
	'a product code'                     => array( 'SKU AB-1234', array( 'sku', 'ab', '1234', 'ab1234' ) ),
	'a decimal is not its digits'        => array( '1.5 inch', array( '1.5', 'inch' ) ),
	'a decimal with a unit'              => array( '3.5mm', array( '3.5mm' ) ),
	'a gauge'                            => array( '12/70', array( '12', '70', '12/70' ) ),
	'two calibers, one a decimal'        => array( '5.56/223', array( '5.56', '223', '5.56/223' ) ),
	'a version'                          => array( '2.0.1', array( '2', '0', '1', '2.0.1' ) ),
	'mixed punctuation keeps parts'      => array( '12/70-magnum 1.5-2.5', array( '12', '70', '12/70', 'magnum', '1.5', '2.5' ) ),
	'a long number'                      => array( '1,500 or 12,000,000', array( '1500', 'or', '12000000' ) ),
	'numbers in a list'                  => array( '1,2,3', array( '1', '2', '3' ) ),
	'numbers that are written together'  => array( '30-06', array( '30', '06', '3006' ) ),
	'numbers that are not'               => array( '3-2', array( '3', '2', '3-2' ) ),
	'a missing space'                    => array( 'end.Next and/or', array( 'end', 'next', 'and', 'or' ) ),
	'an address'                         => array( 'example.com/2026/shop', array( 'example', 'com', '2026', 'shop' ) ),
	'an ISBN'                            => array( '978-3-16-148410-0', array( '978', '3', '16', '148410', '0', '9783161484100' ) ),
	'a long path is not one word'        => array( 'a-b-c-d-e-f', array( 'a', 'b', 'c', 'd', 'e', 'f' ) ),
	'Japanese'                           => array( '東京都 tokyo', array( '東京', '京都', '都', 'tokyo' ) ),
	'Japanese and Latin in one word'     => array( 'Tシャツ', array( 't', 'シャ', 'ャツ', 'ツ' ) ),
	'Thai, with its vowels on letters'   => array( 'กินดี', array( 'กิน', 'นดี', 'ดี' ) ),
	'encoded data'                       => array( 'ok ' . str_repeat( 'a', 65 ), array( 'ok' ) ),
	'broken UTF-8'                       => array( "good \xC3\x28 bytes", array( 'good', 'bytes' ) ),
	'nothing'                            => array( ' -- ', array() ),
) );

it( 'writes words as they are in the index, and leaves what stands between them', function ( string $text, string $folded ) {
	expect( analysis()->tokenizer->folded( $text ) )->toBe( $folded );
} )->with( array(
	'case and accents'           => array( "Café MÜNCHEN,\nCafe\u{301}!", "cafe munchen,\ncafe!" ),
	'Greek endings'              => array( 'ΟΔΟΣ', 'οδοσ' ),
	'characters that nobody sees' => array( "cab\u{AD}inet", 'cabinet' ),
	'nothing'                    => array( '', '' ),
) );

it( 'counts how often a term is there, and how long the text is', function () {
	$found = analysis()->tokenizer->count( 'Oak and oak 1911: Wi-Fi, wifi' );

	// "wi-fi" is two words long, and also one that is written "wifi".
	expect( $found->counts )->toBe( array( 'oak' => 2, 'and' => 1, 1911 => 1, 'wi' => 1, 'fi' => 1, 'wifi' => 2 ) )
		->and( $found->length )->toBe( 7 );
} );

it( 'reads a search', function ( string $search, array $words ) {
	expect( analysis()->tokenizer->words( $search ) )->toEqual( $words );
} )->with( array(
	'words'                             => array( 'Oak cabinet', array( new Word( array( 'oak' ) ), new Word( array( 'cabinet' ) ) ) ),
	'a hyphenated word'                 => array( 'wi-fi', array( new Word( array( 'wi', 'fi' ), 'wifi' ) ) ),
	'a gauge'                           => array( '12/70', array( new Word( array( '12', '70' ), '12/70', true ) ) ),
	'a decimal'                         => array( '1.5', array( new Word( array( '1.5' ) ) ) ),
	'one Japanese character'            => array( '東', array( new Word( array( '東' ), is_start: true ) ) ),
	'an even number of them'            => array( '東京都庁', array( new Word( array( '東京' ) ), new Word( array( '都庁' ) ) ) ),
	'an odd number of them'             => array( '東京都', array( new Word( array( '東京' ) ), new Word( array( '京都' ) ) ) ),
	'encoded data'                      => array( str_repeat( 'a', 65 ), array() ),
	'overlong joined hyphenated word'   => array( str_repeat( 'a', 40 ) . '-' . str_repeat( 'b', 40 ), array( new Word( array( str_repeat( 'a', 40 ), str_repeat( 'b', 40 ) ), null ) ) ),
	'one overlong part keeps the other' => array( 'hello-' . str_repeat( 'a', 65 ), array( new Word( array( 'hello' ), null ) ) ),
	'nothing'                           => array( '???', array() ),
) );

it( 'finds every part of a Japanese text again', function () {
	$text       = '東京都庁舎展望室は無料';
	$characters = mb_str_split( $text );
	$indexed    = terms_in( $text );

	for ( $start = 0; $start < count( $characters ); $start++ ) {
		for ( $length = 1; $start + $length <= count( $characters ); $length++ ) {
			foreach ( analysis()->tokenizer->words( implode( '', array_slice( $characters, $start, $length ) ) ) as $word ) {
				$is_found = $word->is_start
					? array_filter( $indexed, fn ( string $term ) => str_starts_with( $term, $word->terms[0] ) )
					: in_array( $word->terms[0], $indexed, true );

				expect( (bool) $is_found )->toBeTrue();
			}
		}
	}
} );
