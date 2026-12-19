<?php
/**
 * The statistics report screen.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the report and serves the CSV export.
 */
class PLP_Stats_Page {

	const SLUG = 'plp-stats';

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hooks the page.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_plp_export_stats', array( __CLASS__, 'export_csv' ) );
	}

	/**
	 * Adds the submenu entry.
	 */
	public static function add_page() {
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . PLP_Post_Types::TRACK,
			__( 'Statisztika', 'pl-player' ),
			__( 'Statisztika', 'pl-player' ),
			'edit_others_posts',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Loads the report stylesheet.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function enqueue( $hook ) {
		if ( ! self::$hook || $hook !== self::$hook ) {
			return;
		}

		wp_enqueue_style(
			'plp-stats',
			PLP_URL . 'admin/assets/css/stats.css',
			array(),
			PLP_VERSION
		);
	}

	/**
	 * The period currently selected, in days. Zero means all time.
	 *
	 * @return int
	 */
	private static function period() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['period'] ) ) {
			return PLP_Stats::sanitize_period( sanitize_text_field( wp_unslash( $_GET['period'] ) ) );
		}

		// Older links used `days`.
		if ( isset( $_GET['days'] ) ) {
			return PLP_Stats::sanitize_period( absint( $_GET['days'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification

		return 30;
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Renders the report.
	 */
	public static function render() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Nincs jogosultságod a statisztika megtekintéséhez.', 'pl-player' ) );
		}

		$days    = self::period();
		$summary = PLP_Stats::summary( $days );
		$label   = PLP_Stats::period_label( $days );
		?>
		<div class="wrap plp-report">
			<h1><?php esc_html_e( 'Lejátszó statisztika', 'pl-player' ); ?></h1>

			<p class="plp-report__periods">
				<?php
				foreach ( PLP_Stats::PERIODS as $option ) {
					printf(
						'<a class="button %1$s" href="%2$s">%3$s</a> ',
						$option === $days ? 'button-primary' : '',
						esc_url( self::page_url( array( 'period' => 0 === $option ? 'all' : $option ) ) ),
						esc_html( PLP_Stats::period_label( $option ) )
					);
				}
				?>
			</p>

			<?php self::render_cards( $summary, $days ); ?>

			<h2><?php esc_html_e( 'Lejátszások', 'pl-player' ); ?></h2>
			<?php self::render_chart( PLP_Stats::series( $days ) ); ?>

			<h2><?php esc_html_e( 'Mikor hallgatják', 'pl-player' ); ?></h2>
			<?php self::render_rhythm( PLP_Stats::rhythm( $days ) ); ?>

			<h2><?php esc_html_e( 'Végighallgatás: meddig jutnak el a hallgatók', 'pl-player' ); ?></h2>
			<?php self::render_depth( PLP_Stats::depth( $days, 15 ) ); ?>

			<div class="plp-report__columns">
				<?php
				self::render_top_table(
					/* translators: %s: period, e.g. "30 nap". */
					sprintf( __( 'Legtöbbet hallgatott (%s)', 'pl-player' ), $label ),
					PLP_Stats::ranking( 'plays', $days, 20 ),
					__( 'lejátszás', 'pl-player' )
				);

				self::render_top_table(
					/* translators: %s: period, e.g. "30 nap". */
					sprintf( __( 'Legkedveltebb (%s)', 'pl-player' ), $label ),
					PLP_Stats::ranking( 'likes', $days, 20 ),
					__( 'kedvelés', 'pl-player' )
				);
				?>
			</div>

			<h2><?php esc_html_e( 'Műfajok', 'pl-player' ); ?></h2>
			<?php self::render_categories( $days ); ?>

			<h2><?php esc_html_e( 'Legfrissebb mixek', 'pl-player' ); ?></h2>
			<?php self::render_recent( PLP_Stats::recent( 10 ) ); ?>

			<h2><?php esc_html_e( 'Export', 'pl-player' ); ?></h2>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::export_url() ); ?>">
					<?php esc_html_e( 'Letöltés CSV-ben', 'pl-player' ); ?>
				</a>
			</p>
			<p class="description">
				<?php esc_html_e( 'Minden lejátszható szám egy sorban: cím, előadó, hossz, kategóriák, lejátszás- és kedvelésszám. Excelben és Google Táblázatokban is megnyitható.', 'pl-player' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders the summary cards.
	 *
	 * @param array $summary From PLP_Stats::summary().
	 * @param int   $days    Period.
	 */
	private static function render_cards( array $summary, $days ) {
		$current = $summary['current'];
		$none    = '—';

		$cards = array(
			'plays'     => array( __( 'Lejátszás', 'pl-player' ), number_format_i18n( $current['plays'] ) ),
			'listeners' => array( __( 'Egyedi hallgató', 'pl-player' ), number_format_i18n( $current['listeners'] ) ),
			'tracks'    => array( __( 'Lejátszott szám', 'pl-player' ), number_format_i18n( $current['tracks'] ) ),
			'likes'     => array( __( 'Kedvelés', 'pl-player' ), number_format_i18n( $current['likes'] ) ),
			// Not a count but a duration, so it gets the readable form rather than a
			// raw number of seconds nobody can picture.
			'average'   => array(
				__( 'Átlagos hallgatás / lejátszás', 'pl-player' ),
				null === $current['average'] ? $none : plp_format_duration( $current['average'] ),
			),
			'completes' => array(
				__( 'Végighallgatás', 'pl-player' ),
				( null === $current['complete'] && ! $current['completes'] ) ? $none : number_format_i18n( $current['completes'] ),
				null === $current['complete']
					? ''
					/* translators: %s: percentage. */
					: sprintf( __( 'a mért lejátszások %s%%-a', 'pl-player' ), number_format_i18n( $current['complete'], 1 ) ),
			),
			'listened'  => array(
				__( 'Hallgatott idő', 'pl-player' ),
				$current['listened'] ? plp_format_listening_time( $current['listened'] ) : $none,
				'',
				true,
			),
		);

		echo '<div class="plp-cards">';

		foreach ( $cards as $key => $card ) {
			echo '<div class="plp-card">';
			printf( '<span class="plp-card__label">%s</span>', esc_html( $card[0] ) );
			printf(
				'<span class="plp-card__value%1$s">%2$s</span>',
				empty( $card[3] ) ? '' : ' plp-card__value--text',
				esc_html( (string) $card[1] )
			);

			if ( ! empty( $card[2] ) ) {
				printf( '<span class="plp-card__sub">%s</span>', esc_html( $card[2] ) );
			}

			PLP_Stats_View::render_change( $summary, $key );
			echo '</div>';
		}

		echo '</div>';

		$notes = array();

		if ( $days ) {
			$notes[] = sprintf(
				/* translators: %s: period, e.g. "30 nap". */
				__( 'A százalék az előző %s adataihoz képest.', 'pl-player' ),
				365 === $days ? __( 'év', 'pl-player' ) : PLP_Stats::period_label( $days )
			);
		}

		$notes[] = __( 'Egyedi hallgató: bejelentkezve a fiók, vendégként a böngésző sütije alapján (egy vendég két eszközön kettőnek számít).', 'pl-player' );

		if ( '' === $summary['since'] ) {
			$notes[] = __( 'Az időszakra bontott hallgatási idő és a végighallgatás mérése az 1.20-as verzióval indult; adat a következő lejátszásoktól lesz.', 'pl-player' );
		} elseif ( $days ) {
			$notes[] = sprintf(
				/* translators: %s: date. */
				__( 'Átlagos hallgatás és végighallgatás: mérve %s óta, csak az azóta számolt lejátszásokra osztva.', 'pl-player' ),
				wp_date( get_option( 'date_format' ), strtotime( $summary['since'] . ' UTC' ) )
			);
		} else {
			$notes[] = __( 'Minden időkre az átlagos hallgatás az összesített számlálókból jön, így a mérés kezdete előtti hallgatást is tartalmazza.', 'pl-player' );
		}

		printf( '<p class="description plp-report__notes">%s</p>', esc_html( implode( ' ', $notes ) ) );
	}

	/**
	 * Draws the plays chart.
	 *
	 * Hand-drawn SVG rather than a charting library: it is one bar per day, week or
	 * month, and pulling in a script for that would cost more than it is worth.
	 *
	 * @param array $series From PLP_Stats::series().
	 */
	private static function render_chart( array $series ) {
		$points = $series['points'];
		$count  = count( $points );

		$max = 0;
		foreach ( $points as $point ) {
			$max = max( $max, (int) $point['plays'] );
		}

		if ( ! $max ) {
			printf(
				'<p class="plp-report__empty">%s</p>',
				esc_html__( 'Ebben az időszakban még nem volt lejátszás. A számok akkor jelennek meg, amikor a látogatók elérik a beállított minimum hallgatási időt.', 'pl-player' )
			);
			return;
		}

		$units = array(
			'day'   => __( 'naponta', 'pl-player' ),
			'week'  => __( 'hetente', 'pl-player' ),
			'month' => __( 'havonta', 'pl-player' ),
		);

		$width  = 720;
		$height = 200;
		$pad    = 24;
		$plot   = $height - $pad;
		$step   = $width / $count;
		$bar    = max( 1, min( 22, $step - 2 ) );
		?>
		<div class="plp-chart">
			<svg viewBox="0 0 <?php echo esc_attr( (string) $width ); ?> <?php echo esc_attr( (string) $height ); ?>"
				preserveAspectRatio="none" role="img"
				aria-label="<?php esc_attr_e( 'Lejátszások grafikonja', 'pl-player' ); ?>">

				<line x1="0" y1="<?php echo esc_attr( (string) $plot ); ?>" x2="<?php echo esc_attr( (string) $width ); ?>"
					y2="<?php echo esc_attr( (string) $plot ); ?>" class="plp-chart__axis" />

				<?php
				foreach ( $points as $index => $point ) {
					$value = (int) $point['plays'];
					$h     = $value ? max( 2, (int) round( ( $value / $max ) * ( $plot - 6 ) ) ) : 0;
					$x     = ( $index * $step ) + ( ( $step - $bar ) / 2 );

					if ( ! $h ) {
						continue;
					}

					printf(
						'<rect x="%1$s" y="%2$s" width="%3$s" height="%4$s" rx="2" class="plp-chart__bar"><title>%5$s</title></rect>',
						esc_attr( (string) round( $x, 2 ) ),
						esc_attr( (string) ( $plot - $h ) ),
						esc_attr( (string) round( $bar, 2 ) ),
						esc_attr( (string) $h ),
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
			</svg>

			<div class="plp-chart__labels">
				<span><?php echo esc_html( $points[0]['from'] ); ?></span>
				<span class="plp-chart__peak">
					<?php
					printf(
						/* translators: 1: day, week or month, 2: highest value. */
						esc_html__( '%1$s · csúcs: %2$s', 'pl-player' ),
						esc_html( $units[ $series['unit'] ] ),
						esc_html( number_format_i18n( $max ) )
					);
					?>
				</span>
				<span><?php echo esc_html( $points[ $count - 1 ]['from'] ); ?></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Weekday by hour heat map, with the two totals beside it.
	 *
	 * @param array $rhythm From PLP_Stats::rhythm().
	 */
	private static function render_rhythm( array $rhythm ) {
		if ( ! $rhythm['total'] ) {
			printf( '<p class="plp-report__empty">%s</p>', esc_html__( 'Ebben az időszakban még nem volt lejátszás.', 'pl-player' ) );
			return;
		}

		$days = array(
			1 => __( 'hétfő', 'pl-player' ),
			2 => __( 'kedd', 'pl-player' ),
			3 => __( 'szerda', 'pl-player' ),
			4 => __( 'csütörtök', 'pl-player' ),
			5 => __( 'péntek', 'pl-player' ),
			6 => __( 'szombat', 'pl-player' ),
			7 => __( 'vasárnap', 'pl-player' ),
		);

		$busy_hour = (int) array_search( max( $rhythm['hours'] ), $rhythm['hours'], true );
		$busy_day  = (int) array_search( max( $rhythm['weekdays'] ), $rhythm['weekdays'], true );

		printf(
			'<p class="plp-report__lead">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: hour from, 2: hour to, 3: weekday. */
					__( 'A legtöbben %1$d és %2$d óra között hallgatnak, a hét legforgalmasabb napja a %3$s.', 'pl-player' ),
					$busy_hour,
					( $busy_hour + 1 ) % 24,
					$days[ $busy_day ]
				)
			)
		);

		$max_day = max( $rhythm['weekdays'] );
		?>
		<div class="plp-heat-wrap">
			<table class="plp-heat">
				<thead>
					<tr>
						<th></th>
						<?php for ( $h = 0; $h < 24; $h++ ) : ?>
							<th scope="col"><?php echo 0 === $h % 3 ? esc_html( (string) $h ) : ''; ?></th>
						<?php endfor; ?>
						<th scope="col" class="plp-heat__sum"><?php esc_html_e( 'Összesen', 'pl-player' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $days as $day => $name ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $name ); ?></th>
							<?php
							for ( $h = 0; $h < 24; $h++ ) {
								$value = (int) $rhythm['grid'][ $day ][ $h ];
								$alpha = $rhythm['max'] ? round( 0.08 + ( ( $value / $rhythm['max'] ) * 0.92 ), 2 ) : 0;

								printf(
									'<td style="%1$s" title="%2$s">%3$s</td>',
									$value ? esc_attr( '--plp-heat:' . $alpha ) : '',
									esc_attr(
										sprintf(
											/* translators: 1: weekday, 2: hour, 3: next hour, 4: plays. */
											__( '%1$s %2$d–%3$d óra: %4$s lejátszás', 'pl-player' ),
											$name,
											$h,
											$h + 1,
											number_format_i18n( $value )
										)
									),
									$value ? esc_html( number_format_i18n( $value ) ) : ''
								);
							}
							?>
							<td class="plp-heat__sum">
								<span class="plp-report__bar" style="width:<?php echo (int) ( $max_day ? max( 2, round( ( $rhythm['weekdays'][ $day ] / $max_day ) * 100 ) ) : 0 ); ?>%"></span>
								<?php echo esc_html( number_format_i18n( $rhythm['weekdays'][ $day ] ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<th scope="row"><?php esc_html_e( 'Óránként', 'pl-player' ); ?></th>
						<?php
						$max_hour = max( $rhythm['hours'] );

						for ( $h = 0; $h < 24; $h++ ) {
							$share = $max_hour ? (int) round( ( $rhythm['hours'][ $h ] / $max_hour ) * 100 ) : 0;

							printf(
								'<td title="%1$s"><span class="plp-heat__col" style="height:%2$d%%"></span></td>',
								esc_attr(
									sprintf(
										/* translators: 1: hour, 2: next hour, 3: plays. */
										__( '%1$d–%2$d óra: %3$s lejátszás', 'pl-player' ),
										$h,
										$h + 1,
										number_format_i18n( $rhythm['hours'][ $h ] )
									)
								),
								(int) $share
							);
						}
						?>
						<td class="plp-heat__sum"><?php echo esc_html( number_format_i18n( $rhythm['total'] ) ); ?></td>
					</tr>
				</tfoot>
			</table>
		</div>
		<p class="description"><?php esc_html_e( 'Az oldal időzónája szerint. Minden cella egy óra a hét egy napján; minél sötétebb, annál több lejátszás.', 'pl-player' ); ?></p>
		<?php
	}

	/**
	 * How deep listeners get into the most played tracks.
	 *
	 * @param array $rows From PLP_Stats::depth().
	 */
	private static function render_depth( array $rows ) {
		if ( ! $rows ) {
			printf( '<p class="plp-report__empty">%s</p>', esc_html__( 'Ebben az időszakban még nem volt lejátszás.', 'pl-player' ) );
			return;
		}

		echo '<table class="wp-list-table widefat striped plp-report__table plp-depth-table"><thead><tr>';
		printf( '<th class="plp-report__rank">#</th><th class="plp-depth-table__name">%s</th>', esc_html__( 'Szám', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Lejátszás (időszak)', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Hossz', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Átl. meghallgatva', 'pl-player' ) );
		printf( '<th>%s</th>', esc_html__( 'Görbe', 'pl-player' ) );
		printf( '<th>%s</th>', esc_html__( 'Fele kiszáll', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Végig', 'pl-player' ) );
		echo '</tr></thead><tbody>';

		$position = 0;

		foreach ( $rows as $row ) {
			++$position;

			$edit = get_edit_post_link( $row['id'] );
			$name = get_the_title( $row['id'] );

			if ( null === $row['half'] ) {
				$half = array_sum( $row['curve'] ) ? __( 'többség végig marad', 'pl-player' ) : '—';
			} else {
				$percent = $row['half'] * ( 100 / PLP_Stats::BUCKETS );
				$half    = $row['duration']
					/* translators: 1: percent of the track, 2: time position. */
					? sprintf( __( '%1$d%%-nál (%2$s)', 'pl-player' ), $percent, plp_format_duration( (int) round( $row['duration'] * $percent / 100 ) ) )
					/* translators: %d: percent of the track. */
					: sprintf( __( '%d%%-nál', 'pl-player' ), $percent );
			}

			echo '<tr>';
			printf( '<td class="plp-report__rank">%d</td>', (int) $position );
			printf(
				'<td>%s</td>',
				$edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) // phpcs:ignore WordPress.Security.EscapeOutput
			);
			printf( '<td class="num">%s</td>', esc_html( number_format_i18n( $row['period'] ) ) );
			printf( '<td class="num">%s</td>', esc_html( $row['duration'] ? plp_format_duration( $row['duration'] ) : '—' ) );
			printf(
				'<td class="num">%1$s%2$s</td>',
				esc_html( $row['average'] ? plp_format_duration( $row['average'] ) : '—' ),
				null === $row['share'] ? '' : ' <span class="plp-report__share">' . esc_html( $row['share'] . '%' ) . '</span>'
			);
			echo '<td>';
			self::render_curve( $row['curve'], $row['half'] );
			echo '</td>';
			printf( '<td>%s</td>', esc_html( $half ) );
			printf( '<td class="num">%s</td>', esc_html( number_format_i18n( $row['completes'] ) ) );
			echo '</tr>';
		}

		echo '</tbody></table>';
		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Az időszak 15 legtöbbet hallgatott száma. Az átlag és a görbe minden eddigi hallgatásból készül: a szám 20 szeletéből melyiket hányszor hallgatták meg. A görbe magassága az eleje hallgatóihoz mért arány; a halványabb oszlopoknál már a hallgatók kevesebb mint fele van jelen. A „Végig” oszlop az időszakban a szám végéig eljutott lejátszásokat számolja (1.20 óta mérve).', 'pl-player' )
		);
	}

	/**
	 * A small retention curve.
	 *
	 * @param int[]    $curve Retention curve.
	 * @param int|null $half  Where half the listeners have gone.
	 */
	private static function render_curve( array $curve, $half ) {
		$max = max( $curve );

		if ( ! $max ) {
			echo '—';
			return;
		}

		$count = count( $curve );
		$width = 5;

		printf(
			'<svg class="plp-curve" viewBox="0 0 %1$d 24" width="%2$d" height="24" role="img" aria-label="%3$s">',
			(int) ( $count * $width ),
			(int) ( $count * $width ),
			esc_attr__( 'Hallgatási görbe', 'pl-player' )
		);

		foreach ( $curve as $index => $value ) {
			$h = $value ? max( 1, (int) round( ( $value / $max ) * 24 ) ) : 0;

			if ( ! $h ) {
				continue;
			}

			printf(
				'<rect x="%1$d" y="%2$d" width="%3$d" height="%4$d" class="%5$s"><title>%6$s</title></rect>',
				(int) ( $index * $width ),
				(int) ( 24 - $h ),
				(int) ( $width - 1 ),
				(int) $h,
				( null !== $half && $index >= $half ) ? 'plp-curve__bar is-faded' : 'plp-curve__bar',
				esc_html(
					sprintf(
						/* translators: 1: start percent, 2: end percent, 3: listens. */
						__( '%1$d–%2$d%%: %3$s hallgatás', 'pl-player' ),
						$index * 5,
						( $index + 1 ) * 5,
						number_format_i18n( $value )
					)
				)
			);
		}

		echo '</svg>';
	}

	/**
	 * Renders a top list.
	 *
	 * @param string $title Optional heading.
	 * @param array  $rows  Rows from PLP_Stats::ranking().
	 * @param string $unit  Word for the value column.
	 */
	private static function render_top_table( $title, array $rows, $unit ) {
		echo '<div class="plp-report__block">';

		if ( $title ) {
			printf( '<h3>%s</h3>', esc_html( $title ) );
		}

		if ( ! $rows ) {
			printf( '<p class="plp-report__empty">%s</p>', esc_html__( 'Ebben az időszakban még nincs adat.', 'pl-player' ) );
			echo '</div>';
			return;
		}

		echo '<table class="wp-list-table widefat striped plp-report__table"><tbody>';

		$position = 0;

		foreach ( $rows as $row ) {
			$position++;
			$title_text = get_the_title( $row['id'] );
			$edit_link  = get_edit_post_link( $row['id'] );

			printf(
				'<tr><td class="plp-report__rank">%1$d</td><td>%2$s</td><td class="plp-report__value">%3$s <span>%4$s</span></td></tr>',
				(int) $position,
				$edit_link
					? '<a href="' . esc_url( $edit_link ) . '">' . esc_html( $title_text ) . '</a>'
					: esc_html( $title_text ),
				esc_html( number_format_i18n( (int) $row['value'] ) ),
				esc_html( $unit )
			);
		}

		echo '</tbody></table></div>';
	}

	/**
	 * Renders the genre breakdown.
	 *
	 * @param int $days Period.
	 */
	private static function render_categories( $days ) {
		$rows = PLP_Stats::category_period( $days, 25 );

		if ( ! $rows ) {
			printf( '<p class="plp-report__empty">%s</p>', esc_html__( 'Ebben az időszakban még nincs adat.', 'pl-player' ) );
			return;
		}

		$max = 0;
		foreach ( $rows as $row ) {
			$max = max( $max, $row['plays'] );
		}

		echo '<table class="wp-list-table widefat striped plp-report__table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Műfaj', 'pl-player' ) );
		printf( '<th>%s</th>', esc_html__( 'Számok', 'pl-player' ) );
		printf( '<th>%s</th>', esc_html__( 'Lejátszás', 'pl-player' ) );
		printf( '<th></th>' );
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$share = $max ? max( 1, (int) round( ( $row['plays'] / $max ) * 100 ) ) : 0;

			echo '<tr>';
			printf( '<td>%s</td>', esc_html( $row['name'] ) );
			printf( '<td>%s</td>', esc_html( number_format_i18n( $row['tracks'] ) ) );
			printf( '<td>%s</td>', esc_html( number_format_i18n( $row['plays'] ) ) );
			printf(
				'<td class="plp-report__bar-cell"><span class="plp-report__bar" style="width:%d%%"></span></td>',
				(int) $share
			);
			echo '</tr>';
		}

		echo '</tbody></table>';

		$settings_url = add_query_arg(
			array(
				'post_type' => PLP_Post_Types::TRACK,
				'page'      => 'plp-settings',
			),
			admin_url( 'edit.php' )
		);

		printf(
			'<p class="description">%1$s <a href="%2$s">%3$s</a></p>',
			esc_html(
				$days
					? __( 'Az időszak lejátszásai műfajonként. A „Számok” oszlop azt mutatja, hány különböző szám szólt az adott műfajból. Egy szám több műfajban is számít; az azonos nevű kategóriák egy sorban vannak.', 'pl-player' )
					: __( 'Minden idők, az összesített számlálókból. Egy szám több műfajban is számít; az azonos nevű kategóriák egy sorban vannak.', 'pl-player' )
			),
			esc_url( $settings_url ),
			esc_html__( 'Gyűjtőkategóriák kihagyása a Beállításokban.', 'pl-player' )
		);
	}

	/**
	 * The newest tracks and how they are doing since they came out.
	 *
	 * @param array $rows From PLP_Stats::recent().
	 */
	private static function render_recent( array $rows ) {
		if ( ! $rows ) {
			printf( '<p class="plp-report__empty">%s</p>', esc_html__( 'Még nincs adat.', 'pl-player' ) );
			return;
		}

		echo '<table class="wp-list-table widefat striped plp-report__table"><thead><tr>';
		printf( '<th>%s</th>', esc_html__( 'Szám', 'pl-player' ) );
		printf( '<th>%s</th>', esc_html__( 'Megjelent', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Lejátszás', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Naponta', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Kedvelés', 'pl-player' ) );
		printf( '<th class="num">%s</th>', esc_html__( 'Átlagosan meghallgatva', 'pl-player' ) );
		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$edit  = get_edit_post_link( $row['id'] );
			$name  = get_the_title( $row['id'] );
			$share = ( $row['duration'] && $row['average'] ) ? min( 100, (int) round( ( $row['average'] / $row['duration'] ) * 100 ) ) : null;

			echo '<tr>';
			printf(
				'<td>%s</td>',
				$edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) // phpcs:ignore WordPress.Security.EscapeOutput
			);
			printf(
				'<td>%1$s <span class="plp-report__muted">%2$s</span></td>',
				esc_html( wp_date( get_option( 'date_format' ), $row['date'] ) ),
				esc_html(
					sprintf(
						/* translators: %s: number of days. */
						_n( '(%s napja)', '(%s napja)', $row['days'], 'pl-player' ),
						number_format_i18n( $row['days'] )
					)
				)
			);
			printf( '<td class="num">%s</td>', esc_html( number_format_i18n( $row['plays'] ) ) );
			printf( '<td class="num">%s</td>', esc_html( number_format_i18n( $row['plays'] / max( 1, $row['days'] ), 1 ) ) );
			printf( '<td class="num">%s</td>', esc_html( number_format_i18n( $row['likes'] ) ) );
			printf(
				'<td class="num">%1$s%2$s</td>',
				esc_html( $row['average'] ? plp_format_duration( $row['average'] ) : '—' ),
				null === $share ? '' : ' <span class="plp-report__share">' . esc_html( $share . '%' ) . '</span>'
			);
			echo '</tr>';
		}

		echo '</tbody></table>';
		printf(
			'<p class="description">%s</p>',
			esc_html__( 'A megjelenés óta, a kiválasztott időszaktól függetlenül.', 'pl-player' )
		);
	}

	/* ---------------------------------------------------------------------
	 * URLs
	 * ------------------------------------------------------------------ */

	/**
	 * URL of this page with extra arguments.
	 *
	 * @param array $args Extra query arguments.
	 * @return string
	 */
	private static function page_url( array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => PLP_Post_Types::TRACK,
					'page'      => self::SLUG,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Nonce-protected export URL.
	 *
	 * @return string
	 */
	private static function export_url() {
		return wp_nonce_url(
			add_query_arg( 'action', 'plp_export_stats', admin_url( 'admin-post.php' ) ),
			'plp_export_stats'
		);
	}

	/* ---------------------------------------------------------------------
	 * CSV export
	 * ------------------------------------------------------------------ */

	/**
	 * Streams every playable track as CSV.
	 */
	public static function export_csv() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Nincs jogosultságod az exporthoz.', 'pl-player' ) );
		}

		check_admin_referer( 'plp_export_stats' );

		$filename = 'lejatszo-statisztika-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' );

		// Excel needs the byte order mark to read UTF-8 accents correctly.
		fwrite( $out, "\xEF\xBB\xBF" );

		fputcsv(
			$out,
			array(
				__( 'Azonosító', 'pl-player' ),
				__( 'Cím', 'pl-player' ),
				__( 'Előadó', 'pl-player' ),
				__( 'Album', 'pl-player' ),
				__( 'Hossz (mp)', 'pl-player' ),
				__( 'Tartalomtípus', 'pl-player' ),
				__( 'Kategóriák', 'pl-player' ),
				__( 'Lejátszás', 'pl-player' ),
				__( 'Kedvelés', 'pl-player' ),
				__( 'Hallgatott idő (mp)', 'pl-player' ),
				__( 'Közzétéve', 'pl-player' ),
			),
			';'
		);

		$paged = 1;

		// Paged rather than one big query: a few thousand tracks would otherwise load
		// every post object into memory at once.
		do {
			$query = new WP_Query(
				array(
					'post_type'              => PLP_Source::post_types(),
					'post_status'            => 'publish',
					'posts_per_page'         => 200,
					'paged'                  => $paged,
					'ignore_sticky_posts'    => true,
					'update_post_term_cache' => true,
				)
			);

			foreach ( $query->posts as $post ) {
				$categories = array();

				foreach ( PLP_Source::all_taxonomies() as $taxonomy ) {
					$terms = get_the_terms( $post, $taxonomy );

					if ( is_wp_error( $terms ) || ! $terms ) {
						continue;
					}

					foreach ( $terms as $term ) {
						$categories[] = $term->name;
					}
				}

				fputcsv(
					$out,
					array(
						$post->ID,
						get_the_title( $post ),
						(string) get_post_meta( $post->ID, '_pl_artist', true ),
						(string) get_post_meta( $post->ID, '_pl_album', true ),
						absint( get_post_meta( $post->ID, '_pl_duration', true ) ),
						$post->post_type,
						implode( ', ', $categories ),
						PLP_Stats::plays( $post->ID ),
						PLP_Stats::likes( $post->ID ),
						PLP_Stats::seconds( $post->ID ),
						get_the_date( 'Y-m-d', $post ),
					),
					';'
				);
			}

			$paged++;
		} while ( $paged <= (int) $query->max_num_pages );

		fclose( $out );
		exit;
	}
}
