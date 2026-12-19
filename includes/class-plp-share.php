<?php
/**
 * What a shared track link shows, and the short form of that link.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Link previews and short links for shared tracks.
 *
 * A shared link is the player page with `?plp_track=123`. The page itself is the
 * same for every track, and the SEO plugin says so: its og:url is the page without
 * the parameter, its picture the site's default. Facebook follows og:url, so every
 * shared track used to collapse into one preview with the site's picture and the
 * page's title. When the address names a track, this swaps the preview tags for the
 * track's own: its address, title, description and picture — the artwork, or a
 * drawn picture for a track without one (PLP_Share_Image). The canonical link is
 * left alone, so search engines still see one page.
 *
 * The short form, /m/123, redirects to the player page set in the settings with the
 * track named in it, and the player shares that form whenever the page it is on has
 * nothing else in its address worth keeping.
 */
class PLP_Share {

	/**
	 * Path segment of short links.
	 */
	const PREFIX = 'm';

	/**
	 * Preview tags for the current request, when it names a track.
	 *
	 * @var array|null
	 */
	private static $meta = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'do_parse_request', array( __CLASS__, 'short_link' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'prepare' ) );
	}

	/**
	 * The short-link path segment, filterable; empty turns short links off.
	 *
	 * @return string
	 */
	public static function prefix() {
		/**
		 * Filters the path segment of short track links (default `m`, as in /m/123).
		 *
		 * @param string $prefix Segment; empty switches short links off.
		 */
		return trim( (string) apply_filters( 'plp_short_prefix', self::PREFIX ), '/' );
	}

	/**
	 * The address short links start with, when the player should share them.
	 *
	 * Only with a share page set: without one a short link would leave the player.
	 *
	 * @return string Empty when the player should keep sharing full links.
	 */
	public static function short_base() {
		$prefix = self::prefix();

		if ( '' === $prefix || ! self::share_page() ) {
			return '';
		}

		return home_url( '/' . $prefix . '/' );
	}

	/**
	 * The published page short links open, if one is set.
	 *
	 * @return int
	 */
	public static function share_page() {
		$page = absint( plp_get_settings()['share_page'] );

		return ( $page && 'publish' === get_post_status( $page ) ) ? $page : 0;
	}

	/**
	 * Answers /m/123 before WordPress looks for a post of that name.
	 *
	 * @param bool $parse Whether WordPress should parse the request.
	 * @return bool
	 */
	public static function short_link( $parse ) {
		if ( ! $parse || is_admin() || wp_doing_ajax() ) {
			return $parse;
		}

		$prefix = self::prefix();

		if ( '' === $prefix || empty( $_SERVER['REQUEST_URI'] ) ) {
			return $parse;
		}

		$path = (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised by esc_url_raw.
		$home = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );

		if ( 0 !== strpos( $path, $home ) ) {
			return $parse;
		}

		if ( ! preg_match( '#^' . preg_quote( $prefix, '#' ) . '/(\d+)/?$#', substr( $path, strlen( $home ) ), $match ) ) {
			return $parse;
		}

		$target = self::target( (int) $match[1] );

		// Unknown or unpublished: let WordPress answer with its own 404.
		if ( '' === $target ) {
			return $parse;
		}

		nocache_headers();
		wp_safe_redirect( $target, 301, 'pl-player' );
		exit;
	}

	/**
	 * Where a short link goes: the share page with the track, else the track's page.
	 *
	 * @param int $id Track ID.
	 * @return string Empty when the track cannot be played.
	 */
	public static function target( $id ) {
		if ( ! PLP_Source::is_playable( $id ) ) {
			return '';
		}

		$page = self::share_page();

		return $page
			? add_query_arg( 'plp_track', absint( $id ), get_permalink( $page ) )
			: (string) get_permalink( $id );
	}

	/**
	 * Sets up the preview tags when the address names a playable track.
	 */
	public static function prepare() {
		if ( is_admin() || is_feed() || is_404() || empty( $_GET['plp_track'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only address parameter.
			return;
		}

		$id = absint( wp_unslash( $_GET['plp_track'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $id || ! PLP_Source::is_playable( $id ) ) {
			return;
		}

		$track = PLP_Source::track_data( $id );

		if ( ! $track ) {
			return;
		}

		/**
		 * Filters the preview of a shared track; return null to leave the page's own.
		 *
		 * @param array|null $meta  `url`, `title`, `description`, `image` (url, width, height, alt) or null.
		 * @param array      $track Track data.
		 */
		self::$meta = apply_filters( 'plp_share_meta', self::meta( $track ), $track );

		if ( ! is_array( self::$meta ) ) {
			return;
		}

		// Around everything wp_head prints, so the SEO plugin's tags can be replaced
		// rather than merely followed by a second, conflicting set.
		add_action( 'wp_head', array( __CLASS__, 'open' ), PHP_INT_MIN );
		add_action( 'wp_head', array( __CLASS__, 'close' ), PHP_INT_MAX );
	}

	/**
	 * The preview of one track.
	 *
	 * @param array $track Track data.
	 * @return array
	 */
	public static function meta( array $track ) {
		$title = self::text( $track['title'] );

		if ( ! empty( $track['artist'] ) ) {
			$title .= ' – ' . self::text( $track['artist'] );
		}

		return array(
			'url'         => self::address( (int) $track['id'] ),
			'title'       => $title,
			'description' => self::description( $track ),
			'image'       => self::image( $track ),
		);
	}

	/**
	 * Starts collecting what wp_head prints.
	 */
	public static function open() {
		ob_start();
	}

	/**
	 * Prints the collected head with the track's preview tags in place.
	 */
	public static function close() {
		$head = ob_get_clean();

		if ( false === $head ) {
			return;
		}

		echo self::rewrite( $head, self::$meta ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The page's own head, with tags built from escaped values.
	}

	/**
	 * Replaces the preview tags in a block of head markup.
	 *
	 * The first replaced tag's place gets the new set; with no preview tags in the
	 * head at all, the new set goes at the end. Tags about the site rather than the
	 * page (og:site_name, og:locale, fb:app_id) are kept.
	 *
	 * @param string $head Head markup.
	 * @param array  $meta Preview.
	 * @return string
	 */
	public static function rewrite( $head, array $meta ) {
		$names = array( 'og:url', 'og:title', 'og:description', 'twitter:card', 'twitter:title', 'twitter:description' );

		// Without a picture of our own, the page's picture stays.
		if ( ! empty( $meta['image'] ) ) {
			$names[] = 'og:image(?::[a-z_]+)?';
			$names[] = 'twitter:image(?::[a-z_]+)?';
		}

		$pattern = '#<meta\s[^>]*?(?:property|name)\s*=\s*["\'](?:' . implode( '|', $names ) . ')["\'][^>]*>[ \t]*\R?#i';
		$tags    = self::tags( $meta, ! preg_match( '#(?:property|name)\s*=\s*["\']og:type["\']#i', $head ) );
		$placed  = false;

		$head = (string) preg_replace_callback(
			$pattern,
			static function () use ( &$placed, $tags ) {
				if ( $placed ) {
					return '';
				}

				$placed = true;

				return $tags;
			},
			$head
		);

		return $placed ? $head : $head . $tags;
	}

	/**
	 * The preview tags.
	 *
	 * @param array $meta    Preview.
	 * @param bool  $with_type Also print og:type and og:site_name (the page had none).
	 * @return string
	 */
	private static function tags( array $meta, $with_type ) {
		$lines = array( '<!-- pl-player: a megosztott szám előnézete -->' );

		if ( $with_type ) {
			$lines[] = self::tag( 'property', 'og:type', 'website' );
			$lines[] = self::tag( 'property', 'og:site_name', self::text( get_bloginfo( 'name' ) ) );
		}

		$lines[] = self::tag( 'property', 'og:url', $meta['url'], true );
		$lines[] = self::tag( 'property', 'og:title', $meta['title'] );

		if ( '' !== $meta['description'] ) {
			$lines[] = self::tag( 'property', 'og:description', $meta['description'] );
		}

		$image = ! empty( $meta['image'] ) ? $meta['image'] : null;

		if ( $image ) {
			$lines[] = self::tag( 'property', 'og:image', $image['url'], true );

			if ( 0 === strpos( $image['url'], 'https://' ) ) {
				$lines[] = self::tag( 'property', 'og:image:secure_url', $image['url'], true );
			}

			if ( ! empty( $image['width'] ) && ! empty( $image['height'] ) ) {
				$lines[] = self::tag( 'property', 'og:image:width', (string) (int) $image['width'] );
				$lines[] = self::tag( 'property', 'og:image:height', (string) (int) $image['height'] );
			}

			$lines[] = self::tag( 'property', 'og:image:alt', $meta['title'] );
		}

		$lines[] = self::tag( 'name', 'twitter:card', $image ? 'summary_large_image' : 'summary' );
		$lines[] = self::tag( 'name', 'twitter:title', $meta['title'] );

		if ( '' !== $meta['description'] ) {
			$lines[] = self::tag( 'name', 'twitter:description', $meta['description'] );
		}

		if ( $image ) {
			$lines[] = self::tag( 'name', 'twitter:image', $image['url'], true );
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * One meta tag.
	 *
	 * @param string $attribute `property` or `name`.
	 * @param string $key       Tag name.
	 * @param string $value     Content.
	 * @param bool   $url       Whether the content is an address.
	 * @return string
	 */
	private static function tag( $attribute, $key, $value, $url = false ) {
		return sprintf(
			'<meta %s="%s" content="%s" />',
			$attribute,
			esc_attr( $key ),
			$url ? esc_url( $value ) : esc_attr( $value )
		);
	}

	/**
	 * The address of this page with this track: the page's own path, plus the list
	 * it was shared from, plus the track. Nothing else from the query string — a
	 * Facebook click id must not make every click a new object.
	 *
	 * @param int $id Track ID.
	 * @return string
	 */
	private static function address( $id ) {
		global $wp;

		$path = ( $wp instanceof WP && '' !== $wp->request ) ? user_trailingslashit( $wp->request ) : '/';
		$args = array();

		if ( ! empty( $_GET['plp_list'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['plp_list'] = sanitize_title( wp_unslash( $_GET['plp_list'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$args['plp_track'] = absint( $id );

		return add_query_arg( $args, home_url( $path ) );
	}

	/**
	 * The track's own description, or a line built from what is known about it.
	 *
	 * @param array $track Track data.
	 * @return string
	 */
	private static function description( array $track ) {
		$text = self::text( isset( $track['description'] ) ? $track['description'] : '' );

		if ( '' !== $text ) {
			return wp_html_excerpt( $text, 200, '…' );
		}

		$parts = array();

		if ( ! empty( $track['duration'] ) && ! empty( $track['duration_human'] ) ) {
			$parts[] = (string) $track['duration_human'];
		}

		foreach ( array_slice( isset( $track['categories'] ) ? (array) $track['categories'] : array(), 0, 3 ) as $term ) {
			if ( ! empty( $term['name'] ) ) {
				$parts[] = self::text( $term['name'] );
			}
		}

		/* translators: %s: site name. */
		$parts[] = sprintf( __( 'Hallgasd meg: %s', 'pl-player' ), self::text( get_bloginfo( 'name' ) ) );

		return implode( ' · ', $parts );
	}

	/**
	 * The picture: the track's artwork, else a drawn one; null when neither is
	 * possible (the page's own stays).
	 *
	 * @param array $track Track data.
	 * @return array|null
	 */
	private static function image( array $track ) {
		$thumbnail = (int) get_post_thumbnail_id( (int) $track['id'] );

		// A neon cover drawn by the plugin is the square cousin of the share picture:
		// for a link preview the wide one fits better.
		if ( $thumbnail && 'neon' === get_post_meta( $thumbnail, '_pl_generated_cover', true ) ) {
			$thumbnail = 0;
		}

		if ( $thumbnail ) {
			$source = wp_get_attachment_image_src( $thumbnail, 'large' );

			// Facebook ignores pictures under 200×200 px. Artwork under 600 px wide is
			// still used, shown as a smaller square beside the text.
			if ( $source && (int) $source[1] >= 200 && (int) $source[2] >= 200 ) {
				return array(
					'url'    => $source[0],
					'width'  => (int) $source[1],
					'height' => (int) $source[2],
				);
			}
		}

		/**
		 * Filters whether coverless tracks get a drawn share picture.
		 *
		 * @param bool  $draw  Default true.
		 * @param array $track Track data.
		 */
		if ( ! apply_filters( 'plp_share_draw_image', true, $track ) ) {
			return null;
		}

		return PLP_Share_Image::get( $track );
	}

	/**
	 * Plain text from WordPress output: entities decoded, tags gone.
	 *
	 * @param string $text Raw.
	 * @return string
	 */
	private static function text( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
