<?php
/**
 * The drawing of a track's loudness, shown behind the hero seek bar.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one loudness outline per track, and cuts the samples it is measured from.
 *
 * PHP has no audio decoder, shared hosting allows no binaries, and downloading a
 * two-hour mix only to draw it is out of the question. So the work is split: the
 * server cuts a few hundred half-second pieces out of the MP3, on frame boundaries so
 * they can be decoded as one short file, and the browser of someone who may edit the
 * track measures them. The result is stored, so it happens once per file and visitors
 * only ever receive the finished numbers.
 */
class PLP_Waveform {

	const META = '_pl_waveform';

	/** Raised when the way of measuring changes, so old results are redone. */
	const VERSION = 1;

	/** Bars across the whole track. */
	const POINTS = 240;

	/** MP3 frames in each piece: a whole beat, and a few for the decoder to settle. */
	const FRAMES = 22;

	/**
	 * The detailed outline, for looking closer. Kept apart from the plain one: it is many
	 * times longer, and most visitors never need it.
	 */
	const META_DETAIL = '_pl_waveform_fine';

	/** Bars in a detailed outline, at most: two seconds each in a nine-hour recording. */
	const DETAIL_MAX = 16384;

	/**
	 * The stored outline of a track.
	 *
	 * @param int $post_id Post ID.
	 * @return int[] Heights from 0 to 100, or an empty array when there is none yet.
	 */
	public static function get( $post_id ) {
		$stored = get_post_meta( absint( $post_id ), self::META, true );

		if ( ! is_array( $stored ) || ! isset( $stored['stamp'], $stored['points'] ) || self::stamp( $post_id ) !== $stored['stamp'] ) {
			return array();
		}

		return array_map( 'absint', (array) $stored['points'] );
	}

	/**
	 * Whether the track could have an outline but does not.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_missing( $post_id ) {
		return '' !== self::local_path( $post_id ) && ! self::get( $post_id );
	}

	/**
	 * Stores what the browser measured.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $levels  Raw levels, one per bar.
	 * @return int[] The stored heights, or an empty array when the input is unusable.
	 */
	public static function save( $post_id, array $levels ) {
		$levels = array_map( 'floatval', array_values( $levels ) );
		$stamp  = self::stamp( $post_id );

		if ( '' === $stamp || self::POINTS !== count( $levels ) || max( $levels ) <= 0 || min( $levels ) < 0 ) {
			return array();
		}

		$points = self::scale( $levels );

		update_post_meta(
			absint( $post_id ),
			self::META,
			array(
				'stamp'  => $stamp,
				'points' => $points,
			)
		);

		return $points;
	}

	/**
	 * The stored detailed outline of a track.
	 *
	 * @param int $post_id Post ID.
	 * @return string One byte per bar, 0 to 100, in base64; empty when there is none yet.
	 */
	public static function get_detail( $post_id ) {
		$stored = get_post_meta( absint( $post_id ), self::META_DETAIL, true );

		if ( ! is_array( $stored ) || ! isset( $stored['stamp'], $stored['points'] ) || self::stamp( $post_id ) !== $stored['stamp'] ) {
			return '';
		}

		return (string) $stored['points'];
	}

	/**
	 * Whether the track could have a detailed outline but does not.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_detail_missing( $post_id ) {
		return '' !== self::local_path( $post_id ) && '' === self::get_detail( $post_id );
	}

	/**
	 * Stores a detailed outline.
	 *
	 * Any number of bars will do, so the measuring can be as fine as whoever does it can
	 * afford: a browser sends a couple of thousand, a script on the server more.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $levels  Raw levels, evenly spread over the whole track.
	 * @return string The stored outline, or an empty string when the input is unusable.
	 */
	public static function save_detail( $post_id, array $levels ) {
		$levels = array_map( 'floatval', array_values( $levels ) );
		$stamp  = self::stamp( $post_id );
		$count  = count( $levels );

		if ( '' === $stamp || $count < self::POINTS || $count > self::DETAIL_MAX || max( $levels ) <= 0 || min( $levels ) < 0 ) {
			return '';
		}

		// As text, because an array of this many numbers takes ten times the room.
		$points = base64_encode( pack( 'C*', ...self::scale( $levels ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

		update_post_meta(
			absint( $post_id ),
			self::META_DETAIL,
			array(
				'stamp'  => $stamp,
				'points' => $points,
			)
		);

		return $points;
	}

	/**
	 * Identifies the file an outline belongs to, so a replaced recording is redrawn.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function stamp( $post_id ) {
		$path = self::local_path( $post_id );

		return '' === $path ? '' : self::VERSION . ':' . filesize( $path ) . ':' . md5( basename( $path ) );
	}

	/**
	 * The pieces of a track, joined into one short MP3.
	 *
	 * @param int $post_id Post ID.
	 * @param int $part    Which part of the track, from 0.
	 * @param int $parts   How many parts the track is taken in. Each gives POINTS pieces.
	 * @return string Empty when the file cannot be sampled.
	 */
	public static function samples( $post_id, $part = 0, $parts = 1 ) {
		$path = self::local_path( $post_id );

		return '' === $path ? '' : self::cut( $path, $part, $parts );
	}

	/**
	 * The track's file on this server, or an empty string.
	 *
	 * Only MP3s inside the uploads folder: the address can be typed in by hand, and it
	 * must not become a way to open other files.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function local_path( $post_id ) {
		$url     = strtok( (string) PLP_Source::audio_url( $post_id ), '?#' );
		$uploads = wp_get_upload_dir();
		$base    = preg_replace( '#^https?:#', '', (string) $uploads['baseurl'] );
		$url     = preg_replace( '#^https?:#', '', (string) $url );

		if ( '' === $base || 0 !== strpos( $url, $base . '/' ) ) {
			return '';
		}

		$root = realpath( $uploads['basedir'] );
		$path = realpath( $uploads['basedir'] . rawurldecode( substr( $url, strlen( $base ) ) ) );

		if ( ! $root || ! $path || 0 !== strpos( $path, $root . DIRECTORY_SEPARATOR ) ) {
			return '';
		}

		return preg_match( '/\.mp3$/i', $path ) && is_readable( $path ) ? $path : '';
	}

	/**
	 * Cuts the pieces out of a file.
	 *
	 * @param string $path  Path to an MP3.
	 * @param int    $part  Which part of the track, from 0.
	 * @param int    $parts How many parts the track is taken in.
	 * @return string
	 */
	public static function cut( $path, $part = 0, $parts = 1 ) {
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( ! $handle ) {
			return '';
		}

		$size  = (int) filesize( $path );
		$start = 0;
		$head  = (string) fread( $handle, 10 ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		// The tag at the front can hold a cover image of several megabytes.
		if ( 10 === strlen( $head ) && 'ID3' === substr( $head, 0, 3 ) ) {
			$start = 10
				+ ( ( ord( $head[6] ) & 127 ) << 21 )
				+ ( ( ord( $head[7] ) & 127 ) << 14 )
				+ ( ( ord( $head[8] ) & 127 ) << 7 )
				+ ( ord( $head[9] ) & 127 );
		}

		// The largest frame there is, 1441 bytes, for each wanted one and the search.
		$window = 1441 * ( self::FRAMES + 3 );
		$length = $size - $start;

		if ( $length < $window * 4 ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

			return '';
		}

		fseek( $handle, $start );

		$toc   = self::seek_table( (string) fread( $handle, 4096 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out   = '';
		$piece = '';

		for ( $i = 0; $i < self::POINTS; $i++ ) {
			$share = ( $part + $i / self::POINTS ) / $parts;

			// With a variable bit rate, half the bytes are not half the time.
			if ( $toc ) {
				$at    = $share * 100;
				$step  = (int) floor( $at );
				$next  = $step < 99 ? $toc[ $step + 1 ] : 256;
				$share = ( $toc[ $step ] + ( $next - $toc[ $step ] ) * ( $at - $step ) ) / 256;
			}

			// Never the very first frame: it may describe the length of the whole file,
			// which would be wrong for this one.
			$from = (int) max( 4096, min( $share * $length, $length - $window ) );

			fseek( $handle, $start + $from );

			$found = self::frames( (string) fread( $handle, $window ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

			// Every piece has to be the same length in time, or the bars would slide. An
			// unreadable spot repeats the one before it.
			if ( '' !== $found ) {
				$piece = $found;
			}

			if ( '' === $piece ) {
				break;
			}

			$out .= $piece;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return '' === $piece ? '' : $out;
	}

	/**
	 * The first run of whole frames in a piece of the file.
	 *
	 * @param string $data Raw bytes from anywhere in the file.
	 * @return string Empty when there is no such run.
	 */
	private static function frames( $data ) {
		$end = strlen( $data );

		for ( $from = 0; $from < 2 * 1441 && $from < $end; $from++ ) {
			$at    = $from;
			$count = 0;

			// A run of headers exactly one frame apart is real; a single match is often
			// just audio data that happens to look like one.
			while ( $count < self::FRAMES && $at + 4 <= $end ) {
				$size = self::frame_size( $data, $at );

				if ( ! $size || $at + $size > $end ) {
					break;
				}

				$at += $size;
				$count++;
			}

			if ( self::FRAMES === $count ) {
				return substr( $data, $from, $at - $from );
			}
		}

		return '';
	}

	/**
	 * Stretches the raw levels to 0–100.
	 *
	 * Mastered music is loud all the way through, so drawn as it is it would be one
	 * solid block. The floor sits under the quiet parts, but never above half of the
	 * loud ones, so a steady track still looks steady.
	 *
	 * @param float[] $levels Raw levels.
	 * @return int[]
	 */
	private static function scale( array $levels ) {
		$sorted = $levels;
		sort( $sorted );

		$count = count( $sorted );
		$high  = $sorted[ (int) ( $count * 0.98 ) ];
		$floor = min( $sorted[ (int) ( $count * 0.05 ) ] * 0.8, $high * 0.5 );
		$range = max( 0.000001, $high - $floor );

		return array_map(
			static function ( $level ) use ( $floor, $range ) {
				return (int) round( max( 4, min( 100, ( $level - $floor ) / $range * 100 ) ) );
			},
			$levels
		);
	}

	/**
	 * The time-to-position table of a variable bit rate file.
	 *
	 * @param string $data The first bytes after the tag.
	 * @return int[] A hundred values, or an empty array.
	 */
	private static function seek_table( $data ) {
		$at = strpos( $data, 'Xing' );

		// `Info` in the same place means a constant bit rate, which needs no table.
		if ( false === $at || strlen( $data ) < $at + 116 ) {
			return array();
		}

		$flags = ord( $data[ $at + 7 ] );

		if ( ! ( $flags & 4 ) ) {
			return array();
		}

		$from = $at + 8 + ( $flags & 1 ? 4 : 0 ) + ( $flags & 2 ? 4 : 0 );

		return array_values( unpack( 'C100', substr( $data, $from, 100 ) ) );
	}

	/**
	 * Length of the Layer III frame starting here.
	 *
	 * @param string $data Raw bytes.
	 * @param int    $at   Offset.
	 * @return int 0 when no frame starts here.
	 */
	private static function frame_size( $data, $at ) {
		static $rates = array(
			1 => array( 0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320 ),
			2 => array( 0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160 ),
		);
		static $samples = array( 44100, 48000, 32000 );

		if ( "\xFF" !== $data[ $at ] ) {
			return 0;
		}

		$second  = ord( $data[ $at + 1 ] );
		$third   = ord( $data[ $at + 2 ] );
		$version = ( $second >> 3 ) & 3;
		$rate    = $third >> 4;
		$sample  = ( $third >> 2 ) & 3;

		if ( 0xE0 !== ( $second & 0xE0 ) || 1 === $version || 1 !== ( ( $second >> 1 ) & 3 ) || 0 === $rate || 15 === $rate || 3 === $sample ) {
			return 0;
		}

		$hertz = $samples[ $sample ] >> ( 3 === $version ? 0 : ( 2 === $version ? 1 : 2 ) );
		$kbps  = $rates[ 3 === $version ? 1 : 2 ][ $rate ];

		return (int) floor( ( 3 === $version ? 144000 : 72000 ) * $kbps / $hertz ) + ( ( $third >> 1 ) & 1 );
	}
}
