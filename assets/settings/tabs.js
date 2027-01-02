/**
 * The tabs of the settings page.
 *
 * Each one has an address of its own, but the settings of all of them are on the page from the start, and only hidden. So what
 * isn't saved yet stays when somebody goes to another tab. The links and the sections come from the server.
 */
( function ( app ) {
	const page = document.getElementById( 'ikes-fast-site-search' );

	app.tabs = () => {
		const nav = page.querySelector( '[data-tabs]' );
		const links = [ ...nav.querySelectorAll( '[data-tab]' ) ];
		const sections = [ ...page.querySelectorAll( '[data-on]' ) ];

		const linkTo = ( name ) => links.find( ( link ) => link.dataset.tab === name ) ?? links[ 0 ];

		const show = ( shown ) => {
			links.forEach( ( link ) => link === shown ? link.setAttribute( 'aria-current', 'page' ) : link.removeAttribute( 'aria-current' ) );
			sections.forEach( ( section ) => ( section.hidden = ! section.dataset.on.split( ' ' ).includes( shown.dataset.tab ) ) );
		};

		const go = ( link ) => {
			if ( ! link.hasAttribute( 'aria-current' ) ) {
				window.history.pushState( null, '', link.href );
				show( link );
			}
		};

		nav.addEventListener( 'click', ( event ) => {
			const link = event.target.closest( '[data-tab]' );

			if ( link && ! ( event.metaKey || event.ctrlKey || event.shiftKey ) ) {
				event.preventDefault();
				go( link );
				window.scrollTo( 0, 0 );
			}
		} );
		window.addEventListener( 'popstate', () => show( linkTo( new URLSearchParams( window.location.search ).get( 'tab' ) ) ) );

		return {
			/** Goes to the tab that something is on. */
			open: ( element ) => go( linkTo( element.closest( '[data-on]' )?.dataset.on ) ),
		};
	};
}( window.ikesFastSiteSearch ??= {} ) );
