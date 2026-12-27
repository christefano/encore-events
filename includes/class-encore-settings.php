<?php
/**
 * Settings page, built on the Settings API. Stores every option in the
 * single 'encore_settings' array option, sanitized on save.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sitewide defaults.
 */
class Encore_Settings {

	const OPTION_KEY = 'encore_settings';

	/**
	 * Singleton instance.
	 *
	 * @var Encore_Settings|null
	 */
	private static $instance = null;

	/**
	 * The shared instance.
	 *
	 * @return Encore_Settings
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire the settings hooks.
	 */
	private function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'update_option_' . self::OPTION_KEY, array( $this, 'reschedule_cron' ), 10, 2 );
		add_action( 'add_option_' . self::OPTION_KEY, array( $this, 'reschedule_cron_on_add' ), 10, 2 );
	}

	/**
	 * Current settings merged over defaults. A pre-item-15 site stored only
	 * `default_rolling_window_weeks`; read it as value + unit "weeks" so an
	 * existing site keeps its default window unchanged.
	 *
	 * @return array
	 */
	public static function get_options() {
		$saved   = get_option( self::OPTION_KEY, array() );
		$saved   = is_array( $saved ) ? $saved : array();
		$options = array_merge( self::defaults(), $saved );

		if ( ! isset( $saved['default_rolling_window_value'] ) && isset( $saved['default_rolling_window_weeks'] ) ) {
			$options['default_rolling_window_value'] = (int) $saved['default_rolling_window_weeks'];
			$options['default_rolling_window_unit']  = 'weeks';
		}

		return $options;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'default_creation_mode'         => 'cron',
			'default_rolling_window_value'  => 8,
			'default_rolling_window_unit'   => 'weeks',
			'default_hard_limit'            => 'unlimited',
			'default_clone_status'          => 'publish',
			'default_observed'              => false,
			'default_apply_changes_enabled' => true,
			'sitewide_excluded_dates'       => array(),
			'cron_run_time'                 => '03:00',
			'log_retention'                 => 50,
		);
	}

	/**
	 * Register the option with its sanitize callback.
	 */
	public function register_settings() {
		register_setting(
			'encore_settings_group',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Sanitize the settings array. Accepts both the Settings form's shape
	 * (a `sitewide_excluded_dates_raw` textarea and a
	 * `default_hard_limit_unlimited` checkbox) and the stored shape, so an
	 * update_option() call with an already-clean array keeps its sitewide
	 * dates instead of silently erasing them.
	 *
	 * @param mixed $raw Submitted or stored settings.
	 * @return array
	 */
	public function sanitize( $raw ) {
		$raw      = is_array( $raw ) ? $raw : array();
		$defaults = self::defaults();

		$clean                          = array();
		$clean['default_creation_mode'] = in_array( $raw['default_creation_mode'] ?? '', array( 'now', 'cron' ), true ) ? $raw['default_creation_mode'] : $defaults['default_creation_mode'];

		if ( isset( $raw['default_rolling_window_value'] ) || isset( $raw['default_rolling_window_unit'] ) ) {
			list( $clean['default_rolling_window_value'], $clean['default_rolling_window_unit'] ) = Encore_Series::clamp_rolling_window(
				$raw['default_rolling_window_value'] ?? $defaults['default_rolling_window_value'],
				$raw['default_rolling_window_unit'] ?? $defaults['default_rolling_window_unit']
			);
		} elseif ( isset( $raw['default_rolling_window_weeks'] ) ) {
			// Legacy shape (a stored settings array from before item 15).
			list( $clean['default_rolling_window_value'], $clean['default_rolling_window_unit'] ) = Encore_Series::clamp_rolling_window( $raw['default_rolling_window_weeks'], 'weeks' );
		} else {
			$clean['default_rolling_window_value'] = $defaults['default_rolling_window_value'];
			$clean['default_rolling_window_unit']  = $defaults['default_rolling_window_unit'];
		}

		if ( ! empty( $raw['default_hard_limit_unlimited'] ) ) {
			$clean['default_hard_limit'] = 'unlimited';
		} elseif ( isset( $raw['default_hard_limit'] ) && '' !== $raw['default_hard_limit'] && 'unlimited' !== $raw['default_hard_limit'] ) {
			$clean['default_hard_limit'] = max( 1, (int) $raw['default_hard_limit'] );
		} else {
			$clean['default_hard_limit'] = 'unlimited';
		}

		$clean['default_clone_status']          = in_array( $raw['default_clone_status'] ?? '', array( 'publish', 'draft' ), true ) ? $raw['default_clone_status'] : $defaults['default_clone_status'];
		$clean['default_observed']              = ! empty( $raw['default_observed'] );
		$clean['default_apply_changes_enabled'] = ! empty( $raw['default_apply_changes_enabled'] );

		if ( array_key_exists( 'sitewide_excluded_dates_raw', $raw ) ) {
			$clean['sitewide_excluded_dates'] = self::parse_sitewide_dates( (string) $raw['sitewide_excluded_dates_raw'] );
		} else {
			$clean['sitewide_excluded_dates'] = array();
			foreach ( (array) ( $raw['sitewide_excluded_dates'] ?? array() ) as $entry ) {
				$date = Encore_Meta_Box::sanitize_date( is_array( $entry ) ? ( $entry['date'] ?? '' ) : $entry, '' );
				if ( '' !== $date ) {
					$clean['sitewide_excluded_dates'][] = array(
						'date'  => $date,
						'label' => is_array( $entry ) && ! empty( $entry['label'] ) ? sanitize_text_field( $entry['label'] ) : __( 'Venue closure', 'encore-events' ),
					);
				}
			}
		}

		$clean['cron_run_time'] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) ( $raw['cron_run_time'] ?? '' ) ) ? $raw['cron_run_time'] : $defaults['cron_run_time'];
		$clean['log_retention'] = isset( $raw['log_retention'] ) ? max( 1, min( 1000, (int) $raw['log_retention'] ) ) : $defaults['log_retention'];

		return $clean;
	}

	/**
	 * Parse the sitewide excluded dates textarea: one "YYYY-MM-DD" or
	 * "YYYY-MM-DD Label" per line. Lines that are not a real date are dropped.
	 *
	 * @param string $text Textarea value.
	 * @return array<int,array{date:string,label:string}>
	 */
	public static function parse_sitewide_dates( $text ) {
		$dates = array();
		foreach ( preg_split( '/[\r\n]+/', $text ) as $line ) {
			if ( ! preg_match( '/^\s*(\d{4}-\d{2}-\d{2})(?:\s+(.+))?$/', $line, $m ) ) {
				continue;
			}
			$date = Encore_Meta_Box::sanitize_date( $m[1], '' );
			if ( '' === $date ) {
				continue;
			}
			$label   = isset( $m[2] ) ? sanitize_text_field( $m[2] ) : '';
			$dates[] = array(
				'date'  => $date,
				'label' => '' !== $label ? $label : __( 'Venue closure', 'encore-events' ),
			);
		}
		return $dates;
	}

	/**
	 * Reschedule the daily job at the saved run time. Runs only when the
	 * option actually changes, and never from inside sanitize().
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 */
	public function reschedule_cron( $old_value, $value ) {
		$old_time = is_array( $old_value ) ? ( $old_value['cron_run_time'] ?? '' ) : '';
		$new_time = is_array( $value ) ? ( $value['cron_run_time'] ?? '03:00' ) : '03:00';
		if ( $old_time !== $new_time || ! wp_next_scheduled( 'encore_daily_generate' ) ) {
			Encore_Cron::schedule( $new_time, true );
		}
	}

	/**
	 * Schedule the daily job when the option is first created.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 */
	public function reschedule_cron_on_add( $option, $value ) {
		unset( $option );
		$this->reschedule_cron( null, $value );
	}

	/**
	 * Render the Settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( ENCORE_CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		$options = self::get_options();
		$lines   = array();
		foreach ( (array) $options['sitewide_excluded_dates'] as $entry ) {
			$lines[] = $entry['date'] . ( ! empty( $entry['label'] ) ? ' ' . $entry['label'] : '' );
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( Encore_Admin_List::page_heading( 'settings' ) ); ?></h1>
			<?php Encore_Admin_Header::render_tabs( 'encore-settings' ); ?>
			<?php Encore_Admin_Header::render(); ?>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'encore_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Default creation mode', 'encore-events' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Default creation mode', 'encore-events' ); ?></legend>
								<label><input type="radio" name="encore_settings[default_creation_mode]" value="now" <?php checked( $options['default_creation_mode'], 'now' ); ?>> <?php esc_html_e( 'Immediately', 'encore-events' ); ?></label><br>
								<label><input type="radio" name="encore_settings[default_creation_mode]" value="cron" <?php checked( $options['default_creation_mode'], 'cron' ); ?>> <?php esc_html_e( 'WP-Cron', 'encore-events' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default: create events this far ahead', 'encore-events' ); ?></th>
						<td>
							<label class="screen-reader-text" for="encore-default-window-value"><?php esc_html_e( 'Default rolling window amount', 'encore-events' ); ?></label>
							<input type="number" id="encore-default-window-value" min="1" name="encore_settings[default_rolling_window_value]" value="<?php echo esc_attr( $options['default_rolling_window_value'] ); ?>" class="small-text">
							<label class="screen-reader-text" for="encore-default-window-unit"><?php esc_html_e( 'Default rolling window unit', 'encore-events' ); ?></label>
							<select id="encore-default-window-unit" name="encore_settings[default_rolling_window_unit]">
								<option value="days" <?php selected( $options['default_rolling_window_unit'], 'days' ); ?>><?php esc_html_e( 'days', 'encore-events' ); ?></option>
								<option value="weeks" <?php selected( $options['default_rolling_window_unit'], 'weeks' ); ?>><?php esc_html_e( 'weeks', 'encore-events' ); ?></option>
								<option value="months" <?php selected( $options['default_rolling_window_unit'], 'months' ); ?>><?php esc_html_e( 'months', 'encore-events' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default hard limit', 'encore-events' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Default hard limit', 'encore-events' ); ?></legend>
								<label><input type="checkbox" name="encore_settings[default_hard_limit_unlimited]" value="1" <?php checked( 'unlimited' === $options['default_hard_limit'] ); ?>> <?php esc_html_e( 'Unlimited', 'encore-events' ); ?></label>
								<label for="encore-default-hard-limit"><?php esc_html_e( 'or a number', 'encore-events' ); ?></label>
								<input type="number" id="encore-default-hard-limit" min="1" name="encore_settings[default_hard_limit]" value="<?php echo esc_attr( 'unlimited' === $options['default_hard_limit'] ? '' : $options['default_hard_limit'] ); ?>" class="small-text">
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default status for new recurring events', 'encore-events' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Default status for new recurring events', 'encore-events' ); ?></legend>
								<label><input type="radio" name="encore_settings[default_clone_status]" value="publish" <?php checked( $options['default_clone_status'], 'publish' ); ?>> <?php esc_html_e( 'Published', 'encore-events' ); ?></label><br>
								<label><input type="radio" name="encore_settings[default_clone_status]" value="draft" <?php checked( $options['default_clone_status'], 'draft' ); ?>> <?php esc_html_e( 'Draft', 'encore-events' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Observed dates', 'encore-events' ); ?></th>
						<td><label><input type="checkbox" name="encore_settings[default_observed]" value="1" <?php checked( ! empty( $options['default_observed'] ) ); ?>> <?php esc_html_e( 'Default new series to also exclude observed holiday dates', 'encore-events' ); ?></label>
							<p class="description">
							<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: link to the Tools tab */
										__( 'View holidays and observed dates under %s.', 'encore-events' ),
										'<a href="' . esc_url( admin_url( 'admin.php?page=encore-tools' ) ) . '">' . esc_html__( 'Tools', 'encore-events' ) . '</a>'
									),
									array( 'a' => array( 'href' => array() ) )
								);
							?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Update future recurring events button', 'encore-events' ); ?></th>
						<td>
							<label><input type="checkbox" name="encore_settings[default_apply_changes_enabled]" value="1" aria-describedby="encore-apply-changes-description" <?php checked( ! empty( $options['default_apply_changes_enabled'] ) ); ?>> <?php esc_html_e( 'Show the Update future recurring events button by default on a new series', 'encore-events' ); ?></label>
							<p class="description" id="encore-apply-changes-description"><?php esc_html_e( 'Each series can still turn this off or on for itself in its own meta box. The button never runs on its own either way.', 'encore-events' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="encore-sitewide-excluded"><?php esc_html_e( 'Sitewide excluded dates', 'encore-events' ); ?></label></th>
						<td>
							<textarea id="encore-sitewide-excluded" name="encore_settings[sitewide_excluded_dates_raw]" rows="5" cols="40" aria-describedby="encore-sitewide-description"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
							<p class="description" id="encore-sitewide-description"><?php esc_html_e( 'One per line: YYYY-MM-DD, optionally followed by a label (for example, a venue closure). Merged into every series.', 'encore-events' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="encore-cron-run-time"><?php esc_html_e( 'Daily cron run time', 'encore-events' ); ?></label></th>
						<td><input type="time" id="encore-cron-run-time" name="encore_settings[cron_run_time]" value="<?php echo esc_attr( $options['cron_run_time'] ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="encore-log-retention"><?php esc_html_e( 'Tools log retention (runs kept)', 'encore-events' ); ?></label></th>
						<td><input type="number" id="encore-log-retention" min="1" max="1000" name="encore_settings[log_retention]" value="<?php echo esc_attr( $options['log_retention'] ); ?>" class="small-text"></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
