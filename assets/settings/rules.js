/**
 * What is left out of the search: a line for each rule, and the sentence that makes a new one.
 *
 * A rule is a short text, such as "term:12" for a category. The server says what that is called and how many posts it leaves out.
 */
( function ( app ) {
	const { __, _n, sprintf } = wp.i18n;
	const { open, close, toggle, isLeaving } = app.motion;
	const { say, comma, number, safeUrl } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector, within = page ) => within.querySelector( selector );

	/**
	 * @param {Object}   options
	 * @param {Function} options.ask     Asks the server.
	 * @param {Object}   options.start   What the page came with.
	 * @param {Function} options.changed Is called after each change.
	 */
	app.rules = ( { ask, start, changed } ) => {
		const list = find( '[data-rules]' );
		const single = find( '[data-single]', list );
		// What the server has said about rules, and what it is asked just now
		const known = new Map( start.rules.map( ( rule ) => [ rule.rule, rule ] ) );
		const asked = new Map();
		const allLines = () => [ ...list.querySelectorAll( '[data-rule]' ) ];
		const lines = () => allLines().filter( ( line ) => ! isLeaving( line ) );
		const read = () => lines().map( ( line ) => line.dataset.rule );

		const learn = async ( rule ) => {
			if ( ! known.has( rule ) ) {
				// Once, however often somebody comes back to it. Of two answers the older one could be the last.
				asked.has( rule ) || asked.set( rule, ask( `left-out?rule=${ encodeURIComponent( rule ) }` ).finally( () => asked.delete( rule ) ) );
				known.set( rule, await asked.get( rule ) );
			}

			return known.get( rule );
		};

		/* The lines */

		const makeLine = ( rule ) => {
			const line = find( '[data-rule-template]' ).content.firstElementChild.cloneNode( true );
			/* translators: %s: a rule in the database, such as "term:12" */
			const { label, posts } = known.get( rule ) ?? { label: sprintf( __( 'Somebody else has added this (%s). Reload the page to see its name.', 'ikes-fast-site-search' ), rule ) };

			line.dataset.rule = rule;
			find( '.fss-label', line ).textContent = label;
			find( '.fss-count', line ).textContent = posts === undefined ? '' : number.format( posts );
			/* translators: %s: a rule, such as "Everything in Reports" */
			find( '[data-remove-rule]', line ).setAttribute( 'aria-label', sprintf( __( 'Don’t leave out any more: %s', 'ikes-fast-site-search' ), label ) );

			return line;
		};

		/** Changes only the lines that are different. One that is just leaving comes back. */
		const write = ( rules ) => {
			lines().filter( ( line ) => ! rules.includes( line.dataset.rule ) ).forEach( ( line ) => close( line ) );
			rules.forEach( ( rule, i ) => {
				const line = allLines().find( ( its ) => its.dataset.rule === rule ) ?? makeLine( rule );
				const isNew = ! line.isConnected || isLeaving( line );

				if ( isNew || lines()[ i ] !== line ) {
					( lines()[ i ] ?? single ).before( line );
				}

				isNew && open( line );
			} );
			describe();
		};

		list.addEventListener( 'click', ( event ) => {
			const line = event.target.closest( '[data-remove-rule]' )?.closest( '[data-rule]' );

			if ( line ) {
				const at = lines().indexOf( line );
				const near = lines()[ at + 1 ] ?? lines()[ at - 1 ];

				close( line );
				( near ? find( '[data-remove-rule]', near ) : adding.hidden ? about : adding ).focus( { preventScroll: true } );
				describe();
				changed();
			}
		} );

		/* Those that were left out one by one */

		find( '[data-show-single]', single )?.addEventListener( 'click', async ( { currentTarget: button } ) => {
			const names = document.createElement( 'span' );

			names.className = 'fss-more';
			button.disabled = true;

			try {
				const { items, total } = await ask( 'left-out/single' );
				const links = items.map( ( { title, url } ) => {
					const href = safeUrl( url );
					const link = document.createElement( href ? 'a' : 'span' );

					link.textContent = title;
					if ( href ) {
						link.href = href;
					}

					return link;
				} );

				names.append( ...links.flatMap( ( link, i ) => i ? [ comma, link ] : [ link ] ) );

				if ( total > items.length ) {
					/* translators: %s: number of posts, after a list of other ones */
					names.append( ' ', sprintf( __( 'and %s more', 'ikes-fast-site-search' ), number.format( total - items.length ) ) );
				}

				// Somebody may have changed some since the page was loaded.
				find( '.fss-count', single ).textContent = number.format( total );
				total || names.append( __( 'To leave out just one, edit it and tick “Leave this out of the search”.', 'ikes-fast-site-search' ) );
			} catch ( error ) {
				names.textContent = error.message;
			}

			// The button has lost the focus by now, because it is disabled. But somebody may also have gone on to something else.
			const isWaiting = [ button, document.body, null ].includes( document.activeElement );

			names.tabIndex = -1;
			button.replaceWith( names );
			isWaiting && ( names.querySelector( 'a' ) ?? names ).focus( { preventScroll: true } );
		} );

		/* The sentence */

		const builder = find( '#fss-builder' );
		const adding = find( '[data-add-rule]' );
		const about = find( '[data-about]', builder );
		const would = find( '[data-would]', builder );
		const taking = find( '[data-take-rule]', builder );
		const partOf = ( kind, name ) => find( `[data-for="${ kind }"][data-${ name }]`, builder );
		// The lists that have been asked for, each with what there is to say when nothing is in it, once that is known
		const lists = new Map();

		/** The rule that it makes now. Empty as long as nothing can be chosen, also while another list is on its way. */
		const chosen = () => {
			if ( about.value === 'age' ) {
				return `older:${ partOf( 'age', 'years' ).value }:${ partOf( 'age', 'type' ).value }`;
			}

			const choices = partOf( about.value, 'choices' );

			return choices.disabled ? '' : choices.value;
		};

		/** Says what the rule would do. Only then can it be taken, so nothing is left to wait for, and Cancel cancels. */
		const describe = async () => {
			if ( ! adding.hidden ) {
				return;
			}

			const rule = chosen();
			const isThere = read().includes( rule );
			const why = isThere ? __( 'This is left out already.', 'ikes-fast-site-search' ) : lists.get( about.value )?.why;

			taking.disabled = isThere || ! known.has( rule );
			would.toggleAttribute( 'data-old', ! why && ! known.has( rule ) );
			why && say( would, why );

			if ( isThere || ! rule ) {
				return;
			}

			const text = await learn( rule ).then(
				/* translators: %s: number of posts, pages and so on */
				( { posts } ) => sprintf( _n( 'Leaves out %s item.', 'Leaves out %s items.', posts, 'ikes-fast-site-search' ), number.format( posts ) ),
				( error ) => error.message
			);

			// Somebody may have gone on in the meantime.
			if ( chosen() === rule && ! read().includes( rule ) ) {
				taking.disabled = ! known.has( rule );
				would.removeAttribute( 'data-old' );
				say( would, text );
			}
		};

		const makeOption = ( { rule, label } ) => new Option( label, rule );

		const makeGroup = ( { label, choices } ) => {
			const group = document.createElement( 'optgroup' );

			group.label = label;
			group.append( ...choices.map( makeOption ) );

			return group;
		};

		/** Gets what there is to choose. If that is too much for one list, a part of the name is asked for as well. */
		const load = async ( kind, wait = 0 ) => {
			const select = partOf( kind, 'choices' );
			const list = {};
			let groups = [];

			lists.set( kind, list );
			select.disabled = true;
			select.options.length || select.append( new Option( __( 'Loading…', 'ikes-fast-site-search' ), '' ) );

			wait && await new Promise( ( done ) => setTimeout( done, wait ) );

			// Somebody may have typed more in the meantime, here and below.
			if ( lists.get( kind ) !== list ) {
				return;
			}

			try {
				const answer = await ask( `left-out/choices?about=${ kind }&search=${ encodeURIComponent( partOf( kind, 'narrow' ).value.trim() ) }` );

				groups = answer.groups;
				list.why = groups.length ? '' : __( 'None found', 'ikes-fast-site-search' );

				if ( answer.has_more ) {
					partOf( kind, 'narrow' ).dataset.narrow = 'needed';
				}
			} catch ( error ) {
				list.why = error.message;
				list.hasFailed = true;
			}

			if ( lists.get( kind ) === list ) {
				select.replaceChildren( ...( groups.length > 1 ? groups.map( makeGroup ) : groups.flatMap( ( { choices } ) => choices.map( makeOption ) ) ) );
				select.disabled = false;
				draw();
			}
		};

		/** Shows the part of the sentence that belongs to what it is about. */
		const draw = () => {
			if ( about.value !== 'age' && ! lists.has( about.value ) ) {
				load( about.value );
			}

			builder.querySelectorAll( '[data-for]' ).forEach( ( control ) => {
				control.hidden = control.dataset.for !== about.value || control.dataset.narrow === '' || control.options?.length === 0;
			} );

			describe();
		};

		const show = ( isOpen ) => {
			adding.hidden = isOpen;
			adding.setAttribute( 'aria-expanded', isOpen );
			toggle( builder, isOpen, { isSought: isOpen } );
			( isOpen ? about : adding ).focus( { preventScroll: true } );

			if ( isOpen ) {
				// What has failed is asked for again.
				lists.forEach( ( { hasFailed }, kind ) => hasFailed && lists.delete( kind ) );
				draw();
			}
		};

		builder.addEventListener( 'change', ( { target } ) => target.matches( 'select' ) && draw() );
		builder.addEventListener( 'input', ( { target } ) => {
			if ( target.matches( '[data-narrow]' ) ) {
				load( target.dataset.for, 200 );
				describe();
			}
		} );
		adding.addEventListener( 'click', () => show( true ) );
		find( '[data-cancel-rule]', builder ).addEventListener( 'click', () => show( false ) );
		taking.addEventListener( 'click', () => {
			const rules = [ ...read(), chosen() ];

			show( false );
			write( rules );
			changed();
		} );

		return {
			read,
			write,

			/** Gets the names of rules, as far as the server gives them. */
			learn: ( rules ) => Promise.allSettled( rules.map( learn ) ),
		};
	};
}( window.ikesFastSiteSearch ??= {} ) );
