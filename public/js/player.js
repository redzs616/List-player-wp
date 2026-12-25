/**
 * Front end player.
 *
 * One audio element for the whole page, one sticky bar, any number of embedded
 * lists. No framework and no jQuery.
 *
 * @package PL_Player
 */

( function () {
	'use strict';

	var audio = new Audio();
	audio.preload = 'none';

	var currentItem = null;
	var currentList = null;
	var shuffle = false;
	var repeat = false;
	var hasPlayed = false;
	var counted = {};
	var bar = null;
	var els = {};

	/* ------------------------------------------------------------------
	 * REST access
	 * --------------------------------------------------------------- */

	/**
	 * Some servers block the pretty /wp-json/ path at the web server level, before
	 * WordPress ever runs. When that happens the request comes back as a 403 with an
	 * HTML body, so we switch to the ?rest_route= form — which WordPress always
	 * accepts — and stay on it for the rest of the page.
	 */
	var useFallbackRoute = false;

	try {
		// Remembered for the session so later page loads skip the doomed first attempt.
		useFallbackRoute = '1' === sessionStorage.getItem( 'plp_route_fallback' );
	} catch ( error ) {}

	function toQuery( params ) {
		var search = new URLSearchParams();

		Object.keys( params || {} ).forEach( function ( key ) {
			var value = params[ key ];

			if ( value !== '' && value !== null && value !== undefined ) {
				search.set( key, value );
			}
		} );

		return search.toString();
	}

	function endpoint( path, params ) {
		var query = toQuery( params );

		if ( useFallbackRoute ) {
			return PLPlayer.restFallback + path + ( query ? '&' + query : '' );
		}

		return PLPlayer.rest + path + ( query ? '?' + query : '' );
	}

	/**
	 * The nonce printed into the page goes stale when the listener signs out (or
	 * back in) in another tab, or after a day. WordPress then refuses every request
	 * that carries it with a 403 — even a play or a like, which would be welcome
	 * without any nonce at all. So a refused nonce is swapped for a fresh one, or
	 * dropped when the listener is no longer signed in, and the request goes again.
	 *
	 * One renewal at a time; every request that was refused meanwhile waits for it.
	 */
	var nonceRenewal = null;

	function renewNonce() {
		if ( nonceRenewal ) {
			return nonceRenewal;
		}

		var done = function ( text ) {
			text = String( text || '' ).trim();

			// admin-ajax answers with a fresh nonce while the listener is signed in,
			// and with "0" and a 400 once they are not. Anything else is no nonce.
			PLPlayer.nonce = /^[0-9a-f]{10}$/i.test( text ) ? text : '';
			nonceRenewal = null;

			return PLPlayer.nonce;
		};

		if ( ! PLPlayer.nonceUrl ) {
			return Promise.resolve( done( '' ) );
		}

		nonceRenewal = fetch( PLPlayer.nonceUrl, {
			credentials: 'same-origin',
			cache: 'no-store'
		} ).then( function ( response ) {
			return response.ok ? response.text() : '';
		} ).catch( function () {
			return '';
		} ).then( done );

		return nonceRenewal;
	}

	function isStaleNonce( response, data ) {
		return 403 === response.status && data && 'rest_cookie_invalid_nonce' === data.code;
	}

	function send( path, params, options ) {
		options = options || {};

		var headers = {};

		if ( PLPlayer.nonce ) {
			headers['X-WP-Nonce'] = PLPlayer.nonce;
		}

		// Not `init`: that is also a function name in this file, and a hoisted var
		// shadowing it is exactly the kind of bug that cost the hero play button.
		var requestInit = {
			method: options.method || 'GET',
			headers: headers,
			credentials: 'same-origin'
		};

		if ( options.body ) {
			headers['Content-Type'] = 'application/json';
			requestInit.body = JSON.stringify( options.body );
		}

		return fetch( endpoint( path, params ), requestInit ).then( function ( response ) {
			return response.text().then( function ( text ) {
				var data = null;

				try {
					data = JSON.parse( text );
				} catch ( error ) {
					// An HTML body here means something in front of WordPress answered.
					throw { blocked: true, status: response.status };
				}

				if ( headers['X-WP-Nonce'] && isStaleNonce( response, data ) ) {
					// A nonce fresh from the server and still refused: something else
					// is wrong, and carrying on would only repeat the 403. Go on as a
					// guest; whatever needs the account will say so.
					if ( options.nonceRenewed ) {
						PLPlayer.nonce = '';

						throw data;
					}

					return renewNonce().then( function () {
						return send( path, params, {
							method: options.method,
							body: options.body,
							nonceRenewed: true
						} );
					} );
				}

				if ( ! response.ok ) {
					throw data;
				}

				return data;
			} );
		} );
	}

	/**
	 * Runs a request, retrying once on the alternative route form.
	 */
	function request( path, params, options ) {
		return send( path, params, options ).catch( function ( error ) {
			var worthRetrying = ! useFallbackRoute && ( error.blocked || 403 === error.status );

			if ( ! worthRetrying || ! PLPlayer.restFallback ) {
				throw error;
			}

			useFallbackRoute = true;

			try {
				sessionStorage.setItem( 'plp_route_fallback', '1' );
			} catch ( storageError ) {}

			return send( path, params, options );
		} );
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * --------------------------------------------------------------- */

	function q( selector, root ) {
		return ( root || document ).querySelector( selector );
	}

	function qa( selector, root ) {
		return Array.prototype.slice.call( ( root || document ).querySelectorAll( selector ) );
	}

	function formatTime( seconds ) {
		if ( ! isFinite( seconds ) || seconds < 0 ) {
			return '0:00';
		}

		var total = Math.floor( seconds );
		var hours = Math.floor( total / 3600 );
		var minutes = Math.floor( ( total % 3600 ) / 60 );
		var rest = total % 60;
		var pad = rest < 10 ? '0' : '';

		if ( hours ) {
			return hours + ':' + ( minutes < 10 ? '0' : '' ) + minutes + ':' + pad + rest;
		}

		return minutes + ':' + pad + rest;
	}

	function config( list ) {
		if ( ! list.plpConfig ) {
			try {
				list.plpConfig = JSON.parse( list.getAttribute( 'data-plp' ) ) || {};
			} catch ( error ) {
				list.plpConfig = {};
			}
		}

		return list.plpConfig;
	}

	function announce( list, message ) {
		// No player: the message came from the bar's own tools.
		if ( ! list ) {
			barNote( message );

			return;
		}

		var status = q( '.plp-status', list );

		if ( status ) {
			status.textContent = message || '';
		}
	}

	/**
	 * Shows a short message, then clears it — unless something newer replaced it.
	 *
	 * A confirmation that never leaves reads as a live value: "Jelölő: 24:38" still
	 * standing at 25:18 looked as if the marker had landed 40 seconds off.
	 */
	function flashText( element, text, ms ) {
		if ( ! element ) {
			return;
		}

		element.textContent = text || '';
		window.clearTimeout( element.plpFlash );

		if ( text && ms ) {
			element.plpFlash = window.setTimeout( function () {
				if ( element.textContent === text ) {
					element.textContent = '';
				}
			}, ms );
		}
	}

	/** A confirmation above the sticky bar, for its own buttons and the shortcut. */
	function barNote( text, keep ) {
		flashText( q( '#plp-bar-note' ), text, keep ? 0 : 5000 );
	}

	function setIcon( element, name ) {
		var icon = q( '.plp-icon', element );

		if ( icon ) {
			icon.className = 'plp-icon plp-icon--' + name;
		}
	}

	/* ------------------------------------------------------------------
	 * Counters
	 * --------------------------------------------------------------- */

	function paintLike( item, liked, count ) {
		var button = q( '.plp-like', item );
		var value = q( '.plp-like__count', item );

		if ( button ) {
			button.setAttribute( 'aria-pressed', liked ? 'true' : 'false' );
			button.setAttribute( 'aria-label', liked ? PLPlayer.i18n.unlike : PLPlayer.i18n.like );
		}

		if ( value && typeof count === 'number' ) {
			value.textContent = count > 0 ? count : '';
		}

		if ( item === currentItem ) {
			syncHeroStats( item, heroOf( currentList ) );
		}
	}

	function paintPlays( item, count ) {
		var value = q( '.plp-plays__count', item );

		if ( value && typeof count === 'number' ) {
			value.textContent = count > 0 ? count : '';
		}

		if ( item === currentItem ) {
			syncHeroStats( item, heroOf( currentList ) );
		}
	}

	function loadCounters( list ) {
		var items = qa( '.plp-track', list );

		if ( ! items.length ) {
			return;
		}

		var ids = items.map( function ( item ) {
			return item.getAttribute( 'data-id' );
		} );

		request( '/counters', { ids: ids.join( ',' ) } ).then( function ( data ) {
			var counters = data.counters || {};

			items.forEach( function ( item ) {
				var entry = counters[ item.getAttribute( 'data-id' ) ];

				if ( ! entry ) {
					return;
				}

				paintLike( item, entry.liked, entry.likes );
				paintPlays( item, entry.plays );
			} );
		} ).catch( function () {
			// Counters are decoration: a failure here must not break playback.
		} );
	}

	/* ------------------------------------------------------------------
	 * Add to playlist — editors only
	 *
	 * The markup only exists for users who may edit, so everything here is dead code
	 * for a visitor. These calls do send the nonce: creating and modifying posts is
	 * privileged, and unlike the play and like routes these pages are never cached.
	 * --------------------------------------------------------------- */

	var pickerTrack = null;

	/** A player's own panel, or — with no player — the sticky bar's. */
	function pickerOf( list ) {
		return list ? q( '[data-plp-picker]', list ) : q( '#plp-bar-picker' );
	}

	function paintBarPickerButton( open ) {
		if ( els.addto ) {
			els.addto.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			els.addto.classList.toggle( 'is-open', !! open );
		}
	}

	function pickerNote( picker, text ) {
		var note = q( '[data-plp-picker-note]', picker );

		if ( note ) {
			note.textContent = text || '';
		}
	}

	function renderPicker( picker, playlists ) {
		var host = q( '[data-plp-picker-list]', picker );

		host.textContent = '';

		if ( ! playlists.length ) {
			var empty = document.createElement( 'li' );
			empty.className = 'plp-picker__empty';
			empty.textContent = PLPlayer.i18n.noPlaylists;
			host.appendChild( empty );

			return;
		}

		playlists.forEach( function ( list ) {
			var li = document.createElement( 'li' );
			var button = document.createElement( 'button' );

			button.type = 'button';
			button.className = 'plp-picker__pick';
			button.dataset.playlist = list.id;
			button.disabled = !! list.has;

			var name = document.createElement( 'span' );
			name.className = 'plp-picker__name';
			name.textContent = list.title;
			button.appendChild( name );

			var state = document.createElement( 'span' );
			state.className = 'plp-picker__state';
			state.textContent = list.has
				? PLPlayer.i18n.alreadyIn
				: PLPlayer.i18n.trackCount.replace( '%d', list.count );
			button.appendChild( state );

			li.appendChild( button );
			host.appendChild( li );
		} );
	}

	function openPicker( item, list ) {
		var picker = pickerOf( list );

		if ( ! picker || ! item ) {
			return;
		}

		// One track at a time across every panel: they share pickerTrack, so a second
		// panel left open would file its pick under the track the newer one opened for.
		qa( '[data-plp-picker], #plp-bar-picker' ).forEach( function ( other ) {
			if ( other !== picker ) {
				other.hidden = true;
			}
		} );

		pickerTrack = item;
		picker.hidden = false;
		paintBarPickerButton( ! list );
		pickerNote( picker, '' );

		var label = q( '[data-plp-picker-track]', picker );

		if ( label ) {
			label.textContent = item.getAttribute( 'data-title' ) || '';
		}

		q( '[data-plp-picker-list]', picker ).textContent = '';
		pickerNote( picker, PLPlayer.i18n.loading );

		request( '/playlists', { track: item.getAttribute( 'data-id' ) } ).then( function ( data ) {
			pickerNote( picker, '' );
			renderPicker( picker, data.playlists || [] );
		} ).catch( function ( error ) {
			pickerNote( picker, ( error && error.message ) || PLPlayer.i18n.error );
		} );
	}

	function closePicker( list ) {
		var picker = pickerOf( list );

		if ( picker ) {
			picker.hidden = true;
		}

		if ( ! list ) {
			paintBarPickerButton( false );
		}

		pickerTrack = null;
	}

	function addToPlaylist( playlistId, list, playlistName ) {
		if ( ! pickerTrack ) {
			return;
		}

		var picker = pickerOf( list );
		// Captured now: closing the panel clears pickerTrack, and the message below
		// still has to name the track that was actually filed.
		var track = pickerTrack;

		pickerNote( picker, PLPlayer.i18n.saving );

		request( '/playlists/' + playlistId + '/add', null, {
			method: 'POST',
			body: { track: parseInt( track.getAttribute( 'data-id' ), 10 ) }
		} ).then( function () {
			// Close it. A panel left standing still belongs to the track just filed, so
			// the next click would move THAT one somewhere else — which is exactly the
			// mix-up this caused. The confirmation goes to the status line instead,
			// where it survives the panel closing.
			closePicker( list );
			announce( list, addedMessage( PLPlayer.i18n.addedTo, track, playlistName ) );
		} ).catch( function ( error ) {
			pickerNote( picker, ( error && error.message ) || PLPlayer.i18n.error );
		} );
	}

	/**
	 * "<track> added to <playlist>", with both names filled in.
	 */
	function addedMessage( template, track, playlistName ) {
		return template
			.replace( '%1$s', track ? ( track.getAttribute( 'data-title' ) || '' ) : '' )
			.replace( '%2$s', playlistName || '' );
	}

	function createPlaylist( list ) {
		var picker = pickerOf( list );
		var input = q( '[data-plp-picker-name]', picker );
		var title = input ? input.value.trim() : '';

		if ( '' === title ) {
			pickerNote( picker, PLPlayer.i18n.needName );

			return;
		}

		var track = pickerTrack;

		pickerNote( picker, PLPlayer.i18n.saving );

		request( '/playlists', null, {
			method: 'POST',
			body: {
				title: title,
				track: track ? parseInt( track.getAttribute( 'data-id' ), 10 ) : 0
			}
		} ).then( function () {
			input.value = '';

			// Same reasoning as addToPlaylist: the job is done, so the panel goes away
			// rather than lingering with a stale track behind it.
			closePicker( list );
			announce( list, addedMessage( PLPlayer.i18n.createdWith, track, title ) );
		} ).catch( function ( error ) {
			pickerNote( picker, ( error && error.message ) || PLPlayer.i18n.error );
		} );
	}

	/* ------------------------------------------------------------------
	 * Sharing
	 * --------------------------------------------------------------- */

	/**
	 * Hands the track's own page to whatever the device shares with.
	 *
	 * The native share sheet is the whole point: on a phone it already lists Messenger,
	 * WhatsApp and everything else the visitor has, with no third-party buttons and no
	 * tracking scripts of ours. Desktop browsers mostly lack it, so there the link goes
	 * to the clipboard instead.
	 */
	/**
	 * The address that opens this track in this player, on this page.
	 *
	 * Not the track's own page. Sharing a link that takes the recipient somewhere
	 * else — away from the playlist, the search or the panel the sender was actually
	 * using — is the wrong thing to send. Whatever is already in the query string is
	 * kept, so a shared playlist view stays a playlist view.
	 */
	function shareUrl( item ) {
		var id = item.getAttribute( 'data-id' );

		if ( ! id ) {
			return item.getAttribute( 'data-url' ) || '';
		}

		try {
			var url = new URL( window.location.href );

			// The short form (/m/123) opens the share page set in the plugin. It is
			// used only when this address holds nothing else worth passing on — a
			// playlist, a search — so a shared view stays the view that was shared.
			if ( PLPlayer.shortBase && /^\d+$/.test( id ) && ! hasContext( url ) ) {
				return PLPlayer.shortBase + id;
			}

			url.searchParams.set( 'plp_track', id );
			url.hash = '';

			return url.toString();
		} catch ( error ) {
			// No URL constructor: fall back to the track's page rather than nothing.
			return item.getAttribute( 'data-url' ) || '';
		}
	}

	/**
	 * Whether an address carries state of its own: any parameter but the track,
	 * Facebook's click id and campaign tags.
	 */
	function hasContext( url ) {
		var found = false;

		url.searchParams.forEach( function ( value, key ) {
			if ( 'plp_track' !== key && 'fbclid' !== key && 0 !== key.indexOf( 'utm_' ) ) {
				found = true;
			}
		} );

		return found;
	}

	/**
	 * The track id a shared link asked for, if any.
	 */
	function sharedTrackId() {
		try {
			var id = new URL( window.location.href ).searchParams.get( 'plp_track' ) || '';

			// Numeric only. It goes into a selector below, and it is worth being sure.
			return /^\d+$/.test( id ) ? id : '';
		} catch ( error ) {
			return '';
		}
	}

	/**
	 * Opens the track a shared link points at.
	 *
	 * The track may not be among the rows on screen — the link can land on a page
	 * showing a different category, a search, or an earlier page of results — so if it
	 * is missing it gets fetched by id and put at the top of the list.
	 */
	var sharedHandled = false;

	function openSharedTrack( list ) {
		var id = sharedTrackId();

		// Two players can share a page. The link names one track, so the first player
		// takes it; without this the second would insert a duplicate row and steal the
		// selection back.
		if ( ! id || sharedHandled ) {
			return;
		}

		sharedHandled = true;

		var present = q( '.plp-track[data-id="' + id + '"]', list );

		if ( present ) {
			revealShared( present, list );

			return;
		}

		request( '/tracks', { include: id, per_page: 1 } ).then( function ( data ) {
			var track = ( data.tracks || [] )[0];
			var listing = q( '.plp-list', list );

			if ( ! track || ! listing ) {
				return;
			}

			var item = buildItem( track, !! config( list ).showStats );

			listing.insertBefore( item, listing.firstChild );
			loadCounters( list );
			probeRights( list );
			revealShared( item, list );
		} ).catch( function () {
			announce( list, PLPlayer.i18n.sharedMissing );
		} );
	}

	function revealShared( item, list ) {
		select( item, list, true );

		if ( item.scrollIntoView ) {
			item.scrollIntoView( { block: 'center' } );
		}
	}

	function shareTrack( item, list ) {
		var url = shareUrl( item );

		if ( ! url ) {
			return;
		}

		var payload = {
			title: item.getAttribute( 'data-title' ) || document.title,
			url: url
		};

		if ( navigator.share ) {
			navigator.share( payload ).catch( function () {
				// A cancelled share sheet lands here too; nothing to report.
			} );

			return;
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( url ).then( function () {
				announce( list, PLPlayer.i18n.linkCopied );
			} ).catch( function () {
				announce( list, url );
			} );

			return;
		}

		// Last resort: show the address so it can be copied by hand.
		announce( list, url );
	}

	/* ------------------------------------------------------------------
	 * Likes
	 * --------------------------------------------------------------- */

	function toggleLike( item, list ) {
		var button = q( '.plp-like', item );

		if ( ! button || button.disabled ) {
			return;
		}

		button.disabled = true;

		request( '/tracks/' + item.getAttribute( 'data-id' ) + '/like', null, { method: 'POST' } )
			.then( function ( data ) {
				paintLike( item, data.liked, data.likes );
				announce( list, '' );
			} )
			.catch( function ( error ) {
				announce( list, ( error && error.message ) || PLPlayer.i18n.error );
			} )
			.then( function () {
				button.disabled = false;
			} );
	}

	/* ------------------------------------------------------------------
	 * Playback
	 * --------------------------------------------------------------- */

	function queueOf( list ) {
		return qa( '.plp-track', list ).filter( function ( item ) {
			return item.getAttribute( 'data-audio' );
		} );
	}

	function select( item, list, autoplay ) {
		if ( ! item || ! item.getAttribute( 'data-audio' ) ) {
			return;
		}

		// Moving to another track abandons whatever the picker was opened for, so the
		// panel must not stay behind pointing at the previous one. Opening the picker
		// never reaches select() — that branch returns first — so this cannot close the
		// panel that was just opened.
		if ( pickerTrack && pickerTrack !== item ) {
			closePicker( list );
		}

		if ( currentItem && currentItem !== item ) {
			currentItem.classList.remove( 'is-current' );
			setIcon( q( '.plp-track__play', currentItem ), 'play' );
		}

		currentItem = item;
		currentList = list;
		item.classList.add( 'is-current' );

		if ( audio.src !== item.getAttribute( 'data-audio' ) ) {
			audio.src = item.getAttribute( 'data-audio' );
			audio.load();
		}

		showBar();
		paintBar( item );
		paintHero( item, list );
		loadDepth( item, list );
		loadWave( item, list );
		setMediaSession( item );

		if ( autoplay ) {
			// Must happen before play(), see prepareEq().
			prepareEq();

			audio.play().catch( function ( error ) {
				paintPlaying( false );

				announce(
					list,
					( error && 'NotAllowedError' === error.name )
						? PLPlayer.i18n.tapToPlay
						: PLPlayer.i18n.playFailed
				);
			} );
		}
	}

	function toggle() {
		if ( ! currentItem ) {
			return;
		}

		if ( ! audio.paused ) {
			audio.pause();

			return;
		}

		// The bar belongs here too. Reaching play through this path — the panel already
		// preselected a track, and the visitor pressed that row — used to start the
		// sound with no bar and no sign anything had happened.
		showBar();
		prepareEq();

		audio.play().then( function () {
			announce( currentList, '' );
		} ).catch( function ( error ) {
			paintPlaying( false );

			// Silently swallowing this was the reason "nothing happens" looked like
			// nothing happening.
			announce(
				currentList,
				( error && 'NotAllowedError' === error.name )
					? PLPlayer.i18n.tapToPlay
					: PLPlayer.i18n.playFailed
			);
		} );
	}

	function step( direction ) {
		if ( ! currentList ) {
			return;
		}

		var queue = queueOf( currentList );

		if ( ! queue.length ) {
			return;
		}

		var position = queue.indexOf( currentItem );
		var next;

		if ( shuffle && queue.length > 1 ) {
			do {
				next = Math.floor( Math.random() * queue.length );
			} while ( next === position );
		} else {
			next = position + direction;

			if ( next < 0 ) {
				next = queue.length - 1;
			}

			if ( next >= queue.length ) {
				next = 0;
			}
		}

		select( queue[ next ], currentList, true );
	}

	/**
	 * Reports a play once the visitor has actually listened for a while.
	 *
	 * The threshold has to be judged in the browser — the server cannot see how much
	 * audio reached the speakers. What the server does enforce is the cooldown, so a
	 * forged report still cannot inflate the number.
	 */
	function maybeCountPlay() {
		if ( ! currentItem ) {
			return;
		}

		var id = currentItem.getAttribute( 'data-id' );

		if ( counted[ id ] ) {
			return;
		}

		var duration = audio.duration || parseFloat( currentItem.getAttribute( 'data-duration' ) ) || 0;
		var bySeconds = audio.currentTime >= PLPlayer.thresholdSeconds;
		var byPercent = duration > 0 && ( audio.currentTime / duration ) * 100 >= PLPlayer.thresholdPercent;

		if ( ! bySeconds && ! byPercent ) {
			return;
		}

		counted[ id ] = true;

		try {
			sessionStorage.setItem( 'plp_counted_' + id, '1' );
		} catch ( error ) {}

		var item = currentItem;

		request( '/tracks/' + id + '/play', null, { method: 'POST' } ).then( function ( data ) {
			if ( data && typeof data.plays === 'number' ) {
				paintPlays( item, data.plays );
			}
		} ).catch( function () {} );
	}

	/* ------------------------------------------------------------------
	 * Hero panel
	 * --------------------------------------------------------------- */

	function heroOf( list ) {
		if ( ! list ) {
			return null;
		}

		if ( undefined === list.plpHero ) {
			var root = q( '[data-plp-hero]', list );

			list.plpHero = root ? {
				root: root,
				backdrop: q( '.plp-hero__backdrop', root ),
				cover: q( '.plp-hero__cover img', root ),
				coverEmpty: q( '.plp-hero__cover-empty', root ),
				title: q( '.plp-hero__title', root ),
				artist: q( '.plp-hero__artist', root ),
				current: q( '[data-plp-current]', root ),
				total: q( '[data-plp-total]', root ),
				seek: q( '[data-plp-seek]', root ),
				toggle: q( '[data-plp-toggle]', root ),
				like: q( '[data-plp-hero-like]', root ),
				likes: q( '[data-plp-hero-likes]', root ),
				plays: q( '[data-plp-hero-plays]', root ),
				marks: q( '[data-plp-marks-layer]', root ),
				labels: q( '[data-plp-labels]', root ),
				about: q( '[data-plp-about]', root ),
				depth: q( '[data-plp-depth]', root ),
				listened: q( '[data-plp-listened]', root ),
				curve: q( '[data-plp-curve]', root ),
				chapters: q( '[data-plp-hero-chapters]', root ),
				markEdit: q( '[data-plp-mark-edit]', root ),
				markAdd: q( '[data-plp-mark-add]', root ),
				markList: q( '[data-plp-mark-list]', root ),
				markNote: q( '[data-plp-mark-note]', root ),
				// The part of the waveform on screen, and where playback stands.
				view: { from: 0, span: 1 },
				share: 0
			} : null;
		}

		return list.plpHero;
	}

	function paintHero( item, list ) {
		var hero = heroOf( list );

		if ( ! hero ) {
			return;
		}

		var cover = item.getAttribute( 'data-cover' ) || '';
		var hue = item.getAttribute( 'data-hue' ) || '250';

		hero.title.textContent = item.getAttribute( 'data-title' ) || '';
		hero.artist.textContent = item.getAttribute( 'data-artist' ) || '';

		if ( hero.cover ) {
			hero.cover.src = cover;
			hero.cover.hidden = ! cover;
		}

		if ( hero.coverEmpty ) {
			hero.coverEmpty.hidden = !! cover;
			hero.coverEmpty.style.setProperty( '--plp-hue', hue );
			hero.coverEmpty.textContent = item.getAttribute( 'data-initial' ) || '';
		}

		// On the panel itself, not only on the blurred layer: the panel's own gradients
		// key off it too, so the whole background shifts with the track rather than
		// just the blur behind it.
		if ( hero.root ) {
			hero.root.style.setProperty( '--plp-hue', hue );
		}

		// The ambient visualiser takes the same colour, so the bars at the foot of the
		// page belong to whatever is playing rather than being a fixed green.
		viz.hue = parseInt( hue, 10 ) || 250;

		if ( hero.backdrop ) {
			// The hue always applies; a cover image just layers over it.
			hero.backdrop.style.setProperty( '--plp-hue', hue );
			hero.backdrop.style.backgroundImage = cover
				? 'url("' + cover.replace( /"/g, '' ) + '")'
				: '';
		}

		if ( hero.total ) {
			hero.total.textContent = formatTime(
				parseFloat( item.getAttribute( 'data-duration' ) ) || 0
			);
		}

		if ( hero.labels ) {
			var tags = ( item.getAttribute( 'data-labels' ) || '' ).split( '|' ).filter( Boolean );

			hero.labels.textContent = '';

			tags.forEach( function ( text ) {
				var tag = document.createElement( 'span' );
				tag.className = 'plp-tag';
				tag.textContent = text;
				hero.labels.appendChild( tag );
			} );

			hero.labels.hidden = ! tags.length;
		}

		if ( hero.about ) {
			var about = item.getAttribute( 'data-about' ) || '';

			hero.about.textContent = about;
			hero.about.hidden = '' === about;
		}

		paintMarks( item, hero );
		paintHeroChapters( item, hero );
		syncHeroStats( item, hero );

		// The editor follows whichever track is in the panel, and stays hidden unless
		// this visitor may edit that one.
		paintMarkEditor( list );
	}

	/**
	 * Draws the retention curve: one bar per slice of the track.
	 */
	function renderCurve( host, curve ) {
		host.textContent = '';

		var max = 0;

		curve.forEach( function ( value ) {
			max = Math.max( max, value );
		} );

		curve.forEach( function ( value ) {
			var bar = document.createElement( 'span' );
			bar.className = 'plp-depth__bar';
			bar.style.height = ( max ? Math.max( 4, Math.round( ( value / max ) * 100 ) ) : 2 ) + '%';
			host.appendChild( bar );
		} );
	}

	/**
	 * Loads the listening figures for the panel's current track.
	 */
	function loadDepth( item, list ) {
		var hero = heroOf( list );

		if ( ! hero || ! hero.depth ) {
			return;
		}

		var id = item.getAttribute( 'data-id' );

		request( '/tracks/' + id + '/stats' ).then( function ( data ) {
			// The visitor may have moved on while this was in flight.
			if ( ! currentItem || currentItem.getAttribute( 'data-id' ) !== id ) {
				return;
			}

			if ( ! data || ! data.curve ) {
				hero.depth.hidden = true;

				return;
			}

			if ( hero.listened ) {
				hero.listened.textContent = data.seconds_human || '';
			}

			if ( hero.curve ) {
				renderCurve( hero.curve, data.curve );
			}

			hero.depth.hidden = false;
		} ).catch( function () {
			hero.depth.hidden = true;
		} );
	}

	/* ------------------------------------------------------------------
	 * Waveform behind the hero seek bar
	 *
	 * Drawn twice, once dim and once in the accent colour, and the bright copy is
	 * clipped at the playhead. Playback therefore redraws nothing: it moves one clip.
	 * --------------------------------------------------------------- */

	var waves = {};

	/** Detailed outlines by post ID; null while one is being fetched. */
	var details = {};

	function clearWave( hero ) {
		hero.wavePoints = null;

		if ( hero.wave ) {
			hero.wave.hidden = true;
			hero.zoom.row.hidden = true;
			hero.wave.parentNode.classList.remove( 'has-wave' );
		}
	}

	function loadWave( item, list ) {
		var hero = heroOf( list );

		if ( ! hero || ! hero.seek ) {
			return;
		}

		var id = item.getAttribute( 'data-id' );

		// Another recording starts out whole, from its beginning.
		if ( hero.waveFor !== id ) {
			hero.share = 0;
			setView( hero, 0, 1 );
		}

		// A slow answer for the previous track must not land on this one.
		hero.waveFor = id;
		hero.seconds = item.getAttribute( 'data-duration' );

		var show = function ( points ) {
			waves[ id ] = points;

			if ( hero.waveFor === id ) {
				drawWave( hero, points );
			}
		};

		if ( waves[ id ] ) {
			show( waves[ id ] );

			return;
		}

		clearWave( hero );

		request( '/tracks/' + id + '/waveform' ).then( function ( data ) {
			if ( data && data.points && data.points.length ) {
				show( data.points );
			} else if ( data && data.missing && PLPlayer.nonce && PLPlayer.waveMaker ) {
				makeWave( id ).then( show ).catch( function () {} );
			}
		} ).catch( function () {} );
	}

	/**
	 * Has an outline made, when the person listening may edit the track.
	 *
	 * @param {string} id      Post ID.
	 * @param {number} seconds Length of the recording for a detailed outline; left out
	 *                         for the plain one.
	 */
	function makeWave( id, seconds ) {
		return new Promise( function ( resolve, reject ) {
			if ( window.PLPWaveMaker ) {
				resolve();

				return;
			}

			var script = document.createElement( 'script' );

			script.src = PLPlayer.waveMaker;
			script.onload = resolve;
			script.onerror = reject;
			document.head.appendChild( script );
		} ).then( function () {
			return window.PLPWaveMaker( PLPlayer.rest + '/tracks/' + id + '/waveform', PLPlayer.nonce, seconds );
		} );
	}

	function drawWave( hero, points ) {
		var track = hero.seek.parentNode;

		if ( ! hero.wave ) {
			hero.wave = document.createElement( 'span' );
			hero.wave.className = 'plp-hero__wave';
			hero.wave.setAttribute( 'aria-hidden', 'true' );
			hero.wave.appendChild( document.createElement( 'canvas' ) );
			hero.wave.appendChild( document.createElement( 'canvas' ) );
			track.insertBefore( hero.wave, track.firstChild );
			buildZoom( hero, track );

			if ( window.ResizeObserver ) {
				new ResizeObserver( function () {
					if ( hero.wavePoints ) {
						paintWave( hero );
					}
				} ).observe( hero.wave );
			}
		}

		hero.wavePoints = points;
		hero.wave.hidden = false;
		hero.zoom.row.hidden = false;
		track.classList.add( 'has-wave' );
		paintWave( hero );
		paintPlayhead( hero );
		paintZoom( hero );
	}

	function paintWave( hero ) {
		var view = hero.view;
		var points = ( view.span < 1 && details[ hero.waveFor ] ) || hero.wavePoints;
		var width = hero.wave.clientWidth;
		var height = hero.wave.clientHeight;

		if ( ! width || ! height ) {
			return;
		}

		var ratio = Math.min( 2, window.devicePixelRatio || 1 );
		// Three pixels a bar is the narrowest that still reads as bars; on a phone
		// neighbours are merged into one. Counted for the whole track, so a bar keeps
		// its place and height while the view slides over it.
		var bars = Math.max( 1, Math.round( Math.min( points.length * view.span, Math.floor( width / 3 ) ) / view.span ) );
		var slot = width / ( bars * view.span );
		var gap = Math.max( 1, slot * 0.2 );
		var first = Math.floor( view.from * bars );
		var last = Math.min( bars, Math.ceil( ( view.from + view.span ) * bars ) );
		var accent = getComputedStyle( hero.wave ).getPropertyValue( '--plp-accent' ).trim() || '#4a9eff';

		[ 'rgba(255, 255, 255, 0.34)', accent ].forEach( function ( colour, layer ) {
			var canvas = hero.wave.children[ layer ];
			var g = canvas.getContext( '2d' );

			canvas.width = Math.round( width * ratio );
			canvas.height = Math.round( height * ratio );
			g.scale( ratio, ratio );
			g.fillStyle = colour;

			for ( var i = first; i < last; i++ ) {
				var from = Math.floor( i * points.length / bars );
				var to = Math.max( from + 1, Math.floor( ( i + 1 ) * points.length / bars ) );
				var peak = 0;

				for ( var j = from; j < to; j++ ) {
					peak = Math.max( peak, points[ j ] );
				}

				var tall = Math.max( 2, ( peak / 100 ) * height );

				g.fillRect( ( i - view.from * bars ) * slot, ( height - tall ) / 2, Math.max( 1, slot - gap ), tall );
			}
		} );
	}

	/**
	 * Moves the edge between the played and the coming part.
	 */
	function paintPlayhead( hero ) {
		if ( ! hero || ! hero.wavePoints ) {
			return;
		}

		var share = hero.share || 0;
		var view = hero.view;
		var before = share < view.from;
		var after = share > view.from + view.span;
		var done = before ? 0 : after ? 100 : ( parseInt( hero.seek.value, 10 ) || 0 ) / 10;

		hero.wave.style.setProperty( '--plp-done', done + '%' );
		hero.wave.parentNode.classList.toggle( 'is-away', before || after );
		hero.zoom.row.style.setProperty( '--plp-share', share );
	}

	/* ------------------------------------------------------------------
	 * Zooming into the waveform
	 *
	 * `hero.view` is the part on screen, as shares of the whole track. The seek slider
	 * then spans that part only, so the same pointer travel means fewer seconds: on a
	 * four-hour mix one step of the full slider is a quarter of a minute.
	 * --------------------------------------------------------------- */

	/** How far one press of a zoom button goes. */
	var ZOOM_STEP = 2;

	/** The position a slider points to, as a share of the whole track. */
	function shareOf( slider ) {
		var share = ( parseInt( slider.value, 10 ) || 0 ) / 1000;
		var view = slider.plpView;

		return view ? view.from + share * view.span : share;
	}

	function putShare( slider, share ) {
		var view = slider.plpView;

		if ( view ) {
			share = ( share - view.from ) / view.span;
		}

		slider.value = String( Math.round( Math.max( 0, Math.min( 1, share ) ) * 1000 ) );
	}

	/**
	 * The smallest part that may fill the panel: about a hundred bars of real data.
	 */
	function leastSpan( hero ) {
		var points = details[ hero.waveFor ] || hero.wavePoints || [];

		return Math.min( 1 / 8, 100 / Math.max( 1, points.length ) );
	}

	function setView( hero, from, span ) {
		span = Math.max( leastSpan( hero ), Math.min( 1, span ) );

		// A hair under the whole would look the same yet still count as zoomed in.
		if ( span > 0.99 ) {
			span = 1;
		}

		from = Math.max( 0, Math.min( 1 - span, from ) );

		var share = hero.share || 0;
		var track = hero.seek.parentNode;

		hero.view = { from: from, span: span };
		hero.seek.plpView = hero.view;
		// Whoever moves away from the playhead wants to look around, not be pulled back.
		hero.follow = share >= from && share <= from + span;

		track.classList.toggle( 'is-zoomed', span < 1 );
		track.style.setProperty( '--plp-from', from );
		track.style.setProperty( '--plp-zoom', 1 / span );

		if ( ! scrubbing ) {
			putShare( hero.seek, share );
		}

		if ( ! hero.wavePoints ) {
			return;
		}

		if ( span < 1 ) {
			loadDetail( hero );
		}

		paintWave( hero );
		paintPlayhead( hero );
		paintZoom( hero );
	}

	/**
	 * Zooms by a factor, keeping one spot of the picture where it is.
	 *
	 * @param {Object} hero   Panel.
	 * @param {number} factor Above 1 goes closer.
	 * @param {number} at     The spot, from 0 (left edge) to 1 (right edge).
	 */
	function zoomBy( hero, factor, at ) {
		var view = hero.view;
		var span = Math.max( leastSpan( hero ), Math.min( 1, view.span / factor ) );

		setView( hero, view.from + at * ( view.span - span ), span );
	}

	/**
	 * Turns the page when the playhead runs out of the part on screen.
	 */
	function followPlayhead( hero ) {
		var view = hero.view;

		if ( ! view || 1 === view.span || scrubbing || hero.seek.plpPinch ) {
			return;
		}

		var end = view.from + view.span;
		var before = hero.share <= view.from && view.from > 0;
		var after = hero.share >= end && end < 1;

		if ( ! before && ! after ) {
			hero.follow = true;
		} else if ( hero.follow ) {
			setView( hero, hero.share - view.span * ( before ? 0.5 : 0.1 ), view.span );
		}
	}

	/**
	 * Fetches the detailed outline, the first time somebody looks closer.
	 */
	function loadDetail( hero ) {
		var id = hero.waveFor;

		if ( undefined !== details[ id ] ) {
			return;
		}

		details[ id ] = null;

		var seconds = parseFloat( hero.seconds ) || 0;

		var show = function ( packed ) {
			var bytes = window.atob( packed );
			var points = [];

			for ( var i = 0; i < bytes.length; i++ ) {
				points.push( bytes.charCodeAt( i ) );
			}

			details[ id ] = points;

			if ( hero.waveFor === id && hero.wavePoints ) {
				paintWave( hero );
				paintZoom( hero );
			}
		};

		request( '/tracks/' + id + '/waveform', { detail: 1 } ).then( function ( data ) {
			if ( data && data.detail ) {
				show( data.detail );
			} else if ( data && data.missing && PLPlayer.nonce && PLPlayer.waveMaker && seconds ) {
				return makeWave( id, seconds ).then( show );
			}
		} ).catch( function () {
			// A dropped connection is worth another try at the next step.
			delete details[ id ];
		} );
	}

	/**
	 * The row under the waveform: where the view stands, and the two buttons.
	 *
	 * Built here rather than in the markup, because it has nothing to do without a
	 * waveform, and that only ever comes from this script.
	 */
	function buildZoom( hero, track ) {
		var make = function ( tag, name, parent ) {
			var node = document.createElement( tag );

			node.className = name;
			parent.appendChild( node );

			return node;
		};

		var row = document.createElement( 'div' );
		var strip = make( 'span', 'plp-hero__strip', row );
		var button = function ( sign, label, factor ) {
			var node = make( 'button', 'plp-hero__zoom-button', row );

			node.type = 'button';
			node.textContent = sign;
			node.title = label;
			node.setAttribute( 'aria-label', label );
			node.addEventListener( 'click', function () {
				var at = ( ( hero.share || 0 ) - hero.view.from ) / hero.view.span;

				// Around the playhead when it is on screen, otherwise around the middle.
				zoomBy( hero, factor, at >= 0 && at <= 1 ? at : 0.5 );
			} );

			return node;
		};

		row.className = 'plp-hero__zoom';
		strip.setAttribute( 'aria-hidden', 'true' );

		hero.zoom = {
			row: row,
			strip: strip,
			pane: make( 'span', 'plp-hero__strip-view', strip ),
			range: make( 'span', 'plp-hero__zoom-range', row ),
			out: button( '−', PLPlayer.i18n.zoomOut, 1 / ZOOM_STEP ),
			closer: button( '+', PLPlayer.i18n.zoomIn, ZOOM_STEP )
		};

		track.parentNode.parentNode.insertBefore( row, track.parentNode.nextSibling );

		wireStrip( hero );
		wireWheel( hero, track );
		wirePinch( hero, track );
	}

	function paintZoom( hero ) {
		var view = hero.view;
		var seconds = parseFloat( hero.seconds ) || 0;
		var zoomed = view.span < 1;

		if ( isFinite( audio.duration ) && audio.duration > 0 && heroOf( currentList ) === hero ) {
			seconds = audio.duration;
		}

		hero.zoom.row.classList.toggle( 'is-zoomed', zoomed );
		hero.zoom.pane.style.left = ( view.from * 100 ) + '%';
		hero.zoom.pane.style.width = ( view.span * 100 ) + '%';
		hero.zoom.range.textContent = zoomed && seconds
			? formatTime( view.from * seconds ) + ' – ' + formatTime( ( view.from + view.span ) * seconds )
			: '';

		// Not `disabled`: that would drop the keyboard focus at the last step.
		hero.zoom.out.setAttribute( 'aria-disabled', zoomed ? 'false' : 'true' );
		hero.zoom.closer.setAttribute( 'aria-disabled', view.span <= leastSpan( hero ) * 1.001 ? 'true' : 'false' );
	}

	/** Dragging the small strip slides the view along the track. */
	function wireStrip( hero ) {
		var strip = hero.zoom.strip;
		var held = false;

		var slide = function ( event ) {
			var box = strip.getBoundingClientRect();

			setView( hero, ( event.clientX - box.left ) / box.width - hero.view.span / 2, hero.view.span );
		};

		strip.addEventListener( 'pointerdown', function ( event ) {
			held = true;

			try {
				strip.setPointerCapture( event.pointerId );
			} catch ( error ) {}

			slide( event );
		} );

		strip.addEventListener( 'pointermove', function ( event ) {
			if ( held ) {
				slide( event );
			}
		} );

		[ 'pointerup', 'pointercancel' ].forEach( function ( name ) {
			strip.addEventListener( name, function () {
				held = false;
			} );
		} );
	}

	/**
	 * Ctrl and the wheel zoom at the pointer, which is also what a trackpad pinch sends.
	 * A sideways wheel slides. The plain wheel keeps scrolling the page.
	 */
	function wireWheel( hero, track ) {
		track.addEventListener( 'wheel', function ( event ) {
			if ( ! hero.wavePoints ) {
				return;
			}

			var box = track.getBoundingClientRect();
			var unit = 1 === event.deltaMode ? 33 : 1;
			var sideways = event.deltaX || ( event.shiftKey ? event.deltaY : 0 );

			if ( event.ctrlKey || event.metaKey ) {
				event.preventDefault();
				zoomBy(
					hero,
					Math.pow( 2, Math.max( -0.6, Math.min( 0.6, -event.deltaY * unit * 0.01 ) ) ),
					Math.max( 0, Math.min( 1, ( event.clientX - box.left ) / box.width ) )
				);
			} else if ( hero.view.span < 1 && Math.abs( sideways ) >= Math.abs( event.shiftKey ? 0 : event.deltaY ) && sideways ) {
				event.preventDefault();
				setView( hero, hero.view.from + ( sideways * unit / box.width ) * hero.view.span, hero.view.span );
			}
		}, { passive: false } );
	}

	/**
	 * Two fingers zoom and slide at once: whatever is under them stays under them.
	 */
	function wirePinch( hero, track ) {
		var fingers = {};
		var held = null;

		var ends = function () {
			var box = track.getBoundingClientRect();

			return Object.keys( fingers ).slice( 0, 2 ).map( function ( key ) {
				return ( fingers[ key ] - box.left ) / box.width;
			} ).sort( function ( a, b ) {
				return a - b;
			} );
		};

		track.addEventListener( 'pointerdown', function ( event ) {
			if ( 'touch' !== event.pointerType || ! hero.wavePoints ) {
				return;
			}

			fingers[ event.pointerId ] = event.clientX;

			if ( 2 !== Object.keys( fingers ).length ) {
				return;
			}

			// The first finger has already begun a seek; it was not meant as one.
			scrubbing = false;
			scrubSlider = null;
			hero.seek.plpPinch = true;
			paintProgress();

			held = ends().map( function ( at ) {
				return hero.view.from + at * hero.view.span;
			} );
		} );

		track.addEventListener( 'pointermove', function ( event ) {
			if ( undefined === fingers[ event.pointerId ] ) {
				return;
			}

			fingers[ event.pointerId ] = event.clientX;

			if ( ! held || 2 !== Object.keys( fingers ).length ) {
				return;
			}

			var now = ends();
			var span = Math.max( leastSpan( hero ), Math.min( 1, ( held[1] - held[0] ) / Math.max( 0.02, now[1] - now[0] ) ) );

			setView( hero, ( held[0] + held[1] ) / 2 - ( ( now[0] + now[1] ) / 2 ) * span, span );
		} );

		[ 'pointerup', 'pointercancel' ].forEach( function ( name ) {
			track.addEventListener( name, function ( event ) {
				delete fingers[ event.pointerId ];
				held = null;

				if ( ! hero.seek.plpPinch || Object.keys( fingers ).length ) {
					return;
				}

				// The slider still reports its own change after the last finger is up.
				window.setTimeout( function () {
					hero.seek.plpPinch = false;
					paintProgress();
				}, 60 );
			} );
		} );
	}

	/**
	 * Draws the track's chapter marks onto the hero seek bar.
	 *
	 * A range input cannot hold children, so the ticks live in a sibling layer stretched
	 * over the same width. They are decorative there — the clickable list is the one
	 * under the row, which works without a steady hand.
	 */
	function paintMarks( item, hero ) {
		if ( ! hero || ! hero.marks ) {
			return;
		}

		hero.marks.textContent = '';

		var markers = readMarkers( item );
		var duration = parseFloat( item.getAttribute( 'data-duration' ) ) || 0;

		if ( ! markers.length || duration <= 0 ) {
			return;
		}

		markers.forEach( function ( marker ) {
			if ( marker.t > duration ) {
				return;
			}

			var tick = document.createElement( 'span' );

			tick.className = 'plp-hero__mark';
			// Follows the zoomed view by itself; see setView().
			tick.style.left = 'calc( ( ' + ( marker.t / duration ).toFixed( 6 ) + ' - var( --plp-from, 0 ) ) * var( --plp-zoom, 1 ) * 100% )';
			tick.title = marker.time + ( marker.label ? ' — ' + marker.label : '' );

			hero.marks.appendChild( tick );
		} );
	}

	/**
	 * The clickable chapter strip under the hero slider.
	 *
	 * Laid out horizontally, wrapping, because time runs horizontally on the slider
	 * right above it — a vertical list would break that correspondence and, with a
	 * long tracklist, push the rest of the player off the screen. The ticks on the
	 * slider stay: they show where the marks are, these say what they are.
	 */
	function paintHeroChapters( item, hero ) {
		if ( ! hero || ! hero.chapters ) {
			return;
		}

		var markers = item ? readMarkers( item ) : [];

		hero.chapters.textContent = '';
		hero.chapters.hidden = ! markers.length;

		markers.forEach( function ( marker ) {
			var chip = document.createElement( 'button' );

			chip.type = 'button';
			chip.className = 'plp-hero__chapter';
			chip.setAttribute( 'data-plp-hero-chapter', String( marker.t ) );

			var time = document.createElement( 'span' );
			time.className = 'plp-hero__chapter-time';
			time.textContent = marker.time || formatTime( marker.t );
			chip.appendChild( time );

			var label = document.createElement( 'span' );
			label.className = 'plp-hero__chapter-label';
			label.textContent = marker.label || '';
			chip.appendChild( label );

			hero.chapters.appendChild( chip );
		} );
	}

	function readMarkers( item ) {
		var raw = item.getAttribute( 'data-markers' );

		if ( ! raw ) {
			return [];
		}

		try {
			var parsed = JSON.parse( raw );

			return Array.isArray( parsed ) ? parsed : [];
		} catch ( error ) {
			return [];
		}
	}

	/* ------------------------------------------------------------------
	 * Marker editing, for whoever may edit the recording
	 *
	 * The controls exist in the markup for everyone but stay hidden until the /me
	 * route says this visitor may edit this very post. That check cannot happen in
	 * PHP: a page cache would freeze one visitor's answer and hand it to the next.
	 * --------------------------------------------------------------- */

	/** Post ID (as string) -> may edit. Absent means "not asked yet". */
	var editRights = {};

	function mayEdit( item ) {
		return item ? true === editRights[ item.getAttribute( 'data-id' ) ] : false;
	}

	function probeRights( list ) {
		// No nonce, no point asking. WordPress REST cookie authentication needs the
		// X-WP-Nonce header, so without one current_user_can() is false there even with
		// a valid session — the answer could only be "no", and a save could not succeed
		// either. This spares every anonymous visitor a request.
		if ( ! PLPlayer.nonce ) {
			return;
		}

		var unknown = qa( '.plp-track', list )
			.map( function ( item ) {
				return item.getAttribute( 'data-id' );
			} )
			.filter( function ( id ) {
				return id && ! ( id in editRights );
			} );

		if ( ! unknown.length ) {
			paintMarkEditor( list );

			return;
		}

		request( '/me', { ids: unknown.join( ',' ) } ).then( function ( data ) {
			// Record the noes too, so a second look does not re-ask.
			unknown.forEach( function ( id ) {
				editRights[ id ] = false;
			} );

			( ( data && data.editable ) || [] ).forEach( function ( id ) {
				editRights[ String( id ) ] = true;
			} );

			paintMarkEditor( list );
		} ).catch( function () {
			// A visitor with no rights is the normal case, not an error worth showing.
		} );
	}

	function paintMarkEditor( list ) {
		// The bar's marker button follows the same rights, whatever the layout.
		paintBarTools();

		var hero = heroOf( list );

		if ( ! hero || ! hero.markEdit || ! hero.markList ) {
			return;
		}

		var item = ( currentList === list ) ? currentItem : null;
		var allowed = mayEdit( item );

		hero.markEdit.hidden = ! allowed;

		if ( ! allowed ) {
			return;
		}

		var markers = readMarkers( item );

		hero.markList.textContent = '';

		markers.forEach( function ( marker, index ) {
			var li = document.createElement( 'li' );
			li.className = 'plp-mark-edit__row';
			li.setAttribute( 'data-plp-mark-row', String( marker.t ) );

			var jump = document.createElement( 'button' );
			jump.type = 'button';
			jump.className = 'plp-mark-edit__time';
			jump.setAttribute( 'data-plp-mark-jump', String( marker.t ) );
			jump.textContent = marker.time || formatTime( marker.t );
			jump.title = PLPlayer.i18n.markJump;
			li.appendChild( jump );

			var name = document.createElement( 'input' );
			name.type = 'text';
			name.className = 'plp-mark-edit__name';
			// The stored name only. The generated "3. rész" belongs in the placeholder,
			// never in the field, or it would be saved as if someone had typed it.
			name.value = marker.l || '';
			name.placeholder = PLPlayer.i18n.markNamePlaceholder.replace( '%d', index + 1 );
			name.setAttribute( 'data-plp-mark-name', String( marker.t ) );
			name.setAttribute( 'aria-label', PLPlayer.i18n.markName );
			li.appendChild( name );

			var remove = document.createElement( 'button' );
			remove.type = 'button';
			remove.className = 'plp-mark-edit__remove';
			remove.setAttribute( 'data-plp-mark-remove', String( marker.t ) );
			remove.setAttribute( 'aria-label', PLPlayer.i18n.markRemove );
			remove.innerHTML = '<span class="plp-icon plp-icon--close" aria-hidden="true"></span>';
			li.appendChild( remove );

			hero.markList.appendChild( li );
		} );
	}

	/**
	 * The marker list as the server wants it: bare seconds and labels.
	 */
	function markerPayload( item ) {
		return readMarkers( item ).map( function ( marker ) {
			return { t: marker.t, l: marker.l || '' };
		} );
	}

	/**
	 * Writes the marker list.
	 *
	 * `toBar`: the change came from the sticky bar or the keyboard, where the panel's
	 * note may well be out of sight, so the outcome is shown above the bar as well.
	 */
	function saveMarkers( item, list, markers, note, toBar ) {
		var hero = heroOf( list );
		var id = item.getAttribute( 'data-id' );

		var tell = function ( text, keep ) {
			if ( hero && hero.markNote ) {
				flashText( hero.markNote, text, keep ? 0 : 6000 );
			}

			if ( toBar ) {
				barNote( text, keep );
			}
		};

		tell( PLPlayer.i18n.saving, true );

		return request( '/tracks/' + id + '/markers', null, {
			method: 'POST',
			body: { markers: markers }
		} ).then( function ( data ) {
			// The server's cleaned list wins: it de-duplicates and sorts, so the screen
			// must show what was actually stored rather than what we sent.
			item.setAttribute( 'data-markers', JSON.stringify( data.markers || [] ) );

			paintMarks( item, hero );
			paintHeroChapters( item, hero );
			paintChapters( item );
			paintMarkEditor( list );

			tell( note || PLPlayer.i18n.markSaved );
		} ).catch( function () {
			// Kept on screen: this one needs the visitor to act.
			tell( PLPlayer.i18n.markFailed, true );
		} );
	}

	function addMarkerHere( item, list, toBar ) {
		var at = Math.max( 0, Math.floor( audio.currentTime || 0 ) );
		var markers = markerPayload( item );

		var clash = markers.some( function ( marker ) {
			return marker.t === at;
		} );

		if ( clash ) {
			var hero = heroOf( list );

			if ( hero && hero.markNote ) {
				flashText( hero.markNote, PLPlayer.i18n.markExists, 6000 );
			}

			if ( toBar ) {
				barNote( PLPlayer.i18n.markExists );
			}

			return;
		}

		markers.push( { t: at, l: '' } );

		saveMarkers(
			item,
			list,
			markers,
			PLPlayer.i18n.markAdded.replace( '%s', formatTime( at ) ),
			toBar
		);
	}

	function removeMarker( item, list, at ) {
		saveMarkers(
			item,
			list,
			markerPayload( item ).filter( function ( marker ) {
				return marker.t !== at;
			} ),
			PLPlayer.i18n.markRemoved
		);
	}

	function renameMarker( item, list, at, label ) {
		var markers = markerPayload( item );
		var changed = false;

		markers.forEach( function ( marker ) {
			if ( marker.t === at && marker.l !== label ) {
				marker.l = label;
				changed = true;
			}
		} );

		if ( ! changed ) {
			return;
		}

		saveMarkers( item, list, markers, PLPlayer.i18n.markSaved );
	}

	/**
	 * Rebuilds the chapter list under a row, so it matches the markers after an edit.
	 *
	 * The row title doubles as the disclosure control, and it only exists in that form
	 * when there is something to disclose — so going from none to some, or back, means
	 * swapping that element too.
	 */
	function paintChapters( item ) {
		var markers = readMarkers( item );
		var existing = q( '[data-plp-chapters]', item );

		if ( existing ) {
			existing.remove();
		}

		var meta = q( '.plp-track__meta', item );
		var title = q( '.plp-track__title', item );

		if ( meta && title ) {
			var wantToggle = markers.length > 0;
			var isToggle = title.hasAttribute( 'data-plp-chapters-toggle' );

			if ( wantToggle !== isToggle ) {
				var replacement;

				if ( wantToggle ) {
					replacement = document.createElement( 'button' );
					replacement.type = 'button';
					replacement.className = 'plp-track__title plp-track__title--toggle';
					replacement.setAttribute( 'aria-expanded', 'false' );
					replacement.setAttribute( 'data-plp-chapters-toggle', '' );
					replacement.textContent = title.textContent;

					var caret = document.createElement( 'span' );
					caret.className = 'plp-track__caret';
					caret.setAttribute( 'aria-hidden', 'true' );
					replacement.appendChild( caret );
				} else {
					replacement = document.createElement( 'span' );
					replacement.className = 'plp-track__title';
					replacement.textContent = title.textContent;
				}

				title.replaceWith( replacement );
			}
		}

		if ( ! markers.length ) {
			return;
		}

		var chapters = document.createElement( 'ol' );
		chapters.className = 'plp-chapters';
		chapters.setAttribute( 'data-plp-chapters', '' );
		chapters.hidden = true;

		markers.forEach( function ( marker ) {
			var li = document.createElement( 'li' );
			var jump = document.createElement( 'button' );

			jump.type = 'button';
			jump.className = 'plp-chapters__jump';
			jump.setAttribute( 'data-plp-chapter', marker.t );

			var time = document.createElement( 'span' );
			time.className = 'plp-chapters__time';
			time.textContent = marker.time || formatTime( marker.t );
			jump.appendChild( time );

			var label = document.createElement( 'span' );
			label.className = 'plp-chapters__label';
			label.textContent = marker.label || '';
			jump.appendChild( label );

			li.appendChild( jump );
			chapters.appendChild( li );
		} );

		item.appendChild( chapters );
	}

	/**
	 * Plays a track from a given second.
	 */
	function seekTo( item, list, seconds ) {
		var wasCurrent = ( item === currentItem );

		if ( ! wasCurrent ) {
			select( item, list, true );
		} else if ( audio.paused ) {
			prepareEq();
			audio.play().catch( function () {} );
		}

		var apply = function () {
			if ( isFinite( audio.duration ) && seconds < audio.duration ) {
				audio.currentTime = seconds;
			}
		};

		if ( audio.readyState >= 1 ) {
			apply();
		} else {
			var once = function () {
				audio.removeEventListener( 'loadedmetadata', once );
				apply();
			};

			audio.addEventListener( 'loadedmetadata', once );
		}
	}

	/**
	 * Mirrors a row's like and play numbers into the panel.
	 *
	 * The row stays the single source of truth for counters, so there is only ever one
	 * place that has to be kept correct.
	 */
	function syncHeroStats( item, hero ) {
		if ( ! hero || ! item ) {
			return;
		}

		var rowLike = q( '.plp-like', item );
		var rowLikes = q( '.plp-like__count', item );
		var rowPlays = q( '.plp-plays__count', item );

		if ( hero.like && rowLike ) {
			var pressed = 'true' === rowLike.getAttribute( 'aria-pressed' );

			hero.like.setAttribute( 'aria-pressed', pressed ? 'true' : 'false' );
			hero.like.setAttribute( 'aria-label', pressed ? PLPlayer.i18n.unlike : PLPlayer.i18n.like );
		}

		if ( hero.likes && rowLikes ) {
			hero.likes.textContent = rowLikes.textContent;
		}

		if ( hero.plays && rowPlays ) {
			hero.plays.textContent = rowPlays.textContent;
		}
	}

	/* ------------------------------------------------------------------
	 * Listening depth
	 *
	 * Two things get measured: how many seconds actually elapsed, and which of the
	 * track's twenty slices were heard. Both are accumulated in the browser and sent in
	 * one beacon when playback stops, rather than pinged continuously.
	 * --------------------------------------------------------------- */

	var BUCKETS = 20;
	var progress = { id: null, seconds: 0, buckets: {}, lastTime: 0 };

	function resetProgress( id ) {
		progress = { id: id, seconds: 0, buckets: {}, lastTime: 0 };
	}

	function trackProgress() {
		if ( ! currentItem ) {
			return;
		}

		var id = currentItem.getAttribute( 'data-id' );

		if ( progress.id !== id ) {
			flushProgress();
			resetProgress( id );
		}

		var now = audio.currentTime;
		var delta = now - progress.lastTime;

		// Only forward movement of roughly one tick counts. A jump means the visitor
		// dragged the slider, and skipped audio was never heard.
		if ( delta > 0 && delta < 2 ) {
			progress.seconds += delta;
		}

		progress.lastTime = now;

		var duration = audio.duration;

		if ( isFinite( duration ) && duration > 0 ) {
			var bucket = Math.min( BUCKETS - 1, Math.floor( ( now / duration ) * BUCKETS ) );
			progress.buckets[ bucket ] = true;
		}
	}

	/**
	 * Sends what was heard since the last report.
	 *
	 * @param {boolean} ended The audio reached its end by itself. Sent even with
	 *                        nothing else to report: the browser fires `pause` right
	 *                        before `ended`, and that already emptied the tally.
	 */
	function flushProgress( ended ) {
		var id = progress.id;
		var seconds = Math.round( progress.seconds );
		var buckets = Object.keys( progress.buckets );

		if ( ! id || ( ! ended && seconds < 3 && ! buckets.length ) ) {
			return;
		}

		var body = new URLSearchParams();
		body.set( 'seconds', seconds );
		body.set( 'buckets', buckets.join( ',' ) );

		if ( ended ) {
			body.set( 'ended', '1' );
		}

		var url = endpoint( '/tracks/' + id + '/progress', null );

		// sendBeacon survives the page being closed and never blocks it. It cannot set
		// headers, which is fine — this route needs none.
		var sent = false;

		if ( navigator.sendBeacon ) {
			try {
				sent = navigator.sendBeacon( url, body );
			} catch ( error ) {
				sent = false;
			}
		}

		if ( ! sent ) {
			fetch( url, {
				method: 'POST',
				body: body,
				credentials: 'same-origin',
				keepalive: true
			} ).catch( function () {} );
		}

		progress.seconds = 0;
		progress.buckets = {};
	}

	/* ------------------------------------------------------------------
	 * Live equalizer
	 *
	 * Reads the real signal through the Web Audio API rather than faking motion.
	 * Two things this has to survive:
	 *
	 * - Routing the element through a graph means we must reconnect it to the speakers,
	 *   otherwise the sound disappears.
	 * - A file served from another origin without CORS headers reads as pure silence.
	 *   We do NOT set crossOrigin on the element, because that would break playback
	 *   outright on servers that send no CORS headers — a decoration must never cost
	 *   the audio. Instead, if the analyser stays flat while something is clearly
	 *   playing, the canvas simply stays hidden.
	 * --------------------------------------------------------------- */

	var viz = {
		ctx: null,
		analyser: null,
		data: null,
		frame: null,
		// When the analyser last went completely quiet during playback, 0 if it is not.
		flatSince: 0,
		failed: false,
		// Smoothed bar levels, so the meter falls instead of strobing.
		levels: null,
		// How far a bar falls in one frame, scaled to the time since the last one.
		decay: 0.88,
		// Follows the playing track, which is what ties the visualiser to the panel.
		hue: 250,
		// The canvas currently being drawn on, so a loop that outlives its player
		// can let go of it.
		canvas: null,
		// Timestamp of the last drawn frame.
		last: 0,
		// Phone-sized screen: fewer pixels and a coarser wave.
		small: false,
		// Colours resolved once per track rather than per frame.
		colours: null,
		// The wave bands, and the light rings a beat sends out from the middle.
		bands: null,
		rings: [ -1, -1, -1 ],
		// Sparks thrown up from the crest on a beat, and the crest they start from.
		sparks: [],
		crest: null,
		crestSteps: 0,
		beat: false,
		// Beat detection: the bass right now against its own recent average.
		spectrum: null,
		bassAverage: 0,
		bassBefore: 0,
		lastBeat: 0,
		// 1 on a beat, then falling back to 0.
		pulse: 0,
		// Height of the sticky bar, which the waves rise from rather than hide behind.
		floor: 0,
		// Gradients, rebuilt only when the size or the colour changes.
		paints: null
	};

	var reducedMotion = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	/**
	 * The visualiser mode of the player that is playing: no, yes, always or hero.
	 *
	 * It is the shortcode's `equalizer` attribute, carried in the player's config so
	 * every layout has it, not only the hero one. Markup cached from before 1.14.1 has
	 * no `eq` key; for that the old reading off the panel canvas still applies.
	 */
	function eqMode() {
		if ( ! currentList ) {
			return 'no';
		}

		var mode = config( currentList ).eq;

		if ( mode ) {
			return mode;
		}

		var panel = q( '[data-plp-eq]', currentList );

		if ( ! panel ) {
			return 'yes';
		}

		if ( 'hero' === panel.getAttribute( 'data-plp-eq-where' ) ) {
			return 'hero';
		}

		return '1' === panel.getAttribute( 'data-plp-eq-force' ) ? 'always' : 'yes';
	}

	/**
	 * The canvas the visualiser draws on, or null when this player has none.
	 *
	 * The page-level ambient canvas is the default. The old in-panel canvas stays
	 * supported for `equalizer="hero"`, because someone may want the compact version
	 * inside the panel rather than across the page. With `equalizer="no"` there is
	 * nothing to draw on, which is what keeps the audio graph and the loop from
	 * ever starting.
	 */
	function eqCanvas() {
		var mode = eqMode();

		if ( 'no' === mode ) {
			return null;
		}

		var panel = q( '[data-plp-eq]', currentList );

		if ( 'hero' === mode ) {
			return panel;
		}

		return q( '#plp-ambient' ) || panel;
	}

	function isAmbient( canvas ) {
		return !! ( canvas && 'plp-ambient' === canvas.id );
	}

	/**
	 * Whether motion is allowed here.
	 *
	 * The reduced-motion preference is honoured by default. It is worth knowing how
	 * often this fires: on Windows, turning off "animation effects" sets it, so a
	 * visitor can have it on without ever having thought about accessibility. That is
	 * why `equalizer="always"` exists — the owner can decide the equalizer is the
	 * point of the panel rather than decoration.
	 */
	function eqAllowed() {
		return ! reducedMotion || 'always' === eqMode();
	}

	function ensureAnalyser() {
		if ( viz.analyser || viz.failed ) {
			return ! viz.failed;
		}

		var Ctx = window.AudioContext || window.webkitAudioContext;

		if ( ! Ctx ) {
			viz.failed = true;

			return false;
		}

		try {
			if ( ! viz.ctx ) {
				viz.ctx = new Ctx();
			}

			var source = viz.ctx.createMediaElementSource( audio );

			viz.analyser = viz.ctx.createAnalyser();
			viz.analyser.fftSize = 128;
			viz.analyser.smoothingTimeConstant = 0.78;

			source.connect( viz.analyser );
			// Back to the speakers, or nothing would be audible from here on.
			viz.analyser.connect( viz.ctx.destination );

			viz.data = new Uint8Array( viz.analyser.frequencyBinCount );
		} catch ( error ) {
			viz.failed = true;
			viz.analyser = null;

			return false;
		}

		return true;
	}

	function drawEq( now ) {
		var canvas = eqAllowed() ? eqCanvas() : null;

		// The playing player can change under a running loop: from one with the
		// visualiser to one without, or from the panel to the page. Let go of the old
		// canvas instead of leaving its last frame frozen on screen.
		if ( canvas !== viz.canvas ) {
			if ( viz.canvas ) {
				viz.canvas.classList.remove( 'is-live' );
			}

			viz.canvas = canvas;

			if ( canvas && ! audio.paused ) {
				canvas.classList.add( 'is-live' );
			}

			if ( isAmbient( canvas ) ) {
				// Drawing under reduced motion means the owner asked for `always`, which
				// the stylesheet's reduced-motion rule has to let through.
				canvas.classList.toggle( 'is-forced', reducedMotion );
			}
		}

		if ( ! canvas || ! viz.analyser ) {
			viz.frame = null;

			return;
		}

		viz.frame = window.requestAnimationFrame( drawEq );

		var ambient = isAmbient( canvas );

		// A frame budget. The ambient layer is soft and slow, so 30 frames a second
		// look the same as 60 and leave the page twice the room. The panel version is
		// held at 60 so a 144 Hz screen does not draw it 144 times a second.
		if ( viz.last && now - viz.last < ( ambient ? 29 : 12 ) ) {
			return;
		}

		var elapsed = viz.last ? now - viz.last : 16.7;

		viz.last = now;
		// The fall is per frame, so it is scaled to the time that passed: the meter
		// then drops at the same speed whatever the frame rate.
		viz.decay = Math.pow( 0.88, Math.min( 4, elapsed / 16.7 ) );

		viz.analyser.getByteFrequencyData( viz.data );

		var total = 0;
		var i;

		for ( i = 0; i < viz.data.length; i++ ) {
			total += viz.data[ i ];
		}

		if ( 0 === total ) {
			// Only count silence against us while something is actually playing; a
			// paused moment is not evidence of anything.
			if ( ! audio.paused && ! viz.flatSince ) {
				viz.flatSince = now;
			}

			// Three seconds of complete silence during playback means the analyser
			// cannot see this file — give up rather than leave a dead row sitting there.
			if ( viz.flatSince && now - viz.flatSince > 3000 ) {
				canvas.hidden = true;
				stopEq();

				return;
			}
		} else {
			viz.flatSince = 0;
			canvas.hidden = false;
		}

		var width = canvas.clientWidth;
		var height = canvas.clientHeight;
		var ratio = window.devicePixelRatio || 1;

		if ( ambient ) {
			// Soft light has no detail to lose, so it is drawn small and the browser
			// stretches it. The size is capped outright: a 4K screen costs no more
			// than a laptop.
			ratio = Math.min( 1, ( viz.small ? 480 : 960 ) / Math.max( 1, width ) );
		}

		if ( canvas.width !== Math.round( width * ratio ) || canvas.height !== Math.round( height * ratio ) ) {
			canvas.width = Math.round( width * ratio );
			canvas.height = Math.round( height * ratio );
			viz.floor = bar ? bar.offsetHeight : 0;
			viz.paints = null;
		}

		var g = canvas.getContext( '2d' );

		g.setTransform( ratio, 0, 0, ratio, 0, 0 );
		g.clearRect( 0, 0, width, height );

		if ( ambient ) {
			drawAmbientFrame( g, width, height, now, Math.min( 100, elapsed ) );
		} else {
			drawPanelFrame( g, width, height );
		}
	}

	/**
	 * One bar's level, smoothed.
	 *
	 * Raw frame-to-frame values jump hard enough to read as flicker — which is what
	 * the panel version did. Attack stays immediate so a beat still lands, but the
	 * fall is slowed, the way a real meter behaves.
	 */
	function levelAt( index, count ) {
		// The top of the spectrum is mostly empty on music and would leave a dead tail.
		var bin = Math.floor( ( index / count ) * ( viz.data.length * 0.72 ) );

		// A single bin rarely fills to 255 on real music, so without a little headroom
		// the top of the range would never be reached at all.
		var target = Math.min( 1, ( viz.data[ bin ] / 255 ) * 1.35 );

		if ( ! viz.levels || viz.levels.length !== count ) {
			viz.levels = new Float32Array( count );
		}

		var falling = viz.levels[ index ] * viz.decay;

		viz.levels[ index ] = target > falling ? target : falling;

		return viz.levels[ index ];
	}

	/**
	 * The ladder colours of the panel version.
	 *
	 * Resolved once per player and hue. This used to call getComputedStyle on every
	 * frame, which makes the browser settle the page's styles sixty times a second.
	 */
	function ladderColours() {
		var cached = viz.colours;

		if ( cached && cached.list === currentList && cached.hue === viz.hue ) {
			return cached;
		}

		var styles = getComputedStyle( currentList || document.body );
		var hue = viz.hue;

		viz.colours = {
			list: currentList,
			hue: hue,
			low: styles.getPropertyValue( '--plp-eq-low' ).trim() || '#1fe06b',
			mid: styles.getPropertyValue( '--plp-eq-mid' ).trim() || '#ffcf1a',
			high: styles.getPropertyValue( '--plp-eq-high' ).trim() || '#ff3b2f'
		};

		return viz.colours;
	}

	/**
	 * The compact in-panel version, kept for `equalizer="hero"`.
	 */
	function drawPanelFrame( g, width, height ) {
		var colours = ladderColours();

		// One gradient spanning the full height, so a bar's colour is decided by how far
		// it reaches rather than by which bar it is: quiet stays green, louder passes
		// through amber, peaks touch red. That is how a mixer's LED ladder behaves, and
		// it reads at a glance without a legend.
		var ladder = g.createLinearGradient( 0, height, 0, 0 );

		ladder.addColorStop( 0, colours.low );
		ladder.addColorStop( 0.55, colours.low );
		ladder.addColorStop( 0.72, colours.mid );
		ladder.addColorStop( 0.88, colours.mid );
		ladder.addColorStop( 1, colours.high );

		g.fillStyle = ladder;

		var bars = 48;
		var slot = width / bars;
		var barWidth = Math.max( 2, slot - 2 );

		for ( var i = 0; i < bars; i++ ) {
			var barHeight = Math.max( 1, levelAt( i, bars ) * height );

			g.fillRect( i * slot + ( slot - barWidth ) / 2, height - barHeight, barWidth, barHeight );
		}
	}

	/**
	 * The ambient version: three layers of light rolling behind the page.
	 *
	 * The spectrum is mirrored around the middle, bass in the centre and treble at the
	 * edges, and drawn as soft waves instead of bars. Every beat lifts the whole thing
	 * and sends a ring of light outwards along the waves, so the rhythm is visible
	 * even out of the corner of an eye. The edges glow like neon, and sparks fly off the
	 * crest on the beat.
	 *
	 * Cheap on purpose: a few paths and a glow per frame on a small canvas, gradients
	 * cached, no blur, no shadow, no library.
	 */
	var WAVE_BANDS = 14;

	// Back to front: how tall, how fast it drifts, how much detail, colour shift, opacity.
	var WAVES = [
		{ tall: 1, drift: 0.00031, swell: 9, shift: 75, alpha: 0.4 },
		{ tall: 0.76, drift: -0.00043, swell: 14, shift: 38, alpha: 0.46 },
		{ tall: 0.52, drift: 0.00057, swell: 20, shift: 0, alpha: 0.55 }
	];

	/**
	 * Listens for the beat.
	 *
	 * Reads decibels rather than the byte data: a loud master pins the lowest byte at
	 * 255 for the whole track, and a value that never moves has no beat in it.
	 */
	function trackBeat( now, elapsed ) {
		if ( ! viz.spectrum ) {
			viz.spectrum = new Float32Array( viz.analyser.frequencyBinCount );
		}

		viz.analyser.getFloatFrequencyData( viz.spectrum );

		// The lowest bin is everything under ~170 Hz: the kick and the bass line.
		var bass = Math.pow( 10, viz.spectrum[ 0 ] / 20 ) || 0;

		viz.pulse *= Math.exp( -elapsed / 240 );

		// A beat is bass that is above its average and still climbing; a held bass note
		// is only the first. The gap keeps the pulse under four a second, whatever the
		// music does.
		var climbing = bass > viz.bassBefore * 1.06;

		viz.bassBefore = bass;

		if ( climbing && bass > 0.004 && bass > viz.bassAverage * 1.1 && now - viz.lastBeat > 280 ) {
			viz.lastBeat = now;
			viz.pulse = 1;
			viz.beat = true;

			// The ring that has travelled furthest makes way for the new one.
			var oldest = 0;

			for ( var i = 0; i < viz.rings.length; i++ ) {
				if ( viz.rings[ i ] < 0 ) {
					oldest = i;
					break;
				}

				if ( viz.rings[ i ] > viz.rings[ oldest ] ) {
					oldest = i;
				}
			}

			viz.rings[ oldest ] = 0;
		}

		viz.bassAverage += ( bass - viz.bassAverage ) * Math.min( 1, elapsed / 420 );
	}

	/**
	 * One smoothed level per band, spaced the way ears hear: narrow at the bass.
	 */
	function readBands() {
		var bins = viz.data.length * 0.72;

		if ( ! viz.bands ) {
			viz.bands = new Float32Array( WAVE_BANDS );
		}

		for ( var i = 0; i < WAVE_BANDS; i++ ) {
			var from = Math.floor( Math.pow( bins, i / WAVE_BANDS ) ) - 1;
			var to = Math.max( from + 1, Math.floor( Math.pow( bins, ( i + 1 ) / WAVE_BANDS ) ) - 1 );
			var sum = 0;

			for ( var bin = from; bin < to; bin++ ) {
				sum += viz.data[ bin ];
			}

			// Squared for contrast, with the naturally quieter treble lifted.
			var level = sum / ( to - from ) / 255;
			var target = Math.min( 1, level * level * ( 0.8 + ( i / WAVE_BANDS ) * 1.3 ) );
			var falling = viz.bands[ i ] * viz.decay;

			viz.bands[ i ] = target > falling ? target : falling;
		}
	}

	/**
	 * The gradients for the current size and colour.
	 */
	function wavePaints( g, width, height, ground ) {
		if ( viz.paints && viz.paints.hue === viz.hue ) {
			return viz.paints;
		}

		// The layers fan out towards violet and pink. From a warm colour that is down
		// the wheel: going up would lead through olive green, which looks like mud.
		var turn = viz.hue < 100 ? -1 : 1;
		var glow = g.createRadialGradient( 0, 0, 0, 0, 0, 1 );

		glow.addColorStop( 0, 'hsla(' + ( viz.hue + 20 * turn ) + ', 95%, 64%, 0.6)' );
		glow.addColorStop( 0.45, 'hsla(' + viz.hue + ', 90%, 56%, 0.17)' );
		glow.addColorStop( 1, 'hsla(' + viz.hue + ', 90%, 50%, 0)' );

		viz.paints = {
			hue: viz.hue,
			glow: glow,
			waves: WAVES.map( function ( wave ) {
				var hue = viz.hue + ( wave.shift * turn );
				var fill = g.createLinearGradient( 0, ground - ( ground * wave.tall ), 0, ground );

				fill.addColorStop( 0, 'hsla(' + ( hue + 14 * turn ) + ', 100%, 66%, 0.95)' );
				fill.addColorStop( 0.55, 'hsla(' + hue + ', 95%, 55%, 0.5)' );
				fill.addColorStop( 1, 'hsla(' + hue + ', 90%, 42%, 0.1)' );

				return {
					fill: fill,
					crest: 'hsl(' + ( hue + 14 * turn ) + ', 100%, 78%)',
					// The core of the neon edge: nearly white, tinted just enough to belong.
					hot: 'hsl(' + ( hue + 14 * turn ) + ', 100%, 92%)'
				};
			} )
		};

		return viz.paints;
	}

	/**
	 * Puts one wave's outline into the current path, left to right.
	 */
	function traceWave( g, wave, width, ground, now, crest ) {
		var steps = viz.small ? 40 : 72;
		var room = ground * 0.86 * wave.tall;
		var previousX = 0;
		var previousY = 0;

		for ( var i = 0; i <= steps; i++ ) {
			var across = ( i / steps ) * 2 - 1;
			// 0 in the middle, 1 at either edge.
			var out = Math.abs( across );
			var at = out * ( WAVE_BANDS - 1 );
			var band = Math.min( WAVE_BANDS - 2, Math.floor( at ) );
			var level = viz.bands[ band ] + ( viz.bands[ band + 1 ] - viz.bands[ band ] ) * ( at - band );
			var sway = Math.sin( across * wave.swell + now * wave.drift * 6 );
			var lift = 0.07 + ( level * ( 0.56 + sway * 0.26 ) ) + ( sway * 0.025 );

			lift += viz.pulse * 0.13 * ( 1 - out );

			for ( var r = 0; r < viz.rings.length; r++ ) {
				if ( viz.rings[ r ] >= 0 ) {
					var gap = ( out - viz.rings[ r ] ) / 0.1;

					lift += 0.24 * ( 1 - viz.rings[ r ] * 0.75 ) * Math.exp( -gap * gap );
				}
			}

			var x = ( i / steps ) * width;
			// Eased into the ceiling, so a loud passage rounds off instead of going flat.
			var y = ground - ( 1 - Math.exp( -1.5 * Math.max( 0, lift ) ) ) * room;

			if ( crest ) {
				crest[ i * 2 ] = x;
				crest[ i * 2 + 1 ] = y;
			}

			if ( 0 === i ) {
				g.moveTo( x, y );
			} else {
				// Curving through the midpoints is what turns the steps into a wave.
				g.quadraticCurveTo( previousX, previousY, ( previousX + x ) / 2, ( previousY + y ) / 2 );
			}

			previousX = x;
			previousY = y;
		}

		g.lineTo( previousX, previousY );
	}

	function drawAmbientFrame( g, width, height, now, elapsed ) {
		var ground = Math.max( 1, height - viz.floor );
		var paints = wavePaints( g, width, height, ground );
		var i;

		trackBeat( now, elapsed );
		readBands();

		for ( i = 0; i < viz.rings.length; i++ ) {
			if ( viz.rings[ i ] >= 0 ) {
				viz.rings[ i ] += elapsed / 1100;

				if ( viz.rings[ i ] > 1.25 ) {
					viz.rings[ i ] = -1;
				}
			}
		}

		// Light adds up where the layers cross, instead of one covering the other.
		g.globalCompositeOperation = 'lighter';

		// The glow breathing up from the middle. One unit circle, stretched to fit.
		g.save();
		g.translate( width / 2, ground );
		g.scale( width * ( 0.36 + viz.pulse * 0.08 ), ground * ( 0.72 + viz.pulse * 0.2 ) );
		g.globalAlpha = 0.35 + viz.pulse * 0.45;
		g.fillStyle = paints.glow;
		g.fillRect( -1, -1, 2, 1 );
		g.restore();

		if ( ! viz.crest ) {
			viz.crest = new Float32Array( 2 * 73 );
		}

		g.lineJoin = 'round';

		for ( i = 0; i < WAVES.length; i++ ) {
			g.beginPath();
			// The tallest wave is the one the sparks fly from.
			traceWave( g, WAVES[ i ], width, ground, now, 0 === i ? viz.crest : null );

			// The lit edge first, while the path is still open at the bottom. Three strokes,
			// wide and faint to narrow and hot, make a neon tube without any blur.
			g.strokeStyle = paints.waves[ i ].crest;
			g.lineWidth = 9;
			g.globalAlpha = 0.1 + viz.pulse * 0.16;
			g.stroke();
			g.lineWidth = 4;
			g.globalAlpha = 0.26 + viz.pulse * 0.3;
			g.stroke();
			g.strokeStyle = paints.waves[ i ].hot;
			g.lineWidth = 1.5;
			g.globalAlpha = 0.75 + viz.pulse * 0.25;
			g.stroke();

			g.lineTo( width, ground );
			g.lineTo( 0, ground );
			g.closePath();
			g.globalAlpha = WAVES[ i ].alpha + viz.pulse * 0.12;
			g.fillStyle = paints.waves[ i ].fill;
			g.fill();
		}

		throwSparks( g, paints.waves[ 0 ].hot, ground, elapsed );

		g.globalAlpha = 1;
		g.globalCompositeOperation = 'source-over';
	}

	/**
	 * Sparks off the crest: a handful on every beat, thrown up, pulled back by gravity,
	 * gone in a second. Added to the same additive pass as the waves, so they glow.
	 */
	function throwSparks( g, colour, ground, elapsed ) {
		var i;

		if ( viz.beat ) {
			viz.beat = false;

			var wanted = viz.small ? 3 : 8;

			for ( i = 0; i < wanted && viz.sparks.length < 48; i++ ) {
				var at = Math.floor( Math.random() * ( viz.small ? 41 : 73 ) );
				var y = viz.crest[ at * 2 + 1 ];

				// A crest lying on the ground has nothing to throw.
				if ( y < ground - 8 ) {
					viz.sparks.push( {
						x: viz.crest[ at * 2 ],
						y: y,
						vx: ( Math.random() - 0.5 ) * 0.05,
						vy: -( 0.07 + Math.random() * 0.17 ),
						life: 1,
						size: 1 + Math.random() * 1.6
					} );
				}
			}
		}

		g.fillStyle = colour;

		for ( i = viz.sparks.length - 1; i >= 0; i-- ) {
			var spark = viz.sparks[ i ];

			spark.life -= elapsed / 1000;

			if ( spark.life <= 0 ) {
				viz.sparks.splice( i, 1 );
				continue;
			}

			spark.vy += elapsed * 0.00022;
			spark.x += spark.vx * elapsed;
			spark.y += spark.vy * elapsed;

			g.globalAlpha = spark.life;
			// Stretched along the way it is moving, so it reads as a streak.
			g.fillRect( spark.x - spark.size / 2, spark.y, spark.size, spark.size * ( 1.5 + Math.abs( spark.vy ) * 14 ) );
		}
	}

	/**
	 * Builds the audio graph, and must run BEFORE playback starts.
	 *
	 * Connecting an element that is already playing hands back silence in Chrome — the
	 * analyser reports zeros while the sound comes out fine, which looks exactly like a
	 * CORS problem and is not one. Called from the click handlers, before play().
	 */
	function prepareEq() {
		if ( viz.failed || viz.analyser || ! eqCanvas() || ! eqAllowed() ) {
			return;
		}

		var Ctx = window.AudioContext || window.webkitAudioContext;

		if ( ! Ctx ) {
			viz.failed = true;

			return;
		}

		if ( ! viz.ctx ) {
			try {
				viz.ctx = new Ctx();
			} catch ( error ) {
				viz.failed = true;

				return;
			}
		}

		// The decisive guard. Routing the element into a context that is not running
		// sends the sound into a dead graph, and createMediaElementSource cannot be
		// undone — the element would be silent for the rest of the page. So we only
		// wire it up once the context is genuinely running, ask for a resume otherwise,
		// and let the equalizer sit out this play. A decoration must never be able to
		// cost the audio.
		if ( 'running' !== viz.ctx.state ) {
			viz.ctx.resume().catch( function () {} );

			return;
		}

		ensureAnalyser();
	}

	function startEq() {
		if ( ! eqCanvas() || viz.failed || ! eqAllowed() ) {
			return;
		}

		// Never build the graph from here. This runs on the play event, when the
		// element is already going: tapping it that late yields silence in Chrome,
		// and a suspended context would take the sound with it. prepareEq() owns
		// the wiring, and it runs before play(). No analyser simply means no bars.
		if ( ! viz.analyser ) {
			return;
		}

		if ( 'suspended' === viz.ctx.state ) {
			viz.ctx.resume().catch( function () {} );
		}

		if ( null === viz.frame ) {
			viz.flatSince = 0;
			viz.last = 0;
			// Picked up fresh on each start, so a changed theme or palette shows.
			viz.colours = null;
			viz.paints = null;
			viz.floor = bar ? bar.offsetHeight : 0;
			viz.small = window.innerWidth < 768 ||
				!! ( window.matchMedia && window.matchMedia( '(pointer: coarse)' ).matches );
			viz.frame = window.requestAnimationFrame( drawEq );
		}
	}

	function stopEq() {
		if ( null !== viz.frame ) {
			window.cancelAnimationFrame( viz.frame );
			viz.frame = null;
		}
	}

	function fadeEq() {
		stopEq();

		var canvas = viz.canvas || eqCanvas();

		if ( canvas ) {
			canvas.classList.remove( 'is-live' );
		}
	}

	/* ------------------------------------------------------------------
	 * Sticky bar
	 * --------------------------------------------------------------- */

	function showBar() {
		if ( ! bar ) {
			return;
		}

		bar.hidden = false;
		reserveBarSpace();
	}

	/**
	 * Keeps the page from ending underneath the bar.
	 *
	 * The bar is fixed to the bottom of the viewport, so without this the last track
	 * and the "load more" button sit behind it — worst on phones, where the bar wraps
	 * onto two rows and is twice as tall.
	 */
	function reserveBarSpace() {
		if ( ! bar || bar.hidden ) {
			return;
		}

		document.body.style.paddingBottom = bar.offsetHeight + 'px';
	}

	function paintBar( item ) {
		if ( ! bar ) {
			return;
		}

		var cover = item.getAttribute( 'data-cover' );

		els.title.textContent = item.getAttribute( 'data-title' ) || '';
		els.artist.textContent = item.getAttribute( 'data-artist' ) || '';
		els.cover.src = cover || '';
		els.cover.alt = '';

		// The bar's panel names the track it opened for; a new track makes it stale.
		if ( els.picker && ! els.picker.hidden && pickerTrack !== item ) {
			closePicker( null );
		}

		paintBarTools();
	}

	/**
	 * Shows the bar's editing tools only where they can work: "add to playlist" for
	 * editors (its markup is printed for nobody else), the marker for whoever may edit
	 * the track playing right now.
	 */
	function paintBarTools() {
		if ( ! bar || ! ( els.mark || els.addto ) ) {
			return;
		}

		var canMark = !! ( currentItem && els.mark && mayEdit( currentItem ) );
		var canAdd = !! ( currentItem && els.addto );

		if ( els.mark ) {
			els.mark.hidden = ! canMark;
		}

		if ( els.addto ) {
			els.addto.hidden = ! canAdd;
		}

		var had = bar.classList.contains( 'has-tools' );

		bar.classList.toggle( 'has-tools', canMark || canAdd );

		// On a phone the tools are all that shows of this group, and they can add a
		// row to the bar, so the space kept free under the page has to follow.
		if ( had !== ( canMark || canAdd ) ) {
			reserveBarSpace();
		}
	}

	function paintPlaying( playing ) {
		if ( els.toggle ) {
			setIcon( els.toggle, playing ? 'pause' : 'play' );
			els.toggle.setAttribute( 'aria-label', playing ? PLPlayer.i18n.pause : PLPlayer.i18n.play );
		}

		if ( currentItem ) {
			setIcon( q( '.plp-track__play', currentItem ), playing ? 'pause' : 'play' );
		}

		var hero = heroOf( currentList );

		if ( hero && hero.toggle ) {
			setIcon( hero.toggle, playing ? 'pause' : 'play' );
			hero.toggle.setAttribute( 'aria-label', playing ? PLPlayer.i18n.pause : PLPlayer.i18n.play );
		}
	}

	/* ------------------------------------------------------------------
	 * Scrubbing
	 *
	 * The slider used to be protected from the playhead by a `:active` check.
	 * That is not a reliable signal: the moment the pointer leaves the slider's
	 * box mid-drag the pseudo-class drops, timeupdate resumes writing the real
	 * playback position back into the slider, and the thumb snaps away from the
	 * finger — which is felt as the slider sticking at a point. An explicit flag
	 * driven by pointer events cannot come undone that way.
	 * --------------------------------------------------------------- */

	var scrubbing = false;
	var scrubSlider = null;

	function scrubSeconds( slider ) {
		var duration = audio.duration;

		if ( ! isFinite( duration ) || duration <= 0 ) {
			return null;
		}

		return shareOf( slider ) * duration;
	}

	/**
	 * Shows where the drag currently points, without seeking.
	 *
	 * Seeking on every input event asks a file coming over the network to re-seek
	 * on each pixel of travel, which stalls the audio and makes the drag feel like
	 * it is fighting back. The real seek happens once, on release.
	 */
	function previewScrub( slider ) {
		var seconds = scrubSeconds( slider );

		if ( null === seconds ) {
			return;
		}

		var label = formatTime( seconds );
		var share = shareOf( slider );
		var hero = heroOf( currentList );

		if ( bar && els.current ) {
			els.current.textContent = label;
		}

		if ( hero && hero.current ) {
			hero.current.textContent = label;
		}

		// The panel and the sticky bar show the same track, so the slider that is
		// not being dragged has to follow along or it will jump on release.
		if ( hero && hero.seek ) {
			hero.share = share;

			if ( hero.seek !== slider ) {
				putShare( hero.seek, share );
			}
		}

		paintPlayhead( hero );

		if ( bar && els.seek && els.seek !== slider ) {
			putShare( els.seek, share );
		}
	}

	function commitScrub() {
		if ( ! scrubbing ) {
			return;
		}

		var slider = scrubSlider;

		scrubbing = false;
		scrubSlider = null;

		if ( ! slider ) {
			return;
		}

		var seconds = scrubSeconds( slider );

		if ( null !== seconds ) {
			audio.currentTime = seconds;
		}
	}

	function wireScrubber( slider ) {
		if ( ! slider ) {
			return;
		}

		slider.addEventListener( 'pointerdown', function () {
			scrubbing = true;
			scrubSlider = slider;
		} );

		slider.addEventListener( 'input', function () {
			// Two fingers are zooming; the slider only thinks it is being dragged.
			if ( slider.plpPinch ) {
				return;
			}

			// Keyboard use produces input with no pointer down, and it still has to
			// hold the playhead off until the value settles.
			scrubbing = true;
			scrubSlider = slider;
			previewScrub( slider );
		} );

		// Fires on release for a pointer, and on each arrow key press.
		slider.addEventListener( 'change', commitScrub );

		slider.addEventListener( 'pointercancel', function () {
			scrubbing = false;
			scrubSlider = null;
			paintProgress();
		} );
	}

	function paintProgress() {
		var duration = audio.duration;
		var share = ( isFinite( duration ) && duration > 0 ) ? audio.currentTime / duration : null;

		if ( bar && els.current ) {
			els.current.textContent = formatTime( audio.currentTime );
			els.total.textContent = formatTime( duration );

			if ( null !== share && ! scrubbing ) {
				putShare( els.seek, share );
			}
		}

		var hero = heroOf( currentList );

		if ( hero ) {
			if ( hero.current ) {
				hero.current.textContent = formatTime( audio.currentTime );
			}

			if ( hero.total && isFinite( duration ) && duration > 0 ) {
				hero.total.textContent = formatTime( duration );
			}

			if ( hero.seek && null !== share && ! scrubbing ) {
				hero.share = share;
				putShare( hero.seek, share );
				followPlayhead( hero );
			}

			paintPlayhead( hero );
		}
	}

	function setMediaSession( item ) {
		if ( ! ( 'mediaSession' in navigator ) || 'undefined' === typeof MediaMetadata ) {
			return;
		}

		var cover = item.getAttribute( 'data-cover' );

		navigator.mediaSession.metadata = new MediaMetadata( {
			title: item.getAttribute( 'data-title' ) || '',
			artist: item.getAttribute( 'data-artist' ) || '',
			album: item.getAttribute( 'data-album' ) || '',
			artwork: cover ? [ { src: cover, sizes: '512x512' } ] : []
		} );

		try {
			navigator.mediaSession.setActionHandler( 'play', function () { audio.play().catch( function () {} ); } );
			navigator.mediaSession.setActionHandler( 'pause', function () { audio.pause(); } );
			navigator.mediaSession.setActionHandler( 'previoustrack', function () { step( -1 ); } );
			navigator.mediaSession.setActionHandler( 'nexttrack', function () { step( 1 ); } );
		} catch ( error ) {}
	}

	/* ------------------------------------------------------------------
	 * Resuming across page loads
	 * --------------------------------------------------------------- */

	function saveState( leaving ) {
		// Only worth remembering once the visitor actually started something. The hero
		// panel preselects a track so its controls have a target, and saving that would
		// make the sticky bar pop open unprompted on the next page they visit.
		if ( ! currentItem || ! hasPlayed ) {
			return;
		}

		try {
			sessionStorage.setItem( 'plp_state', JSON.stringify( {
				id: currentItem.getAttribute( 'data-id' ),
				time: audio.currentTime
			} ) );
		} catch ( error ) {}

		saveRemote( leaving );
	}

	/* ------------------------------------------------------------------
	 * Resuming on another device (signed-in listeners only)
	 *
	 * The position also goes to the listener's account, so a phone can pick up
	 * where the computer stopped. The server clock orders the writes; the newest
	 * one wins. Guests have no nonce and never reach any of this.
	 * --------------------------------------------------------------- */

	var REMOTE_EVERY = 15000;
	var lastRemoteSave = 0;
	var remoteStamp = 0;
	var remoteBusy = false;

	function canRemote() {
		return !! PLPlayer.nonce;
	}

	/**
	 * Which player on the page the track was in: its position among the players
	 * plus the shortcode settings it was printed with. The page path is kept
	 * separately, so the same tab on the same page is found again.
	 */
	function listKey( list ) {
		if ( ! list ) {
			return '';
		}

		return qa( '.plp' ).indexOf( list ) + '|' + ( list.getAttribute( 'data-plp' ) || '' ).slice( 0, 250 );
	}

	function remoteBody() {
		var body = new URLSearchParams();
		body.set( 'id', currentItem.getAttribute( 'data-id' ) );
		body.set( 'time', ( audio.currentTime || 0 ).toFixed( 1 ) );
		body.set( 'list', listKey( currentList ) );
		body.set( 'page', window.location.pathname );

		return body;
	}

	function saveRemote( leaving ) {
		if ( ! canRemote() || ! currentItem || ! hasPlayed ) {
			return;
		}

		lastRemoteSave = Date.now();

		var body = remoteBody();

		// The page may be going away: a beacon still gets out, and a beacon cannot
		// carry a header, so the nonce rides in the query string, which WordPress
		// accepts as well.
		if ( leaving ) {
			var url = endpoint( '/me/resume', { _wpnonce: PLPlayer.nonce } );
			var sent = false;

			if ( navigator.sendBeacon ) {
				try {
					sent = navigator.sendBeacon( url, body );
				} catch ( error ) {
					sent = false;
				}
			}

			if ( ! sent ) {
				fetch( url, {
					method: 'POST',
					body: body,
					credentials: 'same-origin',
					keepalive: true
				} ).catch( function () {} );
			}

			return;
		}

		var data = {};

		body.forEach( function ( value, key ) {
			data[ key ] = value;
		} );

		request( '/me/resume', null, { method: 'POST', body: data } ).then( function ( response ) {
			if ( response && response.state && response.state.updated ) {
				remoteStamp = Math.max( remoteStamp, response.state.updated );
			}
		} ).catch( function () {} );
	}

	/** Called on every timeupdate; writes at most once per REMOTE_EVERY. */
	function maybeSaveRemote() {
		if ( audio.paused || Date.now() - lastRemoteSave < REMOTE_EVERY ) {
			return;
		}

		saveState();
	}

	function seekWhenReady( time ) {
		if ( ! ( time > 0 ) ) {
			return;
		}

		function apply() {
			if ( ! audio.duration || time < audio.duration ) {
				audio.currentTime = time;
				paintProgress();
			}
		}

		if ( audio.readyState >= 1 ) {
			apply();

			return;
		}

		audio.addEventListener( 'loadedmetadata', function once() {
			audio.removeEventListener( 'loadedmetadata', once );
			apply();
		} );

		audio.load();
	}

	/** The player the saved key points at, or the best stand-in for it. */
	function listForKey( key ) {
		var lists = qa( '.plp' );
		var parts = String( key || '' ).split( '|' );
		var index = parseInt( parts[0], 10 );
		var settings = parts.slice( 1 ).join( '|' );

		if ( lists[ index ] && ( lists[ index ].getAttribute( 'data-plp' ) || '' ).slice( 0, 250 ) === settings ) {
			return lists[ index ];
		}

		for ( var i = 0; i < lists.length; i++ ) {
			if ( settings && ( lists[ i ].getAttribute( 'data-plp' ) || '' ).slice( 0, 250 ) === settings ) {
				return lists[ i ];
			}
		}

		return lists[0] || null;
	}

	/**
	 * Loads a saved position into the player, paused. Browsers refuse to start
	 * sound on their own, and the listener presses play when ready.
	 */
	function applyRemote( state ) {
		var id = String( state.id ).replace( /\D/g, '' );

		if ( ! id ) {
			return;
		}

		if ( currentItem && currentItem.getAttribute( 'data-id' ) === id ) {
			if ( Math.abs( ( audio.currentTime || 0 ) - state.time ) > 2 ) {
				showBar();
				seekWhenReady( state.time );
			}

			return;
		}

		var list = listForKey( state.list );
		var item = q( '.plp-track[data-id="' + id + '"]', list ) || q( '.plp-track[data-id="' + id + '"]' );

		if ( item ) {
			select( item, item.closest( '.plp' ), false );
			seekWhenReady( state.time );

			return;
		}

		if ( ! list ) {
			return;
		}

		// Not on screen — a later page, another category, a search. Fetched by id
		// and put at the top of the list it was played from, as a shared link is.
		request( '/tracks', { include: id, per_page: 1 } ).then( function ( data ) {
			var track = ( data.tracks || [] )[0];
			var listing = q( '.plp-list', list );

			// The listener may have started something in the meantime.
			if ( ! track || ! listing || ! audio.paused ) {
				return;
			}

			var fresh = buildItem( track, !! config( list ).showStats );

			listing.insertBefore( fresh, listing.firstChild );
			loadCounters( list );
			probeRights( list );
			select( fresh, list, false );
			seekWhenReady( state.time );
		} ).catch( function () {} );
	}

	/**
	 * Asks the server for the saved position and loads it if it is newer than
	 * what this page already knows, and nothing is playing here.
	 */
	function pullRemote() {
		if ( ! canRemote() || remoteBusy || sharedTrackId() ) {
			return;
		}

		remoteBusy = true;

		request( '/me/resume' ).then( function ( data ) {
			remoteBusy = false;

			var state = data && data.state;

			if ( ! state || ! state.id || ! ( state.updated > remoteStamp ) ) {
				return;
			}

			remoteStamp = state.updated;

			if ( ! audio.paused ) {
				return;
			}

			applyRemote( state );
		} ).catch( function () {
			remoteBusy = false;
		} );
	}

	function restoreState() {
		var raw;

		try {
			raw = sessionStorage.getItem( 'plp_state' );
		} catch ( error ) {
			return;
		}

		if ( ! raw ) {
			return;
		}

		var state;

		try {
			state = JSON.parse( raw );
		} catch ( error ) {
			return;
		}

		// A position of zero means nothing was really listened to — most likely a stale
		// entry from an older version. Restoring it would open the bar for no reason.
		if ( ! state || ! ( state.time > 1 ) ) {
			return;
		}

		var item = q( '.plp-track[data-id="' + String( state.id ).replace( /"/g, '' ) + '"]' );

		if ( ! item ) {
			return;
		}

		var list = item.closest( '.plp' );

		// Loaded and paused, not playing: browsers refuse autoplay, and starting music
		// on its own after a page change would be rude anyway.
		select( item, list, false );

		audio.addEventListener( 'loadedmetadata', function once() {
			audio.removeEventListener( 'loadedmetadata', once );

			if ( state.time > 0 && state.time < audio.duration ) {
				audio.currentTime = state.time;
				paintProgress();
			}
		} );

		audio.load();
	}

	/* ------------------------------------------------------------------
	 * Listing: filter, sort, search, paging
	 * --------------------------------------------------------------- */

	function buildItem( track, showStats ) {
		var item = document.createElement( 'li' );
		item.className = 'plp-track';
		item.setAttribute( 'data-id', track.id );
		item.setAttribute( 'data-audio', track.audio );
		item.setAttribute( 'data-title', track.title );
		item.setAttribute( 'data-artist', track.artist || '' );
		item.setAttribute( 'data-album', track.album || '' );
		item.setAttribute( 'data-cover', track.cover_large || track.cover || '' );
		item.setAttribute( 'data-hue', track.hue || 250 );
		item.setAttribute( 'data-initial', track.initial || '' );
		item.setAttribute( 'data-duration', track.duration || 0 );
		item.setAttribute( 'data-labels', ( track.labels || [] ).join( '|' ) );
		item.setAttribute( 'data-about', track.description || '' );
		item.setAttribute( 'data-url', track.permalink || '' );
		item.setAttribute( 'data-markers', JSON.stringify( track.markers || [] ) );

		var play = document.createElement( 'button' );
		play.type = 'button';
		play.className = 'plp-track__play';
		play.setAttribute( 'aria-label', PLPlayer.i18n.play );
		play.innerHTML = '<span class="plp-icon plp-icon--play" aria-hidden="true"></span>';
		item.appendChild( play );

		var cover = document.createElement( 'span' );
		cover.className = 'plp-track__cover';

		if ( track.cover ) {
			var image = document.createElement( 'img' );
			image.src = track.cover;
			image.alt = '';
			image.loading = 'lazy';
			cover.appendChild( image );
		} else {
			var blank = document.createElement( 'span' );
			blank.className = 'plp-track__cover-empty';
			blank.setAttribute( 'aria-hidden', 'true' );
			blank.style.setProperty( '--plp-hue', track.hue || 250 );
			blank.textContent = track.initial || '';
			cover.appendChild( blank );
		}

		item.appendChild( cover );

		var meta = document.createElement( 'span' );
		meta.className = 'plp-track__meta';

		var markers = track.markers || [];
		var title;

		if ( markers.length ) {
			// A disclosure control, matching what the server renders for the same case.
			title = document.createElement( 'button' );
			title.type = 'button';
			title.className = 'plp-track__title plp-track__title--toggle';
			title.setAttribute( 'aria-expanded', 'false' );
			title.setAttribute( 'data-plp-chapters-toggle', '' );
			title.textContent = track.title;

			var caret = document.createElement( 'span' );
			caret.className = 'plp-track__caret';
			caret.setAttribute( 'aria-hidden', 'true' );
			title.appendChild( caret );
		} else {
			title = document.createElement( 'span' );
			title.className = 'plp-track__title';
			title.textContent = track.title;
		}

		meta.appendChild( title );

		if ( track.artist ) {
			var artist = document.createElement( 'span' );
			artist.className = 'plp-track__artist';
			artist.textContent = track.artist;
			meta.appendChild( artist );
		}

		item.appendChild( meta );

		var duration = document.createElement( 'span' );
		duration.className = 'plp-track__duration';
		duration.textContent = track.duration_human || '';
		item.appendChild( duration );

		var stats = document.createElement( 'span' );
		stats.className = 'plp-track__stats';

		var like = document.createElement( 'button' );
		like.type = 'button';
		like.className = 'plp-like';
		like.setAttribute( 'aria-pressed', 'false' );
		like.setAttribute( 'aria-label', PLPlayer.i18n.like );
		like.innerHTML = '<span class="plp-icon plp-icon--heart" aria-hidden="true"></span><span class="plp-like__count"></span>';
		stats.appendChild( like );

		var share = document.createElement( 'button' );
		share.type = 'button';
		share.className = 'plp-share';
		share.setAttribute( 'aria-label', PLPlayer.i18n.share );
		share.innerHTML = '<span class="plp-icon plp-icon--share" aria-hidden="true"></span>';
		stats.appendChild( share );

		// Mirrors the server: the control only exists where a picker panel does, which
		// is only rendered for users who may edit.
		if ( q( '[data-plp-picker]' ) ) {
			var addTo = document.createElement( 'button' );
			addTo.type = 'button';
			addTo.className = 'plp-addto';
			addTo.setAttribute( 'data-plp-addto', '' );
			addTo.setAttribute( 'aria-label', PLPlayer.i18n.addToList );
			addTo.title = PLPlayer.i18n.addToList;
			addTo.innerHTML = '<span class="plp-icon plp-icon--plus" aria-hidden="true"></span>';
			stats.appendChild( addTo );
		}

		if ( showStats ) {
			var plays = document.createElement( 'span' );
			plays.className = 'plp-plays';
			plays.innerHTML = '<span class="plp-icon plp-icon--headphones" aria-hidden="true"></span><span class="plp-plays__count"></span>';
			stats.appendChild( plays );
		}

		item.appendChild( stats );

		// One builder for the chapter list, shared with the marker editor, so a row
		// rebuilt after an edit cannot drift from a row that arrived from the server.
		paintChapters( item );

		return item;
	}

	function fetchList( list, append ) {
		var cfg = config( list );
		var listing = q( '.plp-list', list );
		var more = q( '.plp-more__button', list );

		announce( list, PLPlayer.i18n.loading );

		if ( more ) {
			more.disabled = true;
		}

		var params = {
			per_page: cfg.perPage,
			page: cfg.page,
			orderby: cfg.orderby,
			order: cfg.order
		};

		// The playlist has to travel with every request. It defines the set; the
		// categories do not apply inside it.
		if ( cfg.playlist ) {
			params.playlist = cfg.playlist;
		} else if ( cfg.terms && cfg.terms.length ) {
			params.terms = cfg.terms.join( ',' );
		}

		// Every source type the player was set up with, not just the first. A mixed
		// player (podcast and track) that sent one would lose the other type from the
		// second page on, and from every search and filter.
		if ( cfg.postTypes && cfg.postTypes.length ) {
			params.post_type = cfg.postTypes.join( ',' );
		}

		if ( cfg.search ) {
			params.search = cfg.search;
		}

		request( '/tracks', params ).then( function ( data ) {
			var tracks = data.tracks || [];

			if ( ! append ) {
				listing.textContent = '';
			}

			tracks.forEach( function ( track ) {
				listing.appendChild( buildItem( track, cfg.showStats ) );
			} );

			cfg.totalPages = data.pages || 1;

			var empty = q( '.plp-empty', list );

			if ( empty ) {
				empty.hidden = listing.children.length > 0;
			}

			announce( list, listing.children.length ? '' : PLPlayer.i18n.empty );

			if ( more ) {
				more.disabled = false;
				more.parentNode.hidden = cfg.page >= cfg.totalPages;
			}

			// The current track may have just been re-rendered as a new element.
			if ( currentItem && ! document.body.contains( currentItem ) ) {
				var again = q( '.plp-track[data-id="' + currentItem.getAttribute( 'data-id' ) + '"]', list );

				if ( again ) {
					currentItem = again;
					again.classList.add( 'is-current' );
					paintPlaying( ! audio.paused );
				} else if ( audio.paused && heroOf( list ) ) {
					// The track fell out of the filter and nothing is playing, so the
					// panel adopts the first of the new results.
					var replacement = queueOf( list )[0];

					if ( replacement ) {
						currentItem = replacement;
						currentList = list;
						replacement.classList.add( 'is-current' );
						audio.src = replacement.getAttribute( 'data-audio' );
						paintHero( replacement, list );
					}
				}
			}

			loadCounters( list );
			// Freshly arrived rows have not been asked about yet.
			probeRights( list );
		} ).catch( function ( error ) {
			announce( list, ( error && error.message ) || PLPlayer.i18n.error );

			if ( more ) {
				more.disabled = false;
			}
		} );
	}

	/* ------------------------------------------------------------------
	 * Wiring
	 * --------------------------------------------------------------- */

	function wireList( list ) {
		var cfg = config( list );

		list.addEventListener( 'click', function ( event ) {
			// Hero panel controls act on the current track, wherever it came from.
			if ( event.target.closest( '[data-plp-toggle]' ) ) {
				event.preventDefault();
				toggle();

				return;
			}

			if ( event.target.closest( '[data-plp-prev]' ) ) {
				event.preventDefault();
				step( -1 );

				return;
			}

			if ( event.target.closest( '[data-plp-next]' ) ) {
				event.preventDefault();
				step( 1 );

				return;
			}

			if ( event.target.closest( '[data-plp-hero-like]' ) ) {
				event.preventDefault();

				if ( currentItem ) {
					toggleLike( currentItem, list );
				}

				return;
			}

			if ( event.target.closest( '[data-plp-hero-share]' ) ) {
				event.preventDefault();

				if ( currentItem ) {
					shareTrack( currentItem, list );
				}

				return;
			}

			if ( event.target.closest( '[data-plp-mark-add]' ) ) {
				event.preventDefault();

				if ( currentItem && mayEdit( currentItem ) ) {
					addMarkerHere( currentItem, list );
				}

				return;
			}

			var heroChapter = event.target.closest( '[data-plp-hero-chapter]' );

			if ( heroChapter ) {
				event.preventDefault();

				if ( currentItem ) {
					seekTo( currentItem, list, parseInt( heroChapter.getAttribute( 'data-plp-hero-chapter' ), 10 ) || 0 );
				}

				return;
			}

			var markJump = event.target.closest( '[data-plp-mark-jump]' );

			if ( markJump ) {
				event.preventDefault();

				if ( currentItem ) {
					seekTo( currentItem, list, parseInt( markJump.getAttribute( 'data-plp-mark-jump' ), 10 ) || 0 );
				}

				return;
			}

			var markRemove = event.target.closest( '[data-plp-mark-remove]' );

			if ( markRemove ) {
				event.preventDefault();

				if ( currentItem && mayEdit( currentItem ) ) {
					removeMarker( currentItem, list, parseInt( markRemove.getAttribute( 'data-plp-mark-remove' ), 10 ) || 0 );
				}

				return;
			}

			// Not named `toggle`: a var by that name is hoisted over the whole handler
			// and shadows the toggle() function used above, which killed the hero play
			// button outright.
			var chaptersToggle = event.target.closest( '[data-plp-chapters-toggle]' );

			if ( chaptersToggle ) {
				event.preventDefault();

				var panel = q( '[data-plp-chapters]', chaptersToggle.closest( '.plp-track' ) );

				if ( panel ) {
					var open = panel.hidden;
					panel.hidden = ! open;
					chaptersToggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				}

				return;
			}

			var chapter = event.target.closest( '[data-plp-chapter]' );

			if ( chapter ) {
				event.preventDefault();

				var owner = chapter.closest( '.plp-track' );

				if ( owner ) {
					seekTo( owner, list, parseFloat( chapter.getAttribute( 'data-plp-chapter' ) ) || 0 );
				}

				return;
			}

			var addTo = event.target.closest( '[data-plp-addto]' );

			if ( addTo ) {
				event.preventDefault();
				openPicker( addTo.closest( '.plp-track' ), list );

				return;
			}

			if ( event.target.closest( '[data-plp-picker-close]' ) ) {
				event.preventDefault();
				closePicker( list );

				return;
			}

			var pick = event.target.closest( '.plp-picker__pick' );

			if ( pick ) {
				event.preventDefault();

				var pickName = q( '.plp-picker__name', pick );

				addToPlaylist(
					parseInt( pick.dataset.playlist, 10 ),
					list,
					pickName ? pickName.textContent : ''
				);

				return;
			}

			if ( event.target.closest( '[data-plp-picker-create]' ) ) {
				event.preventDefault();
				createPlaylist( list );

				return;
			}

			var shareButton = event.target.closest( '.plp-share' );

			if ( shareButton ) {
				event.preventDefault();
				shareTrack( shareButton.closest( '.plp-track' ), list );

				return;
			}

			var playButton = event.target.closest( '.plp-track__play' );

			if ( playButton ) {
				event.preventDefault();
				var item = playButton.closest( '.plp-track' );

				if ( item === currentItem ) {
					toggle();
				} else {
					select( item, list, true );
				}

				return;
			}

			var likeButton = event.target.closest( '.plp-like' );

			if ( likeButton ) {
				event.preventDefault();
				toggleLike( likeButton.closest( '.plp-track' ), list );

				return;
			}

			var navButton = event.target.closest( '.plp-nav__item' );

			if ( navButton ) {
				event.preventDefault();
				qa( '.plp-nav__item', list ).forEach( function ( button ) {
					button.classList.toggle( 'is-active', button === navButton );
				} );

				var term = parseInt( navButton.getAttribute( 'data-term' ), 10 );
				cfg.terms = term ? [ term ] : [];
				cfg.page = 1;
				fetchList( list, false );

				return;
			}

			var popout = event.target.closest( '.plp-popout' );

			if ( popout ) {
				event.preventDefault();
				openPopout( popout );

				return;
			}

			var moreNav = event.target.closest( '.plp-nav__more' );

			if ( moreNav ) {
				event.preventDefault();

				qa( '.plp-nav__item--extra', list ).forEach( function ( button ) {
					button.hidden = false;
				} );

				moreNav.hidden = true;

				return;
			}

			var moreButton = event.target.closest( '.plp-more__button' );

			if ( moreButton ) {
				event.preventDefault();
				cfg.page = ( cfg.page || 1 ) + 1;
				fetchList( list, true );
			}
		} );

		// Renaming a marker saves on commit — blur or Enter — rather than on each
		// keystroke, so a name is written once instead of letter by letter.
		list.addEventListener( 'change', function ( event ) {
			var field = event.target.closest ? event.target.closest( '[data-plp-mark-name]' ) : null;

			if ( ! field || ! currentItem || ! mayEdit( currentItem ) ) {
				return;
			}

			renameMarker(
				currentItem,
				list,
				parseInt( field.getAttribute( 'data-plp-mark-name' ), 10 ) || 0,
				field.value.trim()
			);
		} );

		list.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' !== event.key || ! event.target.closest ) {
				return;
			}

			if ( event.target.closest( '[data-plp-mark-name]' ) ) {
				event.preventDefault();
				event.target.blur();
			}
		} );

		var sort = q( '.plp-sort__select', list );

		if ( sort ) {
			sort.value = cfg.orderby || 'date';
			sort.addEventListener( 'change', function () {
				cfg.orderby = sort.value;
				cfg.page = 1;
				fetchList( list, false );
			} );
		}

		var search = q( '.plp-search__input', list );

		if ( search ) {
			var timer = null;

			search.addEventListener( 'input', function () {
				window.clearTimeout( timer );
				timer = window.setTimeout( function () {
					cfg.search = search.value.trim();
					cfg.page = 1;
					fetchList( list, false );
				}, 350 );
			} );
		}

		var hero = heroOf( list );

		if ( hero && hero.seek ) {
			wireScrubber( hero.seek );
		}

		// With a hero panel there has to be something for its controls to act on before
		// the visitor picks a track, so the first one is selected without playing. A
		// shared link names its own track, and that takes precedence — preselecting the
		// first one here would only be undone a moment later.
		if ( hero && ! currentItem && ! sharedTrackId() ) {
			var first = queueOf( list )[0];

			if ( first ) {
				currentItem = first;
				currentList = list;
				first.classList.add( 'is-current' );
				audio.src = first.getAttribute( 'data-audio' );
				paintHero( first, list );
				loadDepth( first, list );
				loadWave( first, list );
			}
		}

		loadCounters( list );
		probeRights( list );
		openSharedTrack( list );
	}

	function wireBar() {
		bar = q( '#plp-bar' );

		if ( ! bar ) {
			return;
		}

		els = {
			title: q( '#plp-bar-title' ),
			artist: q( '#plp-bar-artist' ),
			cover: q( '#plp-bar-cover' ),
			toggle: q( '#plp-toggle' ),
			prev: q( '#plp-prev' ),
			next: q( '#plp-next' ),
			seek: q( '#plp-seek' ),
			current: q( '#plp-current' ),
			total: q( '#plp-total' ),
			shuffle: q( '#plp-shuffle' ),
			repeat: q( '#plp-repeat' ),
			volume: q( '#plp-volume' ),
			addto: q( '#plp-bar-addto' ),
			mark: q( '#plp-bar-mark' ),
			picker: q( '#plp-bar-picker' )
		};

		wireBarTools();

		els.toggle.addEventListener( 'click', toggle );
		els.prev.addEventListener( 'click', function () { step( -1 ); } );
		els.next.addEventListener( 'click', function () { step( 1 ); } );

		wireScrubber( els.seek );

		els.volume.addEventListener( 'input', function () {
			audio.volume = parseInt( els.volume.value, 10 ) / 100;
		} );

		els.shuffle.addEventListener( 'click', function () {
			shuffle = ! shuffle;
			els.shuffle.setAttribute( 'aria-pressed', shuffle ? 'true' : 'false' );
		} );

		els.repeat.addEventListener( 'click', function () {
			repeat = ! repeat;
			els.repeat.setAttribute( 'aria-pressed', repeat ? 'true' : 'false' );
		} );
	}

	/**
	 * "Add to playlist" and "Jelölő ide" in the bar, for the track playing.
	 *
	 * They work on currentItem and pass no player: the player it came from may be
	 * scrolled away or sitting in a closed tab, so the panel and the confirmations
	 * belong to the bar.
	 */
	function wireBarTools() {
		if ( els.mark ) {
			els.mark.addEventListener( 'click', function () {
				if ( currentItem && mayEdit( currentItem ) ) {
					addMarkerHere( currentItem, currentList, true );
				}
			} );
		}

		if ( ! els.addto || ! els.picker ) {
			return;
		}

		els.addto.addEventListener( 'click', function () {
			if ( ! els.picker.hidden ) {
				closePicker( null );
			} else if ( currentItem ) {
				openPicker( currentItem, null );
			}
		} );

		els.picker.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( '[data-plp-picker-close]' ) ) {
				event.preventDefault();
				closePicker( null );

				return;
			}

			var pick = event.target.closest( '.plp-picker__pick' );

			if ( pick ) {
				event.preventDefault();

				var pickName = q( '.plp-picker__name', pick );

				addToPlaylist(
					parseInt( pick.dataset.playlist, 10 ),
					null,
					pickName ? pickName.textContent : ''
				);

				return;
			}

			if ( event.target.closest( '[data-plp-picker-create]' ) ) {
				event.preventDefault();
				createPlaylist( null );
			}
		} );

		els.picker.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				closePicker( null );
				els.addto.focus();
			} else if ( 'Enter' === event.key && event.target.closest( '[data-plp-picker-name]' ) ) {
				event.preventDefault();
				createPlaylist( null );
			}
		} );
	}

	/* ------------------------------------------------------------------
	 * The marker shortcut
	 *
	 * Set in the plugin settings, e.g. "Ctrl+Shift+-". The settings page stores it in
	 * one spelling: modifiers in the order Ctrl, Alt, Shift, Meta, then one key.
	 * --------------------------------------------------------------- */

	/** What a key gives with Shift held, on a US layout. Shift+- is "_" there. */
	var SHIFTED = {
		'-': '_', '=': '+', ',': '<', '.': '>', '/': '?', ';': ':', '\'': '"',
		'[': '{', ']': '}', '\\': '|', '`': '~', '1': '!', '2': '@', '3': '#',
		'4': '$', '5': '%', '6': '^', '7': '&', '8': '*', '9': '(', '0': ')'
	};

	function parseHotkey( text ) {
		var match = /^((?:[a-z]+\+)*)(.+)$/i.exec( String( text || '' ).replace( /\s+/g, '' ) );

		if ( ! match ) {
			return null;
		}

		var mods = match[ 1 ].toLowerCase();

		return {
			ctrl: mods.indexOf( 'ctrl+' ) > -1,
			alt: mods.indexOf( 'alt+' ) > -1,
			shift: mods.indexOf( 'shift+' ) > -1,
			meta: mods.indexOf( 'meta+' ) > -1,
			key: match[ 2 ].toLowerCase()
		};
	}

	var markHotkey = parseHotkey( PLPlayer.markHotkey );

	/**
	 * Whether a keydown is the shortcut.
	 *
	 * The key is matched three ways, because what event.key reports depends on the
	 * keyboard layout and on Shift: the character itself, its Shift form ("_" for
	 * "-"), and the physical key. On a Hungarian keyboard "-" sits where US has "/",
	 * and Ctrl+Shift+- arrives as key "_".
	 */
	function isHotkey( hotkey, event ) {
		if ( ! hotkey ||
			event.ctrlKey !== hotkey.ctrl ||
			event.altKey !== hotkey.alt ||
			event.shiftKey !== hotkey.shift ||
			event.metaKey !== hotkey.meta ) {
			return false;
		}

		var key = String( event.key || '' ).toLowerCase();
		var code = event.code || '';

		if ( key === hotkey.key || SHIFTED[ hotkey.key ] === key ) {
			return true;
		}

		if ( /^[a-z]$/.test( hotkey.key ) ) {
			return 'Key' + hotkey.key.toUpperCase() === code;
		}

		if ( /^[0-9]$/.test( hotkey.key ) ) {
			return 'Digit' + hotkey.key === code || 'Numpad' + hotkey.key === code;
		}

		if ( '-' === hotkey.key ) {
			return 'Minus' === code || 'NumpadSubtract' === code;
		}

		return false;
	}

	function isTyping( target ) {
		var tag = target && target.tagName ? target.tagName.toLowerCase() : '';

		return 'input' === tag || 'textarea' === tag || 'select' === tag || !! ( target && target.isContentEditable );
	}

	/** Input types that take no typed text: the marker shortcut is still free there. */
	var NON_TEXT_INPUTS = /^(range|checkbox|radio|button|submit|reset|color|file|image)$/;

	/**
	 * Whether the focus is somewhere the keys type text. Narrower than isTyping on
	 * purpose: after dragging the seek or volume slider the focus stays on it, and
	 * that is exactly when a marker is wanted. Space and the arrows keep isTyping,
	 * because on a slider the arrows move the slider itself.
	 */
	function isTextEntry( target ) {
		var tag = target && target.tagName ? target.tagName.toLowerCase() : '';

		if ( 'input' === tag ) {
			return ! NON_TEXT_INPUTS.test( String( target.type || 'text' ).toLowerCase() );
		}

		return 'textarea' === tag || !! ( target && target.isContentEditable );
	}

	function wireAudio() {
		audio.addEventListener( 'play', function () {
			hasPlayed = true;
			paintPlaying( true );
			// A new track, or a resume: the account learns about it straight away.
			saveRemote();

			var canvas = eqCanvas();

			if ( canvas ) {
				canvas.classList.add( 'is-live' );
			}

			startEq();
		} );

		audio.addEventListener( 'pause', function () {
			paintPlaying( false );
			saveState();
			flushProgress();
			fadeEq();
		} );

		// A pointer released anywhere ends the drag. Without this, letting go outside
		// the slider would leave the flag set and the playhead would never resume
		// driving it. Bound here rather than with the bar, because a player can be on
		// the page without one.
		window.addEventListener( 'pointerup', commitScrub );

		audio.addEventListener( 'timeupdate', function () {
			paintProgress();
			maybeCountPlay();
			trackProgress();
			maybeSaveRemote();
		} );

		audio.addEventListener( 'loadedmetadata', paintProgress );

		// A jump is a wish to be there, so a zoomed waveform goes along even if it was
		// looking elsewhere.
		audio.addEventListener( 'seeking', function () {
			var hero = heroOf( currentList );

			if ( hero ) {
				hero.follow = true;
			}
		} );

		audio.addEventListener( 'ended', function () {
			flushProgress( true );
			fadeEq();

			if ( repeat ) {
				audio.currentTime = 0;
				audio.play().catch( function () {} );

				return;
			}

			step( 1 );
		} );

		window.addEventListener( 'pagehide', function () {
			saveState( true );
			flushProgress();
		} );

		// Phones often switch apps without ever firing pagehide. Hidden: write the
		// position out. Visible again and idle: another device may have moved on.
		document.addEventListener( 'visibilitychange', function () {
			if ( 'hidden' === document.visibilityState ) {
				saveState( true );
			} else if ( audio.paused ) {
				pullRemote();
			}
		} );

		// Rotating a phone changes how many rows the bar wraps onto.
		window.addEventListener( 'resize', reserveBarSpace );
	}

	function wireKeyboard() {
		document.addEventListener( 'keydown', function ( event ) {
			// Checked before the modifier rule below, since the shortcut has modifiers.
			// Only taken over when it can actually do its job: for anyone else, and
			// while typing, the keys keep whatever the browser does with them.
			if ( isHotkey( markHotkey, event ) ) {
				if ( currentItem && mayEdit( currentItem ) && ! isTextEntry( event.target ) ) {
					// Ctrl+Shift+- also zooms out in Chrome; this stops that.
					event.preventDefault();

					// Holding the keys down must not drop a marker every few frames.
					if ( ! event.repeat ) {
						addMarkerHere( currentItem, currentList, true );
					}
				}

				return;
			}

			if ( ! currentItem || event.metaKey || event.ctrlKey || event.altKey ) {
				return;
			}

			if ( isTyping( event.target ) ) {
				return;
			}

			if ( ' ' === event.key ) {
				event.preventDefault();
				toggle();
			} else if ( 'ArrowRight' === event.key ) {
				audio.currentTime = Math.min( audio.duration || 0, audio.currentTime + 5 );
			} else if ( 'ArrowLeft' === event.key ) {
				audio.currentTime = Math.max( 0, audio.currentTime - 5 );
			} else if ( 'm' === event.key || 'M' === event.key ) {
				audio.muted = ! audio.muted;
			}
		} );
	}

	/**
	 * A small public surface, so the popup window can pick up where the page left off.
	 */
	window.PLPlayerAPI = {
		play: function ( id, at ) {
			var item = q( '.plp-track[data-id="' + String( id ).replace( /"/g, '' ) + '"]' );

			if ( ! item ) {
				return false;
			}

			select( item, item.closest( '.plp' ), true );

			if ( at > 0 ) {
				var seek = function () {
					audio.removeEventListener( 'loadedmetadata', seek );

					if ( at < audio.duration ) {
						audio.currentTime = at;
					}
				};

				if ( audio.readyState >= 1 ) {
					seek();
				} else {
					audio.addEventListener( 'loadedmetadata', seek );
				}
			}

			return true;
		},

		current: function () {
			if ( ! currentItem ) {
				return null;
			}

			return {
				id: currentItem.getAttribute( 'data-id' ),
				time: Math.floor( audio.currentTime )
			};
		},

		pause: function () {
			audio.pause();
		}
	};

	function openPopout( button ) {
		var url = button.getAttribute( 'data-plp-popup' );

		if ( ! url ) {
			return;
		}

		var state = window.PLPlayerAPI.current();
		var list  = button.closest( '.plp' );

		// The popup shows this player's tracks only. A track playing from another player
		// on the page (another tab, say) could not carry on there, so it is left playing
		// here rather than cut off.
		var handOver = !! ( state && list && list.querySelector(
			'.plp-track[data-id="' + String( state.id ).replace( /"/g, '' ) + '"]'
		) );

		if ( handOver ) {
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) +
				'track=' + encodeURIComponent( state.id ) +
				'&t=' + encodeURIComponent( state.time );
		}

		var popup = window.open( url, 'plp_popup', 'width=420,height=620,menubar=no,toolbar=no,location=no' );

		if ( ! popup ) {
			// Blocked. Leaving the page player running is better than silently doing
			// nothing.
			announce( button.closest( '.plp' ), PLPlayer.i18n.popupBlocked );

			return;
		}

		// Two windows playing the same track over each other would be nonsense.
		if ( handOver ) {
			window.PLPlayerAPI.pause();
		}

		popup.focus();
	}

	function init() {
		var lists = qa( '.plp' );

		if ( ! lists.length ) {
			return;
		}

		// Plays already reported in this browsing session must not be reported again.
		try {
			for ( var i = 0; i < sessionStorage.length; i++ ) {
				var key = sessionStorage.key( i );

				if ( key && 0 === key.indexOf( 'plp_counted_' ) ) {
					counted[ key.slice( 12 ) ] = true;
				}
			}
		} catch ( error ) {}

		wireBar();
		wireAudio();
		wireKeyboard();

		lists.forEach( wireList );

		restoreState();
		pullRemote();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
