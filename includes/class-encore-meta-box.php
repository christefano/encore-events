<?php
/**
 * The "Recurring Events" meta box on the tribe_events edit screen.
 *
 * An original shows the full recurrence, creation, exclusion, and preview
 * controls. A clone shows series information only and can never become an
 * original (Decisions 5 through 10).
 *
 * The box renders inside the post edit form, so it never contains a
 * <form> of its own: a nested form is dropped by the HTML parser, its
 * fields join the post form, and its closing tag ends the post form early
 * (Decision 35). Actions that are not part of saving the post, such as
 * "Apply changes," are nonce-protected links to admin-post.php.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recurrence meta box, its save handler, preview, and actions.
 */
class Encore_Meta_Box {

	/**
	 * Generation queued by save() for wp_after_insert_post, keyed by post ID.
	 *
	 * @var array<int,string>
	 */
	private $pending_generation = array();

	/**
	 * Wire the meta box hooks.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes_tribe_events', array( $this, 'register' ) );
		add_action( 'save_post_tribe_events', array( $this, 'save' ), 20, 2 );
		add_action( 'wp_after_insert_post', array( $this, 'maybe_generate_after_save' ), 20, 1 );
		add_action( 'wp_ajax_encore_preview', array( $this, 'ajax_preview' ) );
		add_action( 'admin_post_encore_apply_changes', array( $this, 'handle_apply_changes' ) );
		add_action( 'admin_post_encore_detach', array( $this, 'handle_detach' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_filter( 'postbox_classes_tribe_events_encore-recurrence', array( $this, 'collapse_by_default' ) );
	}

	/**
	 * Start the meta box collapsed until the user has toggled any box on
	 * the event screen. WordPress stores the closed boxes as an array once
	 * a user toggles one, and that stored choice wins from then on.
	 *
	 * @param string[] $classes Postbox classes.
	 * @return string[]
	 */
	public function collapse_by_default( $classes ) {
		if ( ! is_array( get_user_option( 'closedpostboxes_tribe_events' ) ) ) {
			$classes[] = 'closed';
		}
		return $classes;
	}

	/**
	 * Enqueue the meta box script and style on the event edit screens.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		global $post;
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! $post || 'tribe_events' !== $post->post_type ) {
			return;
		}
		wp_enqueue_style( 'encore-admin', ENCORE_URL . 'assets/css/admin.css', array(), ENCORE_VERSION );
		wp_enqueue_script( 'encore-meta-box', ENCORE_URL . 'assets/js/meta-box.js', array(), ENCORE_VERSION, true );
		wp_localize_script(
			'encore-meta-box',
			'EncoreMetaBox',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'nonce'           => wp_create_nonce( 'encore_preview' ),
				'postId'          => $post->ID,
				'previewError'    => __( 'The preview could not be updated.', 'encore-events' ),
				'previewDebounce' => 400,
			)
		);
	}

	/**
	 * Register the meta box.
	 */
	public function register() {
		add_meta_box(
			'encore-recurrence',
			__( 'Recurring Events', 'encore-events' ),
			array( $this, 'render' ),
			'tribe_events',
			'normal',
			'high'
		);
	}

	/**
	 * Render the meta box for an original or a clone.
	 *
	 * @param WP_Post $post Event being edited.
	 */
	public function render( $post ) {
		wp_nonce_field( 'encore_meta_box_save_' . $post->ID, 'encore_meta_box_nonce' );

		if ( Encore_Series::is_clone( $post->ID ) ) {
			$this->render_clone_view( $post );
			return;
		}

		$this->render_original_view( $post, Encore_Series::get_config( $post->ID ) );
	}

	/**
	 * Series information shown on a clone.
	 *
	 * @param WP_Post $post Clone being edited.
	 */
	private function render_clone_view( $post ) {
		$series_id = Encore_Series::get_series_id_for_clone( $post->ID );
		$original  = get_post( $series_id );
		$detached  = Encore_Series::is_detached( $post->ID );
		$date      = get_post_meta( $post->ID, ENCORE_META_OCCURRENCE_DATE, true );
		?>
		<p>
			<?php if ( $original ) : ?>
				<?php
				printf(
					/* translators: 1: original event title (linked), 2: occurrence date. */
					esc_html__( 'Part of the series %1$s, occurring %2$s.', 'encore-events' ),
					'<a href="' . esc_url( get_edit_post_link( $series_id ) ) . '">' . esc_html( get_the_title( $series_id ) ) . '</a>',
					esc_html( $date )
				);
				?>
			<?php else : ?>
				<?php esc_html_e( 'Part of a recurring event series. The original event no longer exists.', 'encore-events' ); ?>
			<?php endif; ?>
		</p>
		<?php
		// Short by design: the fuller explanation is the edit-screen notice
		// at the top of the page (item 7c), so this does not repeat it.
		?>
		<p class="description">
			<?php esc_html_e( 'A recurring event cannot itself become the start of a new series.', 'encore-events' ); ?>
		</p>
		<?php if ( ! $detached && $original && 'trash' !== $original->post_status ) : ?>
			<p>
				<a class="button" href="<?php echo esc_url( self::detach_url( $post->ID ) ); ?>" data-encore-confirm="<?php esc_attr_e( 'Detach this recurring event from its series? Updates from the original will then skip it.', 'encore-events' ); ?>"><?php esc_html_e( 'Detach from series', 'encore-events' ); ?></a>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Full recurrence controls shown on an original (or a not-yet-series event).
	 *
	 * @param WP_Post $post   Event being edited.
	 * @param array   $config Series config.
	 */
	private function render_original_view( $post, array $config ) {
		$holidays   = Encore_Holidays::get_definitions();
		$last_run   = Encore_Log::last_run_for_series( $post->ID );
		$last_error = Encore_Log::last_error_for_series( $post->ID );
		$is_original = Encore_Series::is_original( $post->ID );
		?>
		<div id="encore-meta-box">
			<fieldset>
				<legend><strong><?php esc_html_e( 'Recurrence', 'encore-events' ); ?></strong></legend>
				<p>
					<label for="encore-pattern"><?php esc_html_e( 'Pattern', 'encore-events' ); ?></label><br>
					<select id="encore-pattern" name="encore[pattern]">
						<?php foreach ( $this->pattern_options() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $config['ui_pattern'] ?? 'none', $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>

				<fieldset class="encore-field-group" data-encore-for="weekly">
					<legend><?php esc_html_e( 'Days of the week', 'encore-events' ); ?></legend>
					<?php foreach ( $this->weekday_labels() as $iso => $label ) : ?>
						<label>
							<input type="checkbox" name="encore[days_of_week][]" value="<?php echo esc_attr( $iso ); ?>" <?php checked( in_array( (int) $iso, array_map( 'intval', (array) $config['days_of_week'] ), true ) ); ?>>
							<?php echo esc_html( $label ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>

				<fieldset class="encore-field-group" data-encore-for="monthly">
					<legend><?php esc_html_e( 'Repeats on', 'encore-events' ); ?></legend>
					<p>
						<label><input type="radio" name="encore[month_mode]" value="date" <?php checked( 'weekday' !== ( $config['month_mode'] ?? 'date' ) ); ?>>
							<?php esc_html_e( 'On day', 'encore-events' ); ?>
						</label>
						<label class="screen-reader-text" for="encore-month-day"><?php esc_html_e( 'Date of the month', 'encore-events' ); ?></label>
						<input type="number" id="encore-month-day" min="1" max="31" name="encore[month_day]" value="<?php echo esc_attr( $config['month_day'] ); ?>" class="small-text">
					</p>
					<p>
						<label><input type="radio" name="encore[month_mode]" value="weekday" <?php checked( 'weekday' === ( $config['month_mode'] ?? '' ) ); ?>>
							<?php esc_html_e( 'On the', 'encore-events' ); ?>
						</label>
						<label class="screen-reader-text" for="encore-week-position"><?php esc_html_e( 'Week of the month', 'encore-events' ); ?></label>
						<select id="encore-week-position" name="encore[month_week_position]">
							<?php foreach ( $this->week_position_labels() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( (string) $config['month_week_position'], (string) $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<label class="screen-reader-text" for="encore-month-weekday"><?php esc_html_e( 'Weekday', 'encore-events' ); ?></label>
						<select id="encore-month-weekday" name="encore[month_weekday]">
							<?php foreach ( $this->weekday_labels() as $iso => $label ) : ?>
								<option value="<?php echo esc_attr( $iso ); ?>" <?php selected( (string) $config['month_weekday'], (string) $iso ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p class="description" data-encore-for="bimonthly"><?php esc_html_e( 'Every two months.', 'encore-events' ); ?></p>
				</fieldset>

				<fieldset class="encore-field-group" data-encore-for="custom">
					<legend><?php esc_html_e( 'Custom schedule', 'encore-events' ); ?></legend>
					<p>
						<label for="encore-interval"><?php esc_html_e( 'Every', 'encore-events' ); ?></label>
						<input type="number" id="encore-interval" min="0" name="encore[interval]" value="<?php echo esc_attr( $config['interval'] ); ?>" class="small-text">
						<label class="screen-reader-text" for="encore-unit"><?php esc_html_e( 'Interval unit', 'encore-events' ); ?></label>
						<select id="encore-unit" name="encore[unit]">
							<option value="days" <?php selected( $config['unit'], 'days' ); ?>><?php esc_html_e( 'days', 'encore-events' ); ?></option>
							<option value="weeks" <?php selected( $config['unit'], 'weeks' ); ?>><?php esc_html_e( 'weeks', 'encore-events' ); ?></option>
							<option value="months" <?php selected( $config['unit'], 'months' ); ?>><?php esc_html_e( 'months', 'encore-events' ); ?></option>
						</select>
					</p>
					<p>
						<label for="encore-custom-dates"><?php esc_html_e( 'And/or hand-picked dates (one per line, YYYY-MM-DD)', 'encore-events' ); ?></label><br>
						<textarea id="encore-custom-dates" name="encore[custom_dates]" rows="3" cols="30"><?php echo esc_textarea( implode( "\n", (array) $config['custom_dates'] ) ); ?></textarea>
					</p>
				</fieldset>

				<p class="encore-recurring-only">
					<label for="encore-start-date"><?php esc_html_e( 'Start date', 'encore-events' ); ?></label>
					<input type="date" id="encore-start-date" name="encore[start_date]" value="<?php echo esc_attr( $config['start_date'] ); ?>">
				</p>

				<div id="encore-preview-output" class="encore-recurring-only" aria-live="polite">
					<?php $this->render_preview( $post->ID, $config ); ?>
				</div>
			</fieldset>

			<fieldset class="encore-recurring-only">
				<legend><strong><?php esc_html_e( 'End', 'encore-events' ); ?></strong></legend>
				<p>
					<label><input type="radio" name="encore[end_type]" value="date" <?php checked( $config['end_type'], 'date' ); ?>> <?php esc_html_e( 'End date', 'encore-events' ); ?></label>
					<label class="screen-reader-text" for="encore-end-date"><?php esc_html_e( 'End date', 'encore-events' ); ?></label>
					<input type="date" id="encore-end-date" name="encore[end_date]" value="<?php echo esc_attr( $config['end_date'] ); ?>">
				</p>
				<p>
					<label><input type="radio" name="encore[end_type]" value="count" <?php checked( $config['end_type'], 'count' ); ?>> <?php esc_html_e( 'Number of occurrences', 'encore-events' ); ?></label>
					<label class="screen-reader-text" for="encore-end-count"><?php esc_html_e( 'Number of occurrences', 'encore-events' ); ?></label>
					<input type="number" id="encore-end-count" min="1" name="encore[end_count]" value="<?php echo esc_attr( $config['end_count'] ); ?>" class="small-text">
				</p>
				<p>
					<label><input type="radio" name="encore[end_type]" value="unlimited" <?php checked( $config['end_type'], 'unlimited' ); ?>> <?php esc_html_e( 'Unlimited (requires WP-Cron)', 'encore-events' ); ?></label>
				</p>
			</fieldset>

			<fieldset class="encore-recurring-only">
				<legend><strong><?php esc_html_e( 'Creation mode', 'encore-events' ); ?></strong></legend>
				<p>
					<label><input type="radio" name="encore[creation_mode]" value="now" <?php checked( $config['creation_mode'], 'now' ); ?>>
						<?php esc_html_e( 'Immediately', 'encore-events' ); ?>
					</label>
				</p>
				<p>
					<label><input type="radio" name="encore[creation_mode]" value="cron" <?php checked( $config['creation_mode'], 'cron' ); ?>>
						<?php esc_html_e( 'WP-Cron', 'encore-events' ); ?>
					</label>
				</p>
				<div class="encore-field-group" data-encore-for="cron-mode">
					<p>
						<label for="encore-window-value"><?php esc_html_e( 'Create events this far ahead', 'encore-events' ); ?></label>
						<input type="number" id="encore-window-value" min="1" name="encore[rolling_window_value]" value="<?php echo esc_attr( $config['rolling_window_value'] ); ?>" class="small-text">
						<label class="screen-reader-text" for="encore-window-unit"><?php esc_html_e( 'Rolling window unit', 'encore-events' ); ?></label>
						<select id="encore-window-unit" name="encore[rolling_window_unit]">
							<option value="days" <?php selected( $config['rolling_window_unit'], 'days' ); ?>><?php esc_html_e( 'days', 'encore-events' ); ?></option>
							<option value="weeks" <?php selected( $config['rolling_window_unit'], 'weeks' ); ?>><?php esc_html_e( 'weeks', 'encore-events' ); ?></option>
							<option value="months" <?php selected( $config['rolling_window_unit'], 'months' ); ?>><?php esc_html_e( 'months', 'encore-events' ); ?></option>
						</select>
					</p>
					<p>
						<label><input type="checkbox" name="encore[hard_limit_unlimited]" value="1" <?php checked( 'unlimited' === $config['hard_limit'] ); ?>> <?php esc_html_e( 'Unlimited', 'encore-events' ); ?></label>
						<label for="encore-hard-limit"><?php esc_html_e( 'or a hard limit on total recurring events', 'encore-events' ); ?></label>
						<input type="number" id="encore-hard-limit" min="1" name="encore[hard_limit]" value="<?php echo esc_attr( 'unlimited' === $config['hard_limit'] ? '' : $config['hard_limit'] ); ?>" class="small-text">
					</p>
				</div>
			</fieldset>

			<fieldset class="encore-recurring-only">
				<legend><strong><?php esc_html_e( 'New recurring event status', 'encore-events' ); ?></strong></legend>
				<p>
					<label><input type="radio" name="encore[clone_status]" value="publish" <?php checked( $config['clone_status'], 'publish' ); ?>> <?php esc_html_e( 'Published', 'encore-events' ); ?></label>
					<label><input type="radio" name="encore[clone_status]" value="draft" <?php checked( $config['clone_status'], 'draft' ); ?>> <?php esc_html_e( 'Draft', 'encore-events' ); ?></label>
				</p>
			</fieldset>

			<fieldset class="encore-recurring-only">
				<legend><strong><?php esc_html_e( 'Exclusions', 'encore-events' ); ?></strong></legend>
				<fieldset>
					<legend><?php esc_html_e( 'US holidays to exclude', 'encore-events' ); ?></legend>
					<?php foreach ( $holidays as $key => $rule ) : ?>
						<label>
							<input type="checkbox" name="encore[holidays][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, (array) $config['holidays'], true ) ); ?>>
							<?php echo esc_html( $rule['label'] ); ?>
						</label><br>
					<?php endforeach; ?>
				</fieldset>
				<p>
					<label><input type="checkbox" name="encore[observed]" value="1" <?php checked( ! empty( $config['observed'] ) ); ?>> <?php esc_html_e( 'Also exclude the observed date when a holiday falls on a weekend', 'encore-events' ); ?></label>
				</p>
				<p>
					<label for="encore-custom-excluded"><?php esc_html_e( 'Custom excluded dates (one per line, YYYY-MM-DD)', 'encore-events' ); ?></label><br>
					<textarea id="encore-custom-excluded" name="encore[custom_excluded_dates]" rows="3" cols="30"><?php echo esc_textarea( implode( "\n", (array) $config['custom_excluded_dates'] ) ); ?></textarea>
				</p>
			</fieldset>

			<fieldset<?php echo $is_original ? '' : ' class="encore-recurring-only"'; ?>>
				<legend><strong><?php esc_html_e( 'Series status', 'encore-events' ); ?></strong></legend>
				<p>
					<?php if ( $last_run ) : ?>
						<?php
						printf(
							/* translators: 1: date and time, 2: created count, 3: skipped count. */
							esc_html__( 'Last run %1$s: %2$d created, %3$d skipped.', 'encore-events' ),
							esc_html( wp_date( 'Y-m-d H:i', $last_run['time'] ) ),
							(int) $last_run['created'],
							(int) $last_run['skipped']
						);
						?>
					<?php else : ?>
						<?php esc_html_e( 'This series has not generated any recurring events yet.', 'encore-events' ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $last_error ) : ?>
					<p class="encore-error">
						<?php
						printf(
							/* translators: 1: date and time, 2: error message. */
							esc_html__( 'Last error (%1$s): %2$s', 'encore-events' ),
							esc_html( wp_date( 'Y-m-d H:i', $last_error['time'] ) ),
							esc_html( $last_error['message'] )
						);
						?>
					</p>
				<?php endif; ?>
				<p>
					<input type="hidden" id="encore-run-now-flag" name="encore_run_now_inline" value="">
					<button type="submit" class="button" id="encore-save-and-create-events" name="encore_run_now_inline" value="1"><?php esc_html_e( 'Save and create events', 'encore-events' ); ?></button>
				</p>
			</fieldset>

			<fieldset<?php echo $is_original ? '' : ' class="encore-recurring-only"'; ?>>
				<legend><strong><?php esc_html_e( 'Update future recurring events', 'encore-events' ); ?></strong></legend>
				<p class="description"><?php esc_html_e( 'Copies this event\'s saved content and settings to its upcoming recurring events. Recurring events edited separately are skipped. Nothing is copied until the button is clicked.', 'encore-events' ); ?></p>
				<p>
					<label>
						<input type="checkbox" name="encore[apply_changes_enabled]" value="1" <?php checked( ! empty( $config['apply_changes_enabled'] ) ); ?>>
						<?php esc_html_e( 'Show the Update future recurring events button', 'encore-events' ); ?>
					</label>
				</p>
				<?php if ( ! empty( $config['apply_changes_enabled'] ) && Encore_Series::is_original( $post->ID ) ) : ?>
					<p>
						<a class="button" href="<?php echo esc_url( self::apply_changes_url( $post->ID ) ); ?>" data-encore-confirm="<?php esc_attr_e( 'Copy this event\'s saved content to its upcoming recurring events? Recurring events edited separately are skipped, and unsaved changes on this screen are not included.', 'encore-events' ); ?>"><?php esc_html_e( 'Update future recurring events', 'encore-events' ); ?></a>
					</p>
				<?php endif; ?>
			</fieldset>
		</div>
		<?php
	}

	/**
	 * The nonce-protected admin-post URL behind "Apply changes."
	 *
	 * @param int $original_id Original post ID.
	 * @return string
	 */
	public static function apply_changes_url( $original_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'      => 'encore_apply_changes',
					'original_id' => (int) $original_id,
				),
				admin_url( 'admin-post.php' )
			),
			'encore_apply_changes_' . (int) $original_id
		);
	}

	/**
	 * The nonce-protected admin-post URL behind a clone's "Detach from
	 * series" link (item 7d).
	 *
	 * @param int $clone_id Clone post ID.
	 * @return string
	 */
	public static function detach_url( $clone_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'encore_detach',
					'clone_id' => (int) $clone_id,
				),
				admin_url( 'admin-post.php' )
			),
			'encore_detach_' . (int) $clone_id
		);
	}

	/**
	 * Handle a clone's "Detach from series" link (item 7d). Same handler
	 * shape as "Apply changes": a nonce-protected admin-post link, never a
	 * form of its own (Decision 35).
	 */
	public function handle_detach() {
		$clone_id = isset( $_REQUEST['clone_id'] ) ? absint( $_REQUEST['clone_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified on the next line, and it is keyed to this ID.
		check_admin_referer( 'encore_detach_' . $clone_id );

		if ( ! $clone_id || 'tribe_events' !== get_post_type( $clone_id ) || ! Encore_Series::is_clone( $clone_id ) || ! current_user_can( 'edit_post', $clone_id ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		if ( ! Encore_Series::is_detached( $clone_id ) ) {
			Encore_Cloner::mark_detached( $clone_id );
		}

		wp_safe_redirect( add_query_arg( 'encore_detached', 1, get_edit_post_link( $clone_id, 'raw' ) ) );
		exit;
	}

	/**
	 * Render the preview of dates to create and skip.
	 *
	 * @param int   $original_id Original post ID.
	 * @param array $config      Series config (saved, or submitted for an AJAX preview).
	 */
	private function render_preview( $original_id, array $config ) {
		$preview = $this->build_preview( $original_id, $config );
		if ( ! empty( $preview['error'] ) ) {
			echo '<p class="encore-error">' . esc_html( $preview['error'] ) . '</p>';
			return;
		}

		$created_count = count( $preview['included'] );
		$skipped_count = count( $preview['skipped'] );
		?>
		<p>
			<?php if ( $created_count > 0 ) : ?>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of dates that will be created, 2: number skipped. */
						_n(
							'%1$d date will be created, %2$d skipped:',
							'%1$d dates will be created, %2$d skipped:',
							$created_count,
							'encore-events'
						),
						$created_count,
						$skipped_count
					)
				);
				?>
			<?php else : ?>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of dates skipped. */
						__( '0 dates will be created, %d skipped', 'encore-events' ),
						$skipped_count
					)
				);
				?>
			<?php endif; ?>
		</p>
		<?php if ( $created_count > 0 ) : ?>
			<p><?php echo esc_html( implode( ', ', array_slice( $preview['included'], 0, 30 ) ) ); ?><?php echo $created_count > 30 ? esc_html__( ', and more', 'encore-events' ) : ''; ?></p>
		<?php endif; ?>
		<?php if ( $skipped_count > 0 ) : ?>
			<p><strong><?php esc_html_e( 'Will skip:', 'encore-events' ); ?></strong></p>
			<ul>
				<?php foreach ( array_slice( $preview['skipped'], 0, 30, true ) as $date => $reason ) : ?>
					<li>
						<?php
						/* translators: 1: date, 2: reason the date is skipped. */
						echo esc_html( sprintf( __( '%1$s: %2$s', 'encore-events' ), $date, $reason ) );
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
	}

	/**
	 * Compute the preview with the generator's own plan, so it lists what
	 * the next runs would create (dates already created are left out),
	 * capped at 60 dates.
	 *
	 * @param int   $original_id Original post ID.
	 * @param array $config      Series config.
	 * @return array{included:string[], skipped:array<string,string>, error:?string}
	 */
	private function build_preview( $original_id, array $config ) {
		$plan = Encore_Generator::plan( $original_id, $config );
		if ( $plan['error'] ) {
			return array(
				'included' => array(),
				'skipped'  => array(),
				'error'    => $plan['error'],
			);
		}

		$cap                      = 60;
		$max_new                  = ( 'cron' === $config['creation_mode'] && null !== $plan['max_new'] ) ? min( $cap, $plan['max_new'] ) : $cap;
		$config['existing_count'] = $plan['existing_count'];

		$result          = Encore_Recurrence::generate( $config, $plan['exclusions'], $plan['tz'], $plan['after'], $plan['window_end'], $max_new );
		$result['error'] = null;
		return $result;
	}

	/**
	 * AJAX: re-render the preview for the submitted (unsaved) config.
	 */
	public function ajax_preview() {
		check_ajax_referer( 'encore_preview', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || 'tribe_events' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'encore-events' ) ), 403 );
		}

		$raw    = isset( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is cast or whitelisted in sanitize_config() below before use.
		$config = self::sanitize_config( is_array( $raw ) ? $raw : array() );

		ob_start();
		$this->render_preview( $post_id, $config );
		$html = ob_get_clean();

		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * Save the series config from the edit screen. Generation itself waits
	 * for wp_after_insert_post: TEC writes the event's own dates on the
	 * generic save_post hook, which runs after this one, so generating here
	 * would read the original's previous (or, for a new event, missing)
	 * dates.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save( $post_id, $post ) {
		if ( ! isset( $_POST['encore_meta_box_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['encore_meta_box_nonce'] ) ), 'encore_meta_box_save_' . $post_id )
		) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( Encore_Series::is_clone( $post_id ) ) {
			// A clone can never become an original; an edit here detaches it instead.
			if ( ! Encore_Cloner::is_writing() ) {
				Encore_Cloner::mark_detached( $post_id );
			}
			return;
		}
		if ( ! isset( $_POST['encore'] ) || ! is_array( $_POST['encore'] ) ) {
			return;
		}

		$raw    = wp_unslash( $_POST['encore'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is cast or whitelisted in sanitize_config() below before use.
		$config = self::sanitize_config( $raw );

		// "None" never turns an ordinary event into a series original. An
		// existing original keeps its config and clones but generates nothing.
		$no_recurrence = 'none' === $config['ui_pattern'];
		if ( $no_recurrence && ! Encore_Series::is_original( $post_id ) ) {
			return;
		}

		if ( is_wp_error( Encore_Series::save_config( $post_id, $config ) ) ) {
			return;
		}

		if ( in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) {
			return;
		}

		$run_now = ! empty( $_POST['encore_run_now_inline'] );
		if ( ! $no_recurrence && ( 'now' === $config['creation_mode'] || $run_now ) && self::can_generate( $post_id, $config ) ) {
			$this->pending_generation[ $post_id ] = $run_now ? 'manual' : 'now';
		}
	}

	/**
	 * Run generation queued by save(), once the original's own dates, meta,
	 * and terms are all saved.
	 *
	 * @param int $post_id Post ID.
	 */
	public function maybe_generate_after_save( $post_id ) {
		if ( empty( $this->pending_generation[ $post_id ] ) ) {
			return;
		}
		$mode = $this->pending_generation[ $post_id ];
		unset( $this->pending_generation[ $post_id ] );
		Encore_Generator::run( $post_id, $mode );
	}

	/**
	 * Whether the current user may generate recurring events for a series.
	 * Generation creates events as the original's author, so a series that
	 * creates Published events needs the capability to publish events, and
	 * every series needs the capability to edit the original.
	 *
	 * @param int   $original_id Original post ID.
	 * @param array $config      Series config.
	 * @return bool
	 */
	public static function can_generate( $original_id, array $config ) {
		if ( ! current_user_can( 'edit_post', $original_id ) ) {
			return false;
		}
		$type = get_post_type_object( 'tribe_events' );
		if ( 'draft' !== $config['clone_status'] && $type && ! current_user_can( $type->cap->publish_posts ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Whitelist and cast every field of a submitted (or AJAX-previewed)
	 * recurrence config. Never trusts raw POST values past this point.
	 *
	 * @param array $raw Unslashed submitted config.
	 * @return array
	 */
	public static function sanitize_config( array $raw ) {
		$config = Encore_Series::default_config();

		// Five UI pattern choices map onto three stored patterns with an
		// interval (Decision 23); the translation happens once, here.
		$ui_pattern = in_array( $raw['pattern'] ?? '', array_keys( self::pattern_options() ), true ) ? $raw['pattern'] : 'weekly';
		$month_mode = ( 'weekday' === ( $raw['month_mode'] ?? 'date' ) ) ? 'monthly_weekday' : 'monthly_date';

		switch ( $ui_pattern ) {
			case 'none':
				$config['pattern'] = 'none'; // Generates nothing (see Encore_Recurrence::candidates()).
				break;
			case 'daily':
				$config['pattern']  = 'daily';
				$config['interval'] = 1; // "Every N days" is the Custom pattern.
				break;
			case 'weekly':
				$config['pattern']  = 'weekly';
				$config['interval'] = 1;
				break;
			case 'biweekly':
				$config['pattern']  = 'weekly';
				$config['interval'] = 2;
				break;
			case 'monthly':
				$config['pattern']  = $month_mode;
				$config['interval'] = 1;
				break;
			case 'bimonthly':
				$config['pattern']  = $month_mode;
				$config['interval'] = 2;
				break;
			case 'custom':
				$config['pattern']  = 'custom';
				$config['interval'] = isset( $raw['interval'] ) ? max( 0, min( 520, (int) $raw['interval'] ) ) : 0;
				$config['unit']     = in_array( $raw['unit'] ?? '', array( 'days', 'weeks', 'months' ), true ) ? $raw['unit'] : 'days';
				break;
		}
		$config['ui_pattern'] = $ui_pattern;
		$config['month_mode'] = ( 'weekday' === ( $raw['month_mode'] ?? 'date' ) ) ? 'weekday' : 'date';

		$days                          = array_map( 'intval', (array) ( $raw['days_of_week'] ?? array() ) );
		$config['days_of_week']        = array_values( array_unique( array_filter( $days, array( __CLASS__, 'is_iso_weekday' ) ) ) );
		$config['month_day']           = isset( $raw['month_day'] ) ? max( 1, min( 31, (int) $raw['month_day'] ) ) : $config['month_day'];
		$config['month_weekday']       = isset( $raw['month_weekday'] ) ? max( 1, min( 7, (int) $raw['month_weekday'] ) ) : $config['month_weekday'];
		$config['month_week_position'] = ( 'last' === ( $raw['month_week_position'] ?? '' ) ) ? 'last' : max( 1, min( 4, (int) ( $raw['month_week_position'] ?? 1 ) ) );

		$config['custom_dates'] = self::parse_date_lines( $raw['custom_dates'] ?? '' );
		$config['start_date']   = self::sanitize_date( $raw['start_date'] ?? '', $config['start_date'] );

		$config['end_type']  = in_array( $raw['end_type'] ?? '', array( 'date', 'count', 'unlimited' ), true ) ? $raw['end_type'] : $config['end_type'];
		$config['end_date']  = self::sanitize_date( $raw['end_date'] ?? '', '' );
		$config['end_count'] = isset( $raw['end_count'] ) ? max( 1, min( 1000, (int) $raw['end_count'] ) ) : $config['end_count'];
		if ( 'date' === $config['end_type'] && '' === $config['end_date'] ) {
			$config['end_type'] = 'count'; // An end date that is missing or invalid is no end at all.
		}

		$config['creation_mode'] = in_array( $raw['creation_mode'] ?? '', array( 'now', 'cron' ), true ) ? $raw['creation_mode'] : $config['creation_mode'];
		if ( 'now' === $config['creation_mode'] && 'unlimited' === $config['end_type'] ) {
			$config['end_type'] = 'count'; // "Immediately" cannot be Unlimited; fall back instead of discarding the save.
		}

		$config['clone_status'] = in_array( $raw['clone_status'] ?? '', array( 'publish', 'draft' ), true ) ? $raw['clone_status'] : $config['clone_status'];

		$valid_holiday_keys              = array_keys( Encore_Holidays::get_definitions() );
		$config['holidays']              = array_values( array_intersect( (array) ( $raw['holidays'] ?? array() ), $valid_holiday_keys ) );
		$config['observed']              = ! empty( $raw['observed'] );
		$config['custom_excluded_dates'] = self::parse_date_lines( $raw['custom_excluded_dates'] ?? '' );

		if ( isset( $raw['rolling_window_value'] ) || isset( $raw['rolling_window_unit'] ) ) {
			list( $config['rolling_window_value'], $config['rolling_window_unit'] ) = Encore_Series::clamp_rolling_window(
				$raw['rolling_window_value'] ?? $config['rolling_window_value'],
				$raw['rolling_window_unit'] ?? $config['rolling_window_unit']
			);
		}
		$config['hard_limit'] = ! empty( $raw['hard_limit_unlimited'] ) ? 'unlimited' : ( isset( $raw['hard_limit'] ) && '' !== $raw['hard_limit'] ? max( 1, (int) $raw['hard_limit'] ) : 'unlimited' );

		$config['apply_changes_enabled'] = ! empty( $raw['apply_changes_enabled'] );

		return $config;
	}

	/**
	 * Whether a value is an ISO-8601 weekday number (1 Monday through 7 Sunday).
	 *
	 * @param int $day Weekday number.
	 * @return bool
	 */
	public static function is_iso_weekday( $day ) {
		return $day >= 1 && $day <= 7;
	}

	/**
	 * Parse a one-date-per-line textarea into valid, unique, sorted Y-m-d dates.
	 *
	 * @param string $raw Textarea value.
	 * @return string[]
	 */
	public static function parse_date_lines( $raw ) {
		$dates = array();
		foreach ( preg_split( '/[\r\n]+/', (string) $raw ) as $line ) {
			$date = self::sanitize_date( $line, '' );
			if ( '' !== $date ) {
				$dates[] = $date;
			}
		}
		$dates = array_values( array_unique( $dates ) );
		sort( $dates );
		return $dates;
	}

	/**
	 * A real calendar date in Y-m-d form, or the fallback. "2026-02-31"
	 * matches the pattern but is not a date, so it is rejected instead of
	 * rolling over into March.
	 *
	 * @param string $raw      Submitted value.
	 * @param string $fallback Value to return when $raw is not a date.
	 * @return string
	 */
	public static function sanitize_date( $raw, $fallback ) {
		$raw = trim( (string) $raw );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $raw;
		}
		return $fallback;
	}

	/**
	 * Handle "Apply changes to future recurring events" (a nonce-protected
	 * link to admin-post.php).
	 */
	public function handle_apply_changes() {
		$original_id = isset( $_REQUEST['original_id'] ) ? absint( $_REQUEST['original_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified on the next line, and it is keyed to this ID.
		check_admin_referer( 'encore_apply_changes_' . $original_id );

		if ( ! $original_id || 'tribe_events' !== get_post_type( $original_id ) || ! Encore_Series::is_original( $original_id ) || ! current_user_can( 'edit_post', $original_id ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		$config = Encore_Series::get_config( $original_id );
		if ( empty( $config['apply_changes_enabled'] ) ) {
			// The button is not rendered when this is off; the server re-checks
			// the same setting before doing anything (Decision 29).
			wp_die( esc_html__( '"Update future recurring events" is turned off for this series.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		$count = Encore_Cloner::apply_changes_to_future( $original_id );
		$args  = is_wp_error( $count ) ? array( 'encore_apply_busy' => 1 ) : array( 'encore_applied' => (int) $count );

		wp_safe_redirect( add_query_arg( $args, get_edit_post_link( $original_id, 'raw' ) ) );
		exit;
	}

	/**
	 * Result notices for "Apply changes" on the original's edit screen.
	 */
	public function render_notices() {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || 'tribe_events' !== $screen->post_type ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only, decides only which notice to print.
		if ( isset( $_GET['encore_applied'] ) ) {
			$count = absint( $_GET['encore_applied'] );
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of recurring events updated. */
						_n( '%d upcoming recurring event updated.', '%d upcoming recurring events updated.', $count, 'encore-events' ),
						$count
					)
				)
			);
		} elseif ( isset( $_GET['encore_apply_busy'] ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Upcoming recurring events were not updated because this series is busy creating recurring events. Try again in a moment.', 'encore-events' )
			);
		} elseif ( isset( $_GET['encore_detached'] ) ) {
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html__( 'This recurring event was detached from its series.', 'encore-events' )
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Pattern choices shown in the meta box.
	 *
	 * @return array<string,string>
	 */
	private static function pattern_options() {
		return array(
			'none'      => __( 'None', 'encore-events' ),
			'daily'     => __( 'Daily', 'encore-events' ),
			'weekly'    => __( 'Weekly', 'encore-events' ),
			'biweekly'  => __( 'Biweekly (every 2 weeks)', 'encore-events' ),
			'monthly'   => __( 'Monthly', 'encore-events' ),
			'bimonthly' => __( 'Bimonthly (every 2 months)', 'encore-events' ),
			'custom'    => __( 'Custom', 'encore-events' ),
		);
	}

	/**
	 * Weekday labels keyed by ISO-8601 weekday number.
	 *
	 * @return array<int,string>
	 */
	private function weekday_labels() {
		return array(
			1 => __( 'Monday', 'encore-events' ),
			2 => __( 'Tuesday', 'encore-events' ),
			3 => __( 'Wednesday', 'encore-events' ),
			4 => __( 'Thursday', 'encore-events' ),
			5 => __( 'Friday', 'encore-events' ),
			6 => __( 'Saturday', 'encore-events' ),
			7 => __( 'Sunday', 'encore-events' ),
		);
	}

	/**
	 * Week-of-month labels.
	 *
	 * @return array<int|string,string>
	 */
	private function week_position_labels() {
		return array(
			1      => __( '1st', 'encore-events' ),
			2      => __( '2nd', 'encore-events' ),
			3      => __( '3rd', 'encore-events' ),
			4      => __( '4th', 'encore-events' ),
			'last' => __( 'Last', 'encore-events' ),
		);
	}
}
