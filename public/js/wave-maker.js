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

	/**
	 * The detailed outline is measured in parts of POINTS bars. Two seconds a bar would
	 * be ideal, but every part is about five megabytes to fetch, so there is a limit.
	 */
	var SECONDS = 2;
	var MOST_PARTS = 8;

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
	 * @param {string} url       The track's `/waveform` address.
	 * @param {string} nonce     REST nonce.
	 * @param {number} [seconds] Length of the recording, to make the detailed outline
	 *                           instead of the plain one.
	 * @return {Promise} Resolves to the stored points.
	 */
	window.PLPWaveMaker = function ( url, nonce, seconds ) {
		var Offline = window.OfflineAudioContext || window.webkitOfflineAudioContext;
		var headers = { 'X-WP-Nonce': nonce };
		var parts = seconds ? Math.max( 2, Math.min( MOST_PARTS, Math.ceil( seconds / SECONDS / POINTS ) ) ) : 1;

		if ( ! Offline ) {
			return Promise.reject( new Error( 'no-webaudio' ) );
		}

		var measure = function ( part ) {
			// The plain permalink form carries the route in the query string.
			var address = url + '/samples' + ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + 'part=' + part + '&parts=' + parts;

			return fetch( address, { headers: headers, credentials: 'same-origin' } ).then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'samples' );
				}

				return response.arrayBuffer();
			} ).then( function ( buffer ) {
				// Loudness needs no fidelity, and a low rate is far less to add up.
				return new Offline( 1, 1, 11025 ).decodeAudioData( buffer );
			} ).then( levelsOf );
		};

		var levels = [];
		var work = Promise.resolve();

		// One after the other: together they would hold up the music that is playing.
		for ( var i = 0; i < parts; i++ ) {
			work = work.then( measure.bind( null, i ) ).then( function ( found ) {
				levels = levels.concat( found );
			} );
		}

		return work.then( function () {
			return fetch( url, {
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify( { levels: levels, detail: !! seconds } )
			} );
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'save' );
			}

			return response.json();
		} ).then( function ( data ) {
			return seconds ? data.detail : data.points;
		} );
	};
}() );
