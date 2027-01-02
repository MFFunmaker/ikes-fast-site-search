/**
 * The settings page: brings its parts together, keeps what was there before each change, and saves.
 *
 * The controls on the page are the only place where the settings are kept.
 */
( function ( app ) {
	const { __, sprintf } = wp.i18n;
	const { reveal } = app.motion;
	const { say, comma, setWaiting } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const { start } = app;

	if ( ! page || ! start ) {
		return;
	}

	const find = ( selector, within = page ) => within.querySelector( selector );
	const ask = ( path, options ) => wp.apiFetch( { path: `/ikes-fast-site-search/v1/${ path }`, ...options } );
	const pause = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );
	const isSame = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

	/* The parts. They only talk to one another through here. */

	let preview = null;
	const tabs = app.tabs();
	const form = find( '[data-settings]' );
	const typesList = find( '[data-types]' );
	const typeInputs = () => [ ...typesList.querySelectorAll( 'input' ) ];
	const checkTypes = () => {
		const hasOne = typeInputs().some( ( input ) => input.checked );

		reveal( find( '[data-types-error]' ), hasOne ? '' : __( 'Choose at least one, or nobody finds anything.', 'ikes-fast-site-search' ) );

		return hasOne ? null : find( 'input', typesList );
	};

	const fields = app.fields( { changed: () => changed(), highlight: ( name ) => preview?.highlight( name ) } );
	const words = app.words( { ask, start, changed: () => changed() } );
	const rules = app.rules( { ask, start, changed: () => changed() } );
	const status = app.status( {
		ask,
		start,
		isReady: () => {
			preview?.startOver();
			words.refresh();
			marks.startOver();
		},
	} );
	const marks = app.marks( {
		start,
		isReady: () => status.now().searchable,
		changed: () => {
			record();
			drawBar();
		},
	} );

	const read = () => ( {
		weights: fields.read(),
		synonyms: words.read(),
		left_out_types: typeInputs().filter( ( input ) => ! input.checked ).map( ( input ) => input.value ),
		meta_keys: fields.custom(),
		rules: rules.read(),
		marks: marks.read(),
	} );

	app.picker( {
		ask,
		has: ( name ) => fields.has( `meta:${ name }` ),
		choose: ( name, label ) => {
			if ( fields.has( `meta:${ name }` ) ) {
				fields.show( `meta:${ name }` );
			} else {
				fields.add( `meta:${ name }`, label );
			}
		},
	} );

	/* What was there before */

	const labels = Object.assign( Object.create( null ), fields.labels() );
	const past = [ read() ];
	let at = 0;
	let saved = past[ 0 ];
	// Dragging a slider or holding a key down is one change, however many steps it has.
	let gesture = 0;
	let recorded = 0;
	let lastKey = {};

	document.addEventListener( 'pointerdown', () => gesture++, true );
	document.addEventListener( 'keydown', ( { target, timeStamp } ) => {
		if ( target !== lastKey.target || timeStamp - lastKey.timeStamp > 1000 ) {
			gesture++;
		}

		lastKey = { target, timeStamp };
	}, true );

	const record = () => {
		const now = read();

		Object.assign( labels, fields.labels() );

		if ( isSame( now, past[ at ] ) ) {
			return;
		}

		if ( gesture !== recorded ) {
			at++;
		}

		past.splice( at, Infinity, now );
		recorded = gesture;

		// There and back again is no change.
		if ( at > 0 && isSame( now, past[ at - 1 ] ) ) {
			past.pop();
			at--;
			recorded = 0;
		}
	};

	const write = ( settings ) => {
		fields.write( settings.weights, settings.meta_keys, labels );
		words.write( settings.synonyms );
		typeInputs().forEach( ( input ) => ( input.checked = ! settings.left_out_types.includes( input.value ) ) );
		rules.write( settings.rules );
		marks.write( settings.marks );
		reveal( find( '[data-types-error]' ), '' );
	};

	/** Where each of the settings is on the page. */
	const places = { weights: '[data-fields]', meta_keys: '[data-fields]', synonyms: '[data-synonyms]', left_out_types: '[data-types]', rules: '[data-rules]', marks: '[data-marks]' };

	const goTo = ( place ) => {
		if ( past[ place ] ) {
			// Nobody should undo something without seeing it.
			tabs.open( find( places[ Object.keys( places ).find( ( name ) => ! isSame( past[ place ][ name ], past[ at ][ name ] ) ) ] ) );
			at = place;
			recorded = 0;
			write( past[ at ] );
			drawBar();
			preview.update();
		}
	};

	/* What is not saved */

	const bar = find( '[data-bar]' );
	const saveButton = find( '[data-save]' );
	const undoButton = find( '[data-undo]' );
	const discardButton = find( '[data-discard]' );
	const isMac = /mac|iphone|ipad/i.test( navigator.userAgentData?.platform ?? navigator.userAgent );

	// What the bar is for just now: "changed", "saving", "saved" or "discarded". Null when it isn't there.
	let mode = null;
	let lastControl = null;

	const sorted = ( items ) => [ ...items ].sort();
	const normalized = ( settings ) => ( {
		...settings,
		weights: sorted( Object.entries( settings.weights ) ),
		left_out_types: sorted( settings.left_out_types ),
		meta_keys: sorted( settings.meta_keys ),
		rules: sorted( settings.rules ),
	} );
	/** The names of those settings that are not as they are saved. */
	const changedIn = ( settings ) => {
		const [ now, before ] = [ settings, saved ].map( normalized );

		return Object.keys( now ).filter( ( name ) => ! isSame( now[ name ], before[ name ] ) );
	};
	const isChanged = () => changedIn( read() ).length > 0;
	const needsIndex = ( settings ) => changedIn( settings ).some( ( name ) => [ 'left_out_types', 'meta_keys' ].includes( name ) );
	const movedIn = ( { weights } ) => Object.entries( weights ).filter( ( [ name, weight ] ) => weight !== saved.weights[ name ] );

	/** What is different, in a few words each. */
	const changesIn = ( now ) => {
		const amount = ( weight ) => weight === 0 ? find( '.fss-value' ).dataset.off : String( weight );
		const typeLabel = ( input ) => find( '.fss-label', input.closest( 'label' ) ).textContent;

		return [
			...Object.entries( now.weights ).filter( ( [ name, weight ] ) => weight !== saved.weights[ name ] ).map( ( [ name, weight ] ) => Object.hasOwn( saved.weights, name )
				/* translators: 1: name of a field, 2: its value before, 3: its value now */
				? sprintf( __( '%1$s %2$s → %3$s', 'ikes-fast-site-search' ), labels[ name ], amount( saved.weights[ name ] ), amount( weight ) )
				/* translators: %s: name of a custom field */
				: sprintf( __( '%s added', 'ikes-fast-site-search' ), labels[ name ] ) ),
			/* translators: %s: name of a custom field */
			...Object.keys( saved.weights ).filter( ( name ) => ! Object.hasOwn( now.weights, name ) ).map( ( name ) => sprintf( __( '%s removed', 'ikes-fast-site-search' ), labels[ name ] ) ),
			...( isSame( now.synonyms, saved.synonyms ) ? [] : [ __( 'Synonyms changed', 'ikes-fast-site-search' ) ] ),
			...typeInputs().filter( ( input ) => input.checked === saved.left_out_types.includes( input.value ) ).map( ( input ) => input.checked
				/* translators: %s: a kind of content, such as "Products" */
				? sprintf( __( '%s are found', 'ikes-fast-site-search' ), typeLabel( input ) )
				/* translators: %s: a kind of content, such as "Products" */
				: sprintf( __( '%s are left out', 'ikes-fast-site-search' ), typeLabel( input ) ) ),
			...( changedIn( now ).includes( 'rules' ) ? [ __( 'What is left out changed', 'ikes-fast-site-search' ) ] : [] ),
			...( changedIn( now ).includes( 'marks' ) ? [ __( 'Marked words changed', 'ikes-fast-site-search' ) ] : [] ),
		].join( comma );
	};

	const setMode = ( to, text = '', more = '' ) => {
		mode = to;
		bar.dataset.mode = to ?? bar.dataset.mode ?? '';
		bar.inert = ! to;
		// Once a button is hidden, not every browser can tell any more.
		const focused = document.activeElement;
		[ discardButton, saveButton ].forEach( ( button ) => setWaiting( button, to === 'saving' ) );
		undoButton.hidden = at === 0 || to === 'saving' || to === 'saved';
		discardButton.hidden = saveButton.hidden = to === 'discarded';
		discardButton.hidden ||= to === 'saved';

		// A button that goes away takes the keyboard with it.
		if ( [ undoButton, discardButton ].some( ( button ) => button.hidden && button === focused ) ) {
			saveButton.focus( { preventScroll: true } );
		}

		if ( to ) {
			say( find( '[data-bar-text]' ), text );
			say( find( '[data-bar-more]' ), more );
			find( '[data-bar-more]' ).title = more;
			say( find( '[data-save-text]' ), { saving: __( 'Saving…', 'ikes-fast-site-search' ), saved: __( 'Saved', 'ikes-fast-site-search' ) }[ to ] ?? __( 'Save changes', 'ikes-fast-site-search' ) );
		}
	};

	const drawBar = () => {
		if ( mode === 'saving' ) {
			return;
		}

		if ( isChanged() ) {
			const now = read();

			setMode( 'changed', needsIndex( now ) ? __( 'Not saved yet. Saving also rebuilds the index.', 'ikes-fast-site-search' ) : __( 'Not saved yet.', 'ikes-fast-site-search' ), changesIn( now ) );
		} else {
			leaveBar();
			setMode( null );
		}
	};

	/** The bar goes away, and the keyboard shouldn't be left with nothing. What was used last can be on another tab by now. */
	const leaveBar = () => {
		if ( bar.contains( document.activeElement ) ) {
			( lastControl?.getClientRects().length ? lastControl : find( '[data-tab][aria-current]' ) ).focus( { preventScroll: true } );
		}
	};

	/** Lets a message stay for some time. If there is something to do in it, it waits while somebody is at it or away. */
	const letStay = async ( ms, its ) => {
		for ( let left = ms; left > 0 && mode === its; ) {
			await pause( 100 );
			left -= its === 'discarded' && ( document.hidden || bar.matches( ':hover' ) || bar.querySelector( ':focus-visible' ) ) ? 0 : 100;
		}

		if ( mode === its ) {
			mode = null;
			drawBar();
		}
	};

	const changed = () => {
		record();
		drawBar();
		preview.update();
	};

	const goToWrong = ( control ) => {
		if ( control ) {
			tabs.open( control );
			control.focus();
		}
	};

	// Kinds of content that somebody else has left out, and that are newer than the checkboxes here.
	let unknownTypes = [];

	/** Only what was changed here, because somebody else may have changed the rest since this page was opened. */
	const changesOf = ( settings ) => {
		const changes = Object.fromEntries( changedIn( settings ).map( ( name ) => [ name, settings[ name ] ] ) );

		if ( changes.weights ) {
			changes.weights = Object.fromEntries( movedIn( settings ) );
		}

		if ( changes.left_out_types ) {
			changes.left_out_types = [ ...changes.left_out_types, ...unknownTypes ];
		}

		return changes;
	};

	/**
	 * After this, the page knows what is saved and shows what others have changed, but for what was changed here since.
	 *
	 * @param {Object} settings What was on this page when it was saved.
	 * @param {Object} answer   What is saved now, and what the fields are called.
	 */
	const catchUp = async ( settings, { labels: names, ...theirs } ) => {
		saved = settings;
		// What has no slider or checkbox here gets one the next time that the page is opened.
		theirs.weights = Object.fromEntries( Object.entries( theirs.weights ).filter( ( [ name ] ) => Object.hasOwn( settings.weights, name ) || theirs.meta_keys.some( ( key ) => name === `meta:${ key }` ) ) );
		const isKnown = ( type ) => typeInputs().some( ( input ) => input.value === type );
		unknownTypes = theirs.left_out_types.filter( ( type ) => ! isKnown( type ) );
		theirs.left_out_types = theirs.left_out_types.filter( isKnown );

		if ( ! changedIn( theirs ).length ) {
			return;
		}

		await rules.learn( theirs.rules );

		const now = read();
		const newer = changedIn( now );
		const moved = movedIn( now );
		// Who moves a field wants it, also when somebody else has just removed it.
		const wanted = now.meta_keys.filter( ( key ) => ! theirs.meta_keys.includes( key ) && moved.some( ( [ name ] ) => name === `meta:${ key }` ) );

		if ( wanted.length && ! newer.includes( 'meta_keys' ) ) {
			newer.push( 'meta_keys' );
			now.meta_keys = [ ...theirs.meta_keys, ...wanted ];
		}

		const only = ( its ) => Object.fromEntries( newer.map( ( name ) => [ name, its[ name ] ] ) );

		Object.assign( labels, names );
		write( { ...theirs, ...only( now ), weights: { ...theirs.weights, ...Object.fromEntries( moved ) } } );
		saved = { ...read(), ...only( theirs ) };
		// Undo would take away what they have done.
		past.splice( 0, Infinity, saved, ...( isChanged() ? [ read() ] : [] ) );
		at = past.length - 1;
		recorded = 0;
	};

	const save = async () => {
		if ( mode === 'saving' ) {
			return;
		}

		words.finish();

		if ( ! isChanged() ) {
			if ( words.isTyping() ) {
				goToWrong( words.check() );
			}

			return;
		}

		const wrong = [ fields.check(), words.check(), checkTypes() ].find( Boolean );

		if ( wrong ) {
			goToWrong( wrong );
			return;
		}

		const settings = read();
		// Everything else counts at once.
		const isAboutIndex = needsIndex( settings );

		setMode( 'saving', __( 'Saving…', 'ikes-fast-site-search' ), changesIn( settings ) );

		try {
			const { saved: theirs, ...now } = await ask( 'settings', { method: 'POST', data: changesOf( settings ) } );

			await catchUp( settings, theirs );
			status.draw( now );
			preview.startOver();
			status.follow();

			if ( isChanged() ) {
				// Somebody went on in the meantime.
				mode = null;
				drawBar();
				return;
			}

			if ( ! now.searchable || ( now.outdated && isAboutIndex ) ) {
				setMode( 'saved', __( 'Saved. Visitors get these results as soon as the new index is ready.', 'ikes-fast-site-search' ) );
				letStay( 3000, 'saved' );
			} else {
				setMode( 'saved', __( 'Saved. Visitors get these results from now on.', 'ikes-fast-site-search' ) );
				letStay( 1400, 'saved' );
			}
		} catch ( error ) {
			mode = null;
			drawBar();
			/* translators: %s: reason */
			const failure = sprintf( __( 'Not saved. %s', 'ikes-fast-site-search' ), error.message );

			if ( ! mode ) {
				setMode( 'changed', failure );
			} else {
				say( find( '[data-bar-text]' ), failure );
			}

			if ( error.data?.words ) {
				goToWrong( words.check( error.data.words ) );
			}
		}
	};

	const discard = () => {
		if ( mode === 'saving' ) {
			return;
		}

		gesture++;
		words.forget();
		write( saved );
		record();
		leaveBar();
		/* translators: %s: keys, such as "Ctrl+Z" */
		setMode( 'discarded', __( 'Discarded.', 'ikes-fast-site-search' ), sprintf( __( '%s brings it back.', 'ikes-fast-site-search' ), isMac ? '⌘Z' : 'Ctrl+Z' ) );
		letStay( 6000, 'discarded' );
		preview.update();
	};

	/* What people do */

	form.addEventListener( 'focusin', ( event ) => {
		if ( ! bar.contains( event.target ) ) {
			lastControl = event.target;
		}
	} );
	typesList.addEventListener( 'change', () => {
		checkTypes();
		changed();
	} );
	// Enter in one of the fields doesn't change the site for visitors.
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );
	saveButton.addEventListener( 'click', save );
	discardButton.addEventListener( 'click', discard );
	undoButton.addEventListener( 'click', () => goTo( at - 1 ) );

	document.addEventListener( 'keydown', ( event ) => {
		if ( ! ( event.metaKey || event.ctrlKey ) || event.altKey ) {
			return;
		}

		const key = event.key.toLowerCase();
		// Text fields undo what is typed in them by themselves.
		const isText = event.target.matches( 'input:is([type="text"], [type="search"]), textarea, [contenteditable]' );

		if ( key === 's' ) {
			event.preventDefault();
			save();
		} else if ( ( key === 'z' || key === 'y' ) && ! isText && mode !== 'saving' ) {
			event.preventDefault();
			goTo( at + ( key === 'y' || event.shiftKey ? 1 : -1 ) );
		}
	} );

	window.addEventListener( 'beforeunload', ( event ) => {
		if ( isChanged() || words.isTyping() ) {
			event.preventDefault();
		}
	} );

	/** The index has a field until there is a new one, so without one that was removed, the preview has to hear that it counts nothing. */
	const readToTry = () => {
		const settings = read();

		return { ...settings, weights: { ...Object.fromEntries( Object.keys( labels ).map( ( name ) => [ name, 0 ] ) ), ...settings.weights } };
	};

	status.draw( status.now() );
	preview = app.preview( { read: readToTry, ask, start, isReady: () => status.now().searchable, fields: fields.names, labelOf: ( name ) => labels[ name ], showFieldsOf: fields.showOnly } );
	setMode( null );
	status.follow();

	// So that the keyboard never gets to something that is under the bar
	new ResizeObserver( () => document.documentElement.style.setProperty( '--fss-bar', `${ bar.offsetHeight }px` ) ).observe( bar );
}( window.ikesFastSiteSearch ??= {} ) );
