<?php
/**
 * Tools page: cron status, the run log, a "Run now" button (runs every
 * WP-Cron series immediately), and a holiday calendar preview for a year.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tools page and its admin-post handlers.
 */
class Encore_Tools {

	/**
	 * Singleton instance.
	 *
	 * @var Encore_Tools|null
	 */
	private static $instance = null;

	/**
	 * The shared instance.
	 *
	 * @return Encore_Tools
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire the admin-post handlers.
	 */
	private function __construct() {
		add_action( 'admin_post_encore_run_now_all', array( $this, 'handle_run_now_all' ) );
		add_action( 'admin_post_encore_clear_log', array( $this, 'handle_clear_log' ) );
	}

	/**
	 * "Run now": run every WP-Cron series immediately.
	 */
	public function handle_run_now_all() {
		check_admin_referer( 'encore_run_now_all' );
		if ( ! current_user_can( ENCORE_CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		$ran = Encore_Cron::run_all( 'manual' );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => 'encore-tools',
					'encore_ran' => $ran,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * "Clear log".
	 */
	public function handle_clear_log() {
		check_admin_referer( 'encore_clear_log' );
		if ( ! current_user_can( ENCORE_CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		Encore_Log::clear();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => 'encore-tools',
					'encore_cleared' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the Tools page.
	 */
	public function render_page() {
		if ( ! current_user_can( ENCORE_CAP_SETTINGS ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( Encore_Admin_List::page_heading( 'tools' ) ); ?></h1>
			<?php Encore_Admin_Header::render_tabs( 'encore-tools' ); ?>
			<?php Encore_Admin_Header::render(); ?>

			<?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only, decides only which notice to print. ?>
			<?php if ( isset( $_GET['encore_ran'] ) ) : ?>
				<div class="notice notice-success is-dismissible" role="status"><p>
					<?php
					$ran = absint( $_GET['encore_ran'] );
					echo esc_html(
						sprintf(
							/* translators: %d: number of WP-Cron series run. */
							_n( '%d WP-Cron series was run. The run log below has the details.', '%d WP-Cron series were run. The run log below has the details.', $ran, 'encore-events' ),
							$ran
						)
					);
					?>
				</p></div>
			<?php endif; ?>
			<?php if ( ! empty( $_GET['encore_cleared'] ) ) : ?>
				<div class="notice notice-success is-dismissible" role="status"><p><?php esc_html_e( 'The run log was cleared.', 'encore-events' ); ?></p></div>
			<?php endif; ?>
			<?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

			<h2><?php esc_html_e( 'Cron status', 'encore-events' ); ?></h2>
			<?php $this->render_cron_status(); ?>

			<h2><?php esc_html_e( 'Run log', 'encore-events' ); ?></h2>
			<?php $this->render_run_log(); ?>

			<h2 id="encore-holiday-preview"><?php esc_html_e( 'Holiday calendar preview', 'encore-events' ); ?></h2>
			<?php $this->render_holiday_preview(); ?>
		</div>
		<?php
	}

	/**
	 * Next run, the DISABLE_WP_CRON warning, and "Run now."
	 */
	private function render_cron_status() {
		$next = wp_next_scheduled( 'encore_daily_generate' );
		?>
		<p>
			<?php if ( $next ) : ?>
				<?php
				printf(
					/* translators: %s: date and time. */
					esc_html__( 'Next scheduled run: %s', 'encore-events' ),
					esc_html( wp_date( 'Y-m-d H:i', $next ) )
				);
				?>
			<?php else : ?>
				<?php esc_html_e( 'No run is scheduled. Encore restores the daily schedule on the next admin page load.', 'encore-events' ); ?>
			<?php endif; ?>
		</p>
		<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
			<div class="notice notice-warning inline"><p>
				<?php esc_html_e( 'DISABLE_WP_CRON is set, so WP-Cron runs only when a server cron job requests wp-cron.php. Recurring events keep generating only while such a job runs on a schedule (hourly, for example).', 'encore-events' ); ?>
			</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'encore_run_now_all' ); ?>
			<input type="hidden" name="action" value="encore_run_now_all">
			<?php submit_button( __( 'Run now', 'encore-events' ), 'secondary', 'encore-run-now-all', false ); ?>
		</form>
		<?php
	}

	/**
	 * Human label for a run mode.
	 *
	 * @param string $mode Stored mode.
	 * @return string
	 */
	private function mode_label( $mode ) {
		$labels = array(
			'now'    => __( 'Immediately', 'encore-events' ),
			'cron'   => __( 'WP-Cron', 'encore-events' ),
			'manual' => __( 'Run now', 'encore-events' ),
		);
		return $labels[ $mode ] ?? (string) $mode;
	}

	/**
	 * The run log table. A failed run is marked in text ("Failed:") as well
	 * as in color, so the highlight never depends on color alone.
	 */
	private function render_run_log() {
		$log = Encore_Log::get_log();
		if ( empty( $log ) ) {
			echo '<p>' . esc_html__( 'No runs recorded yet.', 'encore-events' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped encore-run-log">
			<caption class="screen-reader-text"><?php esc_html_e( 'Run log, newest first', 'encore-events' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Time', 'encore-events' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Series', 'encore-events' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Mode', 'encore-events' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Created', 'encore-events' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Skipped', 'encore-events' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Result', 'encore-events' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $log as $entry ) : ?>
					<?php $series_id = (int) ( $entry['series_id'] ?? 0 ); ?>
					<tr<?php echo ! empty( $entry['error'] ) ? ' class="encore-failed"' : ''; ?>>
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ) ); ?></td>
						<td>
							<?php if ( $series_id && get_post( $series_id ) ) : ?>
								<a href="<?php echo esc_url( (string) get_edit_post_link( $series_id ) ); ?>"><?php echo esc_html( get_the_title( $series_id ) ); ?></a>
							<?php else : ?>
								<span aria-hidden="true">&mdash;</span><span class="screen-reader-text"><?php esc_html_e( 'None', 'encore-events' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $this->mode_label( $entry['mode'] ?? '' ) ); ?></td>
						<td><?php echo (int) $entry['created']; ?></td>
						<td><?php echo (int) $entry['skipped']; ?></td>
						<td>
							<?php
							if ( ! empty( $entry['error'] ) ) {
								/* translators: %s: error message. */
								echo esc_html( sprintf( __( 'Failed: %s', 'encore-events' ), $entry['error'] ) );
							} else {
								esc_html_e( 'OK', 'encore-events' );
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
			<?php wp_nonce_field( 'encore_clear_log' ); ?>
			<input type="hidden" name="action" value="encore_clear_log">
			<?php submit_button( __( 'Clear log', 'encore-events' ), 'delete', 'encore-clear-log', false ); ?>
		</form>
		<?php
	}

	/**
	 * The holiday table for one year (1900 through 2200).
	 */
	private function render_holiday_preview() {
		$year = isset( $_GET['encore_holiday_year'] ) ? absint( $_GET['encore_holiday_year'] ) : (int) wp_date( 'Y' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only year selector.
		$year = max( 1900, min( 2200, $year ) );
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="encore-tools">
			<label for="encore-holiday-year"><?php esc_html_e( 'Year', 'encore-events' ); ?></label>
			<input type="number" id="encore-holiday-year" name="encore_holiday_year" min="1900" max="2200" value="<?php echo esc_attr( $year ); ?>" class="small-text">
			<?php submit_button( __( 'Show', 'encore-events' ), 'secondary', '', false ); ?>
		</form>
		<table class="widefat striped" style="margin-top:8px;max-width:600px;">
			<caption class="screen-reader-text">
				<?php
				/* translators: %d: year. */
				echo esc_html( sprintf( __( 'Holidays in %d', 'encore-events' ), $year ) );
				?>
			</caption>
			<thead><tr><th scope="col"><?php esc_html_e( 'Holiday', 'encore-events' ); ?></th><th scope="col"><?php esc_html_e( 'Date', 'encore-events' ); ?></th><th scope="col"><?php esc_html_e( 'Observed', 'encore-events' ); ?></th></tr></thead>
			<tbody>
				<?php
				foreach ( Encore_Holidays::get_definitions() as $rule ) :
					$date     = Encore_Holidays::date_for_rule( $rule, $year );
					$observed = ( $date && ! empty( $rule['observed'] ) ) ? Encore_Holidays::observed_date( $date ) : null;
					?>
					<tr>
						<td><?php echo esc_html( $rule['label'] ); ?></td>
						<td><?php echo $date ? esc_html( wp_date( 'Y-m-d (D)', $date->getTimestamp(), new DateTimeZone( 'UTC' ) ) ) : ''; ?></td>
						<td>
							<?php if ( $observed && $observed->format( 'Y-m-d' ) !== $date->format( 'Y-m-d' ) ) : ?>
								<?php echo esc_html( wp_date( 'Y-m-d (D)', $observed->getTimestamp(), new DateTimeZone( 'UTC' ) ) ); ?>
							<?php else : ?>
								<span aria-hidden="true">&mdash;</span><span class="screen-reader-text"><?php esc_html_e( 'Same day', 'encore-events' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
