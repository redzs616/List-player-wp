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
	 * Side of the square cover drawn in the same style (PLP_Share_Image::cover()).
	 */
	const COVER = 1200;

	/**
	 * Looks of the square cover, by key.
	 *
	 * - photo:  the share background, dimmed, with a light in the track's colour.
	 * - tint:   the same photo in black and white, washed in the track's colour.
	 * - club:   no photo: drawn club lights in the track's own colours.
	 * - bottom: the photo kept bright at the top, the title low above the waveform.
	 * - genre:  the photo washed in the colours of the track's genre (FAMILIES).
	 */
	const VARIANTS = array( 'photo', 'tint', 'club', 'bottom', 'genre' );

	/**
	 * Genre families and their colours (hues), matched by words in category names,
	 * in this order: "Tech House" is house, "Melodic Techno" is techno.
	 *
	 * Techno is cold and dark, house warm, trance purple and bright, ambient soft,
	 * EDM the site's own magenta and cyan.
	 */
	const FAMILIES = array(
		'techno'  => array(
			'words' => array( 'techno', 'underground', 'industrial', 'minimal', 'lincore', 'hardstyle' ),
			'hues'  => array( 200, 228, 265 ),
			'light' => 0.50,
			'dim'   => 52,
		),
		'house'   => array(
			'words' => array( 'house', 'disco', 'funk', 'garage' ),
			'hues'  => array( 28, 335, 48 ),
			'light' => 0.56,
			'dim'   => 66,
		),
		'trance'  => array(
			'words' => array( 'trance', 'progressive', 'psy', 'goa' ),
			'hues'  => array( 278, 312, 196 ),
			'light' => 0.60,
			'dim'   => 68,
		),
		'ambient' => array(
			'words' => array( 'ambient', 'chill', 'lounge', 'downtempo', 'melodic' ),
			'hues'  => array( 168, 250, 320 ),
			'light' => 0.70,
			'dim'   => 76,
		),
		'edm'     => array(
			'words' => array( 'edm', 'elektronikus', 'electro', 'dance', 'breaks', 'bass' ),
			'hues'  => array( 322, 190, 262 ),
			'light' => 0.60,
			'dim'   => 64,
		),
	);

	/**
	 * Sizes and positions of the picture being drawn; set by draw().
	 *
	 * @var array
	 */
	private static $layout = array();

	/**
	 * Where things go on a picture of the given shape.
	 *
	 * The share picture keeps its text on the left, under a dark shade, with the
	 * photo showing on the right. The square cover centres a larger title and lays
	 * a light of the track's own colour over the photo, so a row of covers in the
	 * player does not look like the same picture over and over.
	 *
	 * @param bool   $square  Square cover instead of the 1200×630 share picture.
	 * @param string $variant One of VARIANTS, for the square cover.
	 * @return array
	 */
	private static function layout( $square, $variant = 'photo' ) {
		if ( $square ) {
			$low = 'bottom' === $variant;

			return array(
				'square'  => true,
				'variant' => $variant,
				'w'       => self::COVER,
				'h'       => self::COVER,
				'brand'   => array( 'size' => 92, 'top' => 70, 'px' => 27 ),
				'title'   => array(
					'width'  => self::COVER - 2 * self::MARGIN,
					'top'    => $low ? 520 : 250,
					'bottom' => $low ? 935 : 880,
					'max'    => $low ? 108 : 124,
					'tiers'  => $low
						? array( array( 2, 80 ), array( 3, 62 ), array( 4, 50 ) )
						: array( array( 2, 92 ), array( 3, 70 ), array( 4, 54 ) ),
					'align'  => $low ? 'bottom' : 'middle',
				),
				'meta'    => array( 'px' => 36, 'gap' => 78 ),
				'wave'    => array( 'centre' => 1062, 'reach' => 82, 'bars' => 110, 'bar' => 6 ),
			);
		}

		return array(
			'square'  => false,
			'variant' => 'share',
			'w'       => self::WIDTH,
			'h'       => self::HEIGHT,
			'brand'   => array( 'size' => 72, 'top' => 54, 'px' => 21 ),
			'title'   => array(
				'width'  => 740,
				'top'    => 196,
				'bottom' => 410,
				'max'    => 66,
				'tiers'  => array( array( 2, 52 ), array( 3, 36 ) ),
				'align'  => 'top',
			),
			'meta'    => array( 'px' => 25, 'gap' => 56 ),
			'wave'    => array( 'centre' => 560, 'reach' => 46, 'bars' => 150, 'bar' => 4 ),
		);
	}

	/**
	 * Colours of the picture being drawn.
	 *
	 * @param array $track Track data.
	 * @param int   $hue   Track hue.
	 * @return array `glow` (title), `wave_from`/`wave_to`, `light` (corner light or
	 *               null), `lights` (club background), `wash` (tint), `dim` (alpha).
	 */
	private static function palette( array $track, $hue ) {
		$variant = self::$layout['variant'];
		$palette = array(
			'glow'      => self::hsl( $hue, 1, 0.6 ),
			'wave_from' => array( 255, 46, 196 ),
			'wave_to'   => array( 40, 220, 255 ),
			'light'     => null,
			'lights'    => array( self::hsl( $hue, 1, 0.55 ), self::hsl( $hue + 45, 1, 0.5 ), self::hsl( $hue + 180, 1, 0.5 ) ),
			'wash'      => self::hsl( $hue, 0.85, 0.45 ),
			'dim'       => 62,
		);

		if ( 'photo' === $variant || 'bottom' === $variant ) {
			$palette['light'] = self::hsl( $hue, 1, 0.55 );
		} elseif ( 'tint' === $variant ) {
			$palette['dim'] = 76;
		} elseif ( 'club' === $variant ) {
			$palette['wave_from'] = self::hsl( $hue, 1, 0.62 );
			$palette['wave_to']   = self::hsl( $hue + 180, 1, 0.62 );
			$palette['dim']       = 104;
		} elseif ( 'genre' === $variant ) {
			$family = self::genre_family( $track );

			if ( $family ) {
				$def                  = self::FAMILIES[ $family ];
				$palette['glow']      = self::hsl( $def['hues'][0], 1, $def['light'] );
				$palette['wave_from'] = self::hsl( $def['hues'][1], 1, 0.62 );
				$palette['wave_to']   = self::hsl( $def['hues'][2], 1, 0.62 );
				$palette['light']     = self::hsl( $def['hues'][1], 1, 0.5 );
				$palette['wash']      = self::hsl( $def['hues'][0], 0.9, 0.42 );
				$palette['dim']       = $def['dim'];
			}
		}

		return $palette;
	}

	/**
	 * The genre family of a track, from its category names; empty when it has none,
	 * or when it lists so many genres that none of them says anything (bulk imports
	 * tick every box).
	 *
	 * @param array $track Track data.
	 * @return string Key of FAMILIES, or ''.
	 */
	public static function genre_family( array $track ) {
		$skip  = class_exists( 'PLP_Stats' ) ? PLP_Stats::genre_exclusions() : array();
		$names = array();

		foreach ( isset( $track['categories'] ) ? (array) $track['categories'] : array() as $term ) {
			$name = isset( $term['name'] ) ? plp_lower( self::text( $term['name'] ) ) : '';

			if ( '' !== $name && ! in_array( $name, $skip, true ) ) {
				$names[] = $name;
			}
		}

		if ( ! $names || count( $names ) > 6 ) {
			return '';
		}

		foreach ( self::FAMILIES as $family => $def ) {
			foreach ( $names as $name ) {
				foreach ( $def['words'] as $word ) {
					if ( false !== strpos( $name, $word ) ) {
						return $family;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Turns the background black and white and washes it in one colour.
	 *
	 * @param GdImage|resource $image Canvas.
	 * @param int[]            $rgb   Colour.
	 */
	private static function tint( $image, array $rgb ) {
		imagefilter( $image, IMG_FILTER_GRAYSCALE );
		imagefilter( $image, IMG_FILTER_CONTRAST, -12 );
		imagefilledrectangle( $image, 0, 0, self::$layout['w'], self::$layout['h'], imagecolorallocatealpha( $image, $rgb[0], $rgb[1], $rgb[2], 56 ) );
	}

	/**
	 * The look a track's cover gets: the one asked for, or for "mix" (or anything
	 * unknown) one picked from the track's ID, the same every time.
	 *
	 * @param int    $id      Track ID.
	 * @param string $variant Requested look.
	 * @return string
	 */
	public static function variant_for( $id, $variant ) {
		if ( in_array( $variant, self::VARIANTS, true ) ) {
			return $variant;
		}

		// The genre look is left out of the mix: a track without a telling genre
		// would get the plain tint under another name.
		$mix = array( 'photo', 'tint', 'club', 'bottom' );

		return $mix[ absint( $id ) % count( $mix ) ];
	}

	/**
	 * A square cover for a track without artwork, in the style of the share picture.
	 *
	 * @param array  $track   Track data from PLP_Source::track_data().
	 * @param string $variant One of VARIANTS; anything else picks one per track.
	 * @return string|false JPEG bytes; false when it cannot be drawn.
	 */
	public static function cover( array $track, $variant = '' ) {
		if ( empty( $track['id'] ) || ! self::available() ) {
			return false;
		}

		$path = wp_tempnam( 'plp-cover-' . absint( $track['id'] ) );

		if ( ! $path ) {
			return false;
		}

		$variant = self::variant_for( $track['id'], $variant );
		$bytes   = self::draw( $track, $path, $variant ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Our own temp file.
		wp_delete_file( $path );

		return $bytes ? $bytes : false;
	}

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
	 * @param array  $track   Track data.
	 * @param string $path    Target file.
	 * @param string $variant Empty for the share picture; one of VARIANTS for a square cover.
	 * @return bool
	 */
	private static function draw( array $track, $path, $variant = '' ) {
		self::$layout = self::layout( '' !== $variant, $variant );

		$image = imagecreatetruecolor( self::$layout['w'], self::$layout['h'] );

		if ( ! $image ) {
			return false;
		}

		imagealphablending( $image, true );

		$hue     = isset( $track['hue'] ) ? (int) $track['hue'] : 250;
		$palette = self::palette( $track, $hue );

		self::$layout = array_merge( self::$layout, $palette );

		$background = self::background();

		if ( 'club' === $variant ) {
			self::paint_neon( $image, $palette['lights'] );
		} elseif ( ! $background || ! self::paint_photo( $image, $background['path'] ) ) {
			self::paint_neon( $image );
		}

		if ( 'tint' === $variant || 'genre' === $variant ) {
			self::tint( $image, $palette['wash'] );
		}

		self::shade( $image, $hue );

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

		$canvas_w = self::$layout['w'];
		$canvas_h = self::$layout['h'];
		$width    = imagesx( $source );
		$height   = imagesy( $source );
		$scale    = max( $canvas_w / $width, $canvas_h / $height );
		$crop_w   = (int) round( $canvas_w / $scale );
		$crop_h   = (int) round( $canvas_h / $scale );

		imagecopyresampled(
			$image,
			$source,
			0,
			0,
			(int) ( ( $width - $crop_w ) / 2 ),
			(int) ( ( $height - $crop_h ) / 2 ),
			$canvas_w,
			$canvas_h,
			$crop_w,
			$crop_h
		);

		return true;
	}

	/**
	 * A dark club background with magenta and cyan light, for sites with no photo.
	 *
	 * @param GdImage|resource $image   Canvas.
	 * @param int[][]|null     $colours Three colours (top right, bottom left, middle); null for magenta, cyan and violet.
	 */
	private static function paint_neon( $image, $colours = null ) {
		$height = self::$layout['h'];
		$y      = $height / self::HEIGHT; // Drawn for 630 px tall; stretched for the square.
		$c      = $colours ? $colours : array( array( 255, 46, 196 ), array( 30, 210, 255 ), array( 120, 60, 255 ) );

		imagefill( $image, 0, 0, imagecolorallocate( $image, 8, 6, 18 ) );

		self::glow( $image, 980, (int) ( 150 * $y ), 620, $c[0], 34 );
		self::glow( $image, 180, (int) ( 660 * $y ), 560, $c[1], 30 );
		self::glow( $image, 640, (int) ( 330 * $y ), 760, $c[2], 18 );

		// Light beams from the top, as from a club ceiling.
		$tones = $colours ? array( $c[0], $c[2], $c[1] ) : array( array( 255, 46, 196 ), array( 120, 90, 255 ), array( 30, 210, 255 ) );

		foreach ( array( array( 760, $tones[0] ), array( 940, $tones[1] ), array( 1110, $tones[2] ) ) as $beam ) {
			$colour = imagecolorallocatealpha( $image, $beam[1][0], $beam[1][1], $beam[1][2], 116 );

			for ( $spread = 0; $spread < 5; $spread++ ) {
				imagefilledpolygon(
					$image,
					array( $beam[0] - 4, -10, $beam[0] + 4, -10, $beam[0] - 260 + $spread * 40, $height, $beam[0] - 380 + $spread * 40, $height ),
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
	 * Darkens where the text and the waveform go.
	 *
	 * The share picture is darkened on the left and at the bottom. The square cover
	 * is dimmed all over (its title runs the full width), darker at the top and the
	 * bottom, and gets a soft light in the track's colour in its upper right corner.
	 *
	 * @param GdImage|resource $image Canvas.
	 * @param int              $hue   Track hue.
	 */
	private static function shade( $image, $hue = 250 ) {
		$width  = self::$layout['w'];
		$height = self::$layout['h'];

		if ( self::$layout['square'] ) {
			$low = 'bottom' === self::$layout['variant'];

			// The low-title look keeps the photo clear at the top and dark at the bottom.
			imagefilledrectangle( $image, 0, 0, $width, $height, imagecolorallocatealpha( $image, 4, 2, 10, $low ? 96 : self::$layout['dim'] ) );

			if ( self::$layout['light'] ) {
				self::glow( $image, (int) ( $width * 0.86 ), (int) ( $height * 0.16 ), 560, self::$layout['light'], 18 );
			}

			$edge = 300;

			for ( $y = 0; $y < $edge; $y += 3 ) {
				$alpha = (int) ( 40 + ( 127 - 40 ) * pow( $y / $edge, 1.1 ) );
				imagefilledrectangle( $image, 0, $y, $width, $y + 2, imagecolorallocatealpha( $image, 4, 2, 10, min( 127, $alpha ) ) );
			}

			$top = (int) ( $height * ( $low ? 0.38 : 0.66 ) );
		} else {
			$reach = 880;

			for ( $x = 0; $x < $reach; $x += 4 ) {
				$alpha = (int) ( 22 + ( 127 - 22 ) * pow( $x / $reach, 1.5 ) );
				imagefilledrectangle( $image, $x, 0, $x + 3, $height, imagecolorallocatealpha( $image, 4, 2, 10, min( 127, $alpha ) ) );
			}

			$top = 400;
		}

		for ( $y = $top; $y < $height; $y += 3 ) {
			$alpha = (int) ( 127 - ( 127 - 30 ) * pow( ( $y - $top ) / ( $height - $top ), 1.2 ) );
			imagefilledrectangle( $image, 0, $y, $width, $y + 2, imagecolorallocatealpha( $image, 4, 2, 10, max( 0, $alpha ) ) );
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
		$size = self::$layout['brand']['size'];
		$left = self::MARGIN;
		$top  = self::$layout['brand']['top'];
		$px   = self::$layout['brand']['px'];

		self::paint_tile( $image, $left, $top, $size, $hue, $initial );

		$name = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( self::text( get_bloginfo( 'name' ) ) ) : strtoupper( self::text( get_bloginfo( 'name' ) ) );

		self::spaced_text( $image, $px, $left + $size + 22, (int) round( $top + $size / 2 + $px * 0.38 ), self::font( 'text' ), $name, array( 236, 234, 248 ), 3, self::$layout['w'] - $left - $size - 22 - self::MARGIN );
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
			$px   = (int) round( $size * 34 / 72 );
			$box  = imagettfbbox( $px, 0, $font, $initial );
			$x    = (int) ( ( $size - ( $box[2] - $box[0] ) ) / 2 - $box[0] );
			$y    = (int) ( ( $size - ( $box[1] - $box[7] ) ) / 2 - $box[7] );
			imagettftext( $tile, $px, 0, $x, $y, imagecolorallocate( $tile, 255, 255, 255 ), $font, $initial );
		}

		// Copy only what falls inside the rounded corners.
		$radius = (int) round( $size * 14 / 72 );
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
		$font   = self::font( 'title' );
		$layout = self::$layout['title'];
		$width  = $layout['width'];
		$top    = $layout['top'];
		$room   = $layout['bottom'] - $top;
		$tiers  = $layout['tiers'];
		$last   = end( $tiers );
		$size   = 0;
		$lines  = array();
		$words  = preg_split( '/\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY );

		// Two big lines read better than three: try that first, down to a size that
		// is still large, and only then allow a further line.
		foreach ( $tiers as $limit ) {
			for ( $try = $layout['max']; $try >= $limit[1]; $try -= 2 ) {
				// A size at which one word alone is wider than the room would cut it.
				foreach ( (array) $words as $word ) {
					if ( self::width( $word, $font, $try ) > $width ) {
						continue 2;
					}
				}

				$wrapped = self::wrap( $title, $font, $try, $width );

				if ( count( $wrapped ) <= $limit[0] && count( $wrapped ) * $try * 1.22 <= $room + $try * 0.3 ) {
					$size  = $try;
					$lines = $wrapped;
					break 2;
				}
			}
		}

		if ( ! $size ) {
			$size  = $last[1];
			$lines = self::wrap( $title, $font, $size, $width );
		}

		if ( count( $lines ) > $last[0] ) {
			$lines                 = array_slice( $lines, 0, $last[0] );
			$lines[ $last[0] - 1 ] = self::fit( $lines[ $last[0] - 1 ] . '…', $font, $size, $width );
		}

		if ( 'top' !== $layout['align'] ) {
			// The block (lines plus the meta line under it) sits in the middle, or at
			// the bottom, of its room.
			$block = $size + ( count( $lines ) - 1 ) * (int) round( $size * 1.22 ) + self::$layout['meta']['gap'];
			$free  = max( 0, $room - $block );
			$top   = $top + (int) ( 'bottom' === $layout['align'] ? $free : $free / 2 );
		}

		$glow = isset( self::$layout['glow'] ) ? self::$layout['glow'] : self::hsl( $hue, 1, 0.6 );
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
		$px   = self::$layout['meta']['px'];
		$gap  = self::$layout['meta']['gap'];
		$line = self::fit( $line, $font, $px, self::$layout['w'] - 2 * self::MARGIN );

		imagettftext( $image, $px, 0, self::MARGIN + 1, $bottom + $gap + 2, imagecolorallocatealpha( $image, 0, 0, 0, 40 ), $font, $line );
		imagettftext( $image, $px, 0, self::MARGIN, $bottom + $gap, imagecolorallocate( $image, 110, 228, 255 ), $font, $line );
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

		$wave   = self::$layout['wave'];
		$bars   = $wave['bars'];
		$left   = self::MARGIN;
		$span   = self::$layout['w'] - 2 * self::MARGIN;
		$step   = $span / $bars;
		$bar    = $wave['bar'];
		$centre = $wave['centre'];
		$reach  = $wave['reach'];
		$count  = count( $points );
		$from   = self::$layout['wave_from'];
		$to     = self::$layout['wave_to'];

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
		// Letters larger than the share picture's get a halo that grows with them.
		$grow = max( 1, $size / 66 );

		foreach ( array( 18 => 125, 13 => 123, 9 => 120, 5 => 115, 2 => 106 ) as $radius => $alpha ) {
			$colour = imagecolorallocatealpha( $image, $glow[0], $glow[1], $glow[2], $alpha );
			$step   = $radius > 8 ? 20 : 30;
			$radius = (int) round( $radius * $grow );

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
