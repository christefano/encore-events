<?php
/**
 * The single daily WP-Cron hook (`encore_daily_generate`), scheduled on
 * activation and cleared on deactivation, plus the one-off
 * `encore_continue_batch` follow-ups an "Immediately" series schedules.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cron wiring.
 */
class Encore_Cron {

	/**
	 * Wire the cron hooks.
	 */
	public function __construct() {
		add_action( 'encore_daily_generate', array( __CLASS__, 'run_daily' ) );
		add_action( 'encore_continue_batch', array( __CLASS__, 'continue_batch' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Schedule the daily job at a site-time "H:i".
	 *
	 * @param string $time_of_day "H:i", for example "03:00".
	 * @param bool   $replace     Clear an existing schedule first.
	 */
	public static function schedule( $time_of_day, $replace = false ) {
		if ( $replace ) {
			wp_clear_scheduled_hook( 'encore_daily_generate' );
		}
		if ( ! wp_next_scheduled( 'encore_daily_generate' ) ) {
			wp_schedule_event( self::next_run_timestamp( $time_of_day ), 'daily', 'encore_daily_generate' );
		}
	}

	/**
	 * Restore the daily schedule when it has gone missing (a cron option
	 * reset, a migration, or a site restored from backup). The check is one
	 * lookup in the autoloaded cron array.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( 'encore_daily_generate' ) ) {
			self::schedule( Encore_Settings::get_options()['cron_run_time'] );
		}
	}

	/**
	 * Clear every Encore cron event, including one-off follow-ups scheduled
	 * with a series ID argument, which wp_clear_scheduled_hook() without
	 * arguments would miss.
	 */
	public static function unschedule_all() {
		wp_unschedule_hook( 'encore_daily_generate' );
		wp_unschedule_hook( 'encore_continue_batch' );
	}

	/**
	 * The daily job.
	 */
	public static function run_daily() {
		if ( ! function_exists( 'tribe_events' ) ) {
			return; // TEC missing: no-op.
		}
		self::run_all( 'cron' );
	}

	/**
	 * Continue an "Immediately" series that had more dates than one batch
	 * (Encore_Generator::BATCH_SIZE).
	 *
	 * @param int $original_id Original post ID.
	 */
	public static function continue_batch( $original_id ) {
		if ( ! function_exists( 'tribe_events' ) ) {
			return;
		}
		Encore_Generator::run( (int) $original_id, 'now' );
	}

	/**
	 * Run generation for every WP-Cron series.
	 *
	 * A direct query and not get_posts(): TEC 6's custom-tables query
	 * rewriting is skipped only when is_admin() is true, and WP-Cron runs
	 * with is_admin() false, where TEC's default date filter would drop an
	 * original whose own date has passed (the normal case for any series
	 * that has run for a while). The query reads one meta row per original.
	 *
	 * @param string $mode 'cron' or 'manual' (the Tools page's "Run now").
	 * @return int Number of series run.
	 */
	public static function run_all( $mode = 'cron' ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see docblock.
		$originals = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = '1'
				 WHERE p.post_type = 'tribe_events' AND p.post_status IN ('publish','future','draft','pending','private')
				 ORDER BY p.ID ASC",
				ENCORE_META_IS_ORIGINAL
			)
		);

		$ran = 0;
		foreach ( array_map( 'intval', $originals ) as $original_id ) {
			$config = Encore_Series::get_config( $original_id );
			if ( 'cron' !== $config['creation_mode'] ) {
				continue;
			}
			Encore_Generator::run( $original_id, $mode );
			++$ran;
		}

		if ( 0 === $ran ) {
			Encore_Log::record( 0, $mode, 0, 0, null );
		}

		return $ran;
	}

	/**
	 * The next Unix timestamp at which a site-time "H:i" occurs, used to
	 * schedule the daily job and to show "Next scheduled run" on Tools.
	 *
	 * @param string $time_of_day "H:i", for example "03:00".
	 * @return int
	 */
	public static function next_run_timestamp( $time_of_day ) {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );

		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $time_of_day ) ) {
			$time_of_day = '03:00';
		}

		$today = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $time_of_day . ':00', $tz );
		$next  = $today > $now ? $today : $today->modify( '+1 day' );

		return $next->getTimestamp();
	}
}
