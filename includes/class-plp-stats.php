<?php
/**
 * The statistics engine: counters, events and likes.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records plays and likes.
 *
 * Two layers on purpose. The aggregate counters live in post meta so listings can
 * sort on them cheaply; the event table keeps the history that meta cannot express,
 * which is what makes "plays this week" possible later on.
 */
class PLP_Stats {

	const EVENT_PLAY     = 'play';
	const EVENT_COMPLETE = 'complete';
	const EVENT_LIKE     = 'like';
	const EVENT_UNLIKE   = 'unlike';
	const EVENT_LISTEN   = 'listen';

	/**
	 * Hooks counter seeding.
	 */
	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'seed_counters_on_save' ), 20, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Counter seeding
	 * ------------------------------------------------------------------ */

	/**
	 * Gives every newly saved playable post its two counters.
	 *
	 * Ordering a listing by `_pl_plays` silently drops any post that lacks the key, so
	 * the counters have to exist from the start — including on podcast episodes the
	 * plugin did not create.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function seed_counters_on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, PLP_Source::post_types(), true ) ) {
			return;
		}

		add_post_meta( $post_id, '_pl_plays', 0, true );
		add_post_meta( $post_id, '_pl_likes', 0, true );
	}

	/**
	 * Seeds the counters of every existing post of a type, in one pass.
	 *
	 * Run when a post type is switched on in the settings — looping through thousands
	 * of posts in PHP would be needlessly slow, so the database does the work.
	 *
	 * @param string $post_type Post type.
	 * @return int Rows created.
	 */
	public static function backfill_counters( $post_type ) {
		global $wpdb;

		$post_type = sanitize_key( $post_type );

		if ( ! post_type_exists( $post_type ) ) {
			return 0;
		}

		$created = 0;

		foreach ( array( '_pl_plays', '_pl_likes' ) as $meta_key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$result = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$wpdb->postmeta} ( post_id, meta_key, meta_value )
					SELECT p.ID, %s, '0'
					FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
					WHERE p.post_type = %s
					  AND p.post_status = 'publish'
					  AND m.post_id IS NULL",
					$meta_key,
					$meta_key,
					$post_type
				)
			);

			$created += (int) $result;
		}

		// Direct SQL bypasses the object cache, so a persistent one has to be told.
		if ( $created && function_exists( 'wp_cache_flush_group' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'post_meta' );
		}

		return $created;
	}

	/* ---------------------------------------------------------------------
	 * Plays
	 * ------------------------------------------------------------------ */

	/**
	 * Records a play, unless this visitor already had one counted recently.
	 *
	 * The listening threshold itself is enforced in the browser — the server cannot
	 * observe how much audio actually came out of the speakers. What the server can
	 * do, and does here, is stop the same visitor from counting the same track over
	 * and over.
	 *
	 * @param int $post_id Post ID.
	 * @return array{counted:bool,plays:int}
	 */
	public static function record_play( $post_id ) {
		$post_id = absint( $post_id );

		if ( self::played_recently( $post_id ) ) {
			return array(
				'counted' => false,
				'plays'   => self::plays( $post_id ),
			);
		}

		self::log_event( $post_id, self::EVENT_PLAY );
		self::bump( $post_id, '_pl_plays', 1 );

		return array(
			'counted' => true,
			'plays'   => self::plays( $post_id ),
		);
	}

	/**
	 * Whether this visitor already had a play counted inside the cooldown window.
	 *
	 * Answered from the event table rather than a transient: it is the source of truth
	 * anyway, the query is covered by an index, and it keeps the options table from
	 * filling up with one row per visitor and track.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function played_recently( $post_id ) {
		global $wpdb;

		$settings = plp_get_settings();
		$hours    = max( 1, (int) $settings['play_cooldown_hours'] );
		$since    = gmdate( 'Y-m-d H:i:s', time() - ( $hours * HOUR_IN_SECONDS ) );

		$user_id = get_current_user_id();
		$hash    = PLP_Visitor::visitor_hash();
		$table   = plp_events_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table}
				WHERE track_id = %d
				  AND event_type = %s
				  AND created_at > %s
				  AND ( ( %d > 0 AND user_id = %d ) OR ( %d = 0 AND visitor_hash = %s ) )
				LIMIT 1",
				$post_id,
				self::EVENT_PLAY,
				$since,
				$user_id,
				$user_id,
				$user_id,
				$hash
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return (bool) $found;
	}

	/**
	 * Records that a track was listened to the end.
	 *
	 * Never bumps the play counter — that already happened at the threshold. This is
	 * only here so completion rate becomes measurable later.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function record_complete( $post_id ) {
		self::log_event( absint( $post_id ), self::EVENT_COMPLETE );
	}

	/* ---------------------------------------------------------------------
	 * Likes
	 * ------------------------------------------------------------------ */

	/**
	 * Turns a like on or off for the current visitor.
	 *
	 * @param int $post_id Post ID.
	 * @return array{liked:bool,likes:int}
	 */
	public static function toggle_like( $post_id ) {
		global $wpdb;

		$post_id = absint( $post_id );
		$table   = plp_likes_table();
		$user_id = get_current_user_id();
		$hash    = PLP_Visitor::visitor_hash();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$existing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE track_id = %d AND user_id = %d AND visitor_hash = %s",
				$post_id,
				$user_id,
				$hash
			)
		);

		if ( $existing ) {
			$wpdb->delete( $table, array( 'id' => (int) $existing ), array( '%d' ) );
			self::bump( $post_id, '_pl_likes', -1 );
			self::log_event( $post_id, self::EVENT_UNLIKE );

			return array(
				'liked' => false,
				'likes' => self::likes( $post_id ),
			);
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'track_id'     => $post_id,
				'user_id'      => $user_id,
				'visitor_hash' => $hash,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		// The unique index is the real guard here: if two requests race, the second
		// insert fails instead of double counting.
		if ( ! $inserted ) {
			return array(
				'liked' => true,
				'likes' => self::likes( $post_id ),
			);
		}

		self::bump( $post_id, '_pl_likes', 1 );
		self::log_event( $post_id, self::EVENT_LIKE );

		return array(
			'liked' => true,
			'likes' => self::likes( $post_id ),
		);
	}

	/**
	 * Whether the current visitor has liked a post.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_liked( $post_id ) {
		global $wpdb;

		$user_id = get_current_user_id();
		$hash    = PLP_Visitor::visitor_hash_readonly();

		// A guest with no cookie yet cannot have liked anything.
		if ( ! $user_id && '' === $hash ) {
			return false;
		}

		$table = plp_likes_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE track_id = %d AND user_id = %d AND visitor_hash = %s",
				absint( $post_id ),
				$user_id,
				$hash
			)
		);
	}

	/**
	 * Which of these posts the current visitor has liked.
	 *
	 * One query for the whole list instead of one per row.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return int[]
	 */
	public static function liked_among( array $post_ids ) {
		global $wpdb;

		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );

		if ( ! $post_ids ) {
			return array();
		}

		$user_id = get_current_user_id();
		$hash    = PLP_Visitor::visitor_hash_readonly();

		// A guest with no cookie yet cannot have liked anything — skip the query.
		if ( ! $user_id && '' === $hash ) {
			return array();
		}

		$table        = plp_likes_table();
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		$args = array_merge( $post_ids, array( $user_id, $hash ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT track_id FROM {$table}
				WHERE track_id IN ({$placeholders}) AND user_id = %d AND visitor_hash = %s",
				$args
			)
		);

		return array_map( 'absint', (array) $rows );
	}

	/* ---------------------------------------------------------------------
	 * Reading counters
	 * ------------------------------------------------------------------ */

	/**
	 * Play count of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public static function plays( $post_id ) {
		return absint( get_post_meta( absint( $post_id ), '_pl_plays', true ) );
	}

	/**
	 * Like count of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public static function likes( $post_id ) {
		return absint( get_post_meta( absint( $post_id ), '_pl_likes', true ) );
	}

	/**
	 * Counters plus the visitor's own like state for a batch of posts.
	 *
	 * This is what the front end asks for separately from the page HTML, so a page
	 * cache cannot freeze the numbers.
	 *
	 * @param int[] $post_ids Post IDs.
	 * @return array
	 */
	public static function counters( array $post_ids ) {
		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		$liked    = self::liked_among( $post_ids );
		$out      = array();

		foreach ( $post_ids as $post_id ) {
			$out[ (string) $post_id ] = array(
				'plays' => self::plays( $post_id ),
				'likes' => self::likes( $post_id ),
				'liked' => in_array( $post_id, $liked, true ),
			);
		}

		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Listening depth
	 * ------------------------------------------------------------------ */

	/**
	 * How many slices a track is divided into for the retention curve.
	 *
	 * Twenty is enough shape to see where listeners drop off, and coarse enough that no
	 * single slice can be tied back to one person's session.
	 */
	const BUCKETS = 20;

	/**
	 * Records how much of a track was actually heard.
	 *
	 * The browser reports this, because only the browser knows. A forged report can
	 * inflate the totals, which is why the same per-minute limit applies as everywhere
	 * else, and why these numbers are presented as listening patterns rather than as
	 * anything to be paid out on.
	 *
	 * @param int   $post_id Post ID.
	 * @param int   $seconds Seconds actually played.
	 * @param int[] $buckets Slice indexes that were played.
	 * @return array{seconds:int}
	 */
	public static function record_progress( $post_id, $seconds, array $buckets ) {
		global $wpdb;

		$post_id = absint( $post_id );
		$seconds = max( 0, min( 6 * HOUR_IN_SECONDS, absint( $seconds ) ) );

		$clean = array();
		foreach ( $buckets as $bucket ) {
			$bucket = absint( $bucket );

			if ( $bucket < self::BUCKETS ) {
				$clean[ $bucket ] = true;
			}
		}

		if ( $seconds ) {
			self::bump( $post_id, '_pl_seconds', $seconds );

			// The counter above has no date, so a period report could only ever show
			// the all-time average. One dated row per report fixes that from now on.
			self::log_event( $post_id, self::EVENT_LISTEN, $seconds );
		}

		if ( $clean ) {
			$table  = plp_segments_table();
			$values = array();

			foreach ( array_keys( $clean ) as $bucket ) {
				$values[] = $wpdb->prepare( '(%d,%d,1)', $post_id, $bucket );
			}

			// One statement for the whole set. ON DUPLICATE KEY makes the increment
			// atomic, so simultaneous listeners cannot overwrite each other.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$wpdb->query(
				"INSERT INTO {$table} ( track_id, bucket, plays ) VALUES "
				. implode( ',', $values )
				. ' ON DUPLICATE KEY UPDATE plays = plays + 1'
			);
		}

		return array( 'seconds' => self::seconds( $post_id ) );
	}

	/**
	 * Total seconds listened for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public static function seconds( $post_id ) {
		return absint( get_post_meta( absint( $post_id ), '_pl_seconds', true ) );
	}

	/**
	 * The retention curve of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[] One value per slice, always BUCKETS long.
	 */
	public static function curve( $post_id ) {
		global $wpdb;

		$table = plp_segments_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bucket, plays FROM {$table} WHERE track_id = %d",
				absint( $post_id )
			),
			ARRAY_A
		);

		$curve = array_fill( 0, self::BUCKETS, 0 );

		foreach ( (array) $rows as $row ) {
			$bucket = absint( $row['bucket'] );

			if ( $bucket < self::BUCKETS ) {
				$curve[ $bucket ] = (int) $row['plays'];
			}
		}

		return $curve;
	}

	/* ---------------------------------------------------------------------
	 * Reporting
	 * ------------------------------------------------------------------ */

	/**
	 * The site's UTC offset in seconds.
	 *
	 * Events are stored in UTC, but a report has to break days where the listener's
	 * midnight is, not where Greenwich's is.
	 *
	 * @return int
	 */
	private static function offset() {
		return (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
	}

	/**
	 * Start of a period, as a UTC datetime string.
	 *
	 * @param int $days Number of days back. 0 means the start of today.
	 * @return string
	 */
	private static function since( $days ) {
		$offset         = self::offset();
		$local_now      = time() + $offset;
		$local_midnight = $local_now - ( $local_now % DAY_IN_SECONDS );

		return gmdate( 'Y-m-d H:i:s', $local_midnight - ( absint( $days ) * DAY_IN_SECONDS ) - $offset );
	}

	/**
	 * Headline numbers for the report screen.
	 *
	 * @return array
	 */
	public static function totals() {
		global $wpdb;

		$table = plp_events_table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$plays = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT SUM( CAST( meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'_pl_plays'
			)
		);

		$likes = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT SUM( CAST( meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'_pl_likes'
			)
		);

		$seconds = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT SUM( CAST( meta_value AS UNSIGNED ) ) FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'_pl_seconds'
			)
		);

		$today = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_type = %s AND created_at >= %s",
				self::EVENT_PLAY,
				self::since( 0 )
			)
		);

		$week = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE event_type = %s AND created_at >= %s",
				self::EVENT_PLAY,
				self::since( 7 )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$tracks = 0;
		foreach ( PLP_Source::post_types() as $post_type ) {
			$counts  = wp_count_posts( $post_type );
			$tracks += isset( $counts->publish ) ? (int) $counts->publish : 0;
		}

		return array(
			'plays'   => $plays,
			'likes'   => $likes,
			'seconds' => $seconds,
			'today'   => $today,
			'week'    => $week,
			'tracks'  => $tracks,
		);
	}

	/**
	 * Plays per day for the last N days, oldest first.
	 *
	 * Days with no plays are filled in with zero, otherwise the chart would silently
	 * compress quiet stretches and read as busier than reality.
	 *
	 * @param int $days Days to cover.
	 * @return array List of ['date' => 'Y-m-d', 'plays' => int].
	 */
	public static function daily_plays( $days = 30 ) {
		global $wpdb;

		$days   = max( 1, min( 365, absint( $days ) ) );
		$table  = plp_events_table();
		$offset = self::offset();

		// Shifting inside SQL avoids depending on the server's timezone tables, which
		// are often not loaded on shared hosting.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE( created_at + INTERVAL %d SECOND ) AS day, COUNT(*) AS plays
				FROM {$table}
				WHERE event_type = %s AND created_at >= %s
				GROUP BY day
				ORDER BY day ASC",
				$offset,
				self::EVENT_PLAY,
				self::since( $days )
			),
			ARRAY_A
		);

		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[ $row['day'] ] = (int) $row['plays'];
		}

		$series    = array();
		$local_now = time() + $offset;

		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$date = gmdate( 'Y-m-d', $local_now - ( $i * DAY_IN_SECONDS ) );

			$series[] = array(
				'date'  => $date,
				'plays' => isset( $found[ $date ] ) ? $found[ $date ] : 0,
			);
		}

		return $series;
	}

	/**
	 * Best performing tracks.
	 *
	 * All-time comes from the aggregate counters, which also include anything counted
	 * before the event log existed. A bounded period has to come from the log.
	 *
	 * @param string $metric `plays` or `likes`.
	 * @param int    $limit  How many rows.
	 * @param int    $days   0 for all time.
	 * @return array List of ['id' => int, 'value' => int].
	 */
	public static function top_tracks( $metric = 'plays', $limit = 20, $days = 0 ) {
		global $wpdb;

		$limit  = max( 1, min( 100, absint( $limit ) ) );
		$metric = 'likes' === $metric ? 'likes' : 'plays';

		if ( ! $days ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id AS id, CAST( meta_value AS UNSIGNED ) AS value
					FROM {$wpdb->postmeta}
					WHERE meta_key = %s AND CAST( meta_value AS UNSIGNED ) > 0
					ORDER BY value DESC
					LIMIT %d",
					'plays' === $metric ? '_pl_plays' : '_pl_likes',
					$limit
				),
				ARRAY_A
			);
		} else {
			$table = plp_events_table();

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT track_id AS id, COUNT(*) AS value
					FROM {$table}
					WHERE event_type = %s AND created_at >= %s
					GROUP BY track_id
					ORDER BY value DESC
					LIMIT %d",
					'plays' === $metric ? self::EVENT_PLAY : self::EVENT_LIKE,
					self::since( $days ),
					$limit
				),
				ARRAY_A
			);
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row['id'],
				'value' => (int) $row['value'],
			);
		}

		return $out;
	}

	/**
	 * Total plays per category.
	 *
	 * Sums the aggregate counters across each term's posts. A track in several
	 * categories counts in each of them, which is the honest reading of "how much was
	 * this category listened to".
	 *
	 * @param int $limit Maximum rows.
	 * @return array List of ['name' => string, 'taxonomy' => string, 'plays' => int, 'tracks' => int].
	 */
	public static function category_plays( $limit = 20 ) {
		global $wpdb;

		$taxonomies = PLP_Source::all_taxonomies();

		if ( ! $taxonomies ) {
			return array();
		}

		$limit        = max( 1, min( 100, absint( $limit ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
		$args         = array_merge( array( '_pl_plays' ), $taxonomies, array( $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.name AS name, tt.taxonomy AS taxonomy,
					SUM( CAST( pm.meta_value AS UNSIGNED ) ) AS plays,
					COUNT( DISTINCT tr.object_id ) AS tracks
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = tr.object_id AND pm.meta_key = %s
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_status = 'publish'
				WHERE tt.taxonomy IN ({$placeholders})
				GROUP BY tt.term_taxonomy_id, t.name, tt.taxonomy
				ORDER BY plays DESC, tracks DESC
				LIMIT %d",
				$args
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'name'     => (string) $row['name'],
				'taxonomy' => (string) $row['taxonomy'],
				'plays'    => (int) $row['plays'],
				'tracks'   => (int) $row['tracks'],
			);
		}

		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Period reports
	 *
	 * Everything below answers "in this period" questions, so it reads the dated
	 * event log. A period is a run of whole local days ending today: "7 days" is
	 * today and the six days before it. Zero days means all time.
	 * ------------------------------------------------------------------ */

	/**
	 * Periods offered by the selectors, in days. Zero means all time.
	 */
	const PERIODS = array( 7, 30, 90, 365, 0 );

	/**
	 * Turns a request value into one of the offered periods.
	 *
	 * @param mixed $value    Raw value: a number of days, or `all`.
	 * @param int   $fallback Period to use when the value is not offered.
	 * @return int
	 */
	public static function sanitize_period( $value, $fallback = 30 ) {
		$value = strtolower( trim( (string) $value ) );

		if ( 'all' === $value || '0' === $value ) {
			return 0;
		}

		$days = absint( $value );

		// Zero is only all time when asked for by name; junk also reads as zero.
		return ( $days && in_array( $days, self::PERIODS, true ) ) ? $days : (int) $fallback;
	}

	/**
	 * Short human name of a period.
	 *
	 * @param int $days Period.
	 * @return string
	 */
	public static function period_label( $days ) {
		switch ( (int) $days ) {
			case 0:
				return __( 'Minden idők', 'pl-player' );
			case 365:
				return __( '1 év', 'pl-player' );
			default:
				/* translators: %d: number of days. */
				return sprintf( __( '%d nap', 'pl-player' ), (int) $days );
		}
	}

	/**
	 * UTC bounds of a period, as [start, end) datetime strings.
	 *
	 * @param int $days Period. Zero means all time.
	 * @param int $back 0 for the period ending today, 1 for the one before it.
	 * @return string[]
	 */
	private static function window( $days, $back = 0 ) {
		$days = absint( $days );

		if ( ! $days ) {
			return array( '1970-01-01 00:00:00', '9999-12-31 23:59:59' );
		}

		$start = self::since( ( $days * ( $back + 1 ) ) - 1 );
		$end   = $back ? self::since( ( $days * $back ) - 1 ) : '9999-12-31 23:59:59';

		return array( $start, $end );
	}

	/**
	 * Since when seconds listened are logged with a date.
	 *
	 * Before 1.20 only the undated counter existed, so a period average has to divide
	 * by the plays of the measured stretch only, never by all plays in the period.
	 *
	 * @return string UTC datetime, or empty when nothing has been measured yet.
	 */
	public static function listening_since() {
		global $wpdb;

		$table = plp_events_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT MIN( created_at ) FROM {$table} WHERE event_type = %s", self::EVENT_LISTEN )
		);
	}

	/**
	 * The headline numbers of one window.
	 *
	 * @param string[] $window [start, end) from window().
	 * @param string   $since  listening_since().
	 * @return array
	 */
	private static function window_figures( array $window, $since ) {
		global $wpdb;

		$events = plp_events_table();
		$likes  = plp_likes_table();
		$since  = '' === $since ? '9999-12-31 23:59:59' : $since;

		// Only tracks still on the site count, as in the all-time counters: those
		// go with a deleted post, its log rows stay behind.
		$join_events = self::visible_join( 'e.track_id' );
		$join_likes  = self::visible_join( 'l.track_id' );

		// One pass over the window. A guest is told apart by the hashed cookie, a
		// signed-in listener by the account, so the same person on two devices is
		// one listener when signed in and two when not.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( e.event_type = %s ) AS plays,
					COUNT( DISTINCT CASE WHEN e.event_type = %s THEN IF( e.user_id > 0, CONCAT( 'u', e.user_id ), CONCAT( 'v', e.visitor_hash ) ) END ) AS listeners,
					COUNT( DISTINCT CASE WHEN e.event_type = %s THEN e.track_id END ) AS tracks,
					SUM( e.event_type = %s ) AS completes,
					SUM( CASE WHEN e.event_type = %s THEN e.value ELSE 0 END ) AS listened,
					SUM( e.event_type = %s AND e.created_at >= %s ) AS measured
				FROM {$events} e {$join_events}
				WHERE e.created_at >= %s AND e.created_at < %s",
				self::EVENT_PLAY,
				self::EVENT_PLAY,
				self::EVENT_PLAY,
				self::EVENT_COMPLETE,
				self::EVENT_LISTEN,
				self::EVENT_PLAY,
				$since,
				$window[0],
				$window[1]
			),
			ARRAY_A
		);

		// Likes that still stand, by when they were given. The event log would also
		// count a like that was later taken back, or the same like given five times.
		$like_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$likes} l {$join_likes} WHERE l.created_at >= %s AND l.created_at < %s",
				$window[0],
				$window[1]
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		$measured = (int) $row['measured'];
		$listened = (int) $row['listened'];

		return array(
			'plays'     => (int) $row['plays'],
			'listeners' => (int) $row['listeners'],
			'tracks'    => (int) $row['tracks'],
			'likes'     => $like_count,
			'completes' => (int) $row['completes'],
			'listened'  => $listened,
			'measured'  => $measured,
			'average'   => $measured ? (int) round( $listened / $measured ) : null,
			'complete'  => $measured ? round( ( (int) $row['completes'] / $measured ) * 100, 1 ) : null,
		);
	}

	/**
	 * Headline numbers of a period, with the period before it for comparison.
	 *
	 * @param int $days Period. Zero means all time.
	 * @return array{current:array,previous:array|null,changes:array,since:string}
	 */
	public static function summary( $days ) {
		$days    = absint( $days );
		$since   = self::listening_since();
		$current = self::window_figures( self::window( $days ), $since );

		if ( ! $days ) {
			// All time: the undated counters go back further than the dated log, so
			// the average listening time comes from them.
			$totals = self::totals();

			$current['plays']    = (int) $totals['plays'];
			$current['likes']    = (int) $totals['likes'];
			$current['listened'] = (int) $totals['seconds'];
			$current['average']  = $totals['plays'] ? (int) round( $totals['seconds'] / $totals['plays'] ) : null;
		}

		$previous = $days ? self::window_figures( self::window( $days, 1 ), $since ) : null;
		$changes  = array();

		foreach ( array( 'plays', 'listeners', 'tracks', 'likes', 'completes', 'listened', 'average' ) as $key ) {
			$changes[ $key ] = $previous ? self::change( $current[ $key ], $previous[ $key ] ) : null;
		}

		// A stretch that was not measured yet is no comparison at all — not even a
		// "new" badge, since the zero there only means "not counted".
		if ( $previous && ! $previous['measured'] ) {
			foreach ( array( 'average', 'completes', 'listened', 'complete' ) as $key ) {
				$changes[ $key ]  = null;
				$previous[ $key ] = null;
			}
		}

		// Past the log's retention window the visitor fields are blanked (PLP_Cron), so
		// listeners of a year-long previous period would all collapse into one.
		if ( $previous && ( 2 * $days ) > PLP_Cron::KEEP_DAYS ) {
			$changes['listeners']  = null;
			$previous['listeners'] = null;
		}

		return array(
			'current'  => $current,
			'previous' => $previous,
			'changes'  => $changes,
			'since'    => $since,
		);
	}

	/**
	 * Percentage change between two values.
	 *
	 * @param int|null $current  This period.
	 * @param int|null $previous The one before.
	 * @return int|null Null when there is nothing to compare against.
	 */
	private static function change( $current, $previous ) {
		if ( null === $current || null === $previous || ! $previous ) {
			return null;
		}

		return (int) round( ( ( $current - $previous ) / $previous ) * 100 );
	}

	/**
	 * Plays over a period, as chart points, oldest first.
	 *
	 * Daily up to 90 days, weekly for a year, monthly for all time — a year of daily
	 * bars is unreadable on a phone.
	 *
	 * @param int $days Period. Zero means all time.
	 * @return array{unit:string,points:array}
	 */
	public static function series( $days ) {
		global $wpdb;

		$days   = absint( $days );
		$table  = plp_events_table();
		$offset = self::offset();
		$join   = self::visible_join( 'e.track_id' );

		if ( ! $days ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DATE_FORMAT( e.created_at + INTERVAL %d SECOND, '%%Y-%%m' ) AS month, COUNT(*) AS plays
					FROM {$table} e {$join}
					WHERE e.event_type = %s
					GROUP BY month
					ORDER BY month ASC",
					$offset,
					self::EVENT_PLAY
				),
				ARRAY_A
			);

			$found = array();
			foreach ( (array) $rows as $row ) {
				$found[ $row['month'] ] = (int) $row['plays'];
			}

			$points = array();

			if ( $found ) {
				$cursor = strtotime( array_key_first( $found ) . '-01 00:00:00 UTC' );
				$last   = gmdate( 'Y-m', time() + $offset );

				while ( true ) {
					$month    = gmdate( 'Y-m', $cursor );
					$points[] = array(
						'from'  => $month,
						'label' => $month,
						'plays' => isset( $found[ $month ] ) ? $found[ $month ] : 0,
					);

					if ( $month >= $last || count( $points ) > 240 ) {
						break;
					}

					$cursor = strtotime( '+1 month', $cursor );
				}
			}

			return array(
				'unit'   => 'month',
				'points' => $points,
			);
		}

		$span = $days;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE( e.created_at + INTERVAL %d SECOND ) AS day, COUNT(*) AS plays
				FROM {$table} e {$join}
				WHERE e.event_type = %s AND e.created_at >= %s
				GROUP BY day",
				$offset,
				self::EVENT_PLAY,
				self::since( $span - 1 )
			),
			ARRAY_A
		);

		$found = array();
		foreach ( (array) $rows as $row ) {
			$found[ $row['day'] ] = (int) $row['plays'];
		}

		$local_now = time() + $offset;
		$daily     = array();

		for ( $i = $span - 1; $i >= 0; $i-- ) {
			$date    = gmdate( 'Y-m-d', $local_now - ( $i * DAY_IN_SECONDS ) );
			$daily[] = array(
				'from'  => $date,
				'label' => $date,
				'plays' => isset( $found[ $date ] ) ? $found[ $date ] : 0,
			);
		}

		if ( 365 !== $days ) {
			return array(
				'unit'   => 'day',
				'points' => $daily,
			);
		}

		// Whole weeks counted back from today; the oldest one is whatever is left over,
		// so the chart adds up to the same total as the headline number.
		$weeks = array();

		foreach ( array_reverse( array_chunk( array_reverse( $daily ), 7 ) ) as $chunk ) {
			$chunk   = array_reverse( $chunk );
			$last    = end( $chunk );
			$weeks[] = array(
				'from'  => $chunk[0]['from'],
				'label' => $chunk[0]['from'] === $last['from'] ? $last['from'] : $chunk[0]['from'] . ' – ' . $last['from'],
				'plays' => array_sum( wp_list_pluck( $chunk, 'plays' ) ),
			);
		}

		return array(
			'unit'   => 'week',
			'points' => $weeks,
		);
	}

	/**
	 * The SQL that limits a ranking to tracks that can still be shown.
	 *
	 * @param string $column Column holding the post ID.
	 * @return string Prepared JOIN clause.
	 */
	private static function visible_join( $column ) {
		global $wpdb;

		$types        = PLP_Source::post_types();
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL
		return $wpdb->prepare(
			"INNER JOIN {$wpdb->posts} vp ON vp.ID = {$column} AND vp.post_status = 'publish' AND vp.post_type IN ({$placeholders})",
			$types
		);
	}

	/**
	 * One page of a ranking.
	 *
	 * All time reads the aggregate counters, which also hold anything counted before
	 * the log existed. A bounded period reads the log, and for likes the likes that
	 * still stand.
	 *
	 * @param string $metric `plays` or `likes`.
	 * @param int    $days   Period. Zero means all time.
	 * @param int    $limit  Rows per page.
	 * @param int    $offset Rows to skip.
	 * @return array List of ['id' => int, 'value' => int].
	 */
	public static function ranking( $metric, $days, $limit = 10, $offset = 0 ) {
		global $wpdb;

		$metric = 'likes' === $metric ? 'likes' : 'plays';
		$limit  = max( 1, min( 100, absint( $limit ) ) );
		$offset = absint( $offset );
		$days   = absint( $days );

		if ( ! $days ) {
			$join = self::visible_join( 'm.post_id' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.post_id AS id, CAST( m.meta_value AS UNSIGNED ) AS value
					FROM {$wpdb->postmeta} m
					{$join}
					WHERE m.meta_key = %s AND CAST( m.meta_value AS UNSIGNED ) > 0
					ORDER BY value DESC, m.post_id DESC
					LIMIT %d OFFSET %d",
					'plays' === $metric ? '_pl_plays' : '_pl_likes',
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			$window = self::window( $days );
			$join   = self::visible_join( 'e.track_id' );

			if ( 'plays' === $metric ) {
				$table = plp_events_table();

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT e.track_id AS id, COUNT(*) AS value
						FROM {$table} e
						{$join}
						WHERE e.event_type = %s AND e.created_at >= %s
						GROUP BY e.track_id
						ORDER BY value DESC, e.track_id DESC
						LIMIT %d OFFSET %d",
						self::EVENT_PLAY,
						$window[0],
						$limit,
						$offset
					),
					ARRAY_A
				);
			} else {
				$table = plp_likes_table();

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT e.track_id AS id, COUNT(*) AS value
						FROM {$table} e
						{$join}
						WHERE e.created_at >= %s
						GROUP BY e.track_id
						ORDER BY value DESC, e.track_id DESC
						LIMIT %d OFFSET %d",
						$window[0],
						$limit,
						$offset
					),
					ARRAY_A
				);
			}
		}

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'    => (int) $row['id'],
				'value' => (int) $row['value'],
			);
		}

		return $out;
	}

	/**
	 * How many tracks a ranking has in total, for paging.
	 *
	 * @param string $metric `plays` or `likes`.
	 * @param int    $days   Period. Zero means all time.
	 * @return int
	 */
	public static function ranking_size( $metric, $days ) {
		global $wpdb;

		$metric = 'likes' === $metric ? 'likes' : 'plays';
		$days   = absint( $days );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		if ( ! $days ) {
			$join = self::visible_join( 'm.post_id' );

			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->postmeta} m {$join}
					WHERE m.meta_key = %s AND CAST( m.meta_value AS UNSIGNED ) > 0",
					'plays' === $metric ? '_pl_plays' : '_pl_likes'
				)
			);
		}

		$window = self::window( $days );
		$join   = self::visible_join( 'e.track_id' );

		if ( 'plays' === $metric ) {
			$table = plp_events_table();

			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT( DISTINCT e.track_id ) FROM {$table} e {$join}
					WHERE e.event_type = %s AND e.created_at >= %s",
					self::EVENT_PLAY,
					$window[0]
				)
			);
		}

		$table = plp_likes_table();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT( DISTINCT e.track_id ) FROM {$table} e {$join} WHERE e.created_at >= %s",
				$window[0]
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}

	/**
	 * Category names the genre breakdown leaves out, lower-cased.
	 *
	 * @return string[]
	 */
	public static function genre_exclusions() {
		$settings = plp_get_settings();
		$names    = array();

		foreach ( explode( ',', (string) $settings['stats_genre_exclude'] ) as $name ) {
			$name = trim( $name );

			if ( '' !== $name ) {
				$names[] = plp_lower( $name );
			}
		}

		/**
		 * Filters the category names left out of the genre breakdown.
		 *
		 * @param string[] $names Lower-cased names.
		 */
		return (array) apply_filters( 'plp_stats_genre_exclude', $names );
	}

	/**
	 * Plays per genre in a period.
	 *
	 * Genres are the hierarchical taxonomies of the playable types — tags are too
	 * scattered to be a breakdown. Categories with the same name in different
	 * taxonomies (a Techno for tracks and one for podcast episodes) are one row, and
	 * a play is counted once per genre even then.
	 *
	 * @param int $days  Period. Zero means all time, read from the counters.
	 * @param int $limit Maximum rows.
	 * @return array List of ['name', 'plays', 'tracks'].
	 */
	public static function category_period( $days, $limit = 10 ) {
		global $wpdb;

		$days       = absint( $days );
		$limit      = max( 1, min( 100, absint( $limit ) ) );
		$taxonomies = array_values( array_filter( PLP_Source::all_taxonomies(), 'is_taxonomy_hierarchical' ) );

		if ( ! $taxonomies ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		if ( ! $days ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT x.name AS name, SUM( x.plays ) AS plays, COUNT(*) AS tracks
					FROM (
						SELECT DISTINCT t.name AS name, tr.object_id AS id, CAST( pm.meta_value AS UNSIGNED ) AS plays
						FROM {$wpdb->term_relationships} tr
						INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
						INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
						INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = tr.object_id AND pm.meta_key = %s
						INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_status = 'publish'
						WHERE tt.taxonomy IN ({$placeholders})
					) x
					GROUP BY x.name
					HAVING plays > 0
					ORDER BY plays DESC, tracks DESC
					LIMIT 200",
					array_merge( array( '_pl_plays' ), $taxonomies )
				),
				ARRAY_A
			);
		} else {
			$table  = plp_events_table();
			$window = self::window( $days );

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.name AS name, COUNT( DISTINCT e.id ) AS plays, COUNT( DISTINCT e.track_id ) AS tracks
					FROM {$table} e
					INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = e.track_id
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
					INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
					INNER JOIN {$wpdb->posts} p ON p.ID = e.track_id AND p.post_status = 'publish'
					WHERE e.event_type = %s AND e.created_at >= %s
					  AND tt.taxonomy IN ({$placeholders})
					GROUP BY t.name
					ORDER BY plays DESC, tracks DESC
					LIMIT 200",
					array_merge( array( self::EVENT_PLAY, $window[0] ), $taxonomies )
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		$skip = self::genre_exclusions();
		$out  = array();

		foreach ( (array) $rows as $row ) {
			// Term names are stored with HTML entities ("Podcast &amp; Music").
			$name = wp_specialchars_decode( (string) $row['name'], ENT_QUOTES );

			if ( in_array( plp_lower( $name ), $skip, true ) ) {
				continue;
			}

			$out[] = array(
				'name'   => $name,
				'plays'  => (int) $row['plays'],
				'tracks' => (int) $row['tracks'],
			);

			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * The newest playable tracks and how they are doing.
	 *
	 * Counted from publication, not for the selected period: a mix that came out
	 * yesterday has no "last 90 days" to speak of.
	 *
	 * @param int $limit How many.
	 * @return array List of ['id', 'date', 'days', 'plays', 'likes', 'seconds', 'duration', 'average'].
	 */
	public static function recent( $limit = 6 ) {
		$limit = max( 1, min( 24, absint( $limit ) ) );

		$query = new WP_Query(
			array(
				'post_type'              => PLP_Source::post_types(),
				'post_status'            => 'publish',
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'posts_per_page'         => $limit * 2,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
			)
		);

		$out = array();

		foreach ( $query->posts as $post_id ) {
			if ( count( $out ) >= $limit ) {
				break;
			}

			if ( '' === PLP_Source::audio_url( $post_id ) ) {
				continue;
			}

			$plays   = self::plays( $post_id );
			$seconds = self::seconds( $post_id );
			$posted  = (int) get_post_timestamp( $post_id );

			$out[] = array(
				'id'       => (int) $post_id,
				'date'     => $posted,
				'days'     => $posted ? max( 1, (int) ceil( ( time() - $posted ) / DAY_IN_SECONDS ) ) : 1,
				'plays'    => $plays,
				'likes'    => self::likes( $post_id ),
				'seconds'  => $seconds,
				'duration' => absint( get_post_meta( $post_id, '_pl_duration', true ) ),
				'average'  => $plays ? (int) round( $seconds / $plays ) : null,
			);
		}

		return $out;
	}

	/**
	 * Plays by local weekday and hour.
	 *
	 * Converted in PHP with the site's time zone rather than a fixed offset in SQL,
	 * so summer and winter time both land on the right hour.
	 *
	 * @param int $days Period. Zero means all time.
	 * @return array{grid:int[][],hours:int[],weekdays:int[],max:int,total:int}
	 */
	public static function rhythm( $days ) {
		global $wpdb;

		$table  = plp_events_table();
		$window = self::window( absint( $days ) );

		$join = self::visible_join( 'e.track_id' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$stamps = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT e.created_at FROM {$table} e {$join} WHERE e.event_type = %s AND e.created_at >= %s",
				self::EVENT_PLAY,
				$window[0]
			)
		);

		$grid     = array_fill( 1, 7, array_fill( 0, 24, 0 ) );
		$hours    = array_fill( 0, 24, 0 );
		$weekdays = array_fill( 1, 7, 0 );
		$zone     = wp_timezone();
		$utc      = new DateTimeZone( 'UTC' );

		foreach ( (array) $stamps as $stamp ) {
			try {
				$time = new DateTime( $stamp, $utc );
			} catch ( Exception $e ) {
				continue;
			}

			$time->setTimezone( $zone );

			$day  = (int) $time->format( 'N' );
			$hour = (int) $time->format( 'G' );

			++$grid[ $day ][ $hour ];
			++$hours[ $hour ];
			++$weekdays[ $day ];
		}

		$max = 0;
		foreach ( $grid as $row ) {
			$max = max( $max, max( $row ) );
		}

		return array(
			'grid'     => $grid,
			'hours'    => $hours,
			'weekdays' => $weekdays,
			'max'      => $max,
			'total'    => count( (array) $stamps ),
		);
	}

	/**
	 * How deep listeners get into the most played tracks of a period.
	 *
	 * The average and the curve come from the undated counters, so they describe
	 * every listen ever counted, not only this period; the period decides which
	 * tracks are shown.
	 *
	 * @param int $days  Period. Zero means all time.
	 * @param int $limit How many tracks.
	 * @return array List of rows; see the keys below.
	 */
	public static function depth( $days, $limit = 15 ) {
		global $wpdb;

		$rows   = self::ranking( 'plays', $days, $limit );
		$table  = plp_events_table();
		$window = self::window( absint( $days ) );
		$out    = array();

		foreach ( $rows as $row ) {
			$post_id  = $row['id'];
			$plays    = self::plays( $post_id );
			$seconds  = self::seconds( $post_id );
			$duration = absint( get_post_meta( $post_id, '_pl_duration', true ) );
			$curve    = self::curve( $post_id );
			$average  = $plays ? (int) round( $seconds / $plays ) : 0;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$completes = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE track_id = %d AND event_type = %s AND created_at >= %s",
					$post_id,
					self::EVENT_COMPLETE,
					$window[0]
				)
			);

			$out[] = array(
				'id'        => $post_id,
				'period'    => $row['value'],
				'plays'     => $plays,
				'duration'  => $duration,
				'average'   => $average,
				'share'     => $duration ? min( 100, (int) round( ( $average / $duration ) * 100 ) ) : null,
				'curve'     => $curve,
				'half'      => self::half_point( $curve ),
				'completes' => $completes,
			);
		}

		return $out;
	}

	/**
	 * Where half of the listeners have gone, as a slice index.
	 *
	 * Measured against the busier of the first two slices: a listener who starts a
	 * few seconds in still counts as having started.
	 *
	 * @param int[] $curve Retention curve.
	 * @return int|null Slice index, or null when half of them stay to the end.
	 */
	public static function half_point( array $curve ) {
		$base = max( isset( $curve[0] ) ? $curve[0] : 0, isset( $curve[1] ) ? $curve[1] : 0 );

		if ( ! $base ) {
			return null;
		}

		foreach ( $curve as $index => $value ) {
			if ( $index > 0 && $value < $base / 2 ) {
				return (int) $index;
			}
		}

		return null;
	}

	/* ---------------------------------------------------------------------
	 * Internals
	 * ------------------------------------------------------------------ */

	/**
	 * Moves a counter by a delta, atomically.
	 *
	 * A read-modify-write would quietly lose counts whenever two visitors hit the same
	 * track in the same moment, so the arithmetic happens inside the UPDATE.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Counter meta key.
	 * @param int    $delta    Amount to add.
	 */
	private static function bump( $post_id, $meta_key, $delta ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta}
				SET meta_value = GREATEST( 0, CAST( meta_value AS SIGNED ) + %d )
				WHERE post_id = %d AND meta_key = %s",
				(int) $delta,
				absint( $post_id ),
				$meta_key
			)
		);

		// No rows touched usually means the counter does not exist yet. With
		// $unique = true this is also a no-op when another request just created it.
		if ( ! $affected ) {
			add_post_meta( $post_id, $meta_key, max( 0, (int) $delta ), true );
		}

		wp_cache_delete( absint( $post_id ), 'post_meta' );
	}

	/**
	 * Appends one row to the event log.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $event_type Event type.
	 * @param int    $value      Optional amount, e.g. seconds listened.
	 */
	private static function log_event( $post_id, $event_type, $value = 0 ) {
		global $wpdb;

		$data = array(
			'track_id'     => absint( $post_id ),
			'event_type'   => $event_type,
			'user_id'      => get_current_user_id(),
			'visitor_hash' => PLP_Visitor::visitor_hash(),
			'created_at'   => current_time( 'mysql', true ),
		);

		$format = array( '%d', '%s', '%d', '%s', '%s' );

		// Only named when there is something to store: a play or a like must never
		// fail just because a schema upgrade has not reached this database yet.
		if ( $value ) {
			$data['value'] = absint( $value );
			$format[]      = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( plp_events_table(), $data, $format );
	}
}
