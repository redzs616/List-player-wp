<?php
/**
 * Front end markup.
 *
 * @package PL_Player
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the player: category navigation, the track list and the sticky bar.
 *
 * The first page is rendered on the server so the list is visible immediately and
 * readable by search engines. Everything after that — filtering, sorting, paging —
 * is handled by the script through the REST routes.
 */
class PLP_Renderer {

	/**
	 * Whether the sticky bar has been queued for the footer.
	 *
	 * One bar per page, however many players are embedded.
	 *
	 * @var bool
	 */
	private static $bar_queued = false;

	/**
	 * Whether any player on this page asked for the page-wide ambient visualiser.
	 *
	 * The canvas used to go out with the bar unconditionally, so `equalizer="no"`
	 * still left it drawing across the page. Now it is printed only when a player
	 * wants it.
	 *
	 * @var bool
	 */
	private static $ambient_wanted = false;

	/**
	 * Hooks the footer bar.
	 */
	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'maybe_render_bar' ), 20 );
	}

	/* ---------------------------------------------------------------------
	 * Configuration
	 * ------------------------------------------------------------------ */

	/**
	 * Normalises shortcode attributes into a configuration array.
	 *
	 * @param array $atts Raw attributes.
	 * @return array
	 */
	public static function config( $atts ) {
		$atts = shortcode_atts(
			array(
				'category'  => '',
				'terms'     => '',
				'post_type' => '',
				'layout'    => 'list',
				'columns'   => 3,
				'limit'     => 20,
				'orderby'   => 'date',
				'order'     => 'desc',
				'nav'       => 'yes',
				'nav_limit' => 12,
				'nav_taxonomy' => '',
				'search'    => 'yes',
				'sort'      => 'yes',
				'accent'    => '',
				'theme'     => 'auto',
				'popup'     => 'yes',
				'playlist'  => '',
				'equalizer' => 'yes',
			),
			is_array( $atts ) ? $atts : array(),
			'playlist_player'
		);

		$terms = self::resolve_terms( (string) $atts['terms'], (string) $atts['category'] );

		$post_types = array();
		foreach ( array_map( 'sanitize_key', explode( ',', (string) $atts['post_type'] ) ) as $post_type ) {
			if ( $post_type ) {
				$post_types[] = $post_type;
			}
		}

		return array(
			'terms'      => $terms,
			'post_types' => $post_types,
			'layout'     => in_array( $atts['layout'], array( 'list', 'grid', 'hero' ), true ) ? $atts['layout'] : 'list',
			'columns'    => max( 1, min( 6, absint( $atts['columns'] ) ) ),
			'per_page'   => max( 1, min( 100, absint( $atts['limit'] ) ) ),
			'orderby'    => sanitize_key( (string) $atts['orderby'] ),
			'order'      => 'asc' === strtolower( (string) $atts['order'] ) ? 'asc' : 'desc',
			'show_nav'   => self::is_yes( $atts['nav'] ),
			// 0 means show every category at once.
			'nav_limit'  => max( 0, absint( $atts['nav_limit'] ) ),
			'nav_taxonomy' => sanitize_key( (string) $atts['nav_taxonomy'] ),
			'show_search' => self::is_yes( $atts['search'] ),
			'show_sort'  => self::is_yes( $atts['sort'] ),
			'accent'     => sanitize_hex_color( (string) $atts['accent'] ),
			'theme'      => in_array( $atts['theme'], array( 'auto', 'dark', 'light' ), true ) ? $atts['theme'] : 'auto',
			'show_popup' => self::is_yes( $atts['popup'] ),
			'playlist'   => PLP_Playlist::resolve( $atts['playlist'] ),
			// Kept apart from the resolved ID so that a named-but-missing playlist can
			// fail as "nothing to show" instead of silently widening to the whole library.
			'playlist_asked' => '' !== trim( (string) $atts['playlist'] ),
			// The reference as written, for handing on to the popup when it did not resolve.
			'playlist_ref'   => sanitize_title( (string) $atts['playlist'] ),
			// `always` overrides the visitor's reduced-motion preference. Worth having
			// as an explicit opt-in: an equalizer is the feature itself, not decorative
			// chrome, so some owners will want it regardless.
			// `always` overrides a reduced-motion preference; `hero` keeps the old
			// compact version inside the panel instead of the page-wide ambient one.
			'equalizer'  => self::equalizer_mode( (string) $atts['equalizer'] ),
		);
	}

	/**
	 * Accepts the usual ways of writing "yes".
	 *
	 * @param mixed $value Attribute value.
	 * @return bool
	 */
	private static function is_yes( $value ) {
		return in_array( strtolower( (string) $value ), array( 'yes', '1', 'true', 'on' ), true );
	}

	/**
	 * Normalises the `equalizer` attribute.
	 *
	 * `yes` and `always` both mean the page-wide ambient visualiser now; `always` adds
	 * that it should run even for a visitor who asked for reduced motion. `hero` asks
	 * for the older compact version inside the panel.
	 *
	 * @param string $value Raw attribute.
	 * @return string One of no, hero, yes, always.
	 */
	private static function equalizer_mode( $value ) {
		$value = strtolower( trim( $value ) );

		if ( 'hero' === $value ) {
			return $value;
		}

		if ( 'always' === $value ) {
			$mode = 'always';
		} else {
			$mode = self::is_yes( $value ) ? 'yes' : 'no';
		}

		// The site-wide switch in Settings turns the ambient version off everywhere,
		// including players that cannot say `equalizer="no"` themselves (the Divi
		// module has no such field). The compact in-panel `hero` version is left alone.
		if ( 'no' !== $mode && ! self::ambient_enabled() ) {
			return 'no';
		}

		return $mode;
	}

	/**
	 * Whether the page-wide ambient visualiser is allowed on this site at all.
	 *
	 * @return bool
	 */
	public static function ambient_enabled() {
		$settings = plp_get_settings();

		return ! empty( $settings['ambient'] );
	}

	/**
	 * Turns term ids or slugs from the shortcode into term ids.
	 *
	 * Slugs are friendlier to write by hand, so both are accepted.
	 *
	 * @param string $terms    Comma separated ids or slugs.
	 * @param string $category Comma separated ids or slugs.
	 * @return int[]
	 */
	private static function resolve_terms( $terms, $category ) {
		$raw        = array_filter( array_map( 'trim', explode( ',', $terms . ',' . $category ) ) );
		$taxonomies = PLP_Source::all_taxonomies();
		$ids        = array();

		foreach ( $raw as $item ) {
			if ( ctype_digit( $item ) ) {
				$ids[] = absint( $item );
				continue;
			}

			foreach ( $taxonomies as $taxonomy ) {
				$term = get_term_by( 'slug', sanitize_title( $item ), $taxonomy );

				if ( $term instanceof WP_Term ) {
					$ids[] = (int) $term->term_id;
					break;
				}
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * This player's listing, as query arguments for the popup.
	 *
	 * The popup renders a player of its own, so whatever narrows this one has to travel
	 * with the link. Without it every pop-out button opened the whole library, whatever
	 * the player it sat on was showing.
	 *
	 * @param array $config Configuration from config().
	 * @return array Empty values are dropped by PLP_Popup::url().
	 */
	private static function popup_args( array $config ) {
		$args = array(
			'terms'     => implode( ',', $config['terms'] ),
			'post_type' => implode( ',', $config['post_types'] ),
		);

		if ( $config['playlist_asked'] ) {
			// A list that did not resolve still goes along by name, so the popup comes up
			// empty like this player does, rather than widening to everything.
			$args['playlist'] = $config['playlist'] ? (string) $config['playlist'] : $config['playlist_ref'];

			// A playlist plays in its own order; sorting does not apply to it.
			return $args;
		}

		$args['orderby'] = $config['orderby'];
		$args['order']   = $config['order'];

		return $args;
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Renders one player instance.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		$config = self::config( $atts );

		// A named playlist replaces the category and sorting logic with its own order.
		if ( $config['playlist_asked'] ) {
			$config['include'] = $config['playlist']
				? PLP_Playlist::track_ids( $config['playlist'] )
				// Named but unreachable — a typo, a draft, a deleted list. query_args
				// turns an empty set into "match nothing", which is the honest answer.
				: array();

			// The chosen order is the whole point of a playlist, so query_args ignores
			// sorting here. Leaving the control on screen would offer the visitor a
			// dropdown that does nothing.
			$config['show_sort'] = false;
		}

		$query = new WP_Query( PLP_Source::query_args( $config ) );

		$tracks = array();
		foreach ( $query->posts as $post ) {
			$data = PLP_Source::track_data( $post->ID );

			// A post with no resolvable audio is left out rather than shown as a row
			// that cannot play.
			if ( $data ) {
				$tracks[] = $data;
			}
		}

		self::$bar_queued = true;

		if ( in_array( $config['equalizer'], array( 'yes', 'always' ), true ) ) {
			self::$ambient_wanted = true;
		}

		$settings   = plp_get_settings();
		$show_stats = ! empty( $settings['public_stats'] );

		$client_config = array(
			'terms'      => $config['terms'],
			// Carried so that searching and paging stay inside the playlist. Without it
			// the second fetch silently widens to the whole library.
			'playlist'   => $config['playlist'] ? (int) $config['playlist'] : 0,
			'postTypes'  => $config['post_types'],
			'layout'     => $config['layout'],
			'perPage'    => $config['per_page'],
			'orderby'    => $config['orderby'],
			'order'      => $config['order'],
			'showStats'  => $show_stats,
			'page'       => 1,
			'totalPages' => (int) $query->max_num_pages,
			// The visualiser mode, for every layout. Before this only the hero panel
			// carried it, so a list player had no way to say "no".
			'eq'         => $config['equalizer'],
		);

		$style = $config['accent'] ? 'style="--plp-accent:' . esc_attr( $config['accent'] ) . '"' : '';

		ob_start();
		?>
		<div class="plp plp--<?php echo esc_attr( $config['layout'] ); ?> plp--theme-<?php echo esc_attr( $config['theme'] ); ?>"
			data-plp="<?php echo esc_attr( (string) wp_json_encode( $client_config ) ); ?>" <?php echo $style; // phpcs:ignore WordPress.Security.EscapeOutput ?>>

			<?php if ( 'hero' === $config['layout'] ) : ?>
				<?php self::render_hero( $tracks, $show_stats, $config['equalizer'] ); ?>
			<?php endif; ?>

			<?php if ( $config['show_nav'] ) : ?>
				<?php if ( $config['playlist'] ) : ?>
					<?php // A playlist is not a filter, so a category bar with "Összes" on
						// it would be both wrong and clickable-into-nowhere. Its name is
						// the heading the visitor needs. `nav="no"` still turns the whole
						// row off, which is how the playlist page avoids a second title. ?>
					<?php self::render_playlist_heading( $config['playlist'], count( $tracks ) ); ?>
				<?php else : ?>
					<?php self::render_nav( $config ); ?>
				<?php endif; ?>
			<?php endif; ?>

			<?php // The pop-out button counts as a reason to render this row: it must not
				// disappear just because the search field and the sort control are off. ?>
			<?php if ( $config['show_search'] || $config['show_sort'] || $config['show_popup'] ) : ?>
				<div class="plp-toolbar">
					<?php if ( $config['show_search'] ) : ?>
						<div class="plp-search">
							<input type="search" class="plp-search__input"
								aria-label="<?php esc_attr_e( 'Keresés a számok között', 'pl-player' ); ?>"
								placeholder="<?php esc_attr_e( 'Keresés…', 'pl-player' ); ?>" />
						</div>
					<?php endif; ?>

					<?php if ( $config['show_sort'] ) : ?>
						<div class="plp-sort">
							<select class="plp-sort__select" aria-label="<?php esc_attr_e( 'Rendezés', 'pl-player' ); ?>">
								<option value="date"><?php esc_html_e( 'Legújabb', 'pl-player' ); ?></option>
								<?php if ( $show_stats ) : ?>
									<option value="plays"><?php esc_html_e( 'Legtöbbet hallgatott', 'pl-player' ); ?></option>
									<option value="likes"><?php esc_html_e( 'Legkedveltebb', 'pl-player' ); ?></option>
								<?php endif; ?>
								<option value="title"><?php esc_html_e( 'Cím szerint', 'pl-player' ); ?></option>
								<option value="random"><?php esc_html_e( 'Véletlen', 'pl-player' ); ?></option>
							</select>
						</div>
					<?php endif; ?>

					<?php if ( $config['show_popup'] ) : ?>
						<button type="button" class="plp-popout"
							data-plp-popup="<?php echo esc_url( PLP_Popup::url( self::popup_args( $config ) ) ); ?>"
							title="<?php esc_attr_e( 'Külön ablakban folytatja, így oldalváltásnál sem szakad meg', 'pl-player' ); ?>">
							<span class="plp-icon plp-icon--popout" aria-hidden="true"></span>
							<?php esc_html_e( 'Külön ablakban', 'pl-player' ); ?>
						</button>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="plp-status" role="status" aria-live="polite"></div>

			<?php if ( current_user_can( 'edit_posts' ) ) : ?>
				<?php // One panel per player, reused by whichever row asked for it. ?>
				<div class="plp-picker" data-plp-picker hidden>
					<?php self::render_picker_body(); ?>
				</div>
			<?php endif; ?>

			<ol class="plp-list plp-list--<?php echo esc_attr( $config['layout'] ); ?>"
				style="--plp-columns:<?php echo esc_attr( (string) $config['columns'] ); ?>">
				<?php
				foreach ( $tracks as $index => $track ) {
					self::render_item( $track, $index, $show_stats );
				}
				?>
			</ol>

			<?php // Both of these are always in the markup, just hidden: a later filter
				// or search can need them even when the first page did not. ?>
			<p class="plp-empty" <?php echo $tracks ? 'hidden' : ''; ?>>
				<?php esc_html_e( 'Ebben a kategóriában még nincs lejátszható szám.', 'pl-player' ); ?>
			</p>

			<p class="plp-more" <?php echo $query->max_num_pages > 1 ? '' : 'hidden'; ?>>
				<button type="button" class="plp-more__button">
					<?php esc_html_e( 'Több szám betöltése', 'pl-player' ); ?>
				</button>
			</p>

		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders the featured panel used by the hero layout.
	 *
	 * The first track is printed into it on the server so the panel never appears
	 * empty for a moment before the script runs. From then on it follows whatever is
	 * selected.
	 *
	 * @param array $tracks     Tracks on the first page.
	 * @param bool  $show_stats Whether the numbers are public.
	 */
	private static function render_hero( array $tracks, $show_stats, $equalizer = 'yes' ) {
		$first = $tracks ? $tracks[0] : null;
		$cover = $first && $first['cover_large'] ? $first['cover_large'] : ( $first ? $first['cover'] : '' );
		$hue   = $first ? (int) $first['hue'] : 250;

		// The backdrop always carries the hue as a background colour; a cover image just
		// layers on top of it. That way a track without artwork still tints the panel
		// instead of leaving it flat.
		$backdrop = '--plp-hue:' . $hue . ';';

		if ( $cover ) {
			$backdrop .= 'background-image:url(' . esc_url( $cover ) . ');';
		}
		?>
		<?php // Also on the panel, because its own gradients key off the hue — not just
			// the blurred layer behind them. ?>
		<div class="plp-hero" data-plp-hero style="--plp-hue:<?php echo esc_attr( (string) $hue ); ?>">
			<span class="plp-hero__backdrop" aria-hidden="true" style="<?php echo esc_attr( $backdrop ); ?>"></span>

			<?php if ( 'no' !== $equalizer ) : ?>
				<?php // Driven by the actual audio through the Web Audio API. Hidden until
					// there is real signal to draw, so a silent canvas never sits there. ?>
				<?php // Rendered even in ambient mode, where it stays hidden and simply
					// carries the shortcode's settings for the script to read. ?>
				<canvas class="plp-hero__eq" data-plp-eq aria-hidden="true" hidden
					data-plp-eq-where="<?php echo 'hero' === $equalizer ? 'hero' : 'ambient'; ?>"
					data-plp-eq-force="<?php echo 'always' === $equalizer ? '1' : '0'; ?>"></canvas>
			<?php endif; ?>

			<div class="plp-hero__inner">
				<div class="plp-hero__cover">
					<img src="<?php echo esc_url( $cover ); ?>" alt="" decoding="async" <?php echo $cover ? '' : 'hidden'; ?> />
					<span class="plp-hero__cover-empty" aria-hidden="true"
						style="--plp-hue:<?php echo esc_attr( (string) $hue ); ?>"
						<?php echo $cover ? 'hidden' : ''; ?>><?php echo esc_html( $first ? $first['initial'] : '' ); ?></span>
				</div>

				<div class="plp-hero__body">
					<p class="plp-hero__eyebrow"><?php esc_html_e( 'Kiválasztott szám', 'pl-player' ); ?></p>

					<p class="plp-hero__title">
						<?php echo esc_html( $first ? $first['title'] : __( 'Nincs lejátszható szám', 'pl-player' ) ); ?>
					</p>

					<p class="plp-hero__artist"><?php echo esc_html( $first ? $first['artist'] : '' ); ?></p>

					<p class="plp-hero__labels" data-plp-labels <?php echo ( $first && $first['labels'] ) ? '' : 'hidden'; ?>>
						<?php
						if ( $first ) {
							foreach ( $first['labels'] as $label ) {
								printf( '<span class="plp-tag">%s</span>', esc_html( $label ) );
							}
						}
						?>
					</p>

					<p class="plp-hero__about" data-plp-about <?php echo ( $first && '' !== $first['description'] ) ? '' : 'hidden'; ?>>
						<?php echo esc_html( $first ? $first['description'] : '' ); ?>
					</p>

					<div class="plp-hero__progress">
						<span class="plp-hero__time" data-plp-current>0:00</span>

						<span class="plp-hero__track">
							<input type="range" class="plp-hero__seek" data-plp-seek min="0" max="1000" value="0" step="1"
								aria-label="<?php esc_attr_e( 'Tekerés', 'pl-player' ); ?>" />
							<?php // Ticks cannot live inside a range input, so they sit in a
								// sibling layer aligned to the same track. ?>
							<span class="plp-hero__marks" data-plp-marks-layer aria-hidden="true"></span>
						</span>

						<span class="plp-hero__time" data-plp-total>
							<?php echo esc_html( $first ? $first['duration_human'] : '0:00' ); ?>
						</span>
					</div>

					<?php // The ticks on the slider say where the marks are; these say what
						// they are, and can actually be hit. Filled in by the script,
						// because the panel changes track without reloading the page. ?>
					<div class="plp-hero__chapters" data-plp-hero-chapters hidden></div>

					<div class="plp-hero__controls">
						<button type="button" class="plp-hero__button" data-plp-prev
							aria-label="<?php esc_attr_e( 'Előző szám', 'pl-player' ); ?>">
							<span class="plp-icon plp-icon--prev" aria-hidden="true"></span>
						</button>

						<button type="button" class="plp-hero__button plp-hero__button--main" data-plp-toggle
							aria-label="<?php esc_attr_e( 'Lejátszás', 'pl-player' ); ?>">
							<span class="plp-icon plp-icon--play" aria-hidden="true"></span>
						</button>

						<button type="button" class="plp-hero__button" data-plp-next
							aria-label="<?php esc_attr_e( 'Következő szám', 'pl-player' ); ?>">
							<span class="plp-icon plp-icon--next" aria-hidden="true"></span>
						</button>

						<span class="plp-hero__stats">
							<button type="button" class="plp-hero__like" data-plp-hero-like aria-pressed="false"
								aria-label="<?php esc_attr_e( 'Kedvelés', 'pl-player' ); ?>">
								<span class="plp-icon plp-icon--heart" aria-hidden="true"></span>
								<span data-plp-hero-likes></span>
							</button>

							<button type="button" class="plp-hero__like plp-hero__share" data-plp-hero-share
								aria-label="<?php esc_attr_e( 'Megosztás', 'pl-player' ); ?>">
								<span class="plp-icon plp-icon--share" aria-hidden="true"></span>
								<?php esc_html_e( 'Megosztás', 'pl-player' ); ?>
							</button>

							<?php if ( $show_stats ) : ?>
								<span class="plp-hero__plays" title="<?php esc_attr_e( 'Lejátszások', 'pl-player' ); ?>">
									<span class="plp-icon plp-icon--headphones" aria-hidden="true"></span>
									<span data-plp-hero-plays></span>
								</span>
							<?php endif; ?>
						</span>
					</div>

					<?php if ( ! empty( plp_get_settings()['public_listening'] ) ) : ?>
						<div class="plp-depth" data-plp-depth hidden>
							<span class="plp-depth__label" data-plp-listened></span>
							<span class="plp-depth__curve" data-plp-curve aria-hidden="true"></span>
							<span class="plp-depth__hint"><?php esc_html_e( 'Hallgatottság a szám hossza mentén', 'pl-player' ); ?></span>
						</div>
					<?php endif; ?>

					<?php // Rendered for everyone but hidden, and revealed only after the
						// /me route confirms edit rights on this very track. Gating it in
						// PHP would bake one visitor's answer into the page cache and then
						// serve it to the wrong person — in whichever direction. ?>
					<div class="plp-mark-edit" data-plp-mark-edit hidden>
						<div class="plp-mark-edit__head">
							<button type="button" class="plp-mark-edit__add" data-plp-mark-add
								title="<?php echo esc_attr( self::mark_button_title() ); ?>">
								<span class="plp-icon plp-icon--pin" aria-hidden="true"></span>
								<?php esc_html_e( 'Jelölő ide', 'pl-player' ); ?>
							</button>
							<span class="plp-mark-edit__note" data-plp-mark-note role="status"></span>
						</div>

						<ul class="plp-mark-edit__list" data-plp-mark-list></ul>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the [playlist_stats] block: public top lists and the traffic trend.
	 *
	 * Rendered on the server rather than fetched: a statistics page a few hours stale is
	 * no worse for being cached, and it saves every visitor a round trip.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_stats( $atts ) {
		$atts = shortcode_atts(
			array(
				'limit'  => 10,
				'show'   => 'both',
				'trend'  => 'yes',
				'days'   => 30,
				'accent' => '',
			),
			is_array( $atts ) ? $atts : array(),
			'playlist_stats'
		);

		$settings = plp_get_settings();

		if ( empty( $settings['public_stats'] ) ) {
			return '';
		}

		$limit  = max( 1, min( 50, absint( $atts['limit'] ) ) );
		$show   = in_array( $atts['show'], array( 'plays', 'likes', 'both' ), true ) ? $atts['show'] : 'both';
		$days   = max( 7, min( 90, absint( $atts['days'] ) ) );
		$accent = sanitize_hex_color( (string) $atts['accent'] );
		$style  = $accent ? 'style="--plp-accent:' . esc_attr( $accent ) . '"' : '';

		ob_start();
		?>
		<div class="plp plp-stats" <?php echo $style; // phpcs:ignore WordPress.Security.EscapeOutput ?>>

			<?php if ( self::is_yes( $atts['trend'] ) && ! empty( $settings['public_trend'] ) ) : ?>
				<?php self::render_trend( PLP_Stats::daily_plays( $days ), $days ); ?>
			<?php endif; ?>

			<div class="plp-stats__columns">
				<?php
				if ( 'likes' !== $show ) {
					self::render_stats_list(
						__( 'Legtöbbet hallgatott', 'pl-player' ),
						PLP_Stats::top_tracks( 'plays', $limit, 0 ),
						'plays'
					);
				}

				if ( 'plays' !== $show ) {
					self::render_stats_list(
						__( 'Legkedveltebb', 'pl-player' ),
						PLP_Stats::top_tracks( 'likes', $limit, 0 ),
						'likes'
					);
				}
				?>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders the playlist index, or the chosen playlist.
	 *
	 * One shortcode, two states, decided by a query argument. Deliberately a real URL
	 * rather than an in-place swap: the back button works, a chosen list can be linked
	 * and shared, and each state caches separately instead of forcing every visitor to
	 * fetch the same thing again.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public static function render_index( $atts ) {
		$atts = shortcode_atts(
			array(
				'columns' => 3,
				'layout'  => 'hero',
				'accent'  => '',
				'limit'   => 100,
				// Which lists, by slug or ID. Given here, the order typed is the order
				// shown. Left empty, every published list appears.
				'lists'   => '',
				'exclude' => '',
				'orderby' => 'title',
				// Empty on purpose: each sort has its own natural direction, and this
				// only needs a value to go against it.
				'order'   => '',
			),
			is_array( $atts ) ? $atts : array(),
			'playlist_index'
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$chosen = isset( $_GET['plp_list'] ) ? sanitize_title( wp_unslash( $_GET['plp_list'] ) ) : '';
		$accent = sanitize_hex_color( (string) $atts['accent'] );

		if ( '' !== $chosen && PLP_Playlist::resolve( $chosen ) ) {
			return self::render_chosen( $chosen, $atts, $accent );
		}

		$playlists = PLP_Playlist::all(
			absint( $atts['limit'] ),
			array(
				'include' => (string) $atts['lists'],
				'exclude' => (string) $atts['exclude'],
				'orderby' => in_array( $atts['orderby'], array( 'title', 'date', 'tracks' ), true ) ? $atts['orderby'] : 'title',
				'order'   => $atts['order'],
			)
		);

		$named_none = '' !== trim( (string) $atts['lists'] ) && ! $playlists;
		$style      = $accent ? 'style="--plp-accent:' . esc_attr( $accent ) . '"' : '';

		ob_start();
		?>
		<div class="plp plp-index" <?php echo $style; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
			<?php if ( ! $playlists ) : ?>
				<p class="plp-empty">
					<?php
					// Telling these two apart matters: a mistyped slug otherwise reads as
					// "you have no playlists", which sends you looking in the wrong place.
					if ( $named_none ) {
						esc_html_e( 'A megnevezett lejátszási listák egyike sem található. Ellenőrizd a slugokat a Lejátszó → Lejátszási listák oldalon — és hogy közzé vannak-e téve.', 'pl-player' );
					} else {
						esc_html_e( 'Még nincs lejátszási lista.', 'pl-player' );
					}
					?>
				</p>
			<?php else : ?>
				<ul class="plp-index__grid" style="--plp-columns:<?php echo esc_attr( (string) max( 1, min( 6, absint( $atts['columns'] ) ) ) ); ?>">
					<?php foreach ( $playlists as $list ) : ?>
						<li class="plp-index__item">
							<a class="plp-index__link" href="<?php echo esc_url( add_query_arg( 'plp_list', $list['slug'], get_permalink() ) ); ?>">
								<span class="plp-index__cover" style="--plp-hue:<?php echo esc_attr( (string) $list['hue'] ); ?>">
									<?php if ( $list['cover'] ) : ?>
										<img src="<?php echo esc_url( $list['cover'] ); ?>" alt="" loading="lazy" decoding="async" />
									<?php else : ?>
										<span aria-hidden="true"><?php echo esc_html( $list['initial'] ); ?></span>
									<?php endif; ?>
								</span>

								<span class="plp-index__body">
									<span class="plp-index__title"><?php echo esc_html( $list['title'] ); ?></span>
									<span class="plp-index__meta">
										<?php
										printf(
											/* translators: 1: number of tracks, 2: total length. */
											esc_html__( '%1$s szám · %2$s', 'pl-player' ),
											esc_html( number_format_i18n( $list['count'] ) ),
											esc_html( $list['duration'] )
										);
										?>
									</span>
									<?php if ( '' !== $list['excerpt'] ) : ?>
										<span class="plp-index__about"><?php echo esc_html( $list['excerpt'] ); ?></span>
									<?php endif; ?>
								</span>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders one playlist with a way back to the index.
	 *
	 * @param string $slug   Playlist slug.
	 * @param array  $atts   Index attributes.
	 * @param string $accent Accent colour.
	 * @return string
	 */
	private static function render_chosen( $slug, array $atts, $accent ) {
		$playlist_id = PLP_Playlist::resolve( $slug );

		ob_start();
		?>
		<div class="plp-chosen-list">
			<p class="plp-chosen-list__back">
				<a href="<?php echo esc_url( remove_query_arg( 'plp_list', get_permalink() ) ); ?>">
					<?php esc_html_e( '← Vissza a listákhoz', 'pl-player' ); ?>
				</a>
			</p>

			<h2 class="plp-chosen-list__title"><?php echo esc_html( get_the_title( $playlist_id ) ); ?></h2>

			<?php
			echo self::render( // phpcs:ignore WordPress.Security.EscapeOutput
				array(
					'playlist' => (string) $playlist_id,
					'layout'   => $atts['layout'],
					'columns'  => $atts['columns'],
					'nav'      => 'no',
					'sort'     => 'no',
					'accent'   => $accent,
					'limit'    => 100,
				)
			);
			?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders the public traffic trend as a bar chart.
	 *
	 * @param array $series Daily series.
	 * @param int   $days   Days covered.
	 */
	private static function render_trend( array $series, $days ) {
		$max = 0;
		foreach ( $series as $point ) {
			$max = max( $max, (int) $point['plays'] );
		}

		if ( ! $max ) {
			return;
		}
		?>
		<div class="plp-trend">
			<p class="plp-trend__title">
				<?php
				printf(
					/* translators: %d: number of days. */
					esc_html__( 'Lejátszások az elmúlt %d napban', 'pl-player' ),
					(int) $days
				);
				?>
			</p>

			<div class="plp-trend__bars">
				<?php
				foreach ( $series as $point ) {
					$value = (int) $point['plays'];
					$share = $value ? max( 3, (int) round( ( $value / $max ) * 100 ) ) : 0;

					printf(
						'<span class="plp-trend__bar" style="height:%1$d%%" title="%2$s"></span>',
						(int) $share,
						esc_attr(
							sprintf(
								/* translators: 1: date, 2: play count. */
								__( '%1$s — %2$s lejátszás', 'pl-player' ),
								$point['date'],
								number_format_i18n( $value )
							)
						)
					);
				}
				?>
			</div>

			<p class="plp-trend__scale">
				<span><?php echo esc_html( $series[0]['date'] ); ?></span>
				<span><?php echo esc_html( $series[ count( $series ) - 1 ]['date'] ); ?></span>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders one public top list.
	 *
	 * @param string $title  Heading.
	 * @param array  $rows   Rows from PLP_Stats::top_tracks().
	 * @param string $metric `plays` or `likes`.
	 */
	private static function render_stats_list( $title, array $rows, $metric ) {
		echo '<div class="plp-stats__block">';
		printf( '<h3 class="plp-stats__title">%s</h3>', esc_html( $title ) );

		if ( ! $rows ) {
			printf( '<p class="plp-empty">%s</p>', esc_html__( 'Még nincs adat.', 'pl-player' ) );
			echo '</div>';
			return;
		}

		echo '<ol class="plp-stats__list">';

		foreach ( $rows as $row ) {
			$track = PLP_Source::track_data( $row['id'] );

			if ( ! $track ) {
				continue;
			}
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
					<?php if ( $track['artist'] ) : ?>
						<span class="plp-stats__artist"><?php echo esc_html( $track['artist'] ); ?></span>
					<?php endif; ?>
				</span>

				<span class="plp-stats__value">
					<span class="plp-icon plp-icon--<?php echo 'likes' === $metric ? 'heart' : 'headphones'; ?>" aria-hidden="true"></span>
					<?php echo esc_html( number_format_i18n( (int) $row['value'] ) ); ?>
				</span>
			</li>
			<?php
		}

		echo '</ol></div>';
	}

	/**
	 * Renders one row of the list.
	 *
	 * The counters are printed empty on purpose — the script fills them from the REST
	 * route so a page cache cannot freeze the numbers into the HTML.
	 *
	 * @param array $track      Track payload.
	 * @param int   $index      Position in the list.
	 * @param bool  $show_stats Whether the numbers are public.
	 */
	public static function render_item( array $track, $index, $show_stats ) {
		?>
		<li class="plp-track"
			data-id="<?php echo esc_attr( (string) $track['id'] ); ?>"
			data-audio="<?php echo esc_url( $track['audio'] ); ?>"
			data-title="<?php echo esc_attr( $track['title'] ); ?>"
			data-artist="<?php echo esc_attr( $track['artist'] ); ?>"
			data-album="<?php echo esc_attr( $track['album'] ); ?>"
			data-cover="<?php echo esc_url( $track['cover_large'] ? $track['cover_large'] : $track['cover'] ); ?>"
			data-hue="<?php echo esc_attr( (string) $track['hue'] ); ?>"
			data-initial="<?php echo esc_attr( $track['initial'] ); ?>"
			data-labels="<?php echo esc_attr( implode( '|', $track['labels'] ) ); ?>"
			data-about="<?php echo esc_attr( $track['description'] ); ?>"
			data-url="<?php echo esc_url( $track['permalink'] ); ?>"
			data-markers="<?php echo esc_attr( (string) wp_json_encode( $track['markers'] ) ); ?>"
			data-duration="<?php echo esc_attr( (string) $track['duration'] ); ?>">

			<button type="button" class="plp-track__play" aria-label="<?php
				/* translators: %s: track title. */
				echo esc_attr( sprintf( __( '%s lejátszása', 'pl-player' ), $track['title'] ) );
			?>">
				<span class="plp-icon plp-icon--play" aria-hidden="true"></span>
			</button>

			<span class="plp-track__cover">
				<?php if ( $track['cover'] ) : ?>
					<img src="<?php echo esc_url( $track['cover'] ); ?>" alt="" loading="lazy" decoding="async" />
				<?php else : ?>
					<span class="plp-track__cover-empty" aria-hidden="true"
						style="--plp-hue:<?php echo esc_attr( (string) $track['hue'] ); ?>"><?php echo esc_html( $track['initial'] ); ?></span>
				<?php endif; ?>
			</span>

			<span class="plp-track__meta">
				<?php if ( $track['markers'] ) : ?>
					<?php // A disclosure button, because that is what it is: the title opens
						// the chapter list underneath. ?>
					<button type="button" class="plp-track__title plp-track__title--toggle"
						aria-expanded="false" data-plp-chapters-toggle>
						<?php echo esc_html( $track['title'] ); ?>
						<span class="plp-track__caret" aria-hidden="true"></span>
					</button>
				<?php else : ?>
					<span class="plp-track__title"><?php echo esc_html( $track['title'] ); ?></span>
				<?php endif; ?>

				<?php if ( $track['artist'] ) : ?>
					<span class="plp-track__artist"><?php echo esc_html( $track['artist'] ); ?></span>
				<?php endif; ?>
			</span>

			<span class="plp-track__duration"><?php echo esc_html( $track['duration_human'] ); ?></span>

			<span class="plp-track__stats">
				<button type="button" class="plp-like" aria-pressed="false" aria-label="<?php esc_attr_e( 'Kedvelés', 'pl-player' ); ?>">
					<span class="plp-icon plp-icon--heart" aria-hidden="true"></span>
					<span class="plp-like__count"></span>
				</button>

				<button type="button" class="plp-share" aria-label="<?php esc_attr_e( 'Megosztás', 'pl-player' ); ?>">
					<span class="plp-icon plp-icon--share" aria-hidden="true"></span>
				</button>

				<?php // Editors only. A public control that creates posts would be an open
					// door, so the markup is not even printed for visitors. ?>
				<?php if ( current_user_can( 'edit_posts' ) ) : ?>
					<button type="button" class="plp-addto" data-plp-addto
						aria-label="<?php esc_attr_e( 'Hozzáadás lejátszási listához', 'pl-player' ); ?>"
						title="<?php esc_attr_e( 'Hozzáadás lejátszási listához', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--plus" aria-hidden="true"></span>
					</button>
				<?php endif; ?>

				<?php if ( $show_stats ) : ?>
					<span class="plp-plays" title="<?php esc_attr_e( 'Lejátszások', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--headphones" aria-hidden="true"></span>
						<span class="plp-plays__count"></span>
					</span>
				<?php endif; ?>
			</span>

			<?php if ( $track['markers'] ) : ?>
				<ol class="plp-chapters" data-plp-chapters hidden>
					<?php foreach ( $track['markers'] as $marker ) : ?>
						<li>
							<?php // Not data-plp-seek: that name already belongs to the hero
								// range input, and a shared selector would collide. ?>
							<button type="button" class="plp-chapters__jump" data-plp-chapter="<?php echo esc_attr( (string) $marker['t'] ); ?>">
								<span class="plp-chapters__time"><?php echo esc_html( $marker['time'] ); ?></span>
								<span class="plp-chapters__label"><?php echo esc_html( $marker['label'] ); ?></span>
							</button>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Renders the category navigation.
	 *
	 * Hierarchical taxonomies keep their nesting, which is what makes the categories
	 * feel like folders.
	 *
	 * @param array $config Player configuration.
	 */
	/**
	 * Names the playlist in place of the category navigation.
	 *
	 * @param int $playlist_id Playlist post ID.
	 * @param int $count       Tracks actually rendered.
	 */
	private static function render_playlist_heading( $playlist_id, $count ) {
		$title = get_the_title( $playlist_id );

		if ( '' === trim( (string) $title ) ) {
			return;
		}
		?>
		<div class="plp-listname">
			<span class="plp-listname__icon" aria-hidden="true"></span>
			<h3 class="plp-listname__title"><?php echo esc_html( $title ); ?></h3>
			<span class="plp-listname__count">
				<?php
				printf(
					/* translators: %s: number of tracks. */
					esc_html__( '%s szám', 'pl-player' ),
					esc_html( number_format_i18n( (int) $count ) )
				);
				?>
			</span>
		</div>
		<?php
	}

	private static function render_nav( array $config ) {
		$taxonomies = PLP_Source::all_taxonomies();

		// A single named taxonomy keeps the navigation readable on sites where several
		// content types — each with its own categories — feed the same player.
		if ( $config['nav_taxonomy'] && in_array( $config['nav_taxonomy'], $taxonomies, true ) ) {
			$taxonomies = array( $config['nav_taxonomy'] );
		}

		$items = array();

		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
				)
			);

			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}

			$by_parent = array();

			foreach ( $terms as $term ) {
				$by_parent[ (int) $term->parent ][] = $term;
			}

			self::flatten_terms( $by_parent, 0, 0, $items );
		}

		if ( ! $items ) {
			return;
		}

		$limit = $config['nav_limit'];
		$shown = 0;
		$extra = 0;
		?>
		<nav class="plp-nav" aria-label="<?php esc_attr_e( 'Kategóriák', 'pl-player' ); ?>">
			<button type="button" class="plp-nav__item is-active" data-term="0">
				<?php esc_html_e( 'Összes', 'pl-player' ); ?>
			</button>

			<?php
			foreach ( $items as $item ) {
				$term      = $item['term'];
				$is_active = in_array( (int) $term->term_id, $config['terms'], true );

				// An active category is always visible, however far down the list it
				// sits — hiding the current filter behind a "show more" would be absurd.
				$is_extra = $limit && $shown >= $limit && ! $is_active;

				if ( $is_extra ) {
					$extra++;
				} else {
					$shown++;
				}

				printf(
					'<button type="button" class="plp-nav__item%1$s%2$s%3$s" data-term="%4$d"%5$s>%6$s <span class="plp-nav__count">%7$s</span></button>',
					$item['depth'] ? ' plp-nav__item--child' : '',
					$is_active ? ' is-active' : '',
					$is_extra ? ' plp-nav__item--extra' : '',
					(int) $term->term_id,
					$is_extra ? ' hidden' : '',
					esc_html( $term->name ),
					esc_html( number_format_i18n( (int) $term->count ) )
				);
			}
			?>

			<?php if ( $extra ) : ?>
				<button type="button" class="plp-nav__more">
					<?php
					printf(
						/* translators: %s: number of hidden categories. */
						esc_html__( 'További %s kategória', 'pl-player' ),
						esc_html( number_format_i18n( $extra ) )
					);
					?>
				</button>
			<?php endif; ?>
		</nav>
		<?php
	}

	/**
	 * Flattens a term tree into an ordered list, keeping children after their parent.
	 *
	 * @param array $by_parent Terms grouped by parent.
	 * @param int   $parent    Parent term ID.
	 * @param int   $depth     Current depth.
	 * @param array $items     Accumulator, by reference.
	 */
	private static function flatten_terms( array $by_parent, $parent, $depth, array &$items ) {
		if ( empty( $by_parent[ $parent ] ) ) {
			return;
		}

		foreach ( $by_parent[ $parent ] as $term ) {
			$items[] = array(
				'term'  => $term,
				'depth' => $depth,
			);

			self::flatten_terms( $by_parent, (int) $term->term_id, $depth + 1, $items );
		}
	}

	/**
	 * The inside of the "add to playlist" panel, shared by the players and the bar.
	 */
	private static function render_picker_body() {
		?>
		<p class="plp-picker__head">
			<strong data-plp-picker-track></strong>
			<button type="button" class="plp-picker__close" data-plp-picker-close
				aria-label="<?php esc_attr_e( 'Bezárás', 'pl-player' ); ?>">&times;</button>
		</p>

		<ul class="plp-picker__list" data-plp-picker-list></ul>

		<p class="plp-picker__new">
			<input type="text" data-plp-picker-name
				placeholder="<?php esc_attr_e( 'Új lista neve…', 'pl-player' ); ?>" />
			<button type="button" class="plp-picker__create" data-plp-picker-create>
				<?php esc_html_e( 'Létrehozás', 'pl-player' ); ?>
			</button>
		</p>

		<p class="plp-picker__note" data-plp-picker-note></p>
		<?php
	}

	/**
	 * "Jelölő ide", with the keyboard shortcut after it when one is set.
	 *
	 * @return string
	 */
	private static function mark_button_title() {
		$hotkey = (string) plp_get_settings()['mark_hotkey'];
		$label  = __( 'Jelölő ide', 'pl-player' );

		return '' === $hotkey ? $label : $label . ' (' . $hotkey . ')';
	}

	/* ---------------------------------------------------------------------
	 * Sticky bar
	 * ------------------------------------------------------------------ */

	/**
	 * Prints the sticky bar once, if a player was rendered on this page.
	 */
	public static function maybe_render_bar() {
		if ( ! self::$bar_queued ) {
			return;
		}
		?>
		<?php // The ambient visualiser: one canvas for the whole page, pinned to the
			// bottom of the viewport and sitting behind everything. In the panel it was
			// a small rectangle competing with the title for attention; down here it
			// reads as the page breathing with the music. Only when some player on the
			// page asked for it: `equalizer="no"` means no canvas, no audio graph, no loop. ?>
		<?php if ( self::$ambient_wanted ) : ?>
			<canvas class="plp-ambient" id="plp-ambient" aria-hidden="true" hidden></canvas>
		<?php endif; ?>

		<div class="plp-bar" id="plp-bar" hidden>
			<?php // Short confirmations from the bar's own tools ("Jelölő hozzáadva: 12:34"):
				// the player they belong to may be scrolled away or in a closed tab. ?>
			<span class="plp-bar__note" id="plp-bar-note" role="status" aria-live="polite"></span>

			<?php if ( current_user_can( 'edit_posts' ) ) : ?>
				<?php // The bar's own copy of the panel. The players' copies live inside
					// their player, which may be off screen or in a hidden tab. Same
					// editors-only rule as the row button: never printed for visitors. ?>
				<div class="plp-picker plp-bar__picker" id="plp-bar-picker" hidden>
					<?php self::render_picker_body(); ?>
				</div>
			<?php endif; ?>

			<div class="plp-bar__inner">

				<span class="plp-bar__cover"><img src="" alt="" id="plp-bar-cover" /></span>

				<span class="plp-bar__meta">
					<span class="plp-bar__title" id="plp-bar-title"></span>
					<span class="plp-bar__artist" id="plp-bar-artist"></span>
				</span>

				<span class="plp-bar__controls">
					<button type="button" class="plp-bar__button" id="plp-prev" aria-label="<?php esc_attr_e( 'Előző szám', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--prev" aria-hidden="true"></span>
					</button>
					<button type="button" class="plp-bar__button plp-bar__button--main" id="plp-toggle" aria-label="<?php esc_attr_e( 'Lejátszás / megállítás', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--play" aria-hidden="true"></span>
					</button>
					<button type="button" class="plp-bar__button" id="plp-next" aria-label="<?php esc_attr_e( 'Következő szám', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--next" aria-hidden="true"></span>
					</button>
				</span>

				<span class="plp-bar__progress">
					<span class="plp-bar__time" id="plp-current">0:00</span>
					<input type="range" id="plp-seek" min="0" max="1000" value="0" step="1"
						aria-label="<?php esc_attr_e( 'Tekerés', 'pl-player' ); ?>" />
					<span class="plp-bar__time" id="plp-total">0:00</span>
				</span>

				<span class="plp-bar__extras">
					<button type="button" class="plp-bar__button" id="plp-shuffle" aria-pressed="false"
						aria-label="<?php esc_attr_e( 'Véletlen sorrend', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--shuffle" aria-hidden="true"></span>
					</button>
					<?php if ( current_user_can( 'edit_posts' ) ) : ?>
						<button type="button" class="plp-bar__button plp-bar__tool" id="plp-bar-addto" hidden
							aria-haspopup="dialog" aria-expanded="false"
							aria-label="<?php esc_attr_e( 'Hozzáadás lejátszási listához', 'pl-player' ); ?>"
							title="<?php esc_attr_e( 'Hozzáadás lejátszási listához', 'pl-player' ); ?>">
							<span class="plp-icon plp-icon--plus" aria-hidden="true"></span>
						</button>
					<?php endif; ?>
					<?php // Printed for everyone and shown only once the /me route confirms
						// edit rights on the track playing — the same rule as the panel's
						// marker editor, for the same page-cache reason. ?>
					<button type="button" class="plp-bar__button plp-bar__tool" id="plp-bar-mark" hidden
						aria-label="<?php echo esc_attr( self::mark_button_title() ); ?>"
						title="<?php echo esc_attr( self::mark_button_title() ); ?>">
						<span class="plp-icon plp-icon--pin" aria-hidden="true"></span>
					</button>
					<button type="button" class="plp-bar__button" id="plp-repeat" aria-pressed="false"
						aria-label="<?php esc_attr_e( 'Ismétlés', 'pl-player' ); ?>">
						<span class="plp-icon plp-icon--repeat" aria-hidden="true"></span>
					</button>
					<input type="range" id="plp-volume" class="plp-bar__volume" min="0" max="100" value="100"
						aria-label="<?php esc_attr_e( 'Hangerő', 'pl-player' ); ?>" />
				</span>

			</div>
		</div>
		<?php
	}
}
