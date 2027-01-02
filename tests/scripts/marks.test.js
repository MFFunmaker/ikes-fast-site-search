/**
 * Marked words on the settings page: how colors are measured, what is chosen and drawn, and when the site's own page of results
 * can't be shown.
 */
const { test, beforeEach } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const nothing = () => {};

const load = ( name ) => {
	delete require.cache[ require.resolve( `../../assets/settings/${ name }.js` ) ];
	require( `../../assets/settings/${ name }.js` );
};

globalThis.window = globalThis;
load( 'colors' );

const colors = { ...globalThis.ikesFastSiteSearch.colors };
const round = ( value ) => value === null ? null : Math.round( value * 100 ) / 100;

/* Colors */

test( 'contrast is as WCAG counts it', () => {
	for ( const [ a, b, expected ] of [ [ '#000000', '#ffffff', 21 ], [ '#ffffff', '#000000', 21 ], [ '#777777', '#ffffff', 4.48 ], [ '#ff0000', '#ffffff', 4 ], [ '#336699', '#336699', 1 ] ] ) {
		assert.equal( round( colors.contrast( colors.fromHex( a ), colors.fromHex( b ) ) ), expected, `${ a } on ${ b }` );
	}
} );

// The same ones as in PassagesTest.php, or the settings would show something else than the site.
for ( const [ color, text ] of [ [ '#ffd54f', '#000000' ], [ '#ffffff', '#000000' ], [ '#16291f', '#ffffff' ], [ '#0000ff', '#ffffff' ], [ '#777777', '#000000' ], [ '#757575', '#ffffff' ] ] ) {
	test( `a word on ${ color } is ${ text }, as on the site`, () => assert.equal( colors.textOn( color ), text ) );
}

/** Elements in each other, the outermost first. Returns the innermost. */
const nested = ( ...styles ) => {
	const style = new Map();
	// Only what these tests use: "r g b" or "r g b / a", from 0 to 1, and two names.
	const named = { Canvas: '1 1 1', transparent: '0 0 0 / 0' };
	const inside = {
		createElement: () => {
			const probe = { style: {}, remove: nothing };

			style.set( probe, { get color() {
				const [ , color ] = /^color-mix\(in srgb, (.+), \1\)$/.exec( probe.style.color );

				return `color(srgb ${ named[ color ] ?? color })`;
			} } );

			return probe;
		},
		documentElement: { append: nothing },
		defaultView: { getComputedStyle: ( element ) => style.get( element ) },
	};

	return styles.reduce( ( parentElement, its ) => {
		const element = { parentElement, ownerDocument: inside };

		style.set( element, { backgroundColor: 'transparent', backgroundImage: 'none', opacity: '1', ...its } );

		return element;
	}, null );
};

const dark = '0 0 0';
const word = { webkitTextFillColor: dark, textDecorationColor: dark };

for ( const [ name, elements, expected ] of [
	[ 'black on a yellow that stands on white', [ {}, { ...word, backgroundColor: '1 1 0' } ], { word: 19.56, line: 21, mark: 1, color: '#ffff00' } ],
	[ 'without a color of its own it is on that of the page', [ { backgroundColor: '0.2 0.2 0.2' }, { webkitTextFillColor: '1 1 1', textDecorationColor: '0 0 0' } ], { word: 12.63, line: 1.66, mark: 0, color: '#333333' } ],
	[ 'a color that lets half of the page through', [ { backgroundColor: '0 0 0' }, { webkitTextFillColor: '1 1 1', textDecorationColor: dark, backgroundColor: '1 1 1 / 0.5' } ], { word: 3.98, line: 1, mark: 0.87, color: '#808080' } ],
	[ 'text that lets the page through', [ {}, { webkitTextFillColor: '0 0 0 / 0.5', textDecorationColor: dark } ], { word: 3.98, line: 21, mark: 0, color: '#ffffff' } ],
	[ 'all of it is as see-through as the results around it', [ {}, { opacity: '0.5' }, { ...word, backgroundColor: '0 0 0' } ], { word: 1, line: 3.98, mark: 0.87, color: '#808080' } ],
	[ 'nobody knows what is in a picture', [ { backgroundImage: 'url(wood.jpg)' }, { ...word, backgroundColor: '1 1 0 / 0.5' } ], { word: null, line: null, mark: null, color: null } ],
	[ 'nothing is seen of a picture behind a solid color', [ { backgroundImage: 'url(wood.jpg)' }, { backgroundColor: '1 1 1' }, word ], { word: 21, line: 21, mark: 0, color: '#ffffff' } ],
	[ 'nor behind a mark, but the line under it has the picture beside it', [ { backgroundImage: 'url(wood.jpg)' }, { ...word, backgroundColor: '1 1 1' } ], { word: 21, line: null, mark: null, color: '#ffffff' } ],
] ) {
	test( `measures what people see: ${ name }`, () => {
		const { grounds, ...measured } = colors.measure( [ nested( ...elements ) ] );

		assert.deepEqual( { ...measured, word: round( measured.word ), line: round( measured.line ), mark: round( measured.mark ) }, expected );
		assert.equal( grounds.length, expected.line === null ? 0 : 1 );
	} );
}

test( 'the mark that is worst to read counts', () => {
	const on = ( color ) => nested( { backgroundColor: color }, word );

	assert.equal( round( colors.measure( [ on( '1 1 1' ), on( '0.5 0.5 0.5' ), on( '0.9 0.9 0.9' ) ] ).word ), 5.28 );
} );

test( 'a stronger color can be seen, and is like the one that was chosen', () => {
	const grounds = ( ...all ) => all.map( colors.fromHex );
	const hueOf = ( hex ) => {
		const [ red, green, blue ] = colors.fromHex( hex );

		return Math.atan2( Math.sqrt( 3 ) * ( green - blue ), 2 * red - green - blue );
	};

	for ( const [ chosen, isLine, ...pages ] of [ [ '#fffde7', false, '#ffffff' ], [ '#ffe9a8', true, '#ffffff' ], [ '#cfe3d9', false, '#d1e4dd' ], [ '#3a2a2a', false, '#332222' ], [ '#ffcf5c', true, '#ffffff', '#d1e4dd' ] ] ) {
		const better = colors.stronger( chosen, grounds( ...pages ), isLine );

		for ( const ground of grounds( ...pages ) ) {
			const color = colors.fromHex( better );

			assert.ok( isLine ? colors.contrast( color, ground ) >= 3 : Math.hypot( ...color.map( ( value, i ) => value - ground[ i ] ) ) > colors.SEEN, `${ better } for ${ chosen }` );
		}

		assert.ok( Math.abs( hueOf( better ) - hueOf( chosen ) ) < 0.1, `${ better } for ${ chosen }` );
	}

	// No line can be seen on all of these.
	assert.equal( colors.stronger( '#777777', grounds( '#000000', '#777777', '#ffffff' ), true ), null );
} );

/* The choices and the page */

const MARKS = { on: true, look: 'color', color: 'auto', passage: 'automatic' };
const styleOf = ( look ) => ( { auto: `auto ${ look }`, own: `${ look } {color} {text}` } );
const start = {
	marks: MARKS,
	mark_styles: { color: styleOf( 'color' ), line: styleOf( 'line' ), bold: styleOf( 'bold' ) },
	results_page: { url: 'https://example.test/?ikes_fast_site_search_framed=abc', words: 's', passage: 'use' },
	searches: [ 'oak', 'pine', 'elm', 'ash' ],
};
const good = { word: 9, line: 9, mark: 1, color: '#ffff00', grounds: [ [ 1, 1, 1 ] ] };

const makeElement = ( more = {} ) => {
	const inside = {};
	const listeners = {};

	return {
		dataset: {},
		style: { setProperty: nothing },
		children: [],
		hidden: false,
		textContent: '',
		append( ...items ) {
			this.children.push( ...items );
		},
		replaceChildren( ...items ) {
			this.children = items;
		},
		remove: nothing,
		setAttribute: nothing,
		removeAttribute: nothing,
		focus: nothing,
		addEventListener: ( type, listener ) => ( listeners[ type ] = listener ),
		querySelector: ( selector ) => ( inside[ selector ] ??= makeElement() ),
		send: ( type, event = {} ) => listeners[ type ]( event ),
		...more,
	};
};

/**
 * The section, with a frame that nothing is in until somebody answers.
 *
 * @param {Object} options
 * @param {Object} options.more      What the page came with besides the usual.
 * @param {Object} options.measured  What is measured in the page.
 * @param {boolean} options.isSeen   Whether the tab is open.
 * @param {boolean} options.hasIndex Whether there is something to search.
 */
const openSection = ( { more = {}, measured = good, isSeen = true, hasIndex = true } = {} ) => {
	const input = ( value, dataset = {} ) => makeElement( { value, dataset, checked: false } );
	const lists = {
		'[name="fss-marks-look"]': [ 'color', 'line', 'bold' ].map( ( value ) => input( value ) ),
		'[name="fss-marks-color"]': [ input( 'auto' ), input( 'amber', { color: '#ffcf5c', line: '#a87000' } ), input( 'own' ) ],
		'[name="fss-marks-passage"]': [ 'automatic', 'always', 'never' ].map( ( value ) => input( value ) ),
	};
	const frames = [];
	const state = { isSeen, hasIndex, measured, isForced: false, changes: 0 };
	const section = makeElement( { querySelectorAll: ( selector ) => lists[ selector ], getClientRects: () => state.isSeen ? [ {} ] : [] } );
	const find = section.querySelector;
	let look = nothing;

	find( '[data-own-color]' ).value = '#e5484d';
	Object.assign( globalThis, {
		location: new URL( 'https://example.test/wp-admin/options-general.php' ),
		IntersectionObserver: class {
			constructor( seen ) {
				look = seen;
			}

			observe() {}
		},
		matchMedia: ( query ) => ( { matches: query === '(forced-colors: active)' && state.isForced } ),
		wp: { i18n: { __: ( text ) => text, sprintf: ( text, ...values ) => text.replaceAll( '%s', () => values.shift() ) } },
		document: {
			querySelector: () => section,
			createElement: ( tag ) => {
				const element = makeElement( { remove: () => ( element.isGone = true ) } );

				return tag === 'iframe' ? ( frames.push( element ), element ) : element;
			},
		},
	} );
	Object.assign( globalThis.ikesFastSiteSearch, {
		colors: { ...colors, measure: () => state.measured },
		motion: { toggle: ( element, isWanted ) => ( element.hidden = ! isWanted ) },
		text: {
			say: ( element, text ) => ( element.textContent = text ),
			show: ( element, text ) => Object.assign( element, { hidden: ! text, textContent: text } ),
			tenths: new Intl.NumberFormat( 'en', { minimumFractionDigits: 1, maximumFractionDigits: 1 } ),
		},
	} );
	load( 'marks' );

	const marks = globalThis.ikesFastSiteSearch.marks( { start: { ...start, ...more }, isReady: () => state.hasIndex, changed: () => state.changes++ } );

	// A browser calls it as soon as it has drawn the page.
	look();

	return {
		marks, find, frames, state,
		look: () => look(),
		/** What somebody does with one of the choices. */
		choose: ( kind, value ) => {
			lists[ `[name="fss-marks-${ kind }"]` ].forEach( ( one ) => ( one.checked = one.value === value ) );
			section.send( 'input', { target: {} } );
		},
		turn: ( on ) => {
			find( '[data-marks-on]' ).checked = on;
			section.send( 'input', { target: {} } );
		},
		/** The site answers the last frame, or another one: with what its theme shows, and with a mark or without. */
		answer: ( theme, hasMark, page = frames.at( -1 ), isLoaded = true ) => {
			const mark = { getClientRects: () => [ {} ], getBoundingClientRect: () => ( { top: 700 } ) };
			// The same result for narrow screens.
			const hidden = { getClientRects: () => [], getBoundingClientRect: () => ( { top: 0 } ) };
			const style = {};

			page.contentWindow = makeElement( { scrollY: 0, scrollTo: ( { top } ) => ( page.scrolled = top ) } );
			page.contentDocument = {
				documentElement: {},
				querySelector: ( selector ) => selector.startsWith( 'meta' ) ? ( theme === null ? null : { content: theme } ) : ( hasMark ? mark : null ),
				querySelectorAll: () => hasMark ? [ hidden, mark ] : [],
				getElementById: () => style,
				readyState: 'interactive',
			};

			if ( isLoaded ) {
				page.send( 'load' );
			}

			return style;
		},
		said: () => find( '[data-contrast]' ).children.map( ( { dataset, children } ) => `${ dataset.good ? 'good' : 'bad' }: ${ children[ 0 ].textContent }` ),
		isExample: () => ! find( '[data-example]' ).hidden && find( '[data-shown]' ).hidden,
		note: () => find( '[data-shown-note]' ).textContent,
	};
};

// Nobody waits for a site here.
beforeEach( ( { mock } ) => mock.timers.enable( { apis: [ 'setTimeout' ] } ) );

test( 'says what is chosen as the site keeps it, and shows what it is told', () => {
	const { marks, choose, turn, state, find } = openSection();

	assert.deepEqual( marks.read(), MARKS );

	choose( 'color', 'amber' );
	assert.deepEqual( marks.read(), { ...MARKS, color: '#ffcf5c' } );
	// On white, nobody would see a line in that color.
	choose( 'look', 'line' );
	assert.deepEqual( marks.read(), { ...MARKS, look: 'line', color: '#a87000' } );
	choose( 'passage', 'never' );
	turn( false );
	assert.deepEqual( marks.read(), { on: false, look: 'line', color: '#a87000', passage: 'never' } );
	assert.equal( state.changes, 4 );

	for ( const saved of [ MARKS, { on: false, look: 'line', color: '#a87000', passage: 'never' }, { on: true, look: 'bold', color: '#ffcf5c', passage: 'always' }, { on: true, look: 'color', color: '#123456', passage: 'always' } ] ) {
		marks.write( saved );
		assert.deepEqual( marks.read(), saved );
	}

	assert.equal( find( '[data-own-color]' ).hidden, false );
	assert.equal( find( '[data-own-color]' ).value, '#123456' );
	// Showing what is saved is no change by somebody.
	assert.equal( state.changes, 4 );
} );

test( 'whoever wants a color of his own starts from the one that he had', () => {
	const { marks, choose } = openSection();

	choose( 'color', 'amber' );
	choose( 'color', 'own' );
	assert.equal( marks.read().color, '#ffcf5c' );
} );

test( 'each change is drawn into the page at once, and only another choice of passages asks the site for it again', () => {
	const { frames, choose, turn, answer } = openSection();
	const style = answer( 'excerpts', true );

	for ( const [ change, expected ] of [
		[ () => choose( 'color', 'amber' ), /^color #ffcf5c #000000mark\S+\{transition:none!important\}$/ ],
		[ () => choose( 'look', 'line' ), /^line #a87000 #000000mark/ ],
		[ () => choose( 'color', 'auto' ), /^auto linemark/ ],
		// Also while nothing is marked, the page stays where it is.
		[ () => turn( false ), /^mark\S+\{all:unset\}$/ ],
		[ () => turn( true ), /^auto linemark/ ],
	] ) {
		change();
		assert.match( style.textContent, expected );
	}

	assert.equal( frames.length, 1 );
	choose( 'passage', 'always' );
	assert.equal( frames.length, 2 );
	// The one before stays until the new one is there.
	assert.equal( frames[ 0 ].isGone, undefined );
	answer( 'excerpts', true );
	assert.equal( frames[ 0 ].isGone, true );
} );

test( 'the page is asked for with a word and the choice of passages, and nothing in it can be used', () => {
	const { frames, answer, find, isExample } = openSection( { more: { marks: { ...MARKS, passage: 'never' } } } );
	const [ frame ] = frames;

	assert.equal( String( frame.src ), 'https://example.test/?ikes_fast_site_search_framed=abc&s=oak&use=never' );
	assert.equal( frame.sandbox, 'allow-scripts allow-same-origin' );
	// It must not take the keyboard while it loads.
	assert.equal( frame.inert, true );

	answer( 'excerpts', true );
	assert.equal( frame.inert, false );
	assert.equal( frame.contentDocument.documentElement.inert, true );
	assert.equal( frame.scrolled, 540 );
	assert.equal( isExample(), false );
	assert.equal( find( '[data-shown-title]' ).textContent, 'Your own results for “oak”' );
} );

test( 'the page also comes again when a choice of passages is undone', () => {
	const { marks, frames, answer, choose } = openSection();

	answer( 'excerpts', true );
	choose( 'passage', 'never' );
	marks.write( MARKS );
	assert.deepEqual( frames.map( ( { src } ) => src.searchParams.get( 'use' ) ), [ 'automatic', 'never', 'automatic' ] );
	// What else is undone is only drawn into it.
	marks.write( { ...MARKS, look: 'bold' } );
	assert.equal( frames.length, 3 );
} );

test( 'there is an outline as long as somebody is in the page with the keyboard', () => {
	const { find, frames, answer, choose } = openSection();
	const isShown = () => 'focused' in find( '[data-shown]' ).dataset;

	answer( 'excerpts', true );
	assert.equal( isShown(), false );
	frames[ 0 ].contentWindow.send( 'focus' );
	assert.equal( isShown(), true );
	frames[ 0 ].contentWindow.send( 'blur' );
	assert.equal( isShown(), false );

	// A page that is taken away says nothing any more.
	frames[ 0 ].contentWindow.send( 'focus' );
	choose( 'passage', 'always' );
	answer( 'excerpts', true );
	assert.equal( isShown(), false );
} );

test( 'nobody asks the site for its page before the tab is open', () => {
	const { frames, state, look } = openSection( { isSeen: false } );

	assert.equal( frames.length, 0 );
	state.isSeen = true;
	look();
	look();
	assert.equal( frames.length, 1 );
} );

test( 'a word that is in none of the excerpts gives way to the next one, three times at most', () => {
	const { frames, answer, isExample, note } = openSection();

	answer( 'excerpts', false );
	answer( 'excerpts', false );
	answer( 'excerpts', false );
	assert.deepEqual( frames.map( ( { src } ) => src.searchParams.get( 's' ) ), [ 'oak', 'pine', 'elm' ] );
	assert.equal( isExample(), true );
	assert.equal( note(), 'None of the excerpts on your own page has the word just now.' );
} );

test( 'when another choice of passages leaves no marks, the page shows just that', () => {
	const { frames, answer, choose, isExample, note } = openSection();

	answer( 'excerpts', true );
	choose( 'passage', 'never' );
	answer( 'excerpts', false );
	assert.equal( frames.length, 2 );
	assert.equal( isExample(), false );
	assert.equal( note(), 'None of these excerpts has the word, so nothing is marked.' );
} );

for ( const [ name, options, act, expected, isWhole = false ] of [
	[ 'the site forbids frames', {}, ( { frames } ) => frames[ 0 ].send( 'load' ), 'Your site doesn’t allow its pages to be shown in a frame, so this is not your own page.' ],
	[ 'the theme shows no texts', {}, ( { answer } ) => answer( '', false ), 'Your theme shows no texts in the results, or gets them in a way of its own. So nothing is marked there.' ],
	[ 'the theme shows whole texts', {}, ( { answer } ) => answer( 'texts', false ), 'Nothing is marked in the whole texts on your own page.', true ],
	[ 'another page answers', {}, ( { answer } ) => answer( null, false ), 'Your site has answered with something else than its page of results.' ],
	[ 'the site is elsewhere', { more: { results_page: { ...start.results_page, url: 'https://www.example.test/' } } }, nothing, 'Your site has another address than this page, so it can’t be shown here.' ],
	[ 'there is no index yet', { hasIndex: false }, nothing, 'You see your own results here as soon as the index is ready.' ],
	[ 'there are no posts', { more: { searches: [] } }, nothing, 'There is nothing to find on your site yet.' ],
] ) {
	test( `there is an example, and a sentence that says why: ${ name }`, () => {
		const section = openSection( options );

		act( section );
		assert.equal( section.isExample(), true );
		assert.equal( section.note(), expected );
		assert.equal( section.find( '[data-shown-title]' ).textContent, 'An example' );
		assert.equal( section.find( '[data-whole-texts]' ).hidden, ! isWhole );
		// Changes still show in it, and nothing is said about the colors of a page that nobody sees.
		section.choose( 'color', 'amber' );
		assert.match( section.find( '[data-example]' ).children[ 0 ].textContent, /^color #ffcf5c/ );
		assert.deepEqual( section.said(), [] );
	} );
}

test( 'a site that doesn’t answer is not waited for forever, and what comes later changes nothing', ( { mock } ) => {
	const { frames, answer, isExample, note } = openSection();

	mock.timers.tick( 20000 );
	assert.equal( note(), 'Your site has not answered in time.' );
	assert.equal( frames[ 0 ].isGone, true );
	answer( 'excerpts', true );
	assert.equal( isExample(), true );
} );

test( 'a page that only waits for a picture from elsewhere is shown after this time', ( { mock } ) => {
	const { frames, answer, isExample, find } = openSection();

	answer( 'excerpts', true, frames[ 0 ], false );
	mock.timers.tick( 20000 );
	assert.equal( isExample(), false );
	assert.equal( frames[ 0 ].inert, false );
	assert.equal( find( '[data-shown-note]' ).hidden, true );
} );

test( 'the page comes when the index has got ready', () => {
	const { marks, frames, state, answer, isExample } = openSection( { hasIndex: false } );

	state.hasIndex = true;
	marks.startOver();
	assert.equal( frames.length, 1 );
	answer( 'excerpts', true );
	assert.equal( isExample(), false );
} );

test( 'an older answer doesn’t take the place of a newer one', () => {
	const { frames, answer, choose, find } = openSection();

	choose( 'passage', 'always' );
	answer( 'excerpts', true, frames[ 1 ] );
	answer( 'excerpts', false, frames[ 0 ] );
	assert.equal( frames[ 1 ].isGone, undefined );
	assert.equal( frames.length, 2 );
	assert.equal( find( '[data-shown-note]' ).hidden, true );
	// But it can't be used either.
	assert.equal( frames[ 0 ].contentDocument.documentElement.inert, true );
} );

for ( const [ name, chosen, measured, expected, stronger = '' ] of [
	[ 'all is well', {}, {}, [ 'good: 9.0 : 1, easy to read.' ] ],
	[ 'never more than there is', {}, { word: 4.499 }, [ 'bad: 4.4 : 1, hard to read.' ] ],
	[ 'a color that nobody sees', { color: '#fffde7' }, { mark: 0.05 }, [ 'good: 9.0 : 1, easy to read.', 'bad: The color is hard to see on your page.' ], '#fff9b7' ],
	[ 'the automatic color, where a theme happens to have the same', {}, { mark: 0.05, color: '#f0f0f0' }, [ 'good: 9.0 : 1, easy to read.', 'bad: The color is hard to see on your page.' ], '#d8d8d8' ],
	[ 'a pale line', { look: 'line', color: '#ffe9a8' }, { line: 1.5, mark: 0 }, [ 'good: 9.0 : 1, easy to read.', 'bad: The line only has 1.5 : 1, so it is hard to see.' ], '#997f31' ],
	[ 'a line that can be seen', { look: 'line', color: '#a87000' }, { line: 4.1, mark: 0 }, [ 'good: 9.0 : 1, easy to read.', 'good: The line has 4.1 : 1.' ] ],
	[ 'an automatic line is as the text', { look: 'line' }, { line: 2, word: 2, mark: 0 }, [ 'bad: 2.0 : 1, hard to read.' ] ],
	[ 'bold words have no color', { look: 'bold' }, { mark: 0, line: 1 }, [ 'good: 9.0 : 1, easy to read.' ] ],
	[ 'a picture behind the texts', { look: 'line', color: '#a87000' }, { word: null, line: null, mark: null, color: null }, [ 'bad: There is a picture behind your texts, so nobody can measure how well they can be read.' ] ],
	[ 'nothing is marked', { on: false }, {}, [] ],
] ) {
	test( `says how well a word can be read: ${ name }`, () => {
		const { marks, answer, said, find, state } = openSection( { more: { marks: { ...MARKS, ...chosen } }, measured: { ...good, ...measured } } );
		const better = find( '[data-better]' );

		answer( 'excerpts', true );
		assert.deepEqual( said().map( ( line ) => line.replaceAll( '\u00A0', ' ' ) ), expected );
		assert.equal( better.hidden, ! stronger );
		assert.equal( better.value, stronger );

		if ( stronger ) {
			state.measured = good;
			better.send( 'click' );
			assert.deepEqual( marks.read(), { ...MARKS, ...chosen, color: stronger } );
			assert.equal( state.changes, 1 );
			assert.equal( better.hidden, true );
		}
	} );
}

test( 'screen readers don’t hear again what has not changed', () => {
	const { state, answer, choose, find, said } = openSection();

	answer( 'excerpts', true );

	const [ line ] = find( '[data-contrast]' ).children;

	choose( 'color', 'amber' );
	assert.equal( find( '[data-contrast]' ).children[ 0 ], line );
	state.measured = { ...good, word: 2 };
	choose( 'color', 'auto' );
	assert.match( said()[ 0 ], /^bad: 2.0/ );
} );

test( 'nothing is said about the colors of the site on a device that shows its own', () => {
	const { state, answer, said, find } = openSection( { measured: { ...good, word: 1, mark: 0 } } );

	state.isForced = true;
	answer( 'excerpts', true );
	assert.deepEqual( said(), [ 'bad: This device shows colors of its own, so those of your site can’t be measured here.' ] );
	assert.equal( find( '[data-better]' ).hidden, true );
} );
