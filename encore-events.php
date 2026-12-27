<?php
/**
 * Plugin Name: Encore Recurring Events
 * Description: Adds recurring events to The Events Calendar: daily, weekly, biweekly, monthly, bimonthly, and custom schedules, with US holiday exclusions, a rolling WP-Cron window, and an editorial workflow that never touches attendee or ticket-sales data.
 * Version: 1.0.0
 * Author: Christefano Reyes
 * Plugin URI: https://github.com/christefano/encore-events
 * Requires at least: 6.7
 * Tested up to: 7.1
 * Requires PHP: 7.4
 * Requires Plugins: the-events-calendar
 * Text Domain: encore-events
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ENCORE_VERSION', '1.0.0' );
define( 'ENCORE_PATH', plugin_dir_path( __FILE__ ) );
define( 'ENCORE_URL', plugin_dir_url( __FILE__ ) );
define( 'ENCORE_BASENAME', plugin_basename( __FILE__ ) );

// Capabilities: Encore uses TEC's own event capabilities instead of defining
// its own, so a site's existing TEC role setup governs who can see and
// manage recurring events. Per-post actions also check the edit_post and
// delete_post meta capabilities for the specific event.
define( 'ENCORE_CAP_VIEW', 'edit_tribe_events' );
define( 'ENCORE_CAP_DELETE', 'delete_tribe_events' );
define( 'ENCORE_CAP_SETTINGS', 'manage_options' );

// Series/clone postmeta keys, defined once so a key name change touches one place.
define( 'ENCORE_META_SERIES_ID', '_encore_series_id' );
define( 'ENCORE_META_OCCURRENCE_DATE', '_encore_occurrence_date' );
define( 'ENCORE_META_DETACHED', '_encore_detached' );
define( 'ENCORE_META_IS_ORIGINAL', '_encore_is_original' );
define( 'ENCORE_META_CONFIG', '_encore_config' );
define( 'ENCORE_META_LAST_RUN', '_encore_last_run' );
define( 'ENCORE_META_LAST_ERROR', '_encore_last_error' );

require_once ENCORE_PATH . 'includes/data/us-holidays.php';
require_once ENCORE_PATH . 'includes/class-encore-holidays.php';
require_once ENCORE_PATH . 'includes/class-encore-recurrence.php';
require_once ENCORE_PATH . 'includes/class-encore-lock.php';
require_once ENCORE_PATH . 'includes/class-encore-meta-denylist.php';
require_once ENCORE_PATH . 'includes/class-encore-cloner.php';
require_once ENCORE_PATH . 'includes/class-encore-generator.php';
require_once ENCORE_PATH . 'includes/class-encore-log.php';
require_once ENCORE_PATH . 'includes/class-encore-series.php';
require_once ENCORE_PATH . 'includes/class-encore-admin-header.php';
require_once ENCORE_PATH . 'includes/class-encore-meta-box.php';
require_once ENCORE_PATH . 'includes/class-encore-list-table.php';
require_once ENCORE_PATH . 'includes/class-encore-admin-list.php';
require_once ENCORE_PATH . 'includes/class-encore-settings.php';
require_once ENCORE_PATH . 'includes/class-encore-tools.php';
require_once ENCORE_PATH . 'includes/class-encore-cron.php';
require_once ENCORE_PATH . 'includes/class-encore-plugin.php';

/**
 * On activation: schedule the daily cron hook. The job itself does nothing
 * when The Events Calendar is not active.
 */
function encore_activate() {
	if ( ! wp_next_scheduled( 'encore_daily_generate' ) ) {
		$settings = get_option( 'encore_settings', array() );
		$run_time = ! empty( $settings['cron_run_time'] ) ? $settings['cron_run_time'] : '03:00';
		wp_schedule_event( Encore_Cron::next_run_timestamp( $run_time ), 'daily', 'encore_daily_generate' );
	}
}
register_activation_hook( __FILE__, 'encore_activate' );

/**
 * On deactivation: clear the daily hook and any pending "Immediately"
 * follow-up batches. Series configuration, clones, and logs stay in place
 * so reactivating resumes cleanly.
 */
function encore_deactivate() {
	Encore_Cron::unschedule_all();
}
register_deactivation_hook( __FILE__, 'encore_deactivate' );

/**
 * Boot the plugin on plugins_loaded so every other plugin (The Events
 * Calendar in particular) has finished registering its own classes and
 * post types first.
 */
function encore_boot() {
	Encore_Plugin::instance()->init();
}
add_action( 'plugins_loaded', 'encore_boot', 20 );
