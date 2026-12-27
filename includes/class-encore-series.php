<?php
/**
 * Reads, validates, and saves a series' recurrence configuration, stored as
 * a single array in ENCORE_META_CONFIG postmeta on the original event.
 * Also answers the small set of "what kind of post is this" questions the
 * rest of the plugin needs (original, clone, or neither).
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Series configuration and identity helpers.
 */
class Encore_Series {

	/**
	 * Default recurrence config, used for a series that has never been saved.
	 *
	 * @return array
	 */
	public static function default_config() {
		$settings = Encore_Settings::get_options();

		return array(
			'creation_mode'         => $settings['default_creation_mode'],
			'pattern'               => 'weekly',
			// ui_pattern/month_mode exist only so the meta box's <select> and
			// radio buttons can redraw the same choice a user picked, since
			// several UI options (weekly/biweekly, monthly/bimonthly) collapse
			// onto the same stored pattern+interval (Decision 23).
			'ui_pattern'            => 'none',
			'month_mode'            => 'date',
			'interval'              => 1,
			'unit'                  => 'weeks',
			'days_of_week'          => array( 2 ), // Tuesday, matching the README's "Tuesday club night" example.
			'month_day'             => 1,
			'month_weekday'         => 1,
			'month_week_position'   => 1,
			'custom_dates'          => array(),
			'start_date'            => wp_date( 'Y-m-d' ), // The site's own today, never UTC's.
			'end_type'              => 'count',
			'end_date'              => '',
			'end_count'             => 8,
			'clone_status'          => $settings['default_clone_status'],
			'holidays'              => self::default_enabled_holidays(),
			'observed'              => (bool) $settings['default_observed'],
			'custom_excluded_dates' => array(),
			'rolling_window_value'  => (int) $settings['default_rolling_window_value'],
			'rolling_window_unit'   => $settings['default_rolling_window_unit'],
			'hard_limit'            => $settings['default_hard_limit'], // 'unlimited' or an int.
			'apply_changes_enabled' => (bool) $settings['default_apply_changes_enabled'],
		);
	}

	/**
	 * Holiday keys that default on (see includes/data/us-holidays.php).
	 *
	 * @return string[]
	 */
	public static function default_enabled_holidays() {
		$enabled = array();
		foreach ( Encore_Holidays::get_definitions() as $key => $rule ) {
			if ( ! empty( $rule['default_on'] ) ) {
				$enabled[] = $key;
			}
		}
		return $enabled;
	}

	/**
	 * Read a series' saved config, merged over the defaults so a config
	 * saved before a new field existed still has a sane value for it.
	 *
	 * @param int $original_id Original post ID.
	 * @return array
	 */
	public static function get_config( $original_id ) {
		$saved  = get_post_meta( $original_id, ENCORE_META_CONFIG, true );
		$saved  = is_array( $saved ) ? $saved : array();
		$config = array_merge( self::default_config(), $saved );
		return self::migrate_rolling_window( $config, $saved );
	}

	/**
	 * A pre-item-15 series stored only `rolling_window_weeks`; read it as
	 * value + unit "weeks" so an existing series keeps its window
	 * unchanged after the value/unit split.
	 *
	 * @param array $config Config already merged over the defaults.
	 * @param array $saved  The raw saved (or submitted) shape, before the merge.
	 * @return array
	 */
	public static function migrate_rolling_window( array $config, array $saved ) {
		if ( ! isset( $saved['rolling_window_value'] ) && isset( $saved['rolling_window_weeks'] ) ) {
			$config['rolling_window_value'] = (int) $saved['rolling_window_weeks'];
			$config['rolling_window_unit']  = 'weeks';
		}
		return $config;
	}

	/**
	 * Upper bound on the rolling window for each unit (item 15).
	 *
	 * @return array<string,int>
	 */
	public static function rolling_window_bounds() {
		return array(
			'days'   => 3650,
			'weeks'  => 520,
			'months' => 120,
		);
	}

	/**
	 * Clamp a rolling window value to its unit's bound, and fall back to a
	 * valid unit.
	 *
	 * @param mixed $value Raw value.
	 * @param mixed $unit  Raw unit.
	 * @return array{0:int,1:string} [value, unit].
	 */
	public static function clamp_rolling_window( $value, $unit ) {
		$bounds = self::rolling_window_bounds();
		$unit   = isset( $bounds[ $unit ] ) ? $unit : 'weeks';
		$value  = max( 1, min( $bounds[ $unit ], (int) $value ) );
		return array( $value, $unit );
	}

	/**
	 * Validate and save a series config.
	 *
	 * @param int   $original_id Original post ID.
	 * @param array $config      Config already cast and whitelisted by Encore_Meta_Box::sanitize_config().
	 * @return true|WP_Error
	 */
	public static function save_config( $original_id, array $config ) {
		$config = array_merge( self::default_config(), $config );

		if ( 'now' === $config['creation_mode'] && 'unlimited' === $config['end_type'] ) {
			return new WP_Error( 'encore_now_needs_end', __( '"Immediately" needs an end date or an occurrence count. It cannot be Unlimited.', 'encore-events' ) );
		}

		update_post_meta( $original_id, ENCORE_META_CONFIG, $config );
		update_post_meta( $original_id, ENCORE_META_IS_ORIGINAL, 1 );

		return true;
	}

	/**
	 * Whether a post is a series original (has ever been configured as one).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_original( $post_id ) {
		return (bool) get_post_meta( $post_id, ENCORE_META_IS_ORIGINAL, true );
	}

	/**
	 * Whether a post is a clone (belongs to a series).
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_clone( $post_id ) {
		return (bool) get_post_meta( $post_id, ENCORE_META_SERIES_ID, true );
	}

	/**
	 * The original post ID for a clone.
	 *
	 * @param int $clone_id Clone post ID.
	 * @return int The original's ID, or 0 when the post is not a clone.
	 */
	public static function get_series_id_for_clone( $clone_id ) {
		return (int) get_post_meta( $clone_id, ENCORE_META_SERIES_ID, true );
	}

	/**
	 * Whether a clone has been edited independently of its series.
	 *
	 * @param int $clone_id Clone post ID.
	 * @return bool
	 */
	public static function is_detached( $clone_id ) {
		return (bool) get_post_meta( $clone_id, ENCORE_META_DETACHED, true );
	}

	/**
	 * The original event's own start date (Y-m-d, in the series timezone),
	 * or '' when it has none. Generation never creates a clone on this
	 * date, since the original already occupies it (Decision 34).
	 *
	 * @param int $original_id Original post ID.
	 * @return string
	 */
	public static function original_date( $original_id ) {
		$start = get_post_meta( $original_id, '_EventStartDate', true );
		if ( ! $start ) {
			return '';
		}
		try {
			return ( new DateTimeImmutable( $start, Encore_Cloner::event_timezone( $original_id ) ) )->format( 'Y-m-d' );
		} catch ( Exception $e ) {
			return '';
		}
	}

	/**
	 * A per-year exclusion resolver for Encore_Recurrence::generate():
	 * holiday exclusions (per the series' own toggles), sitewide excluded
	 * dates (Settings), the series' own custom excluded dates, and any
	 * extra dates the caller adds. Resolving one year at a time means a
	 * long or unlimited series is never limited to a precomputed span of
	 * years, and each year also looks at the next year's holidays, so an
	 * observed date that crosses New Year (a Saturday January 1 observed on
	 * the Friday before) is still excluded.
	 *
	 * @param array                $config Series recurrence config.
	 * @param array<string,string> $extra  Additional 'Y-m-d' => reason entries.
	 * @return Closure Takes a four-digit year, returns that year's 'Y-m-d' => reason map.
	 */
	public static function exclusion_resolver( array $config, array $extra = array() ) {
		$sitewide = array();
		foreach ( (array) ( Encore_Settings::get_options()['sitewide_excluded_dates'] ?? array() ) as $entry ) {
			$date = is_array( $entry ) ? ( $entry['date'] ?? '' ) : $entry;
			if ( $date ) {
				$sitewide[ $date ] = is_array( $entry ) && ! empty( $entry['label'] ) ? $entry['label'] : __( 'Venue closure', 'encore-events' );
			}
		}

		$custom = array();
		foreach ( (array) ( $config['custom_excluded_dates'] ?? array() ) as $date ) {
			if ( $date ) {
				$custom[ $date ] = __( 'Custom exclusion', 'encore-events' );
			}
		}

		return function ( $year ) use ( $config, $sitewide, $custom, $extra ) {
			$year     = (int) $year;
			$holidays = (array) ( $config['holidays'] ?? array() );
			$observed = ! empty( $config['observed'] );
			$map      = Encore_Holidays::excluded_dates_for_year( $year, $holidays, $observed )
				+ Encore_Holidays::excluded_dates_for_year( $year + 1, $holidays, $observed );
			$map      = array_merge( $map, $sitewide, $custom, $extra );

			$prefix = sprintf( '%04d-', $year );
			$map    = array_filter(
				$map,
				function ( $date ) use ( $prefix ) {
					return 0 === strpos( (string) $date, $prefix );
				},
				ARRAY_FILTER_USE_KEY
			);

			/**
			 * Filter one year of a series' exclusion map.
			 *
			 * @param array $map    Map of 'Y-m-d' => reason, for dates in $year only.
			 * @param array $config The series recurrence config.
			 * @param int   $year   The four-digit year being resolved.
			 */
			return (array) apply_filters( 'encore_series_exclusions', $map, $config, $year );
		};
	}

	/**
	 * The full exclusion map for a span of years, built from
	 * exclusion_resolver() (kept for callers that want a plain array).
	 *
	 * @param array $config     Series recurrence config.
	 * @param int   $start_year First year, inclusive.
	 * @param int   $end_year   Last year, inclusive.
	 * @return array<string,string>
	 */
	public static function exclusions( array $config, $start_year, $end_year ) {
		$resolver   = self::exclusion_resolver( $config );
		$exclusions = array();
		for ( $year = (int) $start_year; $year <= (int) $end_year; $year++ ) {
			$exclusions += $resolver( $year );
		}
		return $exclusions;
	}

	/**
	 * All occurrence dates that already have a clone (including trashed
	 * ones), used for idempotent generation and for end_count accounting.
	 *
	 * A direct query and not WP_Query: see Encore_Cloner::find_existing_clone()
	 * for why a tribe_events WP_Query cannot be trusted to return past
	 * events. The lookup starts from the meta_key index and reads only
	 * Encore's own series rows, one row per clone.
	 *
	 * @param int $original_id Original post ID.
	 * @return string[] Sorted Y-m-d dates.
	 */
	public static function existing_occurrence_dates( $original_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see docblock.
		$dates = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT pm2.meta_value
				 FROM {$wpdb->postmeta} pm1
				 INNER JOIN {$wpdb->postmeta} pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = %s
				 WHERE pm1.meta_key = %s AND pm1.meta_value = %s",
				ENCORE_META_OCCURRENCE_DATE,
				ENCORE_META_SERIES_ID,
				(string) (int) $original_id
			)
		);

		sort( $dates );
		return $dates;
	}

	/**
	 * The latest existing occurrence date for a series.
	 *
	 * @param int $original_id Original post ID.
	 * @return string|null Y-m-d, or null when the series has none yet.
	 */
	public static function latest_occurrence_date( $original_id ) {
		$dates = self::existing_occurrence_dates( $original_id );
		return empty( $dates ) ? null : end( $dates );
	}

	/**
	 * How many non-trashed clones a series has (item 7: the edit-screen
	 * notice and the core Events list's Series column).
	 *
	 * @param int $original_id Original post ID.
	 * @return int
	 */
	public static function clone_count_for_series( $original_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see existing_occurrence_dates() docblock for why a direct query.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = %s
				 WHERE p.post_type = 'tribe_events' AND p.post_status != 'trash'",
				ENCORE_META_SERIES_ID,
				(string) (int) $original_id
			)
		);
	}

	/**
	 * Non-trashed clone counts for several series originals in one grouped
	 * query, so the core Events list's Series column never queries once
	 * per row (item 7b).
	 *
	 * @param int[] $original_ids Original post IDs.
	 * @return array<int,int> Original post ID => clone count.
	 */
	public static function clone_counts_for_series_ids( array $original_ids ) {
		global $wpdb;

		$original_ids = array_values( array_unique( array_map( 'intval', array_filter( $original_ids ) ) ) );
		if ( ! $original_ids ) {
			return array();
		}

		// $placeholders is a comma-joined run of the literal string '%d',
		// one per ID, never user input; the interpolation is the IN clause's
		// placeholder COUNT, not a value, so it is not itself unprepared SQL.
		$placeholders = implode( ',', array_fill( 0, count( $original_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- grouped counts for several series in one query; $placeholders holds only a run of the literal '%d', see comment above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS series_id, COUNT(*) AS total
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value IN ($placeholders)
				 WHERE p.post_type = 'tribe_events' AND p.post_status != 'trash'
				 GROUP BY pm.meta_value",
				array_merge( array( ENCORE_META_SERIES_ID ), $original_ids )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row->series_id ] = (int) $row->total;
		}
		return $counts;
	}
}
