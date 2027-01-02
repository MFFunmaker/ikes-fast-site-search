/**
 * Measures colors on a page as people see them, for the settings of marked words.
 *
 * A color is a list of red, green and blue from 0 to 1, and one that lets something through has a fourth number.
 */
( function ( app ) {
	const BLACK = [ 0, 0, 0 ];
	const WHITE = [ 1, 1, 1 ];

	/** From this distance on, two colors next to each other can be told apart at a glance. */
	const SEEN = 0.16;

	/** How bright it is, as WCAG counts it. */
	const light = ( color ) => [ 0.2126, 0.7152, 0.0722 ].reduce( ( sum, weight, i ) => sum + weight * ( color[ i ] <= 0.04045 ? color[ i ] / 12.92 : ( ( color[ i ] + 0.055 ) / 1.055 ) ** 2.4 ), 0 );

	/** As WCAG counts it, from 1 to 21. */
	const contrast = ( a, b ) => {
		const [ dark, bright ] = [ light( a ), light( b ) ].sort( ( one, other ) => one - other );

		return ( bright + 0.05 ) / ( dark + 0.05 );
	};

	/** WCAG only counts how bright colors are. But everybody sees yellow on white. */
	const distance = ( a, b ) => Math.hypot( ...BLACK.map( ( _, i ) => a[ i ] - b[ i ] ) );

	const mixed = ( a, b, share ) => a.slice( 0, 3 ).map( ( value, i ) => value * ( 1 - share ) + b[ i ] * share );
	const over = ( color, under ) => mixed( under, color, color[ 3 ] ?? 1 );

	const fromHex = ( hex ) => [ 1, 3, 5 ].map( ( at ) => parseInt( hex.slice( at, at + 2 ), 16 ) / 255 );
	const toHex = ( color ) => `#${ color.map( ( value ) => Math.round( value * 255 ).toString( 16 ).padStart( 2, '0' ) ).join( '' ) }`;

	/** Reads any color that a page has computed. */
	const reader = ( inside ) => {
		const known = new Map();
		const probe = inside.createElement( 'i' );

		probe.style.cssText = 'all:unset;display:none';
		inside.documentElement.append( probe );

		const read = ( color ) => {
			if ( ! known.has( color ) ) {
				// A browser gives each color in the way in which it was written. Only mixed ones are always written like this.
				probe.style.color = `color-mix(in srgb, ${ color }, ${ color })`;
				known.set( color, inside.defaultView.getComputedStyle( probe ).color.match( /-?[\d.]+(?:e[-+]?\d+)?|none/gi ).map( ( value ) => Math.min( 1, Math.max( 0, Number( value ) || 0 ) ) ) );
			}

			return known.get( color );
		};

		return { read, close: () => probe.remove() };
	};

	/**
	 * What is seen where an element is: a color of its own, or else what is behind its text.
	 *
	 * @param {Element}  element
	 * @param {Function} read    See reader().
	 * @param {number[]} color   That of its text, for example.
	 *
	 * @return {number[]|null} Null when there is a picture behind it.
	 */
	const seenIn = ( element, read, color = null ) => {
		const around = [];

		for ( let one = element; one; one = one.parentElement ) {
			around.unshift( one.ownerDocument.defaultView.getComputedStyle( one ) );
		}

		const isSolid = ( { backgroundColor, opacity } ) => Number( opacity ) === 1 && ( read( backgroundColor )[ 3 ] ?? 1 ) === 1;
		const picture = around.findLastIndex( ( { backgroundImage } ) => backgroundImage !== 'none' );

		// Nothing is seen of what is behind a solid color.
		if ( picture >= 0 && ! around.slice( picture + 1 ).some( isSolid ) ) {
			return null;
		}

		const paint = ( i, under ) => {
			if ( i === around.length ) {
				return color ? over( color, under ) : under;
			}

			// All that is in an element is as see-through as the element.
			return mixed( under, paint( i + 1, over( read( around[ i ].backgroundColor ), under ) ), Number( around[ i ].opacity ) );
		};

		return paint( 0, over( read( 'Canvas' ), WHITE ) );
	};

	/**
	 * Measures marked words where they stand. What is worst in the page counts.
	 *
	 * @param {Element[]} marks
	 *
	 * @return {{word: ?number, line: ?number, mark: ?number, color: ?string, grounds: number[][]}} How much contrast the word has
	 *     to what is behind it, and the line under it to the page, how far the color behind the word is from the page, that color,
	 *     and those that the page has there. What has a picture behind it is null.
	 */
	const measure = ( marks ) => {
		const { read, close } = reader( marks[ 0 ].ownerDocument );
		const all = marks.map( ( mark ) => {
			const style = mark.ownerDocument.defaultView.getComputedStyle( mark );
			const behind = seenIn( mark, read );
			const ground = seenIn( mark.parentElement, read );

			return {
				word: behind && contrast( seenIn( mark, read, read( style.webkitTextFillColor ) ), behind ),
				line: ground && contrast( seenIn( mark, read, read( style.textDecorationColor ) ), ground ),
				mark: ground && behind && distance( behind, ground ),
				color: behind && toHex( behind ),
				ground,
			};
		} );

		close();

		const worst = ( name ) => all.some( ( one ) => one[ name ] === null ) ? null : Math.min( ...all.map( ( one ) => one[ name ] ) );

		return { word: worst( 'word' ), line: worst( 'line' ), mark: worst( 'mark' ), color: all.toSorted( ( a, b ) => a.mark - b.mark )[ 0 ].color, grounds: all.map( ( { ground } ) => ground ).filter( Boolean ) };
	};

	app.colors = {
		SEEN,
		contrast,
		fromHex,
		measure,

		/** Black or white, whichever can be read better on a color. Marks.php does the same. */
		textOn: ( hex ) => contrast( fromHex( hex ), BLACK ) >= contrast( fromHex( hex ), WHITE ) ? '#000000' : '#ffffff',

		/**
		 * A color like this one that can be seen on the page.
		 *
		 * @param {string}     hex
		 * @param {number[][]} grounds The colors that the page has there.
		 * @param {boolean}    isLine  Whether it is for a line under the word, which needs 3 to 1.
		 *
		 * @return {string|null} Null when there is none.
		 */
		stronger: ( hex, grounds, isLine ) => {
			const color = fromHex( hex );
			const isGood = ( one ) => grounds.every( ( ground ) => isLine ? contrast( fromHex( one ), ground ) >= 3 : distance( fromHex( one ), ground ) >= 1.5 * SEEN );
			const most = Math.max( ...color );
			// Nobody wants a pale yellow to get gray, if it can get a strong yellow.
			const fuller = ( times ) => color.map( ( value ) => Math.max( 0, most - ( most - value ) * times ) );
			const tries = isLine ? [] : [ 2, 3, 4, 5 ].map( fuller );

			for ( let share = 0.1; share < 1; share += 0.1 ) {
				tries.push( mixed( fuller( 2 ), BLACK, share ), mixed( color, WHITE, share ) );
			}

			return tries.map( toHex ).find( isGood ) ?? null;
		},
	};
}( window.ikesFastSiteSearch ??= {} ) );
