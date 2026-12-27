<?php
/**
 * Uninstall: removes Encore's own options and cron hooks only. Clones and
 * their series meta are left in place (Decision 13): a recurring event is
 * a real event a site's editors and visitors depend on, and deleting a
 * plugin should never delete calendar content.
 *
 * @package Encore
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'encore_settings' );
delete_option( 'encore_run_log' );

// Per-series generation locks (add_option-based, see includes/class-encore-lock.php).
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall context, LIKE prefix sweep has no WP API alternative.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( 'encore_lock_' ) . '%'
	)
);

// wp_unschedule_hook() clears every event for a hook whatever its
// arguments; the follow-up batches carry a series ID argument.
wp_unschedule_hook( 'encore_daily_generate' );
wp_unschedule_hook( 'encore_continue_batch' );
