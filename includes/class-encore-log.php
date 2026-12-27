<?php
/**
 * Run log: one entry per generation run (an "Immediately" save, a cron top-up,
 * or a Tools page "Run now"), kept globally on the Tools page and mirrored
 * onto the series' own last-run/last-error postmeta for the meta box.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Run log.
 */
class Encore_Log {

	const OPTION_KEY = 'encore_run_log';

	/**
	 * A sentinel "series ID" the log's read-modify-write locks under,
	 * reusing Encore_Lock directly rather than a second hand-rolled copy of
	 * its INSERT IGNORE / compare-and-swap SQL (item 6). Never a real post
	 * ID, so it can never collide with a genuine per-series lock.
	 */
	const LOCK_SERIES_ID = -1;

	/**
	 * Bounded retry, as a wall-clock deadline rather than a fixed attempt
	 * count paired with a fixed sleep. A live 6-racer test against
	 * macchess.local (Redis persistent object cache) found that a fixed
	 * attempt count and a fixed sleep interval let racing processes fall
	 * into lockstep — whichever process had just released tended to win
	 * the very next acquire before a sleeping competitor woke, so a few
	 * "hot" processes kept winning while others burned their whole budget
	 * and fell back to the unlocked write, losing entries. A jittered
	 * sleep and a wall-clock bound both avoid that.
	 */
	const LOCK_MAX_WAIT_SECONDS = 5;

	/** Random jittered sleep between attempts, in microseconds. */
	const LOCK_RETRY_MIN_MICROSECONDS = 5000;
	const LOCK_RETRY_MAX_MICROSECONDS = 20000;

	/**
	 * Record one run. The read-modify-write (read the log, prepend an
	 * entry, trim, write it back) is serialized under a dedicated lock so
	 * two runs recording at once (an "Immediately" save racing the daily
	 * cron job, for example) can never both read the same log and each
	 * write back a version missing the other's entry.
	 *
	 * The read and the write both go straight to $wpdb instead of
	 * get_option()/update_option(): a live 6-racer test against
	 * macchess.local's persistent Redis object cache found that a fresh
	 * process's very first get_option( 'encore_run_log' ) call can still
	 * see WordPress's 'notoptions' aggregate cache (a single key listing
	 * every option confirmed missing, set by this test's own setup
	 * calling delete_option() first) even when wp_cache_delete() is called
	 * for this option's own key immediately beforehand, since 'notoptions'
	 * is a separate cache entry that call never touches. That short-
	 * circuited get_option() to "does not exist" and silently discarded a
	 * sibling process's already-committed entries. This is exactly the
	 * class of bug Encore_Lock's own docblock documents and avoids by
	 * reading raw SQL instead of using core's option functions; the log
	 * now does the same for its own read-modify-write.
	 *
	 * If the lock cannot be acquired within the bound, the write still
	 * happens unlocked rather than silently dropping the run.
	 *
	 * @param int         $series_id Original post ID, or 0 for a run that touched no series (e.g. cron found nothing to do).
	 * @param string      $mode      'now', 'cron', or 'manual' (Tools page "Run now").
	 * @param int         $created   Clones created.
	 * @param int         $skipped   Dates skipped (exclusions).
	 * @param string|null $error     Error message, or null on success.
	 */
	public static function record( $series_id, $mode, $created, $skipped, $error = null ) {
		global $wpdb;

		$entry = array(
			'time'      => time(),
			'series_id' => (int) $series_id,
			'mode'      => $mode,
			'created'   => (int) $created,
			'skipped'   => (int) $skipped,
			'error'     => $error,
		);

		$locked = self::acquire_lock();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see docblock: a lock-protected read-modify-write must never trust get_option()'s cache.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_KEY ) );
		$log = $raw ? maybe_unserialize( $raw ) : array();
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );

		$retention = (int) ( Encore_Settings::get_options()['log_retention'] ?? 50 );
		if ( $retention > 0 && count( $log ) > $retention ) {
			$log = array_slice( $log, 0, $retention );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see docblock above.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')
				 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)",
				self::OPTION_KEY,
				maybe_serialize( $log )
			)
		);

		// Clear both this option's own cache entry and, defensively, its
		// 'notoptions' aggregate marker, so a plain get_option() elsewhere
		// (the Tools page, for instance) sees the fresh row immediately
		// rather than waiting for that cache to expire on its own.
		wp_cache_delete( self::OPTION_KEY, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION_KEY ] ) ) {
			unset( $notoptions[ self::OPTION_KEY ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		if ( $locked ) {
			Encore_Lock::release( self::LOCK_SERIES_ID );
		}

		if ( $series_id ) {
			update_post_meta( $series_id, ENCORE_META_LAST_RUN, $entry );
			if ( $error ) {
				update_post_meta(
					$series_id,
					ENCORE_META_LAST_ERROR,
					array(
						'time'    => $entry['time'],
						'message' => $error,
					)
				);
			}
		}
	}

	/**
	 * Acquire the log lock with a short jittered, wall-clock-bounded retry
	 * around Encore_Lock::acquire() (see the LOCK_MAX_WAIT_SECONDS
	 * docblock for why a fixed attempt count was replaced with this).
	 *
	 * @return bool Whether this process now holds the lock. False means
	 *              the caller writes unlocked rather than dropping the run.
	 */
	private static function acquire_lock() {
		$deadline = microtime( true ) + self::LOCK_MAX_WAIT_SECONDS;

		do {
			if ( Encore_Lock::acquire( self::LOCK_SERIES_ID ) ) {
				return true;
			}
			usleep( wp_rand( self::LOCK_RETRY_MIN_MICROSECONDS, self::LOCK_RETRY_MAX_MICROSECONDS ) );
		} while ( microtime( true ) < $deadline );

		return false;
	}

	/**
	 * The full run log.
	 *
	 * @return array Entries, newest first.
	 */
	public static function get_log() {
		$log = get_option( self::OPTION_KEY, array() );
		return is_array( $log ) ? $log : array();
	}

	/**
	 * Clear the global run log (per-series last-run meta is kept).
	 */
	public static function clear() {
		delete_option( self::OPTION_KEY );
	}

	/**
	 * The most recent run for one series, or null.
	 *
	 * @param int $series_id Original post ID.
	 * @return array|null
	 */
	public static function last_run_for_series( $series_id ) {
		$run = get_post_meta( $series_id, ENCORE_META_LAST_RUN, true );
		return is_array( $run ) ? $run : null;
	}

	/**
	 * The most recent error for one series, or null.
	 *
	 * @param int $series_id Original post ID.
	 * @return array|null
	 */
	public static function last_error_for_series( $series_id ) {
		$error = get_post_meta( $series_id, ENCORE_META_LAST_ERROR, true );
		return is_array( $error ) ? $error : null;
	}
}
