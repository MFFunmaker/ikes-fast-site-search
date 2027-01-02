/**
 * Marked words: how they look, which results show the passage with them, and the site's own page of results beside that.
 *
 * The page is in a frame. Each change is drawn into it at once, and only another choice of passages asks the site for it again.
 * It is there to be looked at: nothing in it can be clicked, sent or reached with the keyboard.
 */
( function ( app ) {
	const { __, sprintf } = wp.i18n;
	const { toggle } = app.motion;
	const { say, show, tenths } = app.text;
	const { SEEN, measure, stronger, textOn } = app.colors;

	const MARK = 'mark.ikes-fast-site-search-mark';
	/** So many words are tried until one is in the texts of the results. */
	const TRIES = 3;
	/** And so many milliseconds the site has to answer. */
	const PATIENCE = 20000;

	/**
	 * @param {Object}   options
	 * @param {Object}   options.start   What the page came with.
	 * @param {Function} options.isReady Whether there is an index that can find something.
	 * @param {Function} options.changed Is called after each change.
	 */
	app.marks = ( { start, isReady, changed } ) => {
		const section = document.querySelector( '#ikes-fast-site-search [data-marks]' );
		const find = ( selector ) => section.querySelector( selector );
		const all = ( selector ) => [ ...section.querySelectorAll( selector ) ];

		/* The choices */

		const isOn = find( '[data-marks-on]' );
		const own = find( '[data-own-color]' );
		const looks = all( '[name="fss-marks-look"]' );
		const colors = all( '[name="fss-marks-color"]' );
		const passages = all( '[name="fss-marks-passage"]' );
		const chosen = ( inputs ) => inputs.find( ( input ) => input.checked ).value;
		const choose = ( inputs, value ) => inputs.forEach( ( input ) => ( input.checked = input.value === value ) );

		/** What a swatch stands for. The same color is darker as a line, or nobody would see it. */
		const colorOf = ( { value, dataset }, look ) => value === 'own' ? own.value : ( look === 'line' ? dataset.line : dataset.color ) ?? value;

		const read = () => {
			const look = chosen( looks );

			return { on: isOn.checked, look, color: colorOf( colors.find( ( input ) => input.checked ), look ), passage: chosen( passages ) };
		};

		const write = ( marks ) => {
			isOn.checked = marks.on;
			choose( looks, marks.look );
			choose( passages, marks.passage );

			const known = colors.find( ( input ) => input.value !== 'own' && colorOf( input, marks.look ) === marks.color );

			if ( ! known ) {
				own.value = marks.color;
			}

			choose( colors, known?.value ?? 'own' );
			draw();
		};

		/* How the words look */

		const exampleStyle = document.createElement( 'style' );
		const status = find( '[data-contrast]' );
		const better = find( '[data-better]' );
		let said = '';

		const cssFor = ( { on, look, color } ) => {
			if ( ! on ) {
				return `${ MARK }{all:unset}`;
			}

			const { auto, own: its } = start.mark_styles[ look ];

			// What a theme lets fade would be measured halfway.
			return `${ color === 'auto' ? auto : its.replaceAll( '{color}', color ).replaceAll( '{text}', textOn( color ) ) }${ MARK }{transition:none!important}`;
		};

		/* translators: %s: how much contrast, such as "9.7" */
		const ratio = ( value ) => sprintf( __( '%s : 1', 'ikes-fast-site-search' ), tenths.format( Math.floor( value * 10 ) / 10 ) ).replaceAll( ' ', '\u00A0' );

		/** What was measured, in a few words. */
		const judged = ( { look, color }, { word, line, mark } ) => {
			const lines = [];
			const tell = ( isGood, text, more ) => lines.push( { isGood, text, more } );
			/* translators: %s: how much contrast, such as "4.5 : 1" */
			const asked = ( value ) => sprintf( __( 'WCAG AA asks for %s.', 'ikes-fast-site-search' ), value === 3 ? ratio( 3 ) : ratio( 4.5 ) );

			if ( word === null ) {
				tell( false, __( 'There is a picture behind your texts, so nobody can measure how well they can be read.', 'ikes-fast-site-search' ), '' );
			} else if ( word >= 4.5 ) {
				/* translators: %s: how much contrast, such as "9.7 : 1" */
				tell( true, sprintf( __( '%s, easy to read.', 'ikes-fast-site-search' ), ratio( word ) ), asked( 4.5 ) );
			} else {
				/* translators: %s: how much contrast, such as "3.1 : 1" */
				tell( false, sprintf( __( '%s, hard to read.', 'ikes-fast-site-search' ), ratio( word ) ), `${ look === 'color' ? '' : __( 'That is the color of your theme’s own text.', 'ikes-fast-site-search' ) } ${ asked( 4.5 ) }`.trim() );
			}

			if ( look === 'color' && mark !== null && mark < SEEN ) {
				tell( false, __( 'The color is hard to see on your page.', 'ikes-fast-site-search' ), __( 'The word is still bolder than the others.', 'ikes-fast-site-search' ) );
			} else if ( look === 'line' && color !== 'auto' && line !== null ) {
				tell( line >= 3, line >= 3
					/* translators: %s: how much contrast, such as "4.1 : 1" */
					? sprintf( __( 'The line has %s.', 'ikes-fast-site-search' ), ratio( line ) )
					/* translators: %s: how much contrast, such as "1.5 : 1" */
					: sprintf( __( 'The line only has %s, so it is hard to see.', 'ikes-fast-site-search' ), ratio( line ) ), asked( 3 ) );
			}

			return lines;
		};

		const tellContrast = ( marks, inPage ) => {
			const hasMarks = marks.on && inPage.length > 0;
			// Then the page has the colors that the owner has chosen for everything on this device, and not its own.
			const isForced = window.matchMedia( '(forced-colors: active)' ).matches;
			const measured = hasMarks && ! isForced ? measure( inPage ) : null;
			const lines = measured ? judged( marks, measured ) : [];

			if ( hasMarks && isForced ) {
				lines.push( { isGood: false, text: __( 'This device shows colors of its own, so those of your site can’t be measured here.', 'ikes-fast-site-search' ), more: '' } );
			}

			const isLine = marks.look === 'line';
			const seen = ( isLine ? measured?.line : measured?.mark ) ?? Infinity;
			// An automatic line has the color of the text, and there is nothing stronger than that.
			const isWeak = isLine ? seen < 3 && marks.color !== 'auto' : seen < SEEN && marks.look === 'color';
			const color = isWeak ? stronger( marks.color === 'auto' ? measured.color : marks.color, measured.grounds, isLine ) : null;

			better.hidden = ! color;
			better.value = color ?? '';
			better.style.setProperty( '--color', color );

			// Screen readers read it out, so it is only written when it says something else.
			if ( JSON.stringify( lines ) !== said ) {
				said = JSON.stringify( lines );
				status.replaceChildren( ...lines.map( ( { isGood, text, more } ) => {
					const line = document.createElement( 'p' );
					const first = document.createElement( 'strong' );

					line.dataset.good = isGood;
					first.textContent = text;
					line.append( first, ` ${ more }` );

					return line;
				} ) );
			}
		};

		const draw = () => {
			const marks = read();
			const isOwn = colors.at( -1 ).checked;

			toggle( find( '[data-marking]' ), marks.on );
			toggle( find( '[data-colors]' ), marks.look !== 'bold' );
			find( '[data-colors]' ).dataset.look = marks.look;
			own.hidden = ! isOwn;

			if ( ! isOwn && marks.color !== 'auto' ) {
				// Whoever wants another one starts from this.
				own.value = marks.color;
			}

			const inside = frame?.contentDocument;

			for ( const style of [ exampleStyle, inside?.getElementById( 'ikes-fast-site-search-marks' ) ] ) {
				if ( style ) {
					style.textContent = cssFor( marks );
				}
			}

			tellContrast( marks, inside ? [ ...inside.querySelectorAll( MARK ) ] : [] );
		};

		/* The page */

		const host = find( '[data-shown]' );
		const example = find( '[data-example]' );
		const isElsewhere = new URL( start.results_page.url ).origin !== window.location.origin;
		let words = start.searches.slice( 0, TRIES );
		let frame = null;
		let coming = null;
		let waiting;
		// The choice of passages that it was made for. Null when it has to come again.
		let shownFor = null;
		let hasFound = false;

		/** Puts a page in the frame, or an example where there is none that could show something. */
		const settle = ( page, note, isWhole = false ) => {
			clearTimeout( waiting );

			if ( frame !== page ) {
				frame?.remove();
			}

			if ( coming !== page ) {
				coming?.remove();
			}

			frame = page;
			coming = null;
			delete host.dataset.focused;
			example.hidden = Boolean( page );
			host.hidden = ! page;
			host.removeAttribute( 'aria-busy' );
			/* translators: %s: a word */
			say( find( '[data-shown-title]' ), page ? sprintf( __( 'Your own results for “%s”', 'ikes-fast-site-search' ), words[ 0 ] ) : __( 'An example', 'ikes-fast-site-search' ) );
			show( find( '[data-shown-note]' ), note );
			toggle( find( '[data-whole-texts]' ), isWhole );
			draw();
		};

		/** Not with scrollIntoView(), which would move the page around the frame as well. */
		const goToMark = () => {
			const view = frame?.contentWindow;
			// Some themes have each result twice, and hide one of them on a narrow screen.
			const first = frame && [ ...frame.contentDocument.querySelectorAll( MARK ) ].find( ( mark ) => mark.getClientRects().length );

			if ( first && ! view.scrollY ) {
				view.scrollTo( { top: first.getBoundingClientRect().top - 160, behavior: 'instant' } );
			}
		};

		const arrived = ( page ) => {
			const inside = page.contentDocument;

			if ( inside ) {
				// Also when a script has sent the page somewhere else
				inside.documentElement.inert = true;
			}

			if ( page !== ( coming ?? frame ) ) {
				return;
			}

			if ( ! inside ) {
				settle( null, __( 'Your site doesn’t allow its pages to be shown in a frame, so this is not your own page.', 'ikes-fast-site-search' ) );
				return;
			}

			const its = inside.querySelector( 'meta[name="ikes_fast_site_search_framed"]' )?.content;
			const hasMarks = Boolean( inside.querySelector( MARK ) );

			if ( ! hasMarks && ! hasFound && its === 'excerpts' && words.length > 1 ) {
				words.shift();
				load();
				return;
			}

			hasFound ||= hasMarks;

			if ( hasMarks || ( hasFound && its === 'excerpts' ) ) {
				settle( page, hasMarks ? '' : __( 'None of these excerpts has the word, so nothing is marked.', 'ikes-fast-site-search' ), its === 'texts' );
				page.inert = false;
				page.contentWindow.addEventListener( 'focus', () => ( host.dataset.focused = '' ) );
				page.contentWindow.addEventListener( 'blur', () => delete host.dataset.focused );
				goToMark();
				return;
			}

			settle( null, {
				excerpts: __( 'None of the excerpts on your own page has the word just now.', 'ikes-fast-site-search' ),
				texts: __( 'Nothing is marked in the whole texts on your own page.', 'ikes-fast-site-search' ),
				'': __( 'Your theme shows no texts in the results, or gets them in a way of its own. So nothing is marked there.', 'ikes-fast-site-search' ),
			}[ its ] ?? __( 'Your site has answered with something else than its page of results.', 'ikes-fast-site-search' ), its === 'texts' );
		};

		const load = () => {
			const { url, words: search, passage } = start.results_page;
			const address = new URL( url );
			const page = document.createElement( 'iframe' );

			address.searchParams.set( search, words[ 0 ] );
			address.searchParams.set( passage, shownFor );
			// Scripts of a theme may be what makes its texts visible. Nothing in it can be sent or opened.
			page.sandbox = 'allow-scripts allow-same-origin';
			page.src = address;
			page.inert = true;
			// Without it, nobody could scroll the page with the keyboard.
			page.tabIndex = 0;
			page.setAttribute( 'aria-labelledby', 'fss-shown' );
			page.addEventListener( 'load', () => arrived( page ) );

			// A new one each time, because a frame that goes somewhere else becomes a step for the back button. Until it is there, the one before stays.
			coming?.remove();
			coming = page;
			host.hidden = false;
			example.hidden = true;
			host.setAttribute( 'aria-busy', 'true' );
			host.append( page );
			clearTimeout( waiting );
			waiting = setTimeout( () => {
				// Sometimes only a picture or a script from elsewhere is missing.
				if ( page.contentDocument?.readyState === 'interactive' ) {
					arrived( page );
				} else {
					settle( null, __( 'Your site has not answered in time.', 'ikes-fast-site-search' ) );
				}
			}, PATIENCE );
		};

		/** Gets the page as soon as somebody can see it, and not for those who never open this tab. */
		const follow = () => {
			if ( ! section.getClientRects().length || shownFor === chosen( passages ) ) {
				return;
			}

			shownFor = chosen( passages );

			if ( isElsewhere ) {
				settle( null, __( 'Your site has another address than this page, so it can’t be shown here.', 'ikes-fast-site-search' ) );
			} else if ( ! isReady() ) {
				settle( null, __( 'You see your own results here as soon as the index is ready.', 'ikes-fast-site-search' ) );
			} else if ( ! words.length ) {
				settle( null, __( 'There is nothing to find on your site yet.', 'ikes-fast-site-search' ) );
			} else {
				load();
			}
		};

		example.append( exampleStyle );
		new IntersectionObserver( () => {
			follow();
			// What is hidden can't be scrolled.
			goToMark();
		} ).observe( section );

		/* What people do */

		section.addEventListener( 'input', ( { target } ) => {
			if ( target.type !== 'submit' ) {
				draw();
				follow();
				changed();
			}
		} );
		better.addEventListener( 'click', () => {
			const { on, look, passage } = read();

			write( { on, look, color: better.value, passage } );
			own.focus();
			changed();
		} );

		write( start.marks );

		return {
			read,

			write: ( marks ) => {
				write( marks );
				follow();
			},

			/** After the index has got ready. */
			startOver: () => {
				shownFor = null;
				follow();
			},
		};
	};
}( window.ikesFastSiteSearch ??= {} ) );
