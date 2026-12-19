<?php
/**
 * Share pictures for tracks that have no artwork of their own.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Draws one 1200×630 picture per coverless track, for link previews.
 *
 * Facebook, Messenger, WhatsApp and the rest show og:image as the big picture of a
 * shared link. A track without artwork used to fall back to the site's single
 * default picture, so every coverless share looked the same. This draws one per
 * track, once, and keeps it in the uploads folder: the site's share background (or
 * a dark neon one), the track's title, its length and categories, its real waveform
 * where there is one, and the coloured initial the player itself shows in place of
 * a cover.
 *
 * Needs GD with FreeType, which practically every host has. Both fonts ship with
 * the plugin under the SIL Open Font License (public/fonts/OFL.txt).
 */
class PLP_Share_Image {

	const WIDTH  = 1200;
	const HEIGHT = 630;

	/**
	 * Part of every file name: bump it to redraw all pictures after a change here.
	 */
	const STYLE = 1;

	/**
	 * Folder under the uploads directory.
	 */
	const DIR = 'pl-player/share';

	/**
	 * Left margin of the text and the waveform.
	 */
	const MARGIN = 64;

	/**
	 * Whether this server can draw at all.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'imagecreatetruecolor' )
			&& function_exists( 'imagettftext' )
			&& function_exists( 'imagejpeg' )
			&& is_readable( self::font( 'title' ) )
			&& is_readable( self::font( 'text' ) );
	}

	/**
	 * The picture of a track, drawn on first use.
	 *
	 * The file name carries a hash of everything drawn on it, so a renamed track or
	 * a new background gets a new file — and a new address, which is what makes
	 * Facebook fetch it again instead of showing its cached copy.
	 *
	 * @param array $track Track data from PLP_Source::track_data().
	 * @return array|null `url`, `width`, `height`; null when it cannot be drawn.
	 */
	public static function get( array $track ) {
		if ( empty( $track['id'] ) || ! self::available() ) {
			return null;
		}

		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}

		$dir  = trailingslashit( $uploads['basedir'] ) . self::DIR;
		$name = absint( $track['id'] ) . '-' . self::signature( $track ) . '.jpg';
		$path = $dir . '/' . $name;

		if ( ! file_exists( $path ) ) {
			if ( ! wp_mkdir_p( $dir ) || ! self::draw( $track, $path ) ) {
				return null;
			}

			self::prune( $dir, absint( $track['id'] ), $name );
		}

		return array(
			'url'    => set_url_scheme( trailingslashit( $uploads['baseurl'] ) . self::DIR . '/' . $name ),
			'width'  => self::WIDTH,
			'height' => self::HEIGHT,
		);
	}

	/**
	 * Short hash of what the picture shows.
	 *
	 * @param array $track Track data.
	 * @return string
	 */
	private static function signature( array $track ) {
		$background = self::background();

		return substr(
			md5(
				(string) wp_json_encode(
					array(
						self::STYLE,
						self::text( isset( $track['title'] ) ? $track['title'] : '' ),
						self::meta_line( $track ),
						isset( $track['hue'] ) ? (int) $track['hue'] : 0,
						isset( $track['initial'] ) ? (string) $track['initial'] : '',
						md5( implode( ',', PLP_Waveform::get( $track['id'] ) ) ),
						$background ? array( $background['id'], $background['time'] ) : 0,
						self::text( get_bloginfo( 'name' ) ),
					)
				)
			),
			0,
			10
		);
	}

	/**
	 * Deletes the track's earlier pictures once a new one exists.
	 *
	 * @param string $dir  Folder.
	 * @param int    $id   Track ID.
	 * @param string $keep File name to keep.
	 */
	private static function prune( $dir, $id, $keep ) {
		foreach ( (array) glob( $dir . '/' . $id . '-*.jpg' ) as $file ) {
			if ( basename( $file ) !== $keep ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * The background picture: the plugin setting, else the SEO plugin's default
	 * share image, else none (a drawn neon background is used).
	 *
	 * @return array|null `id`, `path`, `time`.
	 */
	private static function background() {
		static $cache = false;

		if ( false !== $cache ) {
			return $cache;
		}

		$id = absint( plp_get_settings()['share_background'] );

		if ( ! $id ) {
			$id = self::seo_default_image();
		}

		/**
		 * Filters the attachment drawn behind coverless share pictures.
		 *
		 * @param int $id Attachment ID; 0 for the built-in neon background.
		 */
		$id   = absint( apply_filters( 'plp_share_background', $id ) );
		$path = ( $id && wp_attachment_is_image( $id ) ) ? get_attached_file( $id ) : '';

		$cache = ( $path && is_readable( $path ) )
			? array(
				'id'   => $id,
				'path' => $path,
				'time' => (int) filemtime( $path ),
			)
			: null;

		return $cache;
	}

	/**
	 * The default share image an SEO plugin already has, as an attachment ID.
	 *
	 * @return int
	 */
	private static function seo_default_image() {
		$seopress = get_option( 'seopress_social_option_name' );

		if ( is_array( $seopress ) ) {
			if ( ! empty( $seopress['seopress_social_facebook_img_attachment_id'] ) ) {
				return absint( $seopress['seopress_social_facebook_img_attachment_id'] );
			}

			if ( ! empty( $seopress['seopress_social_facebook_img'] ) ) {
				return absint( attachment_url_to_postid( $seopress['seopress_social_facebook_img'] ) );
			}
		}

		$yoast = get_option( 'wpseo_social' );

		if ( is_array( $yoast ) && ! empty( $yoast['og_default_image_id'] ) ) {
			return absint( $yoast['og_default_image_id'] );
		}

		return 0;
	}

	/* ---------------------------------------------------------------------
	 * Drawing
	 * ------------------------------------------------------------------ */

	/**
	 * Draws the picture into a file.
	 *
	 * @param array  $track Track data.
	 * @param string $path  Target file.
	 * @return bool
	 */
	private static function draw( array $track, $path ) {
		$image = imagecreatetruecolor( self::WIDTH, self::HEIGHT );

		if ( ! $image ) {
			return false;
		}

		imagealphablending( $image, true );

		$background = self::background();

		if ( ! $background || ! self::paint_photo( $image, $background['path'] ) ) {
			self::paint_neon( $image );
		}

		self::shade( $image );

		$hue = isset( $track['hue'] ) ? (int) $track['hue'] : 250;

		self::paint_brand( $image, $hue, isset( $track['initial'] ) ? (string) $track['initial'] : '' );
		$bottom = self::paint_title( $image, $hue, self::text( isset( $track['title'] ) ? $track['title'] : '' ) );
		self::paint_meta( $image, $bottom, self::meta_line( $track ) );
		self::paint_wave( $image, absint( $track['id'] ) );

		// A temporary name first, so a visitor never gets half a file.
		$temp = $path . '.' . wp_generate_password( 6, false ) . '.tmp';

		imageinterlace( $image, true );
		$written = imagejpeg( $image, $temp, 84 );
		unset( $image );

		if ( ! $written ) {
			wp_delete_file( $temp );

			return false;
		}

		if ( ! @rename( $temp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace within uploads.
			wp_delete_file( $temp );

			return file_exists( $path );
		}

		return true;
	}

	/**
	 * Fills the canvas with a photo, cropped to cover it.
	 *
	 * @param GdImage|resource $image Canvas.
	 * @param string           $file  Photo file.
	 * @return bool
	 */
	private static function paint_photo( $image, $file ) {
		$data   = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local attachment file.
		$source = $data ? @imagecreatefromstring( $data ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable formats fall back to the drawn background.

		if ( ! $source ) {
			return false;
		}

		$width  = imagesx( $source );
		$height = imagesy( $source );
		$scale  = max( self::WIDTH / $width, self::HEIGHT / $height );
		$crop_w = (int) round( self::WIDTH / $scale );
		$crop_h = (int) round( self::HEIGHT / $scale );

		imagecopyresampled(
			$image,
			$source,
			0,
			0,
			(int) ( ( $width - $crop_w ) / 2 ),
			(int) ( ( $height - $crop_h ) / 2 ),
			self::WIDTH,
			self::HEIGHT,
			$crop_w,
			$crop_h
		);

		return true;
	}

	/**
	 * A dark club background with magenta and cyan light, for sites with no photo.
	 *
	 * @param GdImage|resource $image Canvas.
	 */
	private static function paint_neon( $image ) {
		imagefill( $image, 0, 0, imagecolorallocate( $image, 8, 6, 18 ) );

		self::glow( $image, 980, 150, 620, array( 255, 46, 196 ), 34 );
		self::glow( $image, 180, 660, 560, array( 30, 210, 255 ), 30 );
		self::glow( $image, 640, 330, 760, array( 120, 60, 255 ), 18 );

		// Light beams from the top, as from a club ceiling.
		foreach ( array( array( 760, 255, 46, 196 ), array( 940, 120, 90, 255 ), array( 1110, 30, 210, 255 ) ) as $beam ) {
			$colour = imagecolorallocatealpha( $image, $beam[1], $beam[2], $beam[3], 116 );

			for ( $spread = 0; $spread < 5; $spread++ ) {
				imagefilledpolygon(
					$image,
					array( $beam[0] - 4, -10, $beam[0] + 4, -10, $beam[0] - 260 + $spread * 40, self::HEIGHT, $beam[0] - 380 + $spread * 40, self::HEIGHT ),
					$colour
				);
			}
		}
	}

	/**
	 * A soft round light: stacked translucent discs.
	 *
	 * @param GdImage|resource $image    Canvas.
	 * @param int              $x        Centre.
	 * @param int              $y        Centre.
	 * @param int              $radius   Outer radius.
	 * @param int[]            $rgb      Colour.
	 * @param int              $steps    Number of discs; more is brighter.
	 */
	private static function glow( $image, $x, $y, $radius, array $rgb, $steps ) {
		$colour = imagecolorallocatealpha( $image, $rgb[0], $rgb[1], $rgb[2], 122 );

		for ( $i = 0; $i < $steps; $i++ ) {
			$size = (int) ( $radius * 2 * ( 1 - $i / $steps ) );
			imagefilledellipse( $image, $x, $y, $size, $size, $colour );
		}
	}

	/**
	 * Darkens the left side and the bottom, where the text and the waveform go.
	 *
	 * @param GdImage|resource $image Canvas.
	 */
	private static function shade( $image ) {
		$reach = 880;

		for ( $x = 0; $x < $reach; $x += 4 ) {
			$alpha = (int) ( 22 + ( 127 - 22 ) * pow( $x / $reach, 1.5 ) );
			imagefilledrectangle( $image, $x, 0, $x + 3, self::HEIGHT, imagecolorallocatealpha( $image, 4, 2, 10, min( 127, $alpha ) ) );
		}

		$top = 400;

		for ( $y = $top; $y < self::HEIGHT; $y += 3 ) {
			$alpha = (int) ( 127 - ( 127 - 30 ) * pow( ( $y - $top ) / ( self::HEIGHT - $top ), 1.2 ) );
			imagefilledrectangle( $image, 0, $y, self::WIDTH, $y + 2, imagecolorallocatealpha( $image, 4, 2, 10, max( 0, $alpha ) ) );
		}
	}

	/**
	 * The player's coloured initial and the site's name, top left.
	 *
	 * @param GdImage|resource $image   Canvas.
	 * @param int              $hue     Track hue.
	 * @param string           $initial Track initial.
	 */
	private static function paint_brand( $image, $hue, $initial ) {
		$size = 72;
		$left = self::MARGIN;
		$top  = 54;

		self::paint_tile( $image, $left, $top, $size, $hue, $initial );

		$name = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( self::text( get_bloginfo( 'name' ) ) ) : strtoupper( self::text( get_bloginfo( 'name' ) ) );

		self::spaced_text( $image, 21, $left + $size + 22, $top + $size / 2 + 8, self::font( 'text' ), $name, array( 236, 234, 248 ), 3, self::WIDTH - $left - $size - 22 - self::MARGIN );
	}

	/**
	 * The placeholder cover of the player: a rounded square in the track's colour,
	 * lit from the top left, with the initial on it.
	 *
	 * @param GdImage|resource $image   Canvas.
	 * @param int              $left    Position.
	 * @param int              $top     Position.
	 * @param int              $size    Side length.
	 * @param int              $hue     Track hue.
	 * @param string           $initial Initial letter.
	 */
	private static function paint_tile( $image, $left, $top, $size, $hue, $initial ) {
		$tile = imagecreatetruecolor( $size, $size );

		// Same recipe as the player's CSS: a dark diagonal gradient with a light spot.
		for ( $y = 0; $y < $size; $y++ ) {
			$t   = $y / $size;
			$rgb = self::hsl( $hue, 0.44, 0.30 - 0.14 * $t );
			imageline( $tile, 0, $y, $size, $y, imagecolorallocate( $tile, $rgb[0], $rgb[1], $rgb[2] ) );
		}

		imagealphablending( $tile, true );
		$spot = self::hsl( $hue, 0.55, 0.46 );
		self::glow( $tile, (int) ( $size * 0.32 ), (int) ( $size * 0.24 ), (int) ( $size * 0.62 ), $spot, 14 );

		if ( '' !== $initial ) {
			$font = self::font( 'title' );
			$px   = 34;
			$box  = imagettfbbox( $px, 0, $font, $initial );
			$x    = (int) ( ( $size - ( $box[2] - $box[0] ) ) / 2 - $box[0] );
			$y    = (int) ( ( $size - ( $box[1] - $box[7] ) ) / 2 - $box[7] );
			imagettftext( $tile, $px, 0, $x, $y, imagecolorallocate( $tile, 255, 255, 255 ), $font, $initial );
		}

		// Copy only what falls inside the rounded corners.
		$radius = 14;
		$neon   = self::hsl( $hue, 1, 0.62 );

		self::rounded( $image, $left - 4, $top - 4, $size + 8, $radius + 4, imagecolorallocatealpha( $image, $neon[0], $neon[1], $neon[2], 96 ) );

		for ( $y = 0; $y < $size; $y++ ) {
			for ( $x = 0; $x < $size; $x++ ) {
				if ( self::inside_rounded( $x, $y, $size, $radius ) ) {
					imagesetpixel( $image, $left + $x, $top + $y, imagecolorat( $tile, $x, $y ) );
				}
			}
		}

		unset( $tile );
	}

	/**
	 * The title in neon, as large as fits in three lines.
	 *
	 * @param GdImage|resource $image Canvas.
	 * @param int              $hue   Track hue.
	 * @param string           $title Title.
	 * @return int Baseline of the last line.
	 */
	private static function paint_title( $image, $hue, $title ) {
		$font  = self::font( 'title' );
		$width = 740;
		$top   = 196;
		$room  = 410 - $top;
		$size  = 0;
		$lines = array();

		// Two big lines read better than three: try that first, down to a size that
		// is still large, and only then allow a third line.
		foreach ( array( array( 2, 52 ), array( 3, 36 ) ) as $limit ) {
			for ( $try = 66; $try >= $limit[1]; $try -= 2 ) {
				$wrapped = self::wrap( $title, $font, $try, $width );

				if ( count( $wrapped ) <= $limit[0] && count( $wrapped ) * $try * 1.22 <= $room + $try * 0.3 ) {
					$size  = $try;
					$lines = $wrapped;
					break 2;
				}
			}
		}

		if ( ! $size ) {
			$size  = 36;
			$lines = self::wrap( $title, $font, $size, $width );
		}

		if ( count( $lines ) > 3 ) {
			$lines    = array_slice( $lines, 0, 3 );
			$lines[2] = self::fit( $lines[2] . '…', $font, $size, $width );
		}

		$glow = self::hsl( $hue, 1, 0.6 );
		$y    = $top + $size;

		foreach ( $lines as $index => $line ) {
			if ( $index ) {
				$y += (int) round( $size * 1.22 );
			}

			self::neon_text( $image, $size, self::MARGIN, $y, $font, $line, $glow );
		}

		return $y;
	}

	/**
	 * Artist, length and categories under the title.
	 *
	 * @param GdImage|resource $image  Canvas.
	 * @param int              $bottom Baseline of the title's last line.
	 * @param string           $line   Text.
	 */
	private static function paint_meta( $image, $bottom, $line ) {
		if ( '' === $line ) {
			return;
		}

		$font = self::font( 'text' );
		$line = self::fit( $line, $font, 25, self::WIDTH - 2 * self::MARGIN );

		imagettftext( $image, 25, 0, self::MARGIN + 1, $bottom + 58, imagecolorallocatealpha( $image, 0, 0, 0, 40 ), $font, $line );
		imagettftext( $image, 25, 0, self::MARGIN, $bottom + 56, imagecolorallocate( $image, 110, 228, 255 ), $font, $line );
	}

	/**
	 * The track's waveform across the bottom, magenta to cyan.
	 *
	 * Tracks without a measured outline get a made-up one, the same every time for
	 * the same track, so the picture still reads as "audio".
	 *
	 * @param GdImage|resource $image Canvas.
	 * @param int              $id    Track ID.
	 */
	private static function paint_wave( $image, $id ) {
		$points = PLP_Waveform::get( $id );

		if ( ! $points ) {
			$points = self::made_up_wave( $id );
		}

		$bars   = 150;
		$left   = self::MARGIN;
		$span   = self::WIDTH - 2 * self::MARGIN;
		$step   = $span / $bars;
		$bar    = 4;
		$centre = 560;
		$reach  = 46;
		$count  = count( $points );
		$from   = array( 255, 46, 196 );
		$to     = array( 40, 220, 255 );

		for ( $i = 0; $i < $bars; $i++ ) {
			$a     = (int) floor( $i * $count / $bars );
			$b     = max( $a + 1, (int) floor( ( $i + 1 ) * $count / $bars ) );
			$level = max( array_slice( $points, $a, $b - $a ) );
			$half  = max( 2, (int) round( $level / 100 * $reach ) );
			$x     = (int) round( $left + $i * $step );
			$t     = $i / ( $bars - 1 );
			$rgb   = array(
				(int) ( $from[0] + ( $to[0] - $from[0] ) * $t ),
				(int) ( $from[1] + ( $to[1] - $from[1] ) * $t ),
				(int) ( $from[2] + ( $to[2] - $from[2] ) * $t ),
			);

			imagefilledrectangle( $image, $x - 3, $centre - $half - 4, $x + $bar + 2, $centre + $half + 4, imagecolorallocatealpha( $image, $rgb[0], $rgb[1], $rgb[2], 108 ) );
			imagefilledrectangle( $image, $x - 1, $centre - $half - 1, $x + $bar, $centre + $half + 1, imagecolorallocatealpha( $image, $rgb[0], $rgb[1], $rgb[2], 70 ) );
			imagefilledrectangle(
				$image,
				$x,
				$centre - $half,
				$x + $bar - 1,
				$centre + $half,
				imagecolorallocate( $image, (int) ( $rgb[0] * 0.75 + 64 ), (int) ( $rgb[1] * 0.75 + 64 ), (int) ( $rgb[2] * 0.75 + 64 ) )
			);
		}
	}

	/**
	 * A plausible, repeatable outline for a track with none measured.
	 *
	 * @param int $id Track ID.
	 * @return int[]
	 */
	private static function made_up_wave( $id ) {
		$points = array();
		$phase  = ( $id % 97 ) / 9;
		$seed   = $id;

		for ( $i = 0; $i < 240; $i++ ) {
			// A small linear congruential generator: repeatable without touching mt_rand.
			$seed  = ( $seed * 1103515245 + 12345 ) % 2147483648;
			$noise = ( $seed / 2147483648 ) * 24 - 12;
			$level = 52 + 20 * sin( $i / 9 + $phase ) + 14 * sin( $i / 23 + $phase * 2 ) + $noise;

			// Quiet start and end, as a mix fades in and out.
			$edge  = min( 1, min( $i, 239 - $i ) / 12 );
			$points[] = (int) max( 6, min( 100, $level * ( 0.35 + 0.65 * $edge ) ) );
		}

		return $points;
	}

	/* ---------------------------------------------------------------------
	 * Text
	 * ------------------------------------------------------------------ */

	/**
	 * The second line: artist, length, up to two categories.
	 *
	 * @param array $track Track data.
	 * @return string
	 */
	private static function meta_line( array $track ) {
		$parts = array();

		if ( ! empty( $track['artist'] ) ) {
			$parts[] = self::text( $track['artist'] );
		}

		if ( ! empty( $track['duration'] ) && ! empty( $track['duration_human'] ) ) {
			$parts[] = (string) $track['duration_human'];
		}

		foreach ( array_slice( isset( $track['categories'] ) ? (array) $track['categories'] : array(), 0, 2 ) as $term ) {
			if ( ! empty( $term['name'] ) ) {
				$parts[] = self::text( $term['name'] );
			}
		}

		return implode( '  ·  ', $parts );
	}

	/**
	 * Plain text from a WordPress title: entities decoded, tags gone.
	 *
	 * @param string $text Raw.
	 * @return string
	 */
	private static function text( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Text in white with a glow of the given colour around it.
	 *
	 * @param GdImage|resource $image Canvas.
	 * @param int              $size  Font size.
	 * @param int              $x     Left.
	 * @param int              $y     Baseline.
	 * @param string           $font  Font file.
	 * @param string           $text  Text.
	 * @param int[]            $glow  Glow colour.
	 */
	private static function neon_text( $image, $size, $x, $y, $font, $text, array $glow ) {
		// Wide and faint outside, tighter and stronger near the letters: a halo, not
		// an outline.
		foreach ( array( 18 => 125, 13 => 123, 9 => 120, 5 => 115, 2 => 106 ) as $radius => $alpha ) {
			$colour = imagecolorallocatealpha( $image, $glow[0], $glow[1], $glow[2], $alpha );
			$step   = $radius > 8 ? 20 : 30;

			for ( $angle = 0; $angle < 360; $angle += $step ) {
				imagettftext(
					$image,
					$size,
					0,
					$x + (int) round( cos( deg2rad( $angle ) ) * $radius ),
					$y + (int) round( sin( deg2rad( $angle ) ) * $radius ),
					$colour,
					$font,
					$text
				);
			}
		}

		$edge = self::hsl( 0, 0, 1 );
		imagettftext( $image, $size, 0, $x, $y, imagecolorallocate( $image, $edge[0], $edge[1], $edge[2] ), $font, $text );
	}

	/**
	 * Text with extra space between the letters.
	 *
	 * @param GdImage|resource $image   Canvas.
	 * @param int              $size    Font size.
	 * @param int              $x       Left.
	 * @param int              $y       Baseline.
	 * @param string           $font    Font file.
	 * @param string           $text    Text.
	 * @param int[]            $rgb     Colour.
	 * @param int              $spacing Extra pixels per letter.
	 * @param int              $width   Room available.
	 */
	private static function spaced_text( $image, $size, $x, $y, $font, $text, array $rgb, $spacing, $width ) {
		$colour = imagecolorallocate( $image, $rgb[0], $rgb[1], $rgb[2] );
		$end    = $x + $width;

		foreach ( self::chars( $text ) as $char ) {
			$box     = imagettfbbox( $size, 0, $font, $char );
			$advance = ( ' ' === $char ) ? (int) ( $size * 0.33 ) : ( $box[2] - $box[0] );

			if ( $x + $advance > $end ) {
				break;
			}

			imagettftext( $image, $size, 0, $x, $y, $colour, $font, $char );
			$x += $advance + $spacing + ( ' ' === $char ? 0 : 1 );
		}
	}

	/**
	 * Breaks text into lines no wider than the room.
	 *
	 * @param string $text  Text.
	 * @param string $font  Font file.
	 * @param int    $size  Font size.
	 * @param int    $width Room.
	 * @return string[]
	 */
	private static function wrap( $text, $font, $size, $width ) {
		$words = preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$count = count( $words );

		if ( ! $count ) {
			return array();
		}

		// Fewest lines first (greedy), then the most even split into that many lines,
		// so a title never ends up with one short word stranded on a line of its own.
		$greedy = 1;
		$line   = '';

		foreach ( $words as $word ) {
			$try = '' === $line ? $word : $line . ' ' . $word;

			if ( '' !== $line && self::width( $try, $font, $size ) > $width ) {
				++$greedy;
				$try = $word;
			}

			$line = $try;
		}

		// cost[i][k]: least raggedness setting words i.. on k lines.
		$cost  = array();
		$break = array();
		$wide  = array();

		for ( $i = $count; $i >= 0; $i-- ) {
			for ( $k = 0; $k <= $greedy; $k++ ) {
				$cost[ $i ][ $k ] = ( $i === $count && 0 === $k ) ? 0 : INF;
			}
		}

		for ( $i = $count - 1; $i >= 0; $i-- ) {
			for ( $j = $i + 1; $j <= $count; $j++ ) {
				$key = $i . ':' . $j;

				if ( ! isset( $wide[ $key ] ) ) {
					$wide[ $key ] = self::width( implode( ' ', array_slice( $words, $i, $j - $i ) ), $font, $size );
				}

				// One over-wide word may stand alone; it gets cut below.
				if ( $wide[ $key ] > $width && $j > $i + 1 ) {
					break;
				}

				$slack = max( 0, $width - $wide[ $key ] );

				for ( $k = 1; $k <= $greedy; $k++ ) {
					$total = $slack * $slack + $cost[ $j ][ $k - 1 ];

					if ( $total < $cost[ $i ][ $k ] ) {
						$cost[ $i ][ $k ]  = $total;
						$break[ $i ][ $k ] = $j;
					}
				}
			}
		}

		$lines = array();

		if ( is_finite( $cost[0][ $greedy ] ) ) {
			for ( $i = 0, $k = $greedy; $i < $count; $k-- ) {
				$j       = $break[ $i ][ $k ];
				$lines[] = implode( ' ', array_slice( $words, $i, $j - $i ) );
				$i       = $j;
			}
		} else {
			$lines = array( implode( ' ', $words ) );
		}

		// A single word wider than the room is cut rather than left to spill over.
		foreach ( $lines as $index => $one ) {
			if ( self::width( $one, $font, $size ) > $width ) {
				$lines[ $index ] = self::fit( $one, $font, $size, $width );
			}
		}

		return $lines;
	}

	/**
	 * Shortens text with an ellipsis until it fits.
	 *
	 * @param string $text  Text.
	 * @param string $font  Font file.
	 * @param int    $size  Font size.
	 * @param int    $width Room.
	 * @return string
	 */
	private static function fit( $text, $font, $size, $width ) {
		if ( self::width( $text, $font, $size ) <= $width ) {
			return $text;
		}

		$chars = self::chars( rtrim( $text, '…' ) );

		while ( $chars && self::width( rtrim( implode( '', $chars ) ) . '…', $font, $size ) > $width ) {
			array_pop( $chars );
		}

		return rtrim( implode( '', $chars ) ) . '…';
	}

	/**
	 * Width of a line of text in pixels.
	 *
	 * @param string $text Text.
	 * @param string $font Font file.
	 * @param int    $size Font size.
	 * @return int
	 */
	private static function width( $text, $font, $size ) {
		$box = imagettfbbox( $size, 0, $font, $text );

		return $box ? (int) ( $box[2] - $box[0] ) : 0;
	}

	/**
	 * UTF-8 aware character list.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function chars( $text ) {
		return function_exists( 'mb_str_split' ) ? mb_str_split( $text ) : (array) preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
	}

	/**
	 * Font file path.
	 *
	 * @param string $role `title` or `text`.
	 * @return string
	 */
	private static function font( $role ) {
		return PLP_PATH . ( 'title' === $role ? 'public/fonts/RussoOne-Regular.ttf' : 'public/fonts/Inter-Bold.ttf' );
	}

	/* ---------------------------------------------------------------------
	 * Shapes and colours
	 * ------------------------------------------------------------------ */

	/**
	 * A filled rounded square.
	 *
	 * @param GdImage|resource $image  Canvas.
	 * @param int              $left   Position.
	 * @param int              $top    Position.
	 * @param int              $size   Side.
	 * @param int              $radius Corner radius.
	 * @param int              $colour Allocated colour.
	 */
	private static function rounded( $image, $left, $top, $size, $radius, $colour ) {
		$right  = $left + $size - 1;
		$bottom = $top + $size - 1;

		imagefilledrectangle( $image, $left + $radius, $top, $right - $radius, $bottom, $colour );
		imagefilledrectangle( $image, $left, $top + $radius, $left + $radius - 1, $bottom - $radius, $colour );
		imagefilledrectangle( $image, $right - $radius + 1, $top + $radius, $right, $bottom - $radius, $colour );

		foreach ( array( array( $left + $radius, $top + $radius, 180, 270 ), array( $right - $radius, $top + $radius, 270, 360 ), array( $right - $radius, $bottom - $radius, 0, 90 ), array( $left + $radius, $bottom - $radius, 90, 180 ) ) as $corner ) {
			imagefilledarc( $image, $corner[0], $corner[1], $radius * 2, $radius * 2, $corner[2], $corner[3], $colour, IMG_ARC_PIE );
		}
	}

	/**
	 * Whether a pixel of a square lies inside its rounded corners.
	 *
	 * @param int $x      Pixel.
	 * @param int $y      Pixel.
	 * @param int $size   Side.
	 * @param int $radius Corner radius.
	 * @return bool
	 */
	private static function inside_rounded( $x, $y, $size, $radius ) {
		$cx = $x < $radius ? $radius : ( $x >= $size - $radius ? $size - $radius - 1 : $x );
		$cy = $y < $radius ? $radius : ( $y >= $size - $radius ? $size - $radius - 1 : $y );

		return ( $x - $cx ) * ( $x - $cx ) + ( $y - $cy ) * ( $y - $cy ) <= $radius * $radius;
	}

	/**
	 * HSL to RGB.
	 *
	 * @param int   $hue        0–359.
	 * @param float $saturation 0–1.
	 * @param float $lightness  0–1.
	 * @return int[]
	 */
	private static function hsl( $hue, $saturation, $lightness ) {
		$hue    = ( ( $hue % 360 ) + 360 ) % 360 / 360;
		$chroma = ( 1 - abs( 2 * $lightness - 1 ) ) * $saturation;
		$rgb    = array();

		foreach ( array( 1 / 3, 0, -1 / 3 ) as $shift ) {
			$t = $hue + $shift;
			$t = $t < 0 ? $t + 1 : ( $t > 1 ? $t - 1 : $t );

			if ( $t < 1 / 6 ) {
				$value = 6 * $t;
			} elseif ( $t < 1 / 2 ) {
				$value = 1;
			} elseif ( $t < 2 / 3 ) {
				$value = ( 2 / 3 - $t ) * 6;
			} else {
				$value = 0;
			}

			$rgb[] = (int) round( 255 * ( $lightness - $chroma / 2 + $chroma * $value ) );
		}

		return array_map(
			static function ( $channel ) {
				return max( 0, min( 255, $channel ) );
			},
			$rgb
		);
	}
}
