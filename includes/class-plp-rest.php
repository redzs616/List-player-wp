<?php
/**
 * REST API routes.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves the player's data and accepts play and like events.
 */
class PLP_Rest {

	const NAMESPACE_V1 = 'plplayer/v1';

	/**
	 * Hooks route registration.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers every route.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_tracks' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'terms'     => array(
						'description' => __( 'Kategória vagy címke azonosítók, vesszővel.', 'pl-player' ),
						'type'        => 'string',
						'default'     => '',
					),
					'post_type' => array(
						'description' => __( 'Forrástípusok, vesszővel. Üresen minden engedélyezett típus.', 'pl-player' ),
						'type'        => 'string',
						'default'     => '',
					),
					// Without this a playlist survives only the first paint: every later
					// fetch — a search, a sort, a page — would fall back to the whole
					// library and quietly leave the playlist behind.
					'playlist'  => array(
						'description' => __( 'Lejátszási lista azonosítója vagy keresőbarát neve.', 'pl-player' ),
						'type'        => 'string',
						'default'     => '',
					),
					// Named tracks, whatever the filters say. A shared link has to be able
					// to open its track even when the page it lands on is showing a
					// different category, a search, or a later page of results.
					'include'   => array(
						'description' => __( 'Csak ezek a poszt azonosítók, vesszővel.', 'pl-player' ),
						'type'        => 'string',
						'default'     => '',
					),
					'search'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'orderby'   => array(
						'type'    => 'string',
						'enum'    => array( 'date', 'title', 'plays', 'likes', 'random', 'menu_order' ),
						'default' => 'date',
					),
					'order'     => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'desc',
					),
					'page'      => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page'  => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 100,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/categories',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_categories' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/counters',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_counters' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'ids' => array(
						'description' => __( 'Poszt azonosítók, vesszővel.', 'pl-player' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/play',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'post_play' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'completed' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/progress',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'post_progress' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'seconds' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'buckets' => array(
						'type'    => 'string',
						'default' => '',
					),
					'ended'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/stats',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_track_stats' ),
				'permission_callback' => '__return_true',
			)
		);

		// Anyone may read the drawing; only someone who can edit the track may have its
		// samples cut and store a new one.
		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/waveform',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_waveform' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'detail' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'post_waveform' ),
					'permission_callback' => array( __CLASS__, 'can_edit_track' ),
					'args'                => array(
						'levels' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => PLP_Waveform::DETAIL_MAX,
							'items'    => array( 'type' => 'number' ),
						),
						'detail' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/waveform/samples',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_waveform_samples' ),
				'permission_callback' => array( __CLASS__, 'can_edit_track' ),
				'args'                => array(
					'part'  => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
						'maximum' => 63,
					),
					'parts' => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 64,
					),
				),
			)
		);

		// Playlist writing is a privileged action, so unlike the play and like routes
		// these demand a logged-in user with the right capability. A nonce is fine here
		// precisely because admin pages are not page-cached.
		register_rest_route(
			self::NAMESPACE_V1,
			'/playlists',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_playlists' ),
					'permission_callback' => array( __CLASS__, 'can_edit' ),
					'args'                => array(
						'track' => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'post_playlist' ),
					'permission_callback' => array( __CLASS__, 'can_publish' ),
					'args'                => array(
						'title' => array(
							'type'     => 'string',
							'required' => true,
						),
						'track' => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
			)
		);

		// Which of these tracks the caller may edit. The editor controls are rendered
		// hidden and revealed by this answer, because a page cache cannot be trusted to
		// keep an editor's HTML away from a visitor — or the other way round, which
		// would hide the tools from the person who owns them.
		register_rest_route(
			self::NAMESPACE_V1,
			'/me',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_me' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'ids' => array(
						'description' => __( 'Poszt azonosítók, vesszővel.', 'pl-player' ),
						'type'        => 'string',
						'default'     => '',
					),
				),
			)
		);

		// Markers belong to the recording, so writing them needs edit rights on that
		// exact post — not merely a logged-in session.
		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/markers',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'post_markers' ),
				'permission_callback' => array( __CLASS__, 'can_edit_track' ),
				'args'                => array(
					'markers' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'object' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/playlists/(?P<id>\d+)/add',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'post_playlist_add' ),
				'permission_callback' => array( __CLASS__, 'can_edit' ),
				'args'                => array(
					'track' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/stats/public',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_public_stats' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'days'   => array(
						'type'    => 'integer',
						'default' => 30,
					),
					'limit'  => array(
						'type'    => 'integer',
						'default' => 10,
					),
					'period' => array(
						'type'    => 'string',
						'default' => '',
					),
					'offset' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/tracks/(?P<id>\d+)/like',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'post_like' ),
				'permission_callback' => '__return_true',
			)
		);

		// Where a signed-in listener stopped, kept with their account so another device
		// can carry on from there. Guests keep using the per-tab memory in the browser.
		register_rest_route(
			self::NAMESPACE_V1,
			'/me/resume',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'get_resume' ),
					'permission_callback' => array( __CLASS__, 'is_signed_in' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'post_resume' ),
					'permission_callback' => array( __CLASS__, 'is_signed_in' ),
					'args'                => array(
						'id'   => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'time' => array(
							'type'     => 'number',
							'required' => true,
							'minimum'  => 0,
						),
						'list' => array(
							'type'    => 'string',
							'default' => '',
						),
						'page' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Resume position
	 * ------------------------------------------------------------------ */

	const RESUME_META = 'plp_resume';

	/**
	 * Cookie sessions only count with a valid REST nonce, so this is false for a
	 * request that merely carries the login cookie.
	 *
	 * @return bool
	 */
	public static function is_signed_in() {
		return is_user_logged_in();
	}

	/**
	 * The caller's saved position, or null.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_resume() {
		do_action( 'litespeed_control_set_nocache', 'pl-player resume' );

		$state = get_user_meta( get_current_user_id(), self::RESUME_META, true );

		if ( ! is_array( $state ) || empty( $state['id'] ) || ! self::is_playable( (int) $state['id'] ) ) {
			$state = null;
		}

		return self::no_store( rest_ensure_response( array( 'state' => $state ) ) );
	}

	/**
	 * Stores the caller's position. Newest write wins; the server clock decides.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_resume( WP_REST_Request $request ) {
		do_action( 'litespeed_control_set_nocache', 'pl-player resume' );

		$id = absint( $request->get_param( 'id' ) );

		if ( ! self::is_playable( $id ) ) {
			return new WP_Error( 'plp_bad_track', __( 'Ismeretlen szám.', 'pl-player' ), array( 'status' => 400 ) );
		}

		// Only a path on this site, so a stored value can never send the listener away.
		$page = (string) $request->get_param( 'page' );
		$path = wp_parse_url( $page, PHP_URL_PATH );
		$page = ( is_string( $path ) && 0 === strpos( $path, '/' ) && 0 !== strpos( $path, '//' ) )
			? substr( esc_url_raw( $path ), 0, 300 )
			: '';

		$state = array(
			'id'      => $id,
			'time'    => round( min( (float) $request->get_param( 'time' ), 86400 ), 1 ),
			'list'    => substr( sanitize_text_field( (string) $request->get_param( 'list' ) ), 0, 300 ),
			'page'    => $page,
			'updated' => time(),
		);

		update_user_meta( get_current_user_id(), self::RESUME_META, $state );

		return self::no_store( rest_ensure_response( array( 'state' => $state ) ) );
	}

	/**
	 * Whether an ID is a published post of a type the player serves.
	 *
	 * @param int $id Post ID.
	 * @return bool
	 */
	private static function is_playable( $id ) {
		$post = $id ? get_post( $id ) : null;

		return $post
			&& 'publish' === $post->post_status
			&& in_array( $post->post_type, PLP_Source::post_types(), true );
	}

	/* ---------------------------------------------------------------------
	 * Reads
	 * ------------------------------------------------------------------ */

	/**
	 * Returns a page of playable posts.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_tracks( WP_REST_Request $request ) {
		$post_types = PLP_Source::post_types();

		// A comma-separated list. sanitize_key() on the whole string would glue the
		// names into one that matches nothing, so each name is cleaned on its own and
		// only the allowed ones are kept. An empty or unknown list means every type.
		$requested = array_filter( array_map( 'sanitize_key', explode( ',', (string) $request->get_param( 'post_type' ) ) ) );
		$requested = array_values( array_intersect( $requested, $post_types ) );

		if ( $requested ) {
			$post_types = $requested;
		}

		$config = array(
			'post_types' => $post_types,
			'terms'      => array_map( 'absint', explode( ',', (string) $request->get_param( 'terms' ) ) ),
			'search'     => (string) $request->get_param( 'search' ),
			'orderby'    => (string) $request->get_param( 'orderby' ),
			'order'      => (string) $request->get_param( 'order' ),
			'per_page'   => (int) $request->get_param( 'per_page' ),
			'page'       => (int) $request->get_param( 'page' ),
		);

		// A playlist is a fixed set in a chosen order, so it takes over from the
		// categories and the sorting — exactly as it does on the first render.
		$playlist = PLP_Playlist::resolve( (string) $request->get_param( 'playlist' ) );

		if ( $playlist ) {
			$config['include'] = PLP_Playlist::track_ids( $playlist );
		}

		// Applied last, so a directly named track wins over the playlist and the
		// filters. This is what lets a shared link find its track on a page that is
		// currently showing something else entirely.
		$named = self::ids( (string) $request->get_param( 'include' ) );

		if ( $named ) {
			$config['include'] = $named;
		}

		$args = PLP_Source::query_args( $config );

		$query  = new WP_Query( $args );
		$tracks = array();

		foreach ( $query->posts as $post ) {
			$data = PLP_Source::track_data( $post->ID );

			// Posts with no resolvable audio are simply left out rather than shown as
			// a row that cannot play.
			if ( $data ) {
				$tracks[] = $data;
			}
		}

		$response = rest_ensure_response(
			array(
				'tracks' => $tracks,
				'total'  => (int) $query->found_posts,
				'pages'  => (int) $query->max_num_pages,
				'page'   => (int) $request->get_param( 'page' ),
			)
		);

		$response->header( 'X-WP-Total', (string) (int) $query->found_posts );
		$response->header( 'X-WP-TotalPages', (string) (int) $query->max_num_pages );

		return $response;
	}

	/**
	 * Returns the category tree of every supported taxonomy.
	 *
	 * @return WP_REST_Response
	 */
	public static function get_categories() {
		$out = array();

		foreach ( PLP_Source::all_taxonomies() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );

			if ( ! $object ) {
				continue;
			}

			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
				)
			);

			if ( is_wp_error( $terms ) ) {
				continue;
			}

			$items = array();

			foreach ( $terms as $term ) {
				$items[] = array(
					'id'     => (int) $term->term_id,
					'name'   => $term->name,
					'slug'   => $term->slug,
					'parent' => (int) $term->parent,
					'count'  => (int) $term->count,
				);
			}

			$out[] = array(
				'taxonomy' => $taxonomy,
				'label'    => $object->labels->name,
				'terms'    => $items,
			);
		}

		return rest_ensure_response( array( 'groups' => $out ) );
	}

	/**
	 * Returns counters and the visitor's like state for a batch of posts.
	 *
	 * Kept separate from the track payload so a page cache cannot freeze the numbers:
	 * the HTML can be cached while these values stay live.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_counters( WP_REST_Request $request ) {
		$ids = self::ids( (string) $request->get_param( 'ids' ) );

		$response = rest_ensure_response( array( 'counters' => PLP_Stats::counters( $ids ) ) );

		// Never cache: these numbers and the like state are per visitor.
		$response->header( 'Cache-Control', 'no-store, max-age=0' );

		return $response;
	}

	/* ---------------------------------------------------------------------
	 * Writes
	 * ------------------------------------------------------------------ */

	/**
	 * Records a play.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_play( WP_REST_Request $request ) {
		$guard = self::guard_write( 'play', 60, MINUTE_IN_SECONDS );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$post_id = absint( $request['id'] );

		if ( ! PLP_Source::is_playable( $post_id ) ) {
			return new WP_Error(
				'plp_not_playable',
				__( 'Ez a szám nem játszható le.', 'pl-player' ),
				array( 'status' => 404 )
			);
		}

		if ( $request->get_param( 'completed' ) ) {
			PLP_Stats::record_complete( $post_id );
		}

		$result = PLP_Stats::record_play( $post_id );

		return self::no_store( rest_ensure_response( $result ) );
	}

	/**
	 * Toggles a like.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_like( WP_REST_Request $request ) {
		$guard = self::guard_write( 'like', 30, MINUTE_IN_SECONDS );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$settings = plp_get_settings();

		if ( empty( $settings['guest_likes'] ) && ! is_user_logged_in() ) {
			return new WP_Error(
				'plp_login_required',
				__( 'A kedveléshez be kell jelentkezned.', 'pl-player' ),
				array( 'status' => 401 )
			);
		}

		$post_id = absint( $request['id'] );

		if ( ! PLP_Source::is_playable( $post_id ) ) {
			return new WP_Error(
				'plp_not_playable',
				__( 'Ez a szám nem kedvelhető.', 'pl-player' ),
				array( 'status' => 404 )
			);
		}

		return self::no_store( rest_ensure_response( PLP_Stats::toggle_like( $post_id ) ) );
	}

	/**
	 * Records how much of a track was heard.
	 *
	 * Arrives by sendBeacon on pause, track change and page unload, so it must stay
	 * cheap and must never need a custom header.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_progress( WP_REST_Request $request ) {
		$guard = self::guard_write( 'progress', 120, MINUTE_IN_SECONDS );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$post_id = absint( $request['id'] );

		if ( ! PLP_Source::is_playable( $post_id ) ) {
			return new WP_Error(
				'plp_not_playable',
				__( 'Ez a szám nem játszható le.', 'pl-player' ),
				array( 'status' => 404 )
			);
		}

		$buckets = array_map( 'absint', array_filter( explode( ',', (string) $request->get_param( 'buckets' ) ), 'strlen' ) );

		$result = PLP_Stats::record_progress(
			$post_id,
			(int) $request->get_param( 'seconds' ),
			$buckets
		);

		// The player sends this once, when the audio reaches its end by itself.
		if ( $request->get_param( 'ended' ) ) {
			PLP_Stats::record_complete( $post_id );
		}

		return self::no_store( rest_ensure_response( $result ) );
	}

	/**
	 * The loudness outline of a track.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_waveform( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );

		if ( ! PLP_Source::is_playable( $post_id ) ) {
			return new WP_Error( 'plp_not_found', __( 'Nincs ilyen szám.', 'pl-player' ), array( 'status' => 404 ) );
		}

		if ( $request['detail'] ) {
			$points = PLP_Waveform::get_detail( $post_id );
			$answer = array(
				'id'      => $post_id,
				'detail'  => $points,
				'missing' => ! $points && PLP_Waveform::is_detail_missing( $post_id ),
			);
		} else {
			$points = PLP_Waveform::get( $post_id );
			$answer = array(
				'id'      => $post_id,
				'points'  => $points,
				'missing' => ! $points && PLP_Waveform::is_missing( $post_id ),
			);
		}

		$response = rest_ensure_response( $answer );

		// "Not yet" must not be remembered for a week by a page cache.
		if ( ! $points ) {
			do_action( 'litespeed_control_set_nocache', 'pl-player waveform' );
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
		}

		return $response;
	}

	/**
	 * Stores the outline an editor's browser measured.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_waveform( WP_REST_Request $request ) {
		$post_id = absint( $request['id'] );
		$detail  = (bool) $request['detail'];
		$levels  = (array) $request['levels'];
		$points  = $detail ? PLP_Waveform::save_detail( $post_id, $levels ) : PLP_Waveform::save( $post_id, $levels );

		if ( ! $points ) {
			return new WP_Error( 'plp_bad_waveform', __( 'A hullámformát nem lehetett elmenteni.', 'pl-player' ), array( 'status' => 400 ) );
		}

		return rest_ensure_response(
			array(
				'id'                            => $post_id,
				$detail ? 'detail' : 'points' => $points,
			)
		);
	}

	/**
	 * Sends the samples the outline is measured from, as an MP3.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Error|void
	 */
	public static function get_waveform_samples( WP_REST_Request $request ) {
		$parts = (int) $request['parts'];
		$data  = PLP_Waveform::samples( absint( $request['id'] ), min( (int) $request['part'], $parts - 1 ), $parts );

		if ( '' === $data ) {
			return new WP_Error( 'plp_no_samples', __( 'Ebből a fájlból nem készíthető hullámforma.', 'pl-player' ), array( 'status' => 422 ) );
		}

		do_action( 'litespeed_control_set_nocache', 'pl-player waveform' );
		nocache_headers();
		header( 'Content-Type: audio/mpeg' );
		header( 'Content-Length: ' . strlen( $data ) );

		echo $data; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/**
	 * Public statistics of one track.
	 *
	 * Only aggregates: nothing here can be traced to a visitor.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_track_stats( WP_REST_Request $request ) {
		$post_id  = absint( $request['id'] );
		$settings = plp_get_settings();

		if ( empty( $settings['public_stats'] ) ) {
			return new WP_Error(
				'plp_stats_private',
				__( 'A statisztika nem nyilvános.', 'pl-player' ),
				array( 'status' => 403 )
			);
		}

		if ( ! PLP_Source::is_playable( $post_id ) ) {
			return new WP_Error( 'plp_not_found', __( 'Nincs ilyen szám.', 'pl-player' ), array( 'status' => 404 ) );
		}

		$data = array(
			'id'    => $post_id,
			'plays' => PLP_Stats::plays( $post_id ),
			'likes' => PLP_Stats::likes( $post_id ),
		);

		if ( ! empty( $settings['public_listening'] ) ) {
			$seconds = PLP_Stats::seconds( $post_id );

			$data['seconds']       = $seconds;
			$data['seconds_human'] = plp_format_listening_time( $seconds );
			$data['curve']         = PLP_Stats::curve( $post_id );
		}

		return rest_ensure_response( $data );
	}

	/**
	 * Public top lists and, if enabled, the traffic trend.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_public_stats( WP_REST_Request $request ) {
		$settings = plp_get_settings();

		if ( empty( $settings['public_stats'] ) ) {
			return new WP_Error(
				'plp_stats_private',
				__( 'A statisztika nem nyilvános.', 'pl-player' ),
				array( 'status' => 403 )
			);
		}

		$limit = max( 1, min( 50, (int) $request->get_param( 'limit' ) ) );
		$days  = max( 1, min( 365, (int) $request->get_param( 'days' ) ) );
		$raw   = (string) $request->get_param( 'period' );

		if ( '' === $raw ) {
			// The original shape: all-time top lists and a daily trend.
			$data = array(
				'top_plays' => self::decorate( PLP_Stats::top_tracks( 'plays', $limit, 0 ) ),
				'top_likes' => self::decorate( PLP_Stats::top_tracks( 'likes', $limit, 0 ) ),
			);

			if ( ! empty( $settings['public_trend'] ) ) {
				$data['daily'] = PLP_Stats::daily_plays( $days );
			}
		} else {
			$period  = PLP_Stats::sanitize_period( $raw );
			$offset  = min( 500, absint( $request->get_param( 'offset' ) ) );
			$summary = PLP_Stats::summary( $period );

			$data = array(
				'period'    => 0 === $period ? 'all' : $period,
				// Only what the public block shows. Listener counts stay in the admin.
				'summary'   => array(
					'plays'  => $summary['current']['plays'],
					'likes'  => $summary['current']['likes'],
					'tracks' => $summary['current']['tracks'],
					'change' => array(
						'plays'  => $summary['changes']['plays'],
						'likes'  => $summary['changes']['likes'],
						'tracks' => $summary['changes']['tracks'],
					),
				),
				'top_plays' => self::decorate( PLP_Stats::ranking( 'plays', $period, $limit, $offset ) ),
				'top_likes' => self::decorate( PLP_Stats::ranking( 'likes', $period, $limit, $offset ) ),
				'total'     => array(
					'plays' => PLP_Stats::ranking_size( 'plays', $period ),
					'likes' => PLP_Stats::ranking_size( 'likes', $period ),
				),
			);

			if ( ! empty( $settings['public_trend'] ) ) {
				$data['series'] = PLP_Stats::series( $period );
			}
		}

		// Figures an hour old are fine; figures a week old are not, which is what the
		// page cache would otherwise keep serving.
		do_action( 'litespeed_control_set_ttl', PLP_Stats_View::cache_ttl() );

		return rest_ensure_response( $data );
	}

	/**
	 * Turns bare id/value rows into something a front end can render.
	 *
	 * @param array $rows Rows from PLP_Stats::top_tracks().
	 * @return array
	 */
	private static function decorate( array $rows ) {
		$out = array();

		foreach ( $rows as $row ) {
			$track = PLP_Source::track_data( $row['id'] );

			if ( ! $track ) {
				continue;
			}

			$track['value'] = (int) $row['value'];
			$out[]          = $track;
		}

		return $out;
	}

	/* ---------------------------------------------------------------------
	 * The caller's own rights, and markers
	 * ------------------------------------------------------------------ */

	/**
	 * What the caller is allowed to do, for the tracks on screen.
	 *
	 * Deliberately readable by anyone: a visitor simply gets everything false. That is
	 * what makes it safe to ask on a page-cached front end.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_me( WP_REST_Request $request ) {
		$editable = array();

		foreach ( self::ids( (string) $request->get_param( 'ids' ) ) as $id ) {
			if ( current_user_can( 'edit_post', $id ) ) {
				$editable[] = $id;
			}
		}

		return self::no_store(
			rest_ensure_response(
				array(
					'loggedIn'         => is_user_logged_in(),
					'canEditPosts'    => current_user_can( 'edit_posts' ),
					'canPublishPosts' => current_user_can( 'publish_posts' ),
					// Per post, not per role: a contributor may own some of these and
					// none of the others.
					'editable'        => $editable,
				)
			)
		);
	}

	/**
	 * Whether the caller may edit the track named in the route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	public static function can_edit_track( WP_REST_Request $request ) {
		$id   = absint( $request->get_param( 'id' ) );
		$post = $id ? get_post( $id ) : null;

		if ( ! $post || ! in_array( $post->post_type, PLP_Source::post_types(), true ) ) {
			return false;
		}

		return current_user_can( 'edit_post', $id );
	}

	/**
	 * Replaces the marker list of a track.
	 *
	 * The whole set arrives each time rather than a single add or remove: the client
	 * already holds the list, and one write path means the admin screen and the front
	 * end cannot drift apart in how they validate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function post_markers( WP_REST_Request $request ) {
		$id  = absint( $request->get_param( 'id' ) );
		$raw = (array) $request->get_param( 'markers' );

		$markers = PLP_Markers::clean(
			array_map(
				static function ( $marker ) {
					$marker = (array) $marker;

					return array(
						't' => isset( $marker['t'] ) ? absint( $marker['t'] ) : -1,
						'l' => isset( $marker['l'] ) ? (string) $marker['l'] : '',
					);
				},
				$raw
			)
		);

		if ( $markers ) {
			update_post_meta( $id, PLP_Markers::META, (string) wp_json_encode( $markers ) );
		} else {
			delete_post_meta( $id, PLP_Markers::META );
		}

		return self::no_store(
			rest_ensure_response(
				array(
					'id'      => $id,
					'markers' => PLP_Markers::for_display( $id ),
				)
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Playlists
	 * ------------------------------------------------------------------ */

	/**
	 * Whether the caller may edit content at all.
	 *
	 * @return bool
	 */
	public static function can_edit() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Whether the caller may create a playlist.
	 *
	 * @return bool
	 */
	public static function can_publish() {
		return current_user_can( 'publish_posts' );
	}

	/**
	 * The playlists the caller can add to, flagged for whether this track is in them.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function get_playlists( WP_REST_Request $request ) {
		return self::no_store(
			rest_ensure_response(
				array( 'playlists' => PLP_Playlist::editable_for( absint( $request->get_param( 'track' ) ) ) )
			)
		);
	}

	/**
	 * Creates a playlist, optionally seeded with one track.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_playlist( WP_REST_Request $request ) {
		$result = PLP_Playlist::create(
			(string) $request->get_param( 'title' ),
			absint( $request->get_param( 'track' ) )
		);

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );

			return $result;
		}

		return self::no_store( rest_ensure_response( $result ) );
	}

	/**
	 * Adds a track to an existing playlist.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function post_playlist_add( WP_REST_Request $request ) {
		$result = PLP_Playlist::add_track(
			absint( $request['id'] ),
			absint( $request->get_param( 'track' ) )
		);

		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );

			return $result;
		}

		return self::no_store( rest_ensure_response( $result ) );
	}

	/* ---------------------------------------------------------------------
	 * Guards
	 * ------------------------------------------------------------------ */

	/**
	 * Same-origin and rate limit checks for the write routes.
	 *
	 * These endpoints deliberately do not demand a nonce. On a page-cached site the
	 * HTML — and any nonce printed into it — is shared between visitors and goes stale,
	 * so a nonce would break the feature for exactly the visitors it is meant to
	 * protect. Origin checking plus rate limiting is the right trade here: the worst a
	 * forged request can achieve is a like on a track.
	 *
	 * @param string $bucket Rate limit bucket.
	 * @param int    $max    Requests per window.
	 * @param int    $window Window in seconds.
	 * @return true|WP_Error
	 */
	private static function guard_write( $bucket, $max, $window ) {
		if ( ! self::is_same_origin() ) {
			return new WP_Error(
				'plp_bad_origin',
				__( 'Érvénytelen kérés.', 'pl-player' ),
				array( 'status' => 403 )
			);
		}

		if ( PLP_Visitor::is_rate_limited( $bucket, $max, $window ) ) {
			return new WP_Error(
				'plp_rate_limited',
				__( 'Túl sok kérés érkezett. Próbáld újra kicsit később.', 'pl-player' ),
				array( 'status' => 429 )
			);
		}

		return true;
	}

	/**
	 * Whether the request came from this site.
	 *
	 * @return bool
	 */
	private static function is_same_origin() {
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$origin    = get_http_origin();

		if ( $origin ) {
			$origin_host = (string) wp_parse_url( $origin, PHP_URL_HOST );

			if ( $origin_host && 0 === strcasecmp( $origin_host, $site_host ) ) {
				return true;
			}

			/**
			 * Filters whether a foreign origin may post events.
			 *
			 * @param bool   $allowed Default false.
			 * @param string $origin  Origin header.
			 */
			return (bool) apply_filters( 'plp_allow_origin', false, $origin );
		}

		// wp_get_referer() only returns same-host referers, so a present but foreign
		// referer fails here as it should.
		if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
			return (bool) wp_get_referer();
		}

		// Neither header sent — some browsers omit both on same-origin requests. The
		// rate limiter still applies.
		return true;
	}

	/**
	 * Marks a response as never cacheable.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return WP_REST_Response
	 */
	private static function no_store( $response ) {
		$response->header( 'Cache-Control', 'no-store, max-age=0' );

		return $response;
	}

	/**
	 * Parses a comma-separated list of post IDs.
	 *
	 * Capped, because these lists come straight from a query string and each ID costs
	 * a capability check or a row lookup further down.
	 *
	 * @param string $raw Comma-separated IDs.
	 * @return int[]
	 */
	private static function ids( $raw ) {
		$ids = array_values(
			array_filter( array_map( 'absint', explode( ',', (string) $raw ) ) )
		);

		return array_slice( array_unique( $ids ), 0, 100 );
	}
}
