<?php

/**
 * Where the words of a search stand in a text, and which piece of it shows that best.
 */

use IkesFastSiteSearch\Language\Domain\AccentFolder;
use IkesFastSiteSearch\Language\Domain\Tokenizer;
use IkesFastSiteSearch\Searching\Application\SearchPosts;
use IkesFastSiteSearch\Searching\Domain\Breadth;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\MarkLook;
use IkesFastSiteSearch\Searching\Domain\Marks;
use IkesFastSiteSearch\Searching\Domain\Passage;
use IkesFastSiteSearch\Searching\Domain\PassageFinder;
use IkesFastSiteSearch\Searching\Domain\SearchedWords;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use IkesFastSiteSearch\Searching\WordPress\MarkStyle;
use IkesFastSiteSearch\Searching\WordPress\SiteMarks;
use Tests\Fakes\SmallLibrary;
use Tests\Fakes\SomePosts;

/**
 * What a search looks for on a site that has nothing but these texts.
 *
 * @param list<string>      $texts
 * @param array<int, mixed> $synonyms
 *
 * @return list<list<string>>
 */
function patterns( string $search, array $texts, array $synonyms = array(), array $optional = array(), string $locale = 'en_US' ): array {
	$library = new SmallLibrary( array_combine( range( 1, count( $texts ) ), $texts ), analysis( $locale ) );
	$engine  = new Engine( array( 'content' => 1 ), Synonyms::of( $synonyms, analysis( $locale )->tokenizer, analysis( $locale )->stemmer ), $optional );

	return ( new SearchPosts( analysis( $locale ), $library, $library ) )( $search, $engine, new SomePosts(), Breadth::BEST_FIRST )?->patterns() ?? array();
}

/**
 * @return string The text with the marked words in brackets.
 */
function shown( ?Passage $passage ): string {
	return implode( '', array_map( fn ( array $part ) => $part[1] ? "[$part[0]]" : $part[0], $passage->parts ?? array() ) );
}

/**
 * A text with all words in brackets that this search would mark there.
 */
function marked_in( string $text, string $search, array $synonyms = array(), string $locale = 'en_US' ): string {
	$words = new SearchedWords( patterns( $search, array( $text ), $synonyms, locale: $locale ), analysis( $locale )->tokenizer, $search );

	return shown( Passage::of( $text, $words->in( $text ), 0, strlen( $text ) ) );
}

/**
 * The passage for words that are looked for as they are here, the one that says most first.
 *
 * @param list<string> $words
 */
function passage( string $text, array $words, int $length, bool $in_characters = false, string $search = '' ): ?Passage {
	return ( new PassageFinder( new SearchedWords( array_map( fn ( string $word ) => array( $word ), $words ), analysis()->tokenizer, $search ), $length, $in_characters ) )->in( $text );
}

it( 'finds in a text what the index finds there, and nothing else', function () {
	$tokenizer = analysis()->tokenizer;
	$pieces    = array( 'Oak', 'oak', 'café', "cafe\u{301}", 'Wi', 'Fi', 'don', 't', 's', 'l', 'homme', '12', '1,500', '3.5', '06', 'AB', 'Ö', 'ß', 'İ', 'ΟΔΟΣ', 'كِتَاب', 'हिन्दी', "cab\u{AD}inet", 'ａｂ', 'a_b', 'ﬁne', '½', '²' );
	$between   = array( ' ', ' ', ' ', '-', '-', '.', "'", '’', '/', ',', "\u{2011}", "\n", ', ', '"', '(', '&', '😀', "\u{A0}", '' );
	$texts     = array();
	mt_srand( 7 );

	for ( $i = 0; $i < 1500; $i++ ) {
		$text = '';

		for ( $words = mt_rand( 1, 7 ); $words > 0; $words-- ) {
			$text .= $pieces[ array_rand( $pieces ) ] . $between[ array_rand( $between ) ];
		}

		$texts[ $text ] = $tokenizer->count( $text )->counts;
	}

	$others = array();

	foreach ( $texts as $text => $terms ) {
		foreach ( $terms as $term => $count ) {
			$words = new SearchedWords( array( array( (string) $term ) ), $tokenizer );
			expect( $words->in( (string) $text ) )->not->toBe( array(), "\"$term\" in \"$text\"" )
				// A piece of a long text is only read when this says so.
				->and( $words->may_be_in( (string) $text ) )->toBe( 1, "\"$term\" may be in \"$text\"" );
		}

		// What is in the texts before is often nearly in this one.
		foreach ( array_diff_key( $others, $terms ) as $term => $count ) {
			expect( ( new SearchedWords( array( array( (string) $term ) ), $tokenizer ) )->in( (string) $text ) )->toBe( array(), "\"$term\" not in \"$text\"" );
		}

		$others = array_slice( $terms + $others, 0, 12, true );
	}
} );

it( 'finds any number of different words, in their order', function () {
	// Numbers below 1000 written as letters, so that they come in another order than they are found in.
	$words  = array_map( fn ( int $number ) => 'a' . strrev( strtr( (string) $number, '0123456789', 'klmnopqrst' ) ), range( 100, 600 ) );
	$text   = implode( ' ', $words );
	$places = ( new SearchedWords( array( array( 'a*' ) ), analysis()->tokenizer ) )->in( $text );

	expect( array_map( fn ( array $place ) => substr( $text, $place[0], $place[1] - $place[0] ), $places ) )->toBe( $words );
} );

it( 'finds every term of a text without spaces', function ( string $text ) {
	foreach ( analysis()->tokenizer->count( $text )->counts as $term => $count ) {
		$places = ( new SearchedWords( array( array( (string) $term ) ), analysis()->tokenizer ) )->in( $text );
		expect( $places )->not->toBe( array(), "$term in $text" );

		foreach ( $places as [ $start, $end ] ) {
			expect( mb_check_encoding( substr( $text, $start, $end - $start ) ) )->toBeTrue();
		}
	}
} )->with( array( '東京都に行きました。', 'Tシャツとtokyo', 'กินดีอยู่ดี', 'ភាសាខ្មែរ', 'ສະບາຍດີ', 'မြန်မာဘာသာ', '東京 Oak-京都, 日本語2027年' ) );

it( 'marks the words that a post was found by', function ( string $text, string $search, string $marked, array $synonyms = array(), string $locale = 'en_US' ) {
	expect( marked_in( $text, $search, $synonyms, $locale ) )->toBe( $marked );
} )->with( array(
	'as they were typed'                         => array( 'An oak table, and an OAK bench.', 'oak', 'An [oak] table, and an [OAK] bench.' ),
	'and not in the middle of others'            => array( 'Soaked croakers: no oak.', 'oak', 'Soaked croakers: no [oak].' ),
	'in another form'                            => array( 'Two cabinets.', 'cabinet', 'Two [cabinets].' ),
	'the beginning of a word that is not done'   => array( 'Remington, and a premium.', 'remi', '[Remington], and a premium.' ),
	'what goes on only in the last one'          => array( 'A cab and a cabinet of oak.', 'cab oak', 'A [cab] and a cabinet of [oak].' ),
	'a synonym'                                  => array( 'A couch.', 'sofa', 'A [couch].', array( 'sofa' => array( 'couch' ) ) ),
	'what was meant by a typo'                   => array( 'An oak cabinet.', 'cabnet', 'An oak [cabinet].' ),
	'with and without accents'                   => array( "Un café, un cafe\u{301} et un cafe.", 'cafe', "Un [café], un [cafe\u{301}] et un [cafe]." ),
	'typed with an accent'                       => array( 'Cafe and CAFÉ', 'café', '[Cafe] and [CAFÉ]' ),
	'without the apostrophe and the s'           => array( "Browning's rifle, and Smith’s.", 'browning smith', "[Browning]'s rifle, and [Smith]’s." ),
	'without the French article'                 => array( "C'est l'homme d’honneur.", 'homme honneur', "C'est l'[homme] d’[honneur].", array(), 'fr_FR' ),
	'a word with an apostrophe'                  => array( "I don't know.", 'dont', "I [don't] know." ),
	'a word with a hyphen, typed in one'         => array( 'The Wi-Fi is WiFi.', 'wifi', 'The [Wi-Fi] is [WiFi].' ),
	'a word with a hyphen, typed with it'        => array( 'The Wi-Fi is WiFi.', 'wi-fi', 'The [Wi-Fi] is [WiFi].' ),
	'the same, unfinished'                       => array( 'Wi-Fi, WiFi, and a window.', 'wi-f', '[Wi-Fi], [WiFi], and a window.' ),
	'only the part that was typed'               => array( 'A wi-fi-router.', 'router', 'A wi-fi-[router].' ),
	'all parts that were found together'         => array( 'A wi-fi-router.', 'wifi', 'A [wi-fi-router].' ),
	'two parts with another one between them'    => array( 'A wi-a-fi b.', 'wi fi', 'A [wi]-a-[fi] b.' ),
	'a product number'                           => array( 'The AB-1234 and the AB1234.', 'ab1234', 'The [AB-1234] and the [AB1234].' ),
	'a part of a product number'                 => array( 'The AB-1234.', '1234', 'The AB-[1234].' ),
	'a gauge'                                    => array( 'A 12/70, and 12 of 70.', '12/70', 'A [12/70], and 12 of 70.' ),
	'a number with a comma'                      => array( 'It is 1,500 or 1500.', '1500', 'It is [1,500] or [1500].' ),
	'a decimal, and not its digits'              => array( 'A 3.5mm plug for 3 and 5.', '3.5mm', 'A [3.5mm] plug for 3 and 5.' ),
	'a word with a soft hyphen'                  => array( "A cab\u{AD}inet.", 'cabinet', "A [cab\u{AD}inet]." ),
	'words without a space between them'         => array( 'red,oak/elm.pine', 'oak pine', 'red,[oak]/elm.[pine]' ),
	'Greek, with the other s at its end'         => array( 'Ο ΟΔΟΣ και ο οδός.', 'οδοσ', 'Ο [ΟΔΟΣ] και ο [οδός].', array(), 'el' ),
	'Arabic with its vowel signs'                => array( 'هذا كِتَاب.', 'كتاب', 'هذا [كِتَاب].', array(), 'ar' ),
	'two words with such a sign between them'    => array( 'Oak×pine.', 'pine', 'Oak×[pine].' ),
	'Japanese'                                   => array( '東京都と京都', '東京都', '[東京都]と京都' ),
	'Japanese, the words of it where they are apart' => array( '大学の学生', '大学生', '[大学]の[学生]' ),
	'a single character'                         => array( '東京都と都市', '都', '東京[都]と[都]市' ),
	'Japanese behind Latin letters'              => array( '新しいTシャツです', 'tシャツ', '新しい[Tシャツ]です' ),
	'Chinese'                                    => array( '我喜欢北京的秋天', '北京', '我喜欢[北京]的秋天' ),
	'Thai, and no letter without its signs'      => array( 'กินดี กินี', 'กิน', '[กิน]ดี กินี' ),
	// Both halves of "กาแฟ", coffee, are the beginning of other words: "แฟน", a friend, and "การ", which is nearly everywhere.
	'Thai, and no other word with a part of it'  => array( 'แฟนของฉันชอบกาแฟ การเดินทางไปร้านกาแฟ อากาศดี', 'กาแฟ', 'แฟนของฉันชอบ[กาแฟ] การเดินทางไปร้าน[กาแฟ] อากาศดี' ),
	'Thai, each of two words by itself'          => array( 'ป่าใหญ่ในเชียงใหม่ มีร้านกาแฟ การเดินทาง', 'ป่าใหญ่ กาแฟ', '[ป่าใหญ่]ในเชียงใหม่ มีร้าน[กาแฟ] การเดินทาง' ),
	'Thai, a part of it where it is nowhere as a whole' => array( 'แฟนชอบอากาศ', 'กาแฟ', '[แฟ]นชอบอา[กา]ศ' ),
	'nothing that no post was found by'          => array( 'An oak table.', 'elephant', 'An oak table.' ),
) );

it( 'finds a size also where WordPress has made another sign of its "x"', function ( string $term, string $text, string $shown ) {
	$words = new SearchedWords( array( array( $term ) ), analysis()->tokenizer );

	expect( shown( Passage::of( $text, $words->in( $text ), 0, strlen( $text ) ) ) )->toBe( $shown )
		->and( shown( ( new PassageFinder( $words, 55 ) )->in( $text ) ) )->toBe( $shown );
} )->with( array(
	array( '2x4', 'A 2×4, 2x4, 2 × 4, and 12×40.', 'A [2×4], [2x4], 2 × 4, and 12×40.' ),
	array( '7.62x39', 'In 7.62×39 and 9x19mm.', 'In [7.62×39] and 9x19mm.' ),
	array( '12x*', 'Tires 12×70, and 12 of 70.', 'Tires [12×70], and 12 of 70.' ),
	array( '4', 'A 2×4.', 'A 2×[4].' ),
) );

it( 'marks none of the words that a post can do without', function () {
	$texts = array( 'The table is of the oak.' );

	expect( patterns( 'the oak', $texts, optional: array( 'the' ) ) )->toBe( array( array( 'oak' ) ) )
		// Unless nothing else was typed.
		->and( patterns( 'the of', $texts, optional: array( 'the', 'of' ) ) )->toHaveCount( 2 );
} );

it( 'knows the rare words first, and each only once', function () {
	$texts = array( 'oak table', 'oak bench', 'oak chair', 'table', 'nothing' );

	expect( patterns( 'oak table bench oak', $texts ) )->toBe( array( array( 'bench' ), array( 'table' ), array( 'oak' ) ) );
} );

it( 'keeps few words for an unfinished one, however many begin with it', function () {
	$texts = array( implode( ' ', array_map( fn ( int $i ) => "word$i", range( 1, 150 ) ) ) . ' word words' );

	expect( patterns( 'word', $texts ) )->toBe( array( array( 'word', 'words', 'word*' ) ) );
} );

const A_LONG_TEXT = "How it began\nEvery board comes from a mill near us. We dry it for a year, and then we look at each one by hand. The cabinets in the kitchen are made of oak, and the drawers of pine. Nobody has to hurry. Dr. Smith said that his old cabinet was of oak too. Then there is more text about other things that hardly anybody reads, and one more word at the end.";

it( 'shows the sentence with the word, and as much as there is room for', function ( array $words, int $length, string $shown, bool $begins_in_middle = false ) {
	$passage = passage( A_LONG_TEXT, $words, $length );

	expect( shown( $passage ) )->toBe( $shown )
		->and( $passage->begins_in_middle )->toBe( $begins_in_middle )
		->and( str_word_count( $passage->text() ) )->toBeLessThanOrEqual( $length );
} )->with( array(
	'at the beginning of the sentence'      => array( array( 'drawers' ), 40, 'The cabinets in the kitchen are made of oak, and the [drawers] of pine. Nobody has to hurry. Dr. Smith said that his old cabinet was of oak too. Then there is more text about other things that hardly anybody', false ),
	'in the middle of it, when that is far' => array( array( 'pine' ), 12, 'drawers of [pine]. Nobody has to hurry. Dr. Smith said that his', true ),
	'at the beginning of the paragraph'     => array( array( 'comes' ), 10, 'Every board [comes] from a mill near us. We dry', false ),
	'not behind "Dr."'                      => array( array( 'smith' ), 9, 'Dr. [Smith] said that his old cabinet was of', false ),
	'both words, near to each other'        => array( array( 'cabinet', 'oak' ), 12, 'his old [cabinet] was of [oak] too. Then there is more text', true ),
	'the rare one when both do not fit'     => array( array( 'mill', 'oak' ), 9, 'a [mill] near us. We dry it for a', true ),
	'more before it at the end of the text' => array( array( 'end' ), 20, 'hardly anybody reads, and one more word at the [end].', true ),
	'but there no more than anywhere else'  => array( array( 'end' ), 55, 'other things that hardly anybody reads, and one more word at the [end].', true ),
	'the nearest sentence, also near the end' => array( array( 'hurry' ), 60, 'Nobody has to [hurry]. Dr. Smith said that his old cabinet was of oak too. Then there is more text about other things that hardly anybody reads, and one more word at the end.', false ),
) );

it( 'shows all of a text that fits, wherever the word stands', function () {
	$text = 'We left the house at six in the morning and walked along the river for three hours before anybody said that they were hungry, so we sat down on a log and ate bread with a budgerigar.';

	expect( passage( $text, array( 'budgerigar' ), 55 )->text() )->toBe( $text )
		->and( passage( $text, array( 'budgerigar' ), str_word_count( $text ) )->text() )->toBe( $text )
		->and( passage( $text, array( 'budgerigar' ), str_word_count( $text ) - 1 )->text() )->toBe( 'so we sat down on a log and ate bread with a budgerigar.' )
		->and( passage( $text, array( 'budgerigar' ), mb_strlen( $text ), true )->text() )->toBe( $text )
		// Some themes want the whole text, and ask for as much as there can be.
		->and( passage( A_LONG_TEXT, array( 'end' ), PHP_INT_MAX )->text() )->toBe( A_LONG_TEXT );
} );

it( 'has nothing to show when no word is there', function () {
	expect( passage( A_LONG_TEXT, array( 'elephant' ), 20 ) )->toBeNull()
		->and( passage( '', array( 'oak' ), 20 ) )->toBeNull();
} );

it( 'begins with the text when the word is near its beginning, and says whether there is more', function () {
	$all  = passage( 'All of it is about oak.', array( 'oak' ), 55 );
	$some = passage( A_LONG_TEXT, array( 'board' ), 55 );
	$last = passage( A_LONG_TEXT, array( 'end' ), 10 );

	expect( array( $all->is_from_start, $all->is_to_end, $all->begins_in_middle ) )->toBe( array( true, true, false ) )
		->and( array( $some->is_from_start, $some->is_to_end, $some->begins_in_middle ) )->toBe( array( true, false, false ) )
		->and( array( $last->is_from_start, $last->is_to_end ) )->toBe( array( false, true ) );
} );

it( 'never cuts a word or a letter in half, wherever the word stands and however long the passage is', function ( string $text, array $words, bool $in_characters, string $pieces ) {
	preg_match_all( $pieces, $text, $found );
	$whole = array_flip( $found[0] );

	foreach ( array( 1, 2, 3, 5, 8, 13, 21, 34, 55 ) as $length ) {
		foreach ( $words as $word ) {
			$passage = passage( $text, array( $word ), $length, $in_characters );
			preg_match_all( $pieces, $passage->text(), $shown );

			expect( $text )->toContain( $passage->text() )
				->and( array_diff_key( array_flip( $shown[0] ), $whole ) )->toBe( array(), "$word in $length" )
				->and( array_filter( array_column( $passage->parts, 1 ) ) )->not->toBe( array() );

			if ( $in_characters && $length >= 8 ) {
				expect( mb_strlen( $passage->text() ) + (int) $passage->begins_in_middle )->toBeLessThanOrEqual( $length );
			}
		}
	}
} )->with( array(
	'English'                 => array( A_LONG_TEXT, array( 'board', 'kitchen', 'hurry', 'end' ), false, '/\S+/u' ),
	'Thai, in characters'     => array( 'วันนี้อากาศดีมาก เราไปกินข้าวที่ร้านใหม่ใกล้บ้าน แล้วเดินเล่นริมแม่น้ำจนค่ำ', array( 'กิน', 'ข้าว', 'ค่ำ' ), true, '/\X/u' ),
	'Hindi, in words'         => array( 'आज मौसम बहुत अच्छा है और हम नए रेस्तरां में खाना खाने गए थे। फिर नदी के किनारे टहलने निकले।', array( 'रेस्तरां', 'किनारे' ), false, '/\S+/u' ),
	'Japanese, in characters' => array( "今日は天気がとてもいいので、昨日できた新しいパン屋まで歩いて行きました。か\u{3099}っこうの近くにあります。東京都の外から来る人も多いそうです。", array( '東京', 'パン', '天気' ), true, '/\X/u' ),
) );

it( 'counts characters where nobody writes spaces, also on a site that counts words', function () {
	$text = str_repeat( '今日は天気がいいです。', 30 ) . '昨日、東京都に行きました。' . str_repeat( 'とても楽しかったです。', 30 );

	expect( shown( passage( $text, array( '東京', '京都' ), 30, true ) ) )->toBe( '昨日、[東京都]に行きました。とても楽しかったです。とても楽しか' )
		// WordPress would take all of it for one single word.
		->and( mb_strlen( passage( $text, array( '東京', '京都' ), 20 )->text() ) )->toBeBetween( 30, 40 );
} );

it( 'never ends in the middle of a marked word', function () {
	$passage = passage( '私は昨日、東京都に行きました。東京都はとても大きいです。', array( '東京', '京都' ), 17, true );

	expect( shown( $passage ) )->toBe( '私は昨日、[東京都]に行きました。' );
} );

it( 'never begins in the middle of a marked word', function () {
	// "บริการ" and "เดินเล่น" don't both fit, and there would be room for half of the first one.
	$passage = passage( 'เรามีบริการเดินเล่นทุกวัน และร้านอาหารใหม่', array( 'เดิ', 'นเ', 'ล่น', 'บริ', 'กา', 'าร' ), 8, search: 'บริการ เดินเล่น' );

	expect( shown( $passage ) )->toStartWith( '[เดินเล่น]ทุก' );
} );

it( 'finds two words next to each other wherever they stand, and not only one of them before', function ( array $words ) {
	foreach ( range( 1, 400 ) as $i ) {
		$text = 'A red door. ' . str_repeat( 'so ', $i ) . 'A red oak. ' . str_repeat( 'on and ', 200 );
		expect( shown( passage( $text, $words, 8 ) ) )->toBe( 'A [red] [oak]. on and on and on', "behind $i words" );
	}
} )->with( array(
	'the rare one comes second' => array( array( 'oak', 'red' ) ),
	'the rare one comes first'  => array( array( 'red', 'oak' ) ),
) );

it( 'reads no more where nothing better can come', function ( array $words, int $looks ) {
	$accents = new class() implements AccentFolder {
		public int $looks = 0;

		public function fold( string $text ): string {
			++$this->looks;
			return $text;
		}
	};

	( new PassageFinder( new SearchedWords( array_map( fn ( string $word ) => array( $word ), $words ), new Tokenizer( $accents ) ), 12 ) )->in( str_repeat( 'Un café. ', 1000 ) );

	expect( $accents->looks )->toBe( $looks );
} )->with( array(
	// A quick look at the first piece, and one at its words.
	'behind the only word'             => array( array( 'café' ), 2 ),
	// A quick look at each of the seventeen pieces, and one at the words of the first.
	'when one of two words is nowhere' => array( array( 'chêne', 'café' ), 18 ),
) );

it( 'reads a long list only until it knows the best passage', function ( string $text, array $words, string $begins, int $most ) {
	$began = hrtime( true );
	$shown = shown( passage( $text, $words, 12 ) );

	expect( ( hrtime( true ) - $began ) / 1e6 )->toBeLessThan( $most )
		->and( $shown )->toContain( $begins );
} )->with( array(
	'of product numbers'         => array( implode( ' ', array_map( fn ( int $i ) => sprintf( 'QZ-%05d-%s', $i, chr( 65 + $i % 26 ) ), range( 1, 20000 ) ) ), array( 'qz' ), '[QZ]-00001-B', 150 ),
	'of numbers without a space' => array( implode( ';', array_map( fn ( int $i ) => $i * 7 % 10, range( 1, 50000 ) ) ) . ' pine', array( 'pine', '1' ), '[pine]', 400 ),
) );

it( 'finds its words in no time, also in a book', function () {
	$book  = str_repeat( A_LONG_TEXT . ' ', 400 ) . 'The last word is rhubarb.';
	$began = hrtime( true );

	expect( shown( passage( $book, array( 'rhubarb', 'oak' ), 12 ) ) )->toBe( 'The last word is [rhubarb].' )
		->and( ( hrtime( true ) - $began ) / 1e6 )->toBeLessThan( 500 );
} );

it( 'takes black or white for a word, whichever can be read on the color behind it', function ( string $color, string $text ) {
	$marks = new Marks( color: $color );

	expect( $marks->text )->toBe( $text )
		->and( $marks->color )->toBe( strtolower( $color ) );
} )->with( array(
	array( '#FFD54F', '#000000' ),
	array( '#ffffff', '#000000' ),
	array( '#16291f', '#ffffff' ),
	array( '#0000ff', '#ffffff' ),
	// Exactly between the two.
	array( '#777777', '#000000' ),
	array( '#757575', '#ffffff' ),
) );

it( 'takes the theme\'s color for everything that is no color', function ( string $color ) {
	expect( ( new Marks( color: $color ) )->color )->toBeNull()
		->and( ( new Marks( color: $color ) )->text )->toBeNull();
} )->with( array( 'auto', 'red', '#fff', '#ffd54f80', '#ffd54f}body{display:none' ) );

it( 'keeps a marked word easy to read, whatever color its text has, and whatever the theme has behind it', function () {
	preg_match( '~fill-color:color\(from currentcolor xyz-d65 calc\(x\*(.+?)\) calc\(y.+?/1\);background:color\(from currentcolor xyz-d65 calc\(\.9505\*(.+?)\) max.+?/1\);~', MarkStyle::css( new Marks() ), $found );

	// What a browser does with them: "y" is how light the color is. There is nothing in it but numbers, min() and max().
	$formula = fn ( string $css ): Closure => eval( 'return fn ( float $y ): float => ' . str_replace( 'y', '$y', $css ) . ';' );
	$kept    = $formula( $found[1] );
	$gray    = $formula( $found[2] );
	$light   = fn ( int $part ): float => $part <= 10 ? $part / 255 / 12.92 : ( ( $part / 255 + .055 ) / 1.055 ) ** 2.4;
	$part    = fn ( float $light ): int => (int) round( 255 * ( $light <= .0031308 ? 12.92 * $light : 1.055 * $light ** ( 1 / 2.4 ) - .055 ) );
	$all     = fn ( array $parts ): float => .2126 * $light( $parts[0] ) + .7152 * $light( $parts[1] ) + .0722 * $light( $parts[2] );
	$colors  = array( array( 1, 1, 1 ) );

	foreach ( range( 0, 255, 15 ) as $red ) {
		foreach ( range( 0, 255, 15 ) as $green ) {
			array_push( $colors, ...array_map( fn ( int $blue ) => array( $red, $green, $blue ), range( 15, 255, 15 ) ) );
		}
	}

	foreach ( $colors as $color ) {
		$y    = $all( $color );
		$word = $all( array_map( fn ( int $of ) => $part( $light( $of ) * $kept( $y ) ), $color ) );
		$back = $light( $part( $gray( $y ) ) );

		expect( ( max( $word, $back ) + .05 ) / ( min( $word, $back ) + .05 ) )->toBeGreaterThan( 4.5, implode( ',', $color ) )
			// A calm gray: never as light as white paper, and never black.
			->and( $back )->toBeLessThan( .7 )->toBeGreaterThan( .01 );
	}
} );

it( 'gives the settings page the styles that the site has, for any color', function ( MarkLook $look, ?string $color ) {
	$marks = new Marks( look: $look, color: $color );
	$style = ( new SiteMarks() )->styles()[ $look->value ];

	expect( $color === null ? $style['auto'] : strtr( $style['own'], array( '{color}' => $marks->color, '{text}' => $marks->text ) ) )->toBe( MarkStyle::css( $marks ) );
} )->with( MarkLook::cases() )->with( array( null, '#ffd54f', '#000000', '#ffffff' ) );

it( 'makes the style for each look', function ( Marks $marks, string $has, string $has_not ) {
	$css = MarkStyle::css( $marks );

	expect( $css )->toContain( $has )->not->toContain( $has_not )
		->and( substr_count( $css, '{' ) )->toBe( substr_count( $css, '}' ) )
		// Everybody can see that a word is marked, also who sees no colors.
		->and( $css )->toMatch( '/font-weight:[67]00/' )
		->and( $css )->toContain( 'forced-colors' )
		->and( strlen( $css ) )->toBeLessThan( 1000 );
} )->with( array(
	'the color of the theme'         => array( new Marks(), 'from currentcolor', 'color-mix' ),
	'which Chromium misses there when it changes' => array( new Marks(), '-webkit-text-fill-color:color(from currentcolor', ';color:color(' ),
	'a color of the owner'           => array( new Marks( color: '#ffd54f' ), 'color:#000000;background:#ffd54f', 'currentcolor' ),
	'a line'                         => array( new Marks( look: MarkLook::LINE, color: '#ffd54f' ), 'text-decoration-color:#ffd54f', 'background:#ffd54f' ),
	'a line in the theme\'s color'   => array( new Marks( look: MarkLook::LINE ), 'text-decoration-color:currentcolor', 'from currentcolor' ),
	'bold only'                      => array( new Marks( look: MarkLook::BOLD, color: '#ffd54f' ), 'font-weight:700', '#ffd54f' ),
) );
