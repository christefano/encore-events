<?php
/**
 * Computes actual holiday dates for a given year from the rule table in
 * includes/data/us-holidays.php. Every date is computed, never looked up
 * in a static per-year list, so the plugin never needs an annual update.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holiday date math.
 */
class Encore_Holidays {

	/**
	 * Return the holiday definitions (see encore_get_holiday_definitions()).
	 *
	 * @return array
	 */
	public static function get_definitions() {
		return encore_get_holiday_definitions();
	}

	/**
	 * Compute the actual (unshifted) date of one holiday rule in one year.
	 *
	 * @param array $rule One entry from get_definitions().
	 * @param int   $year Four-digit year.
	 * @return DateTimeImmutable|null Null for an unrecognized rule type.
	 */
	public static function date_for_rule( array $rule, $year ) {
		$year = (int) $year;

		switch ( $rule['type'] ) {
			case 'fixed':
				return new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $rule['month'], $rule['day'] ) );

			case 'nth_weekday':
				return self::nth_weekday_of_month( $year, $rule['month'], $rule['weekday'], $rule['nth'] );

			case 'last_weekday':
				return self::last_weekday_of_month( $year, $rule['month'], $rule['weekday'] );

			case 'easter':
				return self::easter_date( $year );

			default:
				return null;
		}
	}

	/**
	 * The Nth occurrence of a weekday in a month (e.g. 3rd Monday of January).
	 *
	 * @param int $year    Four-digit year.
	 * @param int $month   1-12.
	 * @param int $weekday ISO-8601 weekday, 1 (Monday) through 7 (Sunday).
	 * @param int $nth     1-4 (1st through 4th).
	 * @return DateTimeImmutable
	 */
	public static function nth_weekday_of_month( $year, $month, $weekday, $nth ) {
		$first         = new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ) );
		$first_weekday = (int) $first->format( 'N' );
		$offset        = ( ( $weekday - $first_weekday ) + 7 ) % 7;
		$day           = 1 + $offset + ( ( (int) $nth - 1 ) * 7 );
		return $first->modify( '+' . ( $day - 1 ) . ' days' );
	}

	/**
	 * The last occurrence of a weekday in a month (e.g. last Monday of May).
	 *
	 * @param int $year    Four-digit year.
	 * @param int $month   1-12.
	 * @param int $weekday ISO-8601 weekday, 1 (Monday) through 7 (Sunday).
	 * @return DateTimeImmutable
	 */
	public static function last_weekday_of_month( $year, $month, $weekday ) {
		$last_day     = (int) ( new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ) ) )->modify( 'last day of this month' )->format( 'j' );
		$last         = new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $last_day ) );
		$last_weekday = (int) $last->format( 'N' );
		$offset       = ( ( $last_weekday - $weekday ) + 7 ) % 7;
		return $last->modify( '-' . $offset . ' days' );
	}

	/**
	 * Easter Sunday for a year. Uses ext-calendar's easter_days() when it is
	 * compiled in and the pure-PHP computus below otherwise (Encore never
	 * installs ext-calendar). easter_date() is deliberately not used: it
	 * returns a Unix timestamp in the server's local timezone and, before
	 * PHP 8.3, throws a ValueError for any year outside 1970-2037, which a
	 * long series or the Tools page's year picker can reach. easter_days()
	 * has neither problem: it returns the day offset after March 21.
	 *
	 * @param int $year Four-digit year.
	 * @return DateTimeImmutable
	 */
	public static function easter_date( $year ) {
		$year = (int) $year;

		if ( function_exists( 'easter_days' ) && $year > 1582 ) {
			return ( new DateTimeImmutable( sprintf( '%04d-03-21', $year ) ) )->modify( '+' . easter_days( $year, CAL_EASTER_ALWAYS_GREGORIAN ) . ' days' );
		}

		return self::easter_date_computus( $year );
	}

	/**
	 * Anonymous Gregorian computus (Meeus/Jones/Butcher), used when
	 * ext-calendar's easter_date() is not available.
	 *
	 * @param int $year Four-digit year.
	 * @return DateTimeImmutable
	 */
	public static function easter_date_computus( $year ) {
		$year = (int) $year;

		$a     = $year % 19;
		$b     = intdiv( $year, 100 );
		$c     = $year % 100;
		$d     = intdiv( $b, 4 );
		$e     = $b % 4;
		$f     = intdiv( $b + 8, 25 );
		$g     = intdiv( $b - $f + 1, 3 );
		$h     = ( 19 * $a + $b - $d - $g + 15 ) % 30;
		$i     = intdiv( $c, 4 );
		$k     = $c % 4;
		$l     = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
		$m     = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$day   = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;

		return new DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, $day ) );
	}

	/**
	 * Shift a date to its federally observed date: the Friday before when it
	 * falls on a Saturday, the Monday after when it falls on a Sunday, and
	 * unchanged otherwise.
	 *
	 * @param DateTimeImmutable $date Actual holiday date.
	 * @return DateTimeImmutable Observed date.
	 */
	public static function observed_date( DateTimeImmutable $date ) {
		$weekday = (int) $date->format( 'N' );

		if ( 6 === $weekday ) { // Saturday.
			return $date->modify( '-1 day' );
		}

		if ( 7 === $weekday ) { // Sunday.
			return $date->modify( '+1 day' );
		}

		return $date;
	}

	/**
	 * Build the set of excluded dates for one year from a series' holiday
	 * toggles.
	 *
	 * @param int   $year             Four-digit year.
	 * @param array $enabled_keys     Holiday keys (see get_definitions()) that are toggled on.
	 * @param bool  $include_observed Also exclude the shifted (Friday/Monday) date for a weekend holiday.
	 * @return array<string, string> Map of 'Y-m-d' => holiday label (reason).
	 */
	public static function excluded_dates_for_year( $year, array $enabled_keys, $include_observed = false ) {
		$definitions = self::get_definitions();
		$excluded    = array();

		foreach ( $enabled_keys as $key ) {
			if ( ! isset( $definitions[ $key ] ) ) {
				continue;
			}

			$rule = $definitions[ $key ];
			$date = self::date_for_rule( $rule, $year );

			if ( ! $date ) {
				continue;
			}

			$excluded[ $date->format( 'Y-m-d' ) ] = $rule['label'];

			if ( $include_observed && ! empty( $rule['observed'] ) ) {
				$observed = self::observed_date( $date );
				if ( $observed->format( 'Y-m-d' ) !== $date->format( 'Y-m-d' ) ) {
					$excluded[ $observed->format( 'Y-m-d' ) ] = sprintf(
						/* translators: %s: holiday name. */
						__( '%s (observed)', 'encore-events' ),
						$rule['label']
					);
				}
			}
		}

		return $excluded;
	}
}
