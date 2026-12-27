<?php
/**
 * Per-series generation lock.
 *
 * "Immediately," the daily cron job, "Run now," and two editors saving the
 * same series at once must never generate duplicate clones, so every
 * generation run acquires this lock first and re-checks existing clones
 * inside it.
 *
 * The lock is one row in the options table, written and removed with
 * direct SQL so each step is a single atomic statement:
 *
 * - acquire: `INSERT IGNORE`. Exactly one of any number of racing
 *   processes inserts the row (affected rows = 1); every other one sees
 *   0 affected rows. Core's add_option() is deliberately not used: it runs
 *   `INSERT ... ON DUPLICATE KEY UPDATE`, which succeeds for a second
 *   caller too, and it trusts the `notoptions` cache, which a persistent
 *   object cache can serve stale.
 * - stale takeover: a compare-and-swap `UPDATE ... WHERE option_value =
 *   <the stale value just read>`, so two processes that both see the same
 *   stale lock cannot both take it over.
 * - refresh: the holder rewrites its own token after every clone, so a
 *   long run is never mistaken for a crashed one.
 * - release: `DELETE ... WHERE option_value = <own token>`, so a process
 *   whose lock was taken over can never delete the new holder's lock.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic per-series lock built on the options table.
 */
class Encore_Lock {

	/**
	 * A lock not refreshed for this many seconds is treated as abandoned
	 * (a fatal error mid-run left it behind) and may be taken over.
	 */
	const STALE_SECONDS = 300;

	/**
	 * Tokens this process currently holds, keyed by option name.
	 *
	 * @var array<string,string>
	 */
	private static $tokens = array();

	/**
	 * Acquire the lock for a series.
	 *
	 * @param int $series_id Original post ID.
	 * @return bool True when this process now holds the lock.
	 */
	public static function acquire( $series_id ) {
		global $wpdb;

		$key   = self::option_key( $series_id );
		$token = self::new_token();

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock insert, see class docblock.
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
					$key,
					$token
				)
			);
			if ( 1 === (int) $inserted ) {
				return self::took( $key, $token );
			}

			$held = self::read( $key );
			if ( null === $held ) {
				continue; // Released between the insert and the read: try the insert once more.
			}
			if ( ! self::is_stale( $held ) ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap takeover of a stale lock, see class docblock.
			$taken = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
					$token,
					$key,
					$held
				)
			);
			return 1 === (int) $taken ? self::took( $key, $token ) : false;
		}

		return false;
	}

	/**
	 * Extend a held lock so a long run is never treated as stale.
	 *
	 * @param int $series_id Original post ID.
	 * @return bool False when this process no longer holds the lock (it was
	 *              taken over), in which case the caller must stop writing.
	 */
	public static function refresh( $series_id ) {
		global $wpdb;

		$key = self::option_key( $series_id );
		if ( empty( self::$tokens[ $key ] ) ) {
			return false;
		}

		$token = self::new_token();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-swap refresh of this process's own lock.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$token,
				$key,
				self::$tokens[ $key ]
			)
		);

		if ( 1 === (int) $updated ) {
			self::$tokens[ $key ] = $token;
			return true;
		}

		unset( self::$tokens[ $key ] );
		return false;
	}

	/**
	 * Release the lock for a series, only if this process still holds it.
	 *
	 * @param int $series_id Original post ID.
	 */
	public static function release( $series_id ) {
		global $wpdb;

		$key = self::option_key( $series_id );
		if ( empty( self::$tokens[ $key ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owner-only delete, see class docblock.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$key,
				self::$tokens[ $key ]
			)
		);
		unset( self::$tokens[ $key ] );
		wp_cache_delete( $key, 'options' );
	}

	/**
	 * Run a callback under the series lock.
	 *
	 * @param int      $series_id Original post ID.
	 * @param callable $callback  Work to run while holding the lock.
	 * @return mixed|WP_Error The callback's return value, or WP_Error when the lock is busy.
	 */
	public static function with_lock( $series_id, callable $callback ) {
		if ( ! self::acquire( $series_id ) ) {
			return new WP_Error(
				'encore_lock_busy',
				__( 'Another process is already generating recurring events for this series. Try again in a moment.', 'encore-events' )
			);
		}

		try {
			return $callback();
		} finally {
			self::release( $series_id );
		}
	}

	/**
	 * Whether a stored lock value is older than STALE_SECONDS.
	 *
	 * @param string $value Stored lock value, "timestamp|random" (a bare timestamp from an older build also parses).
	 * @return bool
	 */
	public static function is_stale( $value ) {
		$held_at = (int) strtok( (string) $value, '|' );
		return $held_at <= 0 || ( time() - $held_at ) > self::STALE_SECONDS;
	}

	/**
	 * Record a successful acquire.
	 *
	 * @param string $key   Option name.
	 * @param string $token Token written.
	 * @return bool Always true.
	 */
	private static function took( $key, $token ) {
		self::$tokens[ $key ] = $token;
		wp_cache_delete( $key, 'options' );
		return true;
	}

	/**
	 * Read a lock row straight from the database, bypassing every cache.
	 *
	 * @param string $key Option name.
	 * @return string|null
	 */
	private static function read( $key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock must never be read from a cache.
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	}

	/**
	 * A fresh lock value: the current time plus a random suffix unique to
	 * this holder, so every refresh changes the stored value.
	 *
	 * @return string
	 */
	private static function new_token() {
		return time() . '|' . wp_generate_password( 16, false );
	}

	/**
	 * Option name for a series lock.
	 *
	 * @param int $series_id Original post ID.
	 * @return string
	 */
	private static function option_key( $series_id ) {
		return 'encore_lock_' . (int) $series_id;
	}
}
