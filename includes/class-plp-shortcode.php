<?php
/**
 * The [playlist_player] shortcode and its assets.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the shortcode and loads the front end assets only where it is used.
 */
class PLP_Shortcode {

	const TAG       = 'playlist_player';
	const TAG_STATS = 'playlist_stats';
	const TAG_INDEX = 'playlist_index';

	/**
	 * Hooks the shortcodes.
	 */
	public static function init() {
		add_shortcode( self::TAG, array( __CLASS__, 'render' ) );
		add_shortcode( self::TAG_STATS, array( __CLASS__, 'render_stats' ) );
		add_shortcode( self::TAG_INDEX, array( __CLASS__, 'render_index' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	/**
	 * Registers, but does not load, the front end assets.
	 */
	public static function register_assets() {
		wp_register_style(
			'plp-player',
			PLP_URL . 'public/css/player.css',
			array(),
			PLP_VERSION
		);

		wp_register_script(
			'plp-player',
			PLP_URL . 'public/js/player.js',
			array(),
			PLP_VERSION,
			true
		);

		// The statistics block works without it; this only saves the page reload.
		wp_register_script(
			'plp-stats',
			PLP_URL . 'public/js/stats.js',
			array(),
			PLP_VERSION,
			true
		);

		$settings = plp_get_settings();

		/**
		 * Filters the configuration handed to the front end script.
		 *
		 * Useful for forcing the alternative route form on servers that block
		 * /wp-json/ outright: set `rest` to the same value as `restFallback`.
		 *
		 * @param array $config Script configuration.
		 */
		$config = apply_filters(
			'plp_player_config',
			array(
				'rest'             => esc_url_raw( rest_url( PLP_Rest::NAMESPACE_V1 ) ),
				// Some web servers refuse the pretty /wp-json/ path before WordPress
				// ever runs. This form always works, and the script switches to it
				// automatically when the first request comes back blocked.
				'restFallback'     => esc_url_raw(
					add_query_arg( 'rest_route', '/' . PLP_Rest::NAMESPACE_V1, home_url( '/' ) )
				),
				// Only logged-in visitors get a nonce, and only they need one: it is
				// what lets the REST API recognise their cookie. Printing one for
				// guests would bake a stale value into page-cached HTML.
				'nonce'            => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
				// Where a stale nonce is swapped for a fresh one (WordPress core's
				// rest-nonce action; signed-in visitors only, so guests never call it).
				'nonceUrl'         => is_user_logged_in() ? esc_url_raw( add_query_arg( 'action', 'rest-nonce', admin_url( 'admin-ajax.php' ) ) ) : '',
				'thresholdSeconds' => (int) $settings['play_threshold_seconds'],
				'thresholdPercent' => (int) $settings['play_threshold_percent'],
				'showStats'        => ! empty( $settings['public_stats'] ),
				'markHotkey'       => (string) $settings['mark_hotkey'],
				// Short share links (/m/123), when a share page is set; empty otherwise.
				'shortBase'        => esc_url_raw( PLP_Share::short_base() ),
				'i18n'            => array(
					'play'        => __( 'Lejátszás', 'pl-player' ),
					'pause'       => __( 'Megállítás', 'pl-player' ),
					'like'        => __( 'Kedvelés', 'pl-player' ),
					'unlike'      => __( 'Kedvelés visszavonása', 'pl-player' ),
					'loading'     => __( 'Betöltés…', 'pl-player' ),
					'empty'       => __( 'Nincs találat.', 'pl-player' ),
					'error'       => __( 'Nem sikerült betölteni a számokat.', 'pl-player' ),
					'loginNeeded' => __( 'A kedveléshez be kell jelentkezned.', 'pl-player' ),
					'nowPlaying'  => __( 'Most játszik:', 'pl-player' ),
					'popupBlocked' => __( 'A böngésző letiltotta a felugró ablakot. Engedélyezd az oldalnak, és próbáld újra.', 'pl-player' ),
					'share'        => __( 'Megosztás', 'pl-player' ),
					'linkCopied'   => __( 'A link a vágólapra került. Ez a lejátszót nyitja meg ezzel a számmal.', 'pl-player' ),
					'sharedMissing' => __( 'A megosztott szám nem érhető el — lehet, hogy időközben törölték.', 'pl-player' ),
					'addToList'    => __( 'Hozzáadás lejátszási listához', 'pl-player' ),
					'noPlaylists'  => __( 'Még nincs lejátszási lista. Írj be egy nevet alább.', 'pl-player' ),
					'alreadyIn'    => __( 'már benne van', 'pl-player' ),
					/* translators: %d: number of tracks in the playlist. */
					'trackCount'   => __( '%d szám', 'pl-player' ),
					'saving'       => __( 'Mentés…', 'pl-player' ),
					'addedToList'  => __( 'Hozzáadva.', 'pl-player' ),
					'listCreated'  => __( 'A lista elkészült, és a szám bekerült.', 'pl-player' ),
					/* translators: 1: track title, 2: playlist name. */
					'addedTo'      => __( '„%1$s" hozzáadva ehhez a listához: %2$s', 'pl-player' ),
					/* translators: 1: track title, 2: playlist name. */
					'createdWith'  => __( '„%2$s" lista elkészült, és „%1$s" bekerült.', 'pl-player' ),
					'needName'     => __( 'Adj nevet a listának.', 'pl-player' ),
					'markJump'     => __( 'Ugrás ide', 'pl-player' ),
					'markName'     => __( 'A jelölő megnevezése', 'pl-player' ),
					/* translators: %d: marker number. */
					'markNamePlaceholder' => __( '%d. rész', 'pl-player' ),
					'markRemove'   => __( 'Jelölő törlése', 'pl-player' ),
					/* translators: %s: timestamp, for example 12:34. */
					'markAdded'    => __( 'Jelölő hozzáadva: %s', 'pl-player' ),
					'markRemoved'  => __( 'Jelölő törölve.', 'pl-player' ),
					'markSaved'    => __( 'Mentve.', 'pl-player' ),
					'markExists'   => __( 'Ezen a másodpercen már van jelölő.', 'pl-player' ),
					'markFailed'   => __( 'A jelölőt nem sikerült mentenie. Töltsd újra az oldalt, és próbáld megint.', 'pl-player' ),
					'tapToPlay'    => __( 'A böngésző nem engedte magától elindulni — koppints vagy kattints még egyszer a lejátszásra.', 'pl-player' ),
					'zoomIn'       => __( 'Hullámforma nagyítása (Ctrl + görgő)', 'pl-player' ),
					'zoomOut'      => __( 'Hullámforma kicsinyítése (Ctrl + görgő)', 'pl-player' ),
					'playFailed'   => __( 'A hangfájlt nem sikerült elindítani. Ellenőrizd, hogy elérhető-e.', 'pl-player' ),
				),
			)
		);

		// Whoever may edit tracks draws the missing waveforms simply by listening.
		if ( current_user_can( 'edit_posts' ) ) {
			$config['waveMaker'] = PLP_URL . 'public/js/wave-maker.js?ver=' . PLP_VERSION;
		}

		wp_localize_script( 'plp-player', 'PLPlayer', $config );
	}

	/**
	 * Renders the shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		wp_enqueue_style( 'plp-player' );
		wp_enqueue_script( 'plp-player' );

		return PLP_Renderer::render( $atts );
	}

	/**
	 * Renders the public statistics block.
	 *
	 * The block is static markup; the small script only swaps it in place when the
	 * visitor picks another period or page.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_stats( $atts ) {
		wp_enqueue_style( 'plp-player' );
		wp_enqueue_script( 'plp-stats' );

		return PLP_Renderer::render_stats( $atts );
	}

	/**
	 * Renders the playlist index, or the chosen playlist.
	 *
	 * The script is needed either way: the chosen state contains a real player.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_index( $atts ) {
		wp_enqueue_style( 'plp-player' );
		wp_enqueue_script( 'plp-player' );

		return PLP_Renderer::render_index( $atts );
	}
}
