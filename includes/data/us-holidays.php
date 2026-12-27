<?php
/**
 * US holiday rule definitions.
 *
 * Every holiday is a rule (nth weekday of a month, a fixed month/day, or
 * Easter), never a stored date, so the same table produces correct dates
 * for any year without an annual edit. Encore_Holidays (see
 * includes/class-encore-holidays.php) turns a rule plus a year into an
 * actual date.
 *
 * Rule types:
 *   fixed        month/day every year (New Year's Day, Juneteenth, ...).
 *   nth_weekday  the Nth occurrence of a weekday in a month (MLK Day: 3rd Monday of January).
 *   last_weekday the last occurrence of a weekday in a month (Memorial Day: last Monday of May).
 *   easter       Easter Sunday, computed separately (see Encore_Holidays::easter_date()).
 *
 * `observed` marks a fixed-date holiday as eligible for the Friday/Monday
 * shift when it falls on a weekend (a floating Monday/Thursday holiday is
 * never on a weekend, so it is never eligible).
 *
 * `default_on` is the initial per-series toggle state: the 11 federal
 * holidays plus Christmas Eve and New Year's Eve default on; Easter
 * defaults off (it is not a federal holiday, and it moves the calendar
 * every year, which the owner asked to keep as an opt-in).
 *
 * Filterable via `encore_holidays` so a site can add or remove entries
 * (e.g. a state holiday, or a club-specific closure) without editing this
 * file.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Return the holiday rule table, filtered.
 *
 * @return array<string, array<string, mixed>> Keyed by a stable holiday key.
 */
function encore_get_holiday_definitions() {
	$holidays = array(
		'new_years_day'        => array(
			'label'      => __( "New Year's Day", 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 1,
			'day'        => 1,
			'federal'    => true,
			'observed'   => true,
			'default_on' => true,
		),
		'mlk_day'              => array(
			'label'      => __( 'Martin Luther King, Jr. Day', 'encore-events' ),
			'type'       => 'nth_weekday',
			'month'      => 1,
			'weekday'    => 1, // Monday.
			'nth'        => 3,
			'federal'    => true,
			'observed'   => false,
			'default_on' => true,
		),
		'washingtons_birthday' => array(
			'label'      => __( "Washington's Birthday", 'encore-events' ),
			'type'       => 'nth_weekday',
			'month'      => 2,
			'weekday'    => 1,
			'nth'        => 3,
			'federal'    => true,
			'observed'   => false,
			'default_on' => true,
		),
		'memorial_day'         => array(
			'label'      => __( 'Memorial Day', 'encore-events' ),
			'type'       => 'last_weekday',
			'month'      => 5,
			'weekday'    => 1,
			'federal'    => true,
			'observed'   => false,
			'default_on' => true,
		),
		'juneteenth'           => array(
			'label'      => __( 'Juneteenth National Independence Day', 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 6,
			'day'        => 19,
			'federal'    => true,
			'observed'   => true,
			'default_on' => true,
		),
		'independence_day'     => array(
			'label'      => __( 'Independence Day', 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 7,
			'day'        => 4,
			'federal'    => true,
			'observed'   => true,
			'default_on' => true,
		),
		'labor_day'            => array(
			'label'      => __( 'Labor Day', 'encore-events' ),
			'type'       => 'nth_weekday',
			'month'      => 9,
			'weekday'    => 1,
			'nth'        => 1,
			'federal'    => true,
			'observed'   => false,
			'default_on' => true,
		),
		'columbus_day'         => array(
			'label'      => __( 'Columbus Day', 'encore-events' ),
			'type'       => 'nth_weekday',
			'month'      => 10,
			'weekday'    => 1,
			'nth'        => 2,
			'federal'    => true,
			'observed'   => false,
			'default_on' => true,
		),
		'veterans_day'         => array(
			'label'      => __( 'Veterans Day', 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 11,
			'day'        => 11,
			'federal'    => true,
			'observed'   => true,
			'default_on' => true,
		),
		'thanksgiving_day'     => array(
			'label'      => __( 'Thanksgiving Day', 'encore-events' ),
			'type'       => 'nth_weekday',
			'month'      => 11,
			'weekday'    => 4, // Thursday.
			'nth'        => 4,
			'federal'    => true,
			'observed'   => false,
			'default_on' => true,
		),
		'christmas_day'        => array(
			'label'      => __( 'Christmas Day', 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 12,
			'day'        => 25,
			'federal'    => true,
			'observed'   => true,
			'default_on' => true,
		),
		// Not federal holidays, default on alongside the 11 (owner decision).
		'christmas_eve'        => array(
			'label'      => __( 'Christmas Eve', 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 12,
			'day'        => 24,
			'federal'    => false,
			'observed'   => true,
			'default_on' => true,
		),
		'new_years_eve'        => array(
			'label'      => __( "New Year's Eve", 'encore-events' ),
			'type'       => 'fixed',
			'month'      => 12,
			'day'        => 31,
			'federal'    => false,
			'observed'   => true,
			'default_on' => true,
		),
		// Optional, off by default: moves every year and is not a federal holiday.
		'easter'               => array(
			'label'      => __( 'Easter Sunday', 'encore-events' ),
			'type'       => 'easter',
			'federal'    => false,
			'observed'   => false,
			'default_on' => false,
		),
	);

	/**
	 * Filter the US holiday rule table.
	 *
	 * @param array $holidays Keyed by holiday key, see encore_get_holiday_definitions() docblock for shape.
	 */
	return apply_filters( 'encore_holidays', $holidays );
}
