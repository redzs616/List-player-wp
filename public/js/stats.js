/**
 * Statistics block: swaps in another period or page without reloading the page.
 *
 * Every link in the block is a real URL that works on its own; this only fetches
 * that URL and replaces the block with the same block from the answer. If anything
 * goes wrong, the browser simply follows the link.
 *
 * @package PL_Player
 */

( function () {
	'use strict';

	if ( ! window.fetch || ! window.DOMParser || ! window.history || ! history.pushState ) {
		return;
	}

	var moved = false;

	function swap( root, url, push ) {
		var key = root.getAttribute( 'data-plp-stats' );

		root.setAttribute( 'aria-busy', 'true' );
		root.classList.add( 'is-loading' );

		fetch( url, { credentials: 'same-origin' } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}

				return response.text();
			} )
			.then( function ( html ) {
				var doc = new DOMParser().parseFromString( html, 'text/html' );
				var fresh = doc.querySelector( '[data-plp-stats="' + key + '"]' );

				if ( ! fresh ) {
					throw new Error( 'no block' );
				}

				root.parentNode.replaceChild( fresh, root );

				if ( push ) {
					history.pushState( { plpStats: true }, '', url );
					moved = true;
				}

				// Keep the reader where they were, unless the new block starts above
				// the screen — then show its top.
				if ( fresh.getBoundingClientRect().top < 0 ) {
					fresh.scrollIntoView( { block: 'start' } );
				}
			} )
			.catch( function () {
				window.location.href = url;
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		if ( event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}

		var link = event.target.closest ? event.target.closest( 'a[data-plp-stats-nav]' ) : null;
		var root = link ? link.closest( '[data-plp-stats]' ) : null;

		if ( ! root ) {
			return;
		}

		event.preventDefault();
		swap( root, link.href, true );
	} );

	// Back and forward between states this script created.
	window.addEventListener( 'popstate', function () {
		var root = document.querySelector( '[data-plp-stats]' );

		if ( moved && root ) {
			swap( root, window.location.href, false );
		}
	} );
}() );
