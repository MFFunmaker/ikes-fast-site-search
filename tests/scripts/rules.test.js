/**
 * The rules on the settings page: what a new one does to the others. And what the page sends and shows when somebody changes
 * settings, saves and discards.
 */
const { test, beforeEach } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const nothing = () => {};

/** Something on the page. What is in it is made when somebody looks for it, and is the same the next time. */
const makeElement = ( more = {} ) => {
	const inside = {};
	const listeners = {};

	return {
		dataset: {},
		style: { setProperty: nothing },
		value: '',
		options: [],
		// Of a list: the first of the new ones is chosen.
		replaceChildren( ...options ) {
			this.options = options;
			this.value = options[ 0 ]?.value ?? '';
		},
		append: nothing,
		getClientRects: () => [],
		contains: () => false,
		addEventListener: ( type, listener ) => ( listeners[ type ] = listener ),
		setAttribute: nothing,
		removeAttribute: nothing,
		toggleAttribute: nothing,
		focus: nothing,
		querySelector: ( selector ) => ( inside[ selector ] ??= makeElement() ),
		querySelectorAll: () => [],
		send: ( type, event = {} ) => listeners[ type ]( event ),
		click() {
			return this.disabled ? undefined : listeners.click( {} );
		},
		...more,
	};
};

const load = ( name ) => {
	delete require.cache[ require.resolve( `../../assets/settings/${ name }.js` ) ];
	require( `../../assets/settings/${ name }.js` );
};

let page;

beforeEach( () => {
	page = makeElement();
	Object.assign( globalThis, {
		window: globalThis,
		wp: { i18n: { __: ( text ) => text, _n: ( one ) => one, sprintf: ( text ) => text } },
		document: {
			getElementById: () => page,
			addEventListener: nothing,
			documentElement: makeElement(),
			createElement: ( tag ) => {
				const element = makeElement( { tag, children: [], append: ( ...items ) => element.children.push( ...items ) } );

				return element;
			},
		},
		addEventListener: nothing,
		Option: class {
			constructor( label, value ) {
				Object.assign( this, { label, value } );
			}
		},
		ikesFastSiteSearch: {
			motion: { open: nothing, close: nothing, toggle: nothing, reveal: nothing, isLeaving: () => false },
			text: { say: nothing, safeUrl: nothing, setWaiting: ( button, is ) => button.setAttribute( 'aria-disabled', is ), comma: ', ', number: new Intl.NumberFormat( 'en' ) },
		},
	} );
} );

/** Until everything that has an answer has gone on. */
const settle = () => new Promise( setImmediate );

/** An answer that is given later. */
const later = () => {
	let answer;
	const promise = new Promise( ( resolve ) => ( answer = resolve ) );

	return { promise, answer };
};

/**
 * The list with two rules, and the sentence that makes a new one. Its categories are Reports (12) and News (13).
 *
 * @param {Function} answer Gives another answer than usual to what is asked, or none.
 */
const openBuilder = async ( answer = nothing ) => {
	const lines = [];
	const makeLine = ( rule ) => {
		const line = makeElement( { dataset: { rule }, before: ( other ) => lines.splice( lines.indexOf( line ), 0, other ) } );

		return Object.defineProperty( line, 'isConnected', { get: () => lines.includes( line ) } );
	};
	const list = makeElement( { querySelectorAll: () => [ ...lines ] } );
	const builder = makeElement();
	const inside = { '[data-rules]': list, '#fss-builder': builder, '[data-rule-template]': { content: { firstElementChild: { cloneNode: () => makeLine() } } } };
	const { querySelector } = page;
	page.querySelector = ( selector ) => inside[ selector ] ?? querySelector( selector );
	list.querySelector( '[data-single]' ).before = ( line ) => lines.push( line );
	lines.push( makeLine( 'term:3' ), makeLine( 'below:5' ) );

	const text = globalThis.ikesFastSiteSearch.text;
	const motion = globalThis.ikesFastSiteSearch.motion;
	const asked = [];
	const changes = [];
	const usual = ( path ) => path.startsWith( 'left-out/choices' )
		? { groups: [ { label: 'Categories', choices: [ { rule: 'term:12', label: 'Reports' }, { rule: 'term:13', label: 'News' } ] } ], has_more: true }
		: { rule: 'term:12', label: 'Everything in Reports', posts: 4 };
	const ask = async ( path ) => {
		asked.push( path );
		return await answer( path ) ?? usual( path );
	};
	text.say = ( element, its ) => ( element.textContent = its );
	motion.close = ( line ) => lines.splice( lines.indexOf( line ), 1 );
	load( 'rules' );
	const rules = globalThis.ikesFastSiteSearch.rules( {
		ask,
		start: { rules: [ 'term:3', 'below:5' ].map( ( rule ) => ( { rule, label: rule, posts: 1 } ) ) },
		changed: () => changes.push( rules.read() ),
	} );
	const narrow = builder.querySelector( '[data-for="terms"][data-narrow]' );
	narrow.dataset.for = 'terms';
	narrow.matches = ( selector ) => selector === '[data-narrow]';
	builder.querySelector( '[data-about]' ).value = 'terms';
	page.querySelector( '[data-add-rule]' ).click();
	await settle();

	return {
		rules,
		lines,
		single: list.querySelector( '[data-single]' ),
		asked,
		changes,
		would: builder.querySelector( '[data-would]' ),
		take: builder.querySelector( '[data-take-rule]' ),
		cancel: builder.querySelector( '[data-cancel-rule]' ),
		open: page.querySelector( '[data-add-rule]' ),
		choose: ( rule ) => {
			builder.querySelector( '[data-for="terms"][data-choices]' ).value = rule;
			builder.send( 'change', { target: { matches: () => true } } );
		},
		find: ( name ) => {
			narrow.value = name;
			builder.send( 'input', { target: narrow } );
		},
	};
};

test( 'a new rule is added to the others', async () => {
	const { rules, lines, asked, changes, take, open } = await openBuilder();
	asked.shift();

	assert.deepEqual( rules.read(), [ 'term:3', 'below:5' ] );
	await take.click();

	assert.deepEqual( rules.read(), [ 'term:3', 'below:5', 'term:12' ] );
	assert.deepEqual( asked, [ 'left-out?rule=term%3A12' ] );
	assert.equal( changes.length, 1 );
	assert.equal( lines[ 2 ].querySelector( '.fss-label' ).textContent, 'Everything in Reports' );

	// Once is enough.
	open.click();
	await take.click();
	assert.equal( rules.read().length, 3 );
} );

test( 'nothing is left out after Cancel, however long the server counts', async () => {
	const count = later();
	const { rules, changes, take, cancel } = await openBuilder( ( path ) => path.startsWith( 'left-out?' ) ? count.promise : undefined );

	take.click();
	cancel.click();
	count.answer( { rule: 'term:12', label: 'Everything in Reports', posts: 4 } );
	await settle();

	assert.deepEqual( rules.read(), [ 'term:3', 'below:5' ] );
	assert.equal( changes.length, 0 );
} );

test( 'what was chosen before is not left out while somebody looks for something else', async ( { mock } ) => {
	const found = later();
	const { rules, asked, take, find } = await openBuilder( ( path ) => path.endsWith( 'search=news' ) ? found.promise : undefined );
	mock.timers.enable( { apis: [ 'setTimeout' ] } );

	find( 'new' );
	await take.click();
	find( 'news' );
	await take.click();
	mock.timers.tick( 200 );
	await settle();
	await take.click();
	assert.deepEqual( rules.read(), [ 'term:3', 'below:5' ] );
	// What was typed first is no longer looked for.
	assert.deepEqual( asked.slice( 2 ), [ 'left-out/choices?about=terms&search=news' ] );

	found.answer( { groups: [ { label: 'Categories', choices: [ { rule: 'term:13', label: 'News' } ] } ], has_more: false } );
	await settle();
	await take.click();
	assert.deepEqual( rules.read(), [ 'term:3', 'below:5', 'term:13' ] );
} );

test( 'undo and discard tell the sentence what is left out now', async () => {
	const { rules, asked, would, take, cancel, choose } = await openBuilder();

	choose( 'term:3' );
	assert.equal( take.disabled, true );
	assert.equal( would.textContent, 'This is left out already.' );

	rules.write( [ 'below:5' ] );
	await settle();
	assert.equal( take.disabled, false );
	assert.equal( would.textContent, 'Leaves out %s item.' );

	rules.write( [ 'term:3', 'below:5' ] );
	assert.equal( take.disabled, true );
	assert.equal( would.textContent, 'This is left out already.' );

	// When nobody sees it, nothing has to be counted for it.
	choose( 'term:13' );
	await settle();
	cancel.click();
	choose( 'term:14' );
	rules.write( [] );
	assert.equal( asked.includes( 'left-out?rule=term%3A14' ), false );
} );

for ( const [ name, answer, count, expected ] of [
	[
		'those that were left out one by one are named, with a link to each one that can be edited',
		{ items: [ { title: 'Oak', url: 'https://example.test/edit' }, { title: 'Elm', url: '' } ], total: 2 },
		'2',
		[ 'a: Oak, https://example.test/edit', ', ', 'span: Elm' ],
	],
	[ 'how many more there are is as of now, and not of when the page was loaded', { items: [ { title: 'Elm', url: '' } ], total: 7 }, '7', [ 'span: Elm', ' ', 'and %s more' ] ],
	[ 'when none of them are left, it says how to have some', { items: [], total: 0 }, '0', [ 'To leave out just one, edit it and tick “Leave this out of the search”.' ] ],
] ) {
	test( name, async () => {
		globalThis.ikesFastSiteSearch.text.safeUrl = ( url ) => url;
		const { single } = await openBuilder( ( path ) => path === 'left-out/single' ? answer : undefined );
		const button = single.querySelector( '[data-show-single]' );
		let shown;

		button.replaceWith = ( names ) => ( shown = names );
		await button.send( 'click', { currentTarget: button } );

		assert.deepEqual( shown.children.map( ( item ) => item.tag ? [ `${ item.tag }: ${ item.textContent }`, item.href ].filter( Boolean ).join( ', ' ) : item ), expected );
		assert.equal( single.querySelector( '.fss-count' ).textContent, count );
	} );
}

test( 'a rule is counted once, however often somebody comes back to it, so no older answer takes the place of a newer one', async () => {
	const counts = [ later(), later() ];
	const pending = [ ...counts ];
	const { asked, would, choose } = await openBuilder( ( path ) => path === 'left-out?rule=term%3A12' ? pending.shift().promise : undefined );

	choose( 'term:13' );
	await settle();
	choose( 'term:12' );
	counts[ 1 ].answer( { rule: 'term:12', label: 'Everything in Reports', posts: 5 } );
	await settle();
	counts[ 0 ].answer( { rule: 'term:12', label: 'Everything in Reports', posts: 4 } );
	await settle();

	assert.equal( asked.filter( ( path ) => path.endsWith( 'term%3A12' ) ).length, 1 );
	assert.equal( would.textContent, 'Leaves out %s item.' );
} );

test( 'a rule that could not be counted is asked for again', async () => {
	const answers = [ () => Promise.reject( new Error( 'Too busy' ) ), () => ( { rule: 'term:12', label: 'Everything in Reports', posts: 4 } ) ];
	const { would, take, choose } = await openBuilder( ( path ) => path === 'left-out?rule=term%3A12' ? answers.shift()() : undefined );

	assert.equal( would.textContent, 'Too busy' );
	assert.equal( take.disabled, true );
	choose( 'term:12' );
	await settle();
	assert.equal( take.disabled, false );
} );

test( 'a rule whose name doesn’t arrive has a line all the same, or the next save would take it away from the site', async () => {
	const { rules, lines } = await openBuilder( ( path ) => path === 'left-out?rule=term%3A456' ? Promise.reject( new Error( 'Too busy' ) ) : undefined );

	await rules.learn( [ 'term:456', 'term:12' ] );
	rules.write( [ 'term:3', 'below:5', 'term:456', 'term:12' ] );

	assert.deepEqual( rules.read(), [ 'term:3', 'below:5', 'term:456', 'term:12' ] );
	assert.deepEqual( lines.slice( 2 ).map( ( line ) => [ line.querySelector( '.fss-label' ).textContent, line.querySelector( '.fss-count' ).textContent ] ), [
		[ 'Somebody else has added this (%s). Reload the page to see its name.', '' ],
		[ 'Everything in Reports', '4' ],
	] );
} );

for ( const [ name, where, expected ] of [
	[ 'the names of single items get the focus of who has asked for them', () => document.body, true ],
	[ 'whoever is somewhere else by the time they are there stays there', () => makeElement(), false ],
] ) {
	test( name, async () => {
		document.body = makeElement();

		for ( const answer of [ async () => ( { items: [], total: 0 } ), () => Promise.reject( new Error( 'Too busy' ) ) ] ) {
			const { single } = await openBuilder( ( path ) => path === 'left-out/single' ? answer() : undefined );
			const button = single.querySelector( '[data-show-single]' );
			let hasFocus = false;

			button.replaceWith = ( names ) => ( names.querySelector = () => null, names.focus = () => ( hasFocus = true ) );
			// A button that is disabled loses it.
			document.activeElement = where();
			await button.send( 'click', { currentTarget: button } );
			assert.equal( hasFocus, expected );
		}
	} );
}

/** As it is after installing. */
const MARKS = { on: true, look: 'color', color: 'auto', passage: 'automatic' };

/**
 * The page with its other parts left out. What is in "settings" is what somebody has set on it, and "server" has what is saved.
 *
 * @param {Function} answer Says more about the index than usual. Only then it is saved.
 */
const openPage = ( answer = nothing ) => {
	const settings = { weights: { title: 5, 'meta:colour': 2 }, synonyms: [], left_out_types: [], meta_keys: [ 'colour' ], rules: [ 'term:3', 'below:5' ], marks: MARKS };
	const server = structuredClone( settings );
	const sent = [];
	const written = [];
	const learned = [];
	const previewed = [];
	const labelsOf = ( weights ) => Object.fromEntries( Object.keys( weights ).map( ( name ) => [ name, name ] ) );
	const types = [ 'post', 'page' ].map( ( value ) => Object.defineProperty( makeElement( { value, closest: () => makeElement() } ), 'checked', {
		get: () => ! settings.left_out_types.includes( value ),
		set: ( is ) => ( settings.left_out_types = [ ...settings.left_out_types.filter( ( type ) => type !== value ), ...( is ? [] : [ value ] ) ] ),
	} ) );
	let preview;
	let changeMarks;

	Object.assign( globalThis, { ResizeObserver: class { observe() {} } } );
	globalThis.wp.apiFetch = async ( { data } ) => {
		sent.push( JSON.parse( JSON.stringify( data ) ) );

		const index = await answer();

		Object.assign( server, structuredClone( data ), { weights: { ...server.weights, ...data.weights } } );

		const names = [ ...Object.keys( server.weights ).filter( ( name ) => ! name.startsWith( 'meta:' ) ), ...server.meta_keys.map( ( key ) => `meta:${ key }` ) ];
		const weights = Object.fromEntries( names.map( ( name ) => [ name, server.weights[ name ] ?? 1 ] ) );

		return { searchable: true, stage: null, outdated: false, ...index, saved: { ...structuredClone( server ), weights, labels: labelsOf( weights ) } };
	};
	page.querySelector( '[data-types]' ).querySelectorAll = () => types;
	page.querySelector( '.fss-value' ).dataset.off = 'off';
	Object.assign( globalThis.ikesFastSiteSearch, {
		start: {},
		tabs: () => ( { open: nothing } ),
		fields: () => ( {
			read: () => ( { ...settings.weights } ),
			write: ( weights, custom ) => {
				written.push( weights );
				settings.meta_keys = custom;
				settings.weights = Object.fromEntries( [ 'title', ...custom.map( ( key ) => `meta:${ key }` ) ].map( ( name ) => [ name, weights[ name ] ?? settings.weights[ name ] ] ) );
			},
			custom: () => [ ...settings.meta_keys ],
			labels: () => labelsOf( settings.weights ),
			check: nothing,
		} ),
		words: () => ( { read: () => structuredClone( settings.synonyms ), write: ( synonyms ) => ( settings.synonyms = synonyms ), finish: nothing, isTyping: () => false, check: nothing, forget: nothing } ),
		rules: () => ( { read: () => [ ...settings.rules ], write: ( rules ) => ( settings.rules = rules ), learn: async ( rules ) => learned.push( ...rules ) } ),
		marks: ( { changed } ) => {
			changeMarks = changed;
			return { read: () => ( { ...settings.marks } ), write: ( marks ) => ( settings.marks = marks ), startOver: nothing };
		},
		status: () => ( { draw: nothing, now: () => ( {} ), follow: nothing } ),
		picker: nothing,
		preview: ( options ) => {
			preview = options;
			return { startOver: nothing, update: () => previewed.push( options.read() ) };
		},
	} );
	load( 'page' );

	return { settings, server, sent, written, learned, previewed, mark: ( marks ) => ( settings.marks = { ...settings.marks, ...marks }, changeMarks() ), tried: () => preview.read(), canUndo: () => ! page.querySelector( '[data-undo]' ).hidden, click: ( name ) => page.querySelector( `[data-${ name }]` ).click() };
};

/** Changes settings on the page, saves, and says what was sent for it. */
const save = async ( change ) => {
	const { settings, sent, click } = openPage();

	Object.assign( settings, change );
	await click( 'save' );

	assert.equal( sent.length, 1 );

	return sent[ 0 ];
};

test( 'only what somebody has changed is sent, so what others have saved since stays', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );

	assert.deepEqual( await save( { weights: { title: 2, 'meta:colour': 2 } } ), { weights: { title: 2 } } );
	assert.deepEqual( await save( { synonyms: [ [ 'sofa', 'couch' ] ] } ), { synonyms: [ [ 'sofa', 'couch' ] ] } );
	assert.deepEqual( await save( { left_out_types: [ 'page' ] } ), { left_out_types: [ 'page' ] } );
	assert.deepEqual( await save( { rules: [ 'term:3' ] } ), { rules: [ 'term:3' ] } );
	assert.deepEqual( await save( { rules: [] } ), { rules: [] } );
	assert.deepEqual( await save( { marks: { ...MARKS, look: 'bold' } } ), { marks: { ...MARKS, look: 'bold' } } );
	// The order means nothing.
	assert.deepEqual( await save( { rules: [ 'below:5', 'term:3' ], synonyms: [ [ 'sofa', 'couch' ] ] } ), { synonyms: [ [ 'sofa', 'couch' ] ] } );
	// A new field has a weight of its own.
	assert.deepEqual( await save( { meta_keys: [ 'colour', 'level' ], weights: { title: 5, 'meta:colour': 2, 'meta:level': 1 } } ), { meta_keys: [ 'colour', 'level' ], weights: { 'meta:level': 1 } } );
} );

test( 'after saving, the page has what others have saved as well', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const { settings, server, sent, learned, canUndo, click } = openPage();

	Object.assign( server, { synonyms: [ [ 'sofa', 'couch' ] ], left_out_types: [ 'page' ], meta_keys: [ 'colour', 'level' ], weights: { title: 5, 'meta:colour': 7 } } );
	server.rules.push( 'term:7' );
	server.marks = { ...MARKS, look: 'line' };
	settings.weights = { title: 2, 'meta:colour': 2 };
	await click( 'save' );

	assert.deepEqual( settings, { weights: { title: 2, 'meta:colour': 7, 'meta:level': 1 }, synonyms: [ [ 'sofa', 'couch' ] ], left_out_types: [ 'page' ], meta_keys: [ 'colour', 'level' ], rules: [ 'term:3', 'below:5', 'term:7' ], marks: { ...MARKS, look: 'line' } } );
	// There is a line for the rule only when it has a name.
	assert.ok( learned.includes( 'term:7' ) );
	// Undo would take away what others have done.
	assert.equal( canUndo(), false );

	settings.rules = [ ...settings.rules, 'term:8' ];
	await click( 'save' );
	assert.deepEqual( sent[ 1 ], { rules: [ 'term:3', 'below:5', 'term:7', 'term:8' ] } );
} );

test( 'what somebody has changed while the page was saving stays, and the rest is what others have saved', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const saving = later();
	const { settings, server, sent, click } = openPage( () => saving.promise );

	Object.assign( server, { synonyms: [ [ 'sofa', 'couch' ] ], weights: { title: 9, 'meta:colour': 9 }, rules: [] } );
	settings.left_out_types = [ 'page' ];
	const saved = click( 'save' );
	settings.synonyms = [ [ 'elm', 'oak' ] ];
	settings.weights = { title: 7, 'meta:colour': 2 };
	saving.answer( {} );
	await saved;

	assert.deepEqual( settings, { weights: { title: 7, 'meta:colour': 9 }, synonyms: [ [ 'elm', 'oak' ] ], left_out_types: [ 'page' ], meta_keys: [ 'colour' ], rules: [], marks: MARKS } );
	await click( 'save' );
	assert.deepEqual( sent[ 1 ], { weights: { title: 7 }, synonyms: [ [ 'elm', 'oak' ] ] } );
} );

test( 'a field that was moved while the page was saving stays, also when somebody else has removed it', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const saving = later();
	const { settings, server, sent, click } = openPage( () => saving.promise );

	Object.assign( server, { meta_keys: [ 'level' ] } );
	settings.left_out_types = [ 'page' ];
	const saved = click( 'save' );
	settings.weights = { title: 5, 'meta:colour': 8 };
	saving.answer( {} );
	await saved;

	assert.deepEqual( settings.weights, { title: 5, 'meta:level': 1, 'meta:colour': 8 } );
	await click( 'save' );
	assert.deepEqual( sent[ 1 ], { weights: { 'meta:colour': 8 }, meta_keys: [ 'level', 'colour' ] } );
} );

for ( const [ name, button, expected ] of [
	[ 'what somebody else has set for a plugin that is newer than this page can’t keep the bar open', 'discard', undefined ],
	[ 'what somebody else has left out of a plugin that is newer than this page stays', 'save', { weights: { title: 7 }, left_out_types: [ 'page', 'recipe' ] } ],
] ) {
	test( name, async ( { mock } ) => {
		mock.timers.enable( { apis: [ 'setTimeout' ] } );
		const saving = later();
		const { settings, server, sent, click } = openPage( () => saving.promise );

		// There is no checkbox for it here, and no slider for its field, which is called like a custom field.
		server.left_out_types = [ 'recipe' ];
		server.weights.colour = 3;
		settings.synonyms = [ [ 'sofa', 'couch' ] ];
		const saved = click( 'save' );
		settings.left_out_types = [ 'page' ];
		settings.weights = { title: 7, 'meta:colour': 2 };
		saving.answer( {} );
		await saved;

		await click( button );
		await click( 'save' );
		assert.deepEqual( sent[ 1 ], expected );
	} );
}

test( 'there is nothing to undo when somebody else has saved the same meanwhile', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const saving = later();
	const { settings, server, click } = openPage( () => saving.promise );
	const looked = [];
	const { querySelector } = page;
	page.querySelector = ( selector ) => looked.push( selector ) && querySelector( selector );

	server.weights.title = 8;
	settings.left_out_types = [ 'page' ];
	const saved = click( 'save' );
	settings.weights = { title: 8, 'meta:colour': 2 };
	saving.answer( {} );
	await saved;
	click( 'undo' );

	// A browser would stop at a place that isn’t there.
	assert.equal( looked.includes( undefined ), false );
	assert.deepEqual( settings.weights, { title: 8, 'meta:colour': 2 } );
} );

test( 'when nobody else has changed anything, nothing is written to the page, and Undo still works', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const { settings, written, learned, click } = openPage();

	settings.weights = { 'meta:colour': 2, title: 2 };
	await click( 'save' );
	assert.deepEqual( written, [] );
	assert.deepEqual( learned, [] );
} );

test( 'nothing can be discarded while it is being saved, because visitors get it anyway', async ( { mock } ) => {
	// Messages go away after some time.
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const saving = later();
	const { settings, sent, written, click } = openPage( () => saving.promise );

	settings.weights = { title: 2, 'meta:colour': 2 };
	const saved = click( 'save' );
	click( 'discard' );
	assert.deepEqual( written, [] );

	saving.answer( {} );
	await saved;

	// It is about what is saved now from then on.
	settings.weights = { title: 7, 'meta:colour': 2 };
	click( 'discard' );
	assert.deepEqual( written, [ { title: 2, 'meta:colour': 2 } ] );
	assert.equal( sent.length, 1 );
} );

test( 'the keyboard stays at the button while it is being saved, and when that fails, what somebody has set stays as well', async () => {
	const saving = later();
	const { settings, written, click } = openPage( () => saving.promise.then( () => Promise.reject( new Error( 'Too busy' ) ) ) );
	const buttons = [ 'save', 'discard' ].map( ( name ) => page.querySelector( `[data-${ name }]` ) );
	const waiting = {};
	// A browser takes the focus away from a button that is disabled.
	buttons.forEach( ( button, i ) => Object.defineProperty( button, 'disabled', { get: () => false, set: ( is ) => assert.equal( is, false ) } ) && ( button.setAttribute = ( name, value ) => ( waiting[ i ] = value ) ) );

	settings.weights = { title: 2 };
	const saved = click( 'save' );
	assert.deepEqual( waiting, { 0: true, 1: true } );
	saving.answer();
	await saved;
	assert.deepEqual( waiting, { 0: false, 1: false } );
	assert.deepEqual( written, [] );
	assert.deepEqual( settings.weights, { title: 2 } );
} );

test( 'who is at a button that goes away is at the one for saving then', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );

	for ( const name of [ 'discard', 'undo' ] ) {
		page = makeElement();
		const { settings, click } = openPage();
		const saveButton = page.querySelector( '[data-save]' );
		const button = page.querySelector( `[data-${ name }]` );
		let hasFocus = false;

		saveButton.focus = () => ( hasFocus = true );
		settings.weights = { title: 2, 'meta:colour': 2 };
		button.hidden = false;
		// As soon as it is hidden, some browsers say that it doesn’t have the focus.
		Object.defineProperty( document, 'activeElement', { configurable: true, get: () => button.hidden ? null : button } );
		await click( 'save' );
		assert.equal( hasFocus, true, name );
	}
} );

test( 'a custom field that somebody has removed counts nothing in the preview, although the index still has it', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const { settings, sent, tried, click } = openPage();

	assert.deepEqual( tried().weights, { title: 5, 'meta:colour': 2 } );
	Object.assign( settings, { weights: { title: 5 }, meta_keys: [] } );
	assert.deepEqual( tried().weights, { title: 5, 'meta:colour': 0 } );

	await click( 'save' );
	assert.deepEqual( sent[ 0 ], { weights: {}, meta_keys: [] } );
} );

test( 'how words are marked is named in the bar, can be undone, and is nothing that the preview asks the site for', async ( { mock } ) => {
	mock.timers.enable( { apis: [ 'setTimeout' ] } );
	const shown = [];
	globalThis.ikesFastSiteSearch.text.say = ( element, text ) => shown.push( text );
	let press;
	document.addEventListener = ( type, listener ) => ( type === 'pointerdown' && ( press = listener ) );
	const { settings, previewed, mark, click } = openPage();

	press();
	mark( { color: '#ffcf5c' } );
	assert.ok( shown.includes( 'Marked words changed' ) );
	assert.equal( page.querySelector( '[data-bar]' ).inert, false );

	const looked = [];
	const { querySelector } = page;
	page.querySelector = ( selector ) => looked.push( selector ) && querySelector( selector );
	click( 'undo' );
	assert.deepEqual( settings.marks, MARKS );
	// Nobody should undo something without seeing it.
	assert.ok( looked.includes( '[data-marks]' ) );
	previewed.length = 0;
	mark( { on: false } );
	assert.deepEqual( previewed, [] );
	click( 'discard' );
	assert.deepEqual( settings.marks, MARKS );
} );

for ( const [ name, change, index, isAtOnce ] of [
	[ 'weights count at once', { weights: { title: 2, 'meta:colour': 2 } }, {}, true ],
	[ 'weights, synonyms and rules also count at once while a new index is built', { weights: { title: 2, 'meta:colour': 2 }, synonyms: [ [ 'sofa', 'couch' ] ], rules: [] }, { stage: 'reading' }, true ],
	[ 'rules count at once while another choice waits for a new index', { rules: [] }, { stage: 'reading', outdated: true }, true ],
	[ 'a new field needs a new index', { meta_keys: [ 'level' ], weights: { title: 5, 'meta:level': 1 } }, { stage: 'reading', outdated: true }, false ],
	[ 'a kind of content needs a new index, also when that can’t be started yet', { left_out_types: [ 'page' ] }, { outdated: true }, false ],
	[ 'a choice that the index has already counts at once', { left_out_types: [ 'page' ] }, { stage: 'reading' }, true ],
	[ 'another weight of a custom field counts at once, also while another field waits for a new index', { weights: { title: 5, 'meta:colour': 9 } }, { stage: 'reading', outdated: true }, true ],
	[ 'without an index, WordPress answers until there is one', { weights: { title: 2, 'meta:colour': 2 } }, { searchable: false, stage: 'reading' }, false ],
] ) {
	test( `says when visitors get what was saved: ${ name }`, async ( { mock } ) => {
		mock.timers.enable( { apis: [ 'setTimeout' ] } );
		const shown = [];
		globalThis.ikesFastSiteSearch.text.say = ( element, text ) => shown.push( text );
		const { settings, click } = openPage( () => index );

		Object.assign( settings, change );
		await click( 'save' );
		assert.deepEqual( shown.filter( ( text ) => /^Saved\. /.test( text ) ), [ isAtOnce ? 'Saved. Visitors get these results from now on.' : 'Saved. Visitors get these results as soon as the new index is ready.' ] );
	} );
}
