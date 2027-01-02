/**
 * The tabs of the settings page, each with an address of its own.
 */
const { test, beforeEach } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const address = 'https://example.test/wp-admin/options-general.php?page=ikes-fast-site-search';

const makeLink = ( tab, attributes = {} ) => ( {
	dataset: { tab },
	href: `${ address }&tab=${ tab }`,
	attributes,
	setAttribute: ( name, value ) => ( attributes[ name ] = value ),
	removeAttribute: ( name ) => delete attributes[ name ],
	hasAttribute: ( name ) => name in attributes,
} );

let links;
let sections;
let listeners;
let visited;

const listen = ( type, listener ) => ( listeners[ type ] = listener );

const click = ( link, keys = {} ) => {
	let isPrevented = false;

	listeners.click( { target: { closest: () => link }, preventDefault: () => ( isPrevented = true ), ...keys } );

	return isPrevented;
};

const current = () => links.filter( ( link ) => link.attributes[ 'aria-current' ] === 'page' ).map( ( link ) => link.dataset.tab );
const shown = () => sections.filter( ( section ) => ! section.hidden ).map( ( section ) => section.dataset.on );

beforeEach( () => {
	links = [ makeLink( 'ranking', { 'aria-current': 'page' } ), makeLink( 'content' ) ];
	sections = [ { dataset: { on: 'ranking' }, hidden: false }, { dataset: { on: 'ranking' }, hidden: false }, { dataset: { on: 'content' }, hidden: true } ];
	listeners = {};
	visited = [];

	Object.assign( globalThis, {
		window: globalThis,
		location: { search: '?page=ikes-fast-site-search' },
		history: { pushState: ( state, title, url ) => visited.push( url ) },
		scrollTo: () => {},
		addEventListener: listen,
		document: {
			getElementById: () => ( {
				querySelector: () => ( { querySelectorAll: () => links, addEventListener: listen } ),
				querySelectorAll: () => sections,
			} ),
		},
		ikesFastSiteSearch: {},
	} );
	delete require.cache[ require.resolve( '../../assets/settings/tabs.js' ) ];
	require( '../../assets/settings/tabs.js' );
} );

test( 'a click shows the tab without loading the page again, and gives it its address', () => {
	globalThis.ikesFastSiteSearch.tabs();

	assert.equal( click( links[ 1 ] ), true );
	assert.deepEqual( current(), [ 'content' ] );
	assert.deepEqual( shown(), [ 'content' ] );
	assert.deepEqual( visited, [ `${ address }&tab=content` ] );

	// Clicking it again is no second step for the back button.
	assert.equal( click( links[ 1 ] ), true );
	assert.equal( visited.length, 1 );
} );

test( 'a click that opens another window is left to the browser', () => {
	globalThis.ikesFastSiteSearch.tabs();

	for ( const key of [ 'metaKey', 'ctrlKey', 'shiftKey' ] ) {
		assert.equal( click( links[ 1 ], { [ key ]: true } ), false );
	}

	assert.deepEqual( current(), [ 'ranking' ] );
	assert.deepEqual( visited, [] );
} );

test( 'the back button shows the tab of the address', () => {
	globalThis.ikesFastSiteSearch.tabs();
	click( links[ 1 ] );

	listeners.popstate();
	assert.deepEqual( current(), [ 'ranking' ] );
	assert.deepEqual( shown(), [ 'ranking', 'ranking' ] );

	globalThis.location.search = '?page=ikes-fast-site-search&tab=content';
	listeners.popstate();
	assert.deepEqual( shown(), [ 'content' ] );
	assert.equal( visited.length, 1 );
} );

test( 'what somebody has to see is brought to sight, on whatever tab it is', () => {
	const { open } = globalThis.ikesFastSiteSearch.tabs();

	open( { closest: () => sections[ 0 ] } );
	assert.deepEqual( visited, [] );

	open( { closest: () => sections[ 2 ] } );
	assert.deepEqual( current(), [ 'content' ] );
	assert.deepEqual( shown(), [ 'content' ] );
	assert.deepEqual( visited, [ `${ address }&tab=content` ] );
} );

test( 'what belongs to two tabs is on both of them, and on no other', () => {
	links.push( makeLink( 'site' ) );
	sections = [ { dataset: { on: 'ranking content' }, hidden: false }, { dataset: { on: 'site' }, hidden: true } ];
	globalThis.ikesFastSiteSearch.tabs();

	for ( const [ i, expected ] of [ 'ranking content', 'ranking content', 'site' ].entries() ) {
		click( links[ i ] );
		assert.deepEqual( shown(), [ expected ] );
	}
} );
