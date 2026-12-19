<?php
/**
 * The public statistics block, [playlist_stats].
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the public statistics block.
 *
 * Server-rendered, and every choice the visitor can make (period, page of a top
 * list) is a real URL. That way the block works without a script, each state is
 * cached on its own, the back button works and a view can be linked. A small script
 * then swaps the block in place, so a click does not reload the whole page.
 *
 * Only aggregates are shown here. How many different people listen, when they
 * listen and where they stop stays in the admin report.
 */
class PLP_Stats_View {

	/**
	 * Query arguments the block reads.
	 */
	const ARG_PERIOD = 'plp_period';
	const ARG_PLAYS  = 'plp_p';
	const ARG_LIKES  = 'plp_l';

	/**
	 * How many blocks have been rendered on this page, for unique anchors.
	 *
	 * @var int
	 */
	private static $instance = 0;

	/**
	 * How long a page with the block may be served from the page cache, in seconds.
	 *
	 * @return int
	 */
	public static function cache_ttl() {
		/**
		 * Filters how long a page showing statistics may stay in the page cache.
		 *
		 * @param int $seconds Seconds. Default one hour.
		 */
		return max( 60, (int) apply_filters( 'plp_stats_cache_ttl', HOUR_IN_SECONDS ) );
	}

	/**
	 * Renders the block.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		$atts = shortcode_atts(
			array(
				// Rows per page of a top list, and how far down the list goes.
				'limit'   => 10,
				'max'     => 50,
				'show'    => 'both',
				'trend'   => 'yes',
				// Default period: 7, 30, 90, 365 or all.
				'days'    => 30,
				'periods' => 'yes',
				'summary' => 'yes',
				'genres'  => 10,
				'recent'  => 6,
				'accent'  => '',
			),
			is_array( $atts ) ? $atts : array(),
			'playlist_stats'
		);

		$settings = plp_get_settings();

		if ( empty( $settings['public_stats'] ) ) {
			return '';
		}

		// Shorter than the cache's default week, or the numbers go stale.
		do_action( 'litespeed_control_set_ttl', self::cache_ttl() );

		++self::$instance;

		$limit   = max( 1, min( 50, absint( $atts['limit'] ) ) );
		$max     = max( $limit, min( 100, absint( $atts['max'] ) ) );
		$show    = in_array( $atts['show'], array( 'plays', 'likes', 'both' ), true ) ? $atts['show'] : 'both';
		$default = PLP_Stats::sanitize_period( $atts['days'], 30 );
		$choose  = self::is_yes( $atts['periods'] );
		$period  = $default;

		// phpcs:disable WordPress.Security.NonceVerification
		if ( $choose && isset( $_GET[ self::ARG_PERIOD ] ) ) {
			$period = PLP_Stats::sanitize_period( sanitize_text_field( wp_unslash( $_GET[ self::ARG_PERIOD ] ) ), $default );
		}

		$pages = array(
			'plays' => isset( $_GET[ self::ARG_PLAYS ] ) ? absint( $_GET[ self::ARG_PLAYS ] ) : 1,
			'likes' => isset( $_GET[ self::ARG_LIKES ] ) ? absint( $_GET[ self::ARG_LIKES ] ) : 1,
		);
		// phpcs:enable WordPress.Security.NonceVerification

		$view = array(
			'period'  => $period,
			'default' => $default,
			'limit'   => $limit,
			'max'     => $max,
			'pages'   => $pages,
			'anchor'  => 1 === self::$instance ? 'plp-stats' : 'plp-stats-' . self::$instance,
		);

		$accent = sanitize_hex_color( (string) $atts['accent'] );
		$style  = $accent ? ' style="--plp-accent:' . esc_attr( $accent ) . '"' : '';

		ob_start();
		?>
		<div class="plp plp-stats" id="<?php echo esc_attr( $view['anchor'] ); ?>"
			data-plp-stats="<?php echo esc_attr( (string) self::$instance ); ?>"<?php echo $style; // phpcs:ignore WordPress.Security.EscapeOutput ?>>

			<?php
			if ( $choose ) {
				self::render_periods( $view );
			}

			if ( self::is_yes( $atts['summary'] ) ) {
				self::render_summary( $period );
			}

			if ( self::is_yes( $atts['trend'] ) && ! empty( $settings['public_trend'] ) ) {
				self::render_trend( PLP_Stats::series( $period ), $period );
			}
			?>

			<div class="plp-stats__columns">
				<?php
				if ( 'likes' !== $show ) {
					self::render_ranking( __( 'Legtöbbet hallgatott', 'pl-player' ), 'plays', $view );
				}

				if ( 'plays' !== $show ) {
					self::render_ranking( __( 'Legkedveltebb', 'pl-player' ), 'likes', $view );
				}
				?>
			</div>

			<?php
			$genres = self::is_yes( $atts['genres'] ) ? 10 : min( 30, absint( $atts['genres'] ) );
			$recent = self::is_yes( $atts['recent'] ) ? 6 : min( 24, absint( $atts['recent'] ) );

			if ( $genres || $recent ) {
				echo '<div class="plp-stats__columns">';

				if ( $genres ) {
					self::render_genres( PLP_Stats::category_period( $period, $genres ), $period );
				}

				if ( $recent ) {
					self::render_recent( PLP_Stats::recent( $recent ) );
				}

				echo '</div>';
			}
			?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/* ---------------------------------------------------------------------
	 * Parts
	 * ------------------------------------------------------------------ */

	/**
	 * The period selector.
	 *
	 * @param array $view View state.
	 */
	private static function render_periods( array $view ) {
		echo '<nav class="plp-stats__periods" aria-label="' . esc_attr__( 'Időszak', 'pl-player' ) . '">';

		foreach ( PLP_Stats::PERIODS as $option ) {
			$label = PLP_Stats::period_label( $option );

			if ( $option === $view['period'] ) {
				printf( '<span class="plp-stats__period is-active" aria-current="true">%s</span>', esc_html( $label ) );
				continue;
			}

			printf(
				'<a class="plp-stats__period" href="%1$s" rel="nofollow" data-plp-stats-nav>%2$s</a>',
				esc_url( self::url( $view, array( 'period' => $option ) ) ),
				esc_html( $label )
			);
		}

		echo '</nav>';
	}

	/**
	 * The headline numbers.
	 *
	 * @param int $period Period.
	 */
	private static function render_summary( $period ) {
		$summary = PLP_Stats::summary( $period );
		$current = $summary['current'];
		$cards   = array(
			'plays'  => __( 'Lejátszás', 'pl-player' ),
			'likes'  => __( 'Kedvelés', 'pl-player' ),
			'tracks' => __( 'Lejátszott szám', 'pl-player' ),
		);

		echo '<div class="plp-stats__cards">';

		foreach ( $cards as $key => $label ) {
			?>
			<div class="plp-stats__card">
				<span class="plp-stats__card-label"><?php echo esc_html( $label ); ?></span>
				<span class="plp-stats__card-value"><?php echo esc_html( number_format_i18n( (int) $current[ $key ] ) ); ?></span>
				<?php self::render_change( $summary, $key ); ?>
			</div>
			<?php
		}

		echo '</div>';

		if ( $period ) {
			printf(
				'<p class="plp-stats__note">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: period, e.g. "30 nap". */
						__( 'A változás az előző %s adataihoz képest.', 'pl-player' ),
						365 === $period ? __( 'év', 'pl-player' ) : PLP_Stats::period_label( $period )
					)
				)
			);
		}
	}

	/**
	 * The change badge of one headline number.
	 *
	 * @param array  $summary From PLP_Stats::summary().
	 * @param string $key     Figure.
	 */
	public static function render_change( array $summary, $key ) {
		if ( ! $summary['previous'] ) {
			return;
		}

		$change = $summary['changes'][ $key ];

		if ( null === $change ) {
			// Nothing before, something now: a percentage of zero is meaningless.
			if ( empty( $summary['previous'][ $key ] ) && ! empty( $summary['current'][ $key ] ) && null !== $summary['previous'][ $key ] ) {
				printf( '<span class="plp-stats__change is-up">%s</span>', esc_html__( 'új', 'pl-player' ) );
			}

			return;
		}

		if ( 0 === $change ) {
			echo '<span class="plp-stats__change">±0%</span>';
			return;
		}

		printf(
			'<span class="plp-stats__change %1$s"><span aria-hidden="true">%2$s</span> %3$s</span>',
			$change > 0 ? 'is-up' : 'is-down',
			$change > 0 ? '▲' : '▼',
			esc_html( ( $change > 0 ? '+' : '−' ) . number_format_i18n( abs( $change ) ) . '%' )
		);
	}

	/**
	 * The plays chart.
	 *
	 * @param array $series From PLP_Stats::series().
	 * @param int   $period Period.
	 */
	private static function render_trend( array $series, $period ) {
		$points = $series['points'];
		$max    = 0;
		$total  = 0;

		foreach ( $points as $point ) {
			$max    = max( $max, (int) $point['plays'] );
			$total += (int) $point['plays'];
		}

		switch ( $series['unit'] ) {
			case 'month':
				$title = __( 'Lejátszások havonta', 'pl-player' );
				break;
			case 'week':
				$title = __( 'Lejátszások hetente, az elmúlt évben', 'pl-player' );
				break;
			default:
				/* translators: %d: number of days. */
				$title = sprintf( __( 'Lejátszások az elmúlt %d napban', 'pl-player' ), (int) $period );
		}

		$dense = count( $points ) > 60 ? ' plp-trend__bars--dense' : '';
		?>
		<div class="plp-trend">
			<p class="plp-trend__title">
				<span><?php echo esc_html( $title ); ?></span>
				<?php if ( $max ) : ?>
					<span class="plp-trend__peak">
						<?php
						printf(
							/* translators: %s: highest value in the chart. */
							esc_html__( 'csúcs: %s', 'pl-player' ),
							esc_html( number_format_i18n( $max ) )
						);
						?>
					</span>
				<?php endif; ?>
			</p>

			<?php if ( ! $max ) : ?>
				<p class="plp-trend__empty"><?php esc_html_e( 'Ebben az időszakban nem volt lejátszás.', 'pl-player' ); ?></p>
			<?php else : ?>
				<div class="plp-trend__bars<?php echo esc_attr( $dense ); ?>">
					<?php
					foreach ( $points as $point ) {
						$value = (int) $point['plays'];
						$share = $value ? max( 3, (int) round( ( $value / $max ) * 100 ) ) : 0;

						printf(
							'<span class="plp-trend__bar" style="height:%1$d%%" title="%2$s"></span>',
							(int) $share,
							esc_attr(
								sprintf(
									/* translators: 1: date or date range, 2: play count. */
									__( '%1$s — %2$s lejátszás', 'pl-player' ),
									$point['label'],
									number_format_i18n( $value )
								)
							)
						);
					}
					?>
				</div>

				<p class="plp-trend__scale">
					<span><?php echo esc_html( $points[0]['from'] ); ?></span>
					<span>
						<?php
						printf(
							/* translators: %s: total plays in the chart. */
							esc_html__( 'összesen %s', 'pl-player' ),
							esc_html( number_format_i18n( $total ) )
						);
						?>
					</span>
					<span><?php echo esc_html( $points[ count( $points ) - 1 ]['from'] ); ?></span>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One top list with its pager.
	 *
	 * @param string $title  Heading.
	 * @param string $metric `plays` or `likes`.
	 * @param array  $view   View state.
	 */
	private static function render_ranking( $title, $metric, array $view ) {
		$size  = min( $view['max'], PLP_Stats::ranking_size( $metric, $view['period'] ) );
		$pages = max( 1, (int) ceil( $size / $view['limit'] ) );
		$page  = max( 1, min( $pages, (int) $view['pages'][ $metric ] ) );
		$skip  = ( $page - 1 ) * $view['limit'];
		$take  = min( $view['limit'], max( 0, $size - $skip ) );
		$rows  = $take ? PLP_Stats::ranking( $metric, $view['period'], $take, $skip ) : array();

		echo '<div class="plp-stats__block">';
		printf( '<h3 class="plp-stats__title">%s</h3>', esc_html( $title ) );

		if ( ! $rows ) {
			printf( '<p class="plp-empty">%s</p>', esc_html__( 'Ebben az időszakban még nincs adat.', 'pl-player' ) );
			echo '</div>';
			return;
		}

		// The counter carries on across pages: page two starts at 11.
		printf( '<ol class="plp-stats__list" style="counter-reset:plp-stat %d">', (int) $skip );

		foreach ( $rows as $row ) {
			$track = PLP_Source::track_data( $row['id'] );

			if ( ! $track ) {
				continue;
			}

			self::render_row(
				$track,
				array(
					array( 'likes' === $metric ? 'heart' : 'headphones', (int) $row['value'] ),
				)
			);
		}

		echo '</ol>';

		if ( $pages > 1 ) {
			self::render_pager( $metric, $page, $pages, $view );
		}

		echo '</div>';
	}

	/**
	 * Page links under a top list.
	 *
	 * @param string $metric `plays` or `likes`.
	 * @param int    $page   Current page.
	 * @param int    $pages  Number of pages.
	 * @param array  $view   View state.
	 */
	private static function render_pager( $metric, $page, $pages, array $view ) {
		echo '<nav class="plp-stats__pager" aria-label="' . esc_attr__( 'Lapozás', 'pl-player' ) . '">';

		for ( $i = 1; $i <= $pages; $i++ ) {
			$from  = ( ( $i - 1 ) * $view['limit'] ) + 1;
			$label = sprintf(
				/* translators: 1: first place on the page, 2: last place. */
				__( '%1$d–%2$d. hely', 'pl-player' ),
				$from,
				min( $view['max'], $i * $view['limit'] )
			);

			if ( $i === $page ) {
				printf(
					'<span class="plp-stats__page is-active" aria-current="page" title="%1$s">%2$d</span>',
					esc_attr( $label ),
					(int) $i
				);
				continue;
			}

			printf(
				'<a class="plp-stats__page" href="%1$s" rel="nofollow" data-plp-stats-nav title="%2$s">%3$d</a>',
				esc_url( self::url( $view, array( $metric => $i ) ) ),
				esc_attr( $label ),
				(int) $i
			);
		}

		echo '</nav>';
	}

	/**
	 * One track row.
	 *
	 * @param array  $track  Track payload.
	 * @param array  $values List of [icon, number] pairs.
	 * @param string $sub    Optional line under the title instead of the artist.
	 */
	private static function render_row( array $track, array $values, $sub = '' ) {
		$sub = '' !== $sub ? $sub : (string) $track['artist'];
		?>
		<li class="plp-stats__row">
			<span class="plp-stats__cover" style="--plp-hue:<?php echo esc_attr( (string) $track['hue'] ); ?>">
				<?php if ( $track['cover'] ) : ?>
					<img src="<?php echo esc_url( $track['cover'] ); ?>" alt="" loading="lazy" decoding="async" />
				<?php else : ?>
					<span aria-hidden="true"><?php echo esc_html( $track['initial'] ); ?></span>
				<?php endif; ?>
			</span>

			<span class="plp-stats__meta">
				<a class="plp-stats__name" href="<?php echo esc_url( $track['permalink'] ); ?>">
					<?php echo esc_html( $track['title'] ); ?>
				</a>
				<?php if ( '' !== $sub ) : ?>
					<span class="plp-stats__artist"><?php echo esc_html( $sub ); ?></span>
				<?php endif; ?>
			</span>

			<span class="plp-stats__values">
				<?php foreach ( $values as $value ) : ?>
					<span class="plp-stats__value">
						<span class="plp-icon plp-icon--<?php echo esc_attr( $value[0] ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( number_format_i18n( (int) $value[1] ) ); ?>
					</span>
				<?php endforeach; ?>
			</span>
		</li>
		<?php
	}

	/**
	 * Plays by genre.
	 *
	 * @param array $rows   From PLP_Stats::category_period().
	 * @param int   $period Period.
	 */
	private static function render_genres( array $rows, $period ) {
		echo '<div class="plp-stats__block">';
		printf( '<h3 class="plp-stats__title">%s</h3>', esc_html__( 'Műfajok', 'pl-player' ) );

		if ( ! $rows ) {
			printf( '<p class="plp-empty">%s</p>', esc_html__( 'Ebben az időszakban még nincs adat.', 'pl-player' ) );
			echo '</div>';
			return;
		}

		$max = max( wp_list_pluck( $rows, 'plays' ) );

		echo '<ul class="plp-stats__genres">';

		foreach ( $rows as $row ) {
			$share = $max ? max( 2, (int) round( ( $row['plays'] / $max ) * 100 ) ) : 0;
			?>
			<li class="plp-stats__genre">
				<span class="plp-stats__genre-name">
					<?php echo esc_html( $row['name'] ); ?>
					<small>
						<?php
						printf(
							/* translators: %s: number of tracks. */
							esc_html( _n( '%s szám', '%s szám', (int) $row['tracks'], 'pl-player' ) ),
							esc_html( number_format_i18n( (int) $row['tracks'] ) )
						);
						?>
					</small>
				</span>
				<span class="plp-stats__genre-bar" aria-hidden="true"><span style="width:<?php echo (int) $share; ?>%"></span></span>
				<span class="plp-stats__value">
					<span class="plp-icon plp-icon--headphones" aria-hidden="true"></span>
					<?php echo esc_html( number_format_i18n( (int) $row['plays'] ) ); ?>
				</span>
			</li>
			<?php
		}

		echo '</ul>';

		if ( ! $period ) {
			printf(
				'<p class="plp-stats__note">%s</p>',
				esc_html__( 'Egy szám több műfajban is szerepelhet, ilyenkor mindegyikben számít.', 'pl-player' )
			);
		}

		echo '</div>';
	}

	/**
	 * The newest mixes and how they are doing since they came out.
	 *
	 * @param array $rows From PLP_Stats::recent().
	 */
	private static function render_recent( array $rows ) {
		echo '<div class="plp-stats__block">';
		printf( '<h3 class="plp-stats__title">%s</h3>', esc_html__( 'Legfrissebb mixek', 'pl-player' ) );

		if ( ! $rows ) {
			printf( '<p class="plp-empty">%s</p>', esc_html__( 'Még nincs adat.', 'pl-player' ) );
			echo '</div>';
			return;
		}

		echo '<ol class="plp-stats__list plp-stats__list--plain">';

		foreach ( $rows as $row ) {
			$track = PLP_Source::track_data( $row['id'] );

			if ( ! $track ) {
				continue;
			}

			$age = 1 === $row['days']
				? __( 'ma', 'pl-player' )
				/* translators: %s: number of days. */
				: sprintf( _n( '%s napja', '%s napja', $row['days'], 'pl-player' ), number_format_i18n( $row['days'] ) );

			self::render_row(
				$track,
				array(
					array( 'headphones', $row['plays'] ),
					array( 'heart', $row['likes'] ),
				),
				wp_date( get_option( 'date_format' ), $row['date'] ) . ' · ' . $age
			);
		}

		echo '</ol>';
		printf(
			'<p class="plp-stats__note">%s</p>',
			esc_html__( 'A megjelenés óta, az időszaktól függetlenül.', 'pl-player' )
		);
		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * URL of this page in another state of the block.
	 *
	 * A new period starts both lists from their first page; the default period and
	 * the first page are left out, so the plain address stays the canonical one.
	 *
	 * @param array $view   Current view state.
	 * @param array $change Keys: period, plays, likes.
	 * @return string
	 */
	private static function url( array $view, array $change ) {
		$period = array_key_exists( 'period', $change ) ? (int) $change['period'] : $view['period'];
		$pages  = array_key_exists( 'period', $change ) ? array(
			'plays' => 1,
			'likes' => 1,
		) : $view['pages'];

		foreach ( array( 'plays', 'likes' ) as $metric ) {
			if ( isset( $change[ $metric ] ) ) {
				$pages[ $metric ] = (int) $change[ $metric ];
			}
		}

		$url = remove_query_arg( array( self::ARG_PERIOD, self::ARG_PLAYS, self::ARG_LIKES ) );
		$add = array();

		if ( $period !== $view['default'] ) {
			$add[ self::ARG_PERIOD ] = 0 === $period ? 'all' : $period;
		}

		if ( $pages['plays'] > 1 ) {
			$add[ self::ARG_PLAYS ] = $pages['plays'];
		}

		if ( $pages['likes'] > 1 ) {
			$add[ self::ARG_LIKES ] = $pages['likes'];
		}

		if ( $add ) {
			$url = add_query_arg( $add, $url );
		}

		return $url . '#' . $view['anchor'];
	}

	/**
	 * Whether a shortcode attribute says yes.
	 *
	 * @param mixed $value Attribute value.
	 * @return bool
	 */
	private static function is_yes( $value ) {
		return in_array( strtolower( (string) $value ), array( 'yes', '1', 'true', 'on' ), true );
	}
}
