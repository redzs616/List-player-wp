/**
 * Measures a track's loudness outline from the samples the server cuts.
 *
 * Loaded only for people who may edit tracks: by the player when a track has no
 * outline yet, and by the analysis screen for all of them at once.
 *
 * @package PL_Player
 */

( function () {
	'use strict';

	/** Both must match PLP_Waveform. */
	var POINTS = 240;
	var FRAMES = 22;

	/** The decoder needs a few frames after each cut before its output is right. */
	var SETTLE = 4.5;

	function levelsOf( sound ) {
		var data = sound.getChannelData( 0 );
		var size = data.length / POINTS;
		var levels = [];

		for ( var i = 0; i < POINTS; i++ ) {
			var from = Math.floor( ( i + SETTLE / FRAMES ) * size );
			var to = Math.min( data.length, Math.floor( ( i + 0.98 ) * size ) );
			var sum = 0;

			for ( var j = from; j < to; j++ ) {
				sum += data[ j ] * data[ j ];
			}

			levels.push( Math.round( Math.sqrt( sum / Math.max( 1, to - from ) ) * 100000 ) / 100000 );
		}

		return levels;
	}

	/**
	 * Makes and stores the outline of one track.
	 *
	 * @param {string} url   The track's `/waveform` address.
	 * @param {string} nonce REST nonce.
	 * @return {Promise} Resolves to the stored points.
	 */
	window.PLPWaveMaker = function ( url, nonce ) {
		var Offline = window.OfflineAudioContext || window.webkitOfflineAudioContext;
		var headers = { 'X-WP-Nonce': nonce };

		if ( ! Offline ) {
			return Promise.reject( new Error( 'no-webaudio' ) );
		}

		// The plain permalink form carries the route in the query string.
		return fetch( url + '/samples', { headers: headers, credentials: 'same-origin' } ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'samples' );
			}

			return response.arrayBuffer();
		} ).then( function ( buffer ) {
			// Loudness needs no fidelity, and a low rate is far less to add up.
			return new Offline( 1, 1, 11025 ).decodeAudioData( buffer );
		} ).then( function ( sound ) {
			return fetch( url, {
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify( { levels: levelsOf( sound ) } )
			} );
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'save' );
			}

			return response.json();
		} ).then( function ( data ) {
			return data.points;
		} );
	};
}() );
