<?php
/**
 * Recurrence date math: turns a series recurrence config into an ordered
 * list of occurrence dates, applying an exclusion set (holidays and custom
 * excluded dates) along the way. Pure date math, no WordPress or TEC calls,
 * so it is covered by tests/run-tests.php without a WordPress bootstrap.
 *
 * Every date is handled as a 'Y-m-d' string plus a DateTimeZone, and clone
 * wall-clock times are always built from an 'Y-m-d H:i:s' string against
 * that timezone (never by adding a number of seconds to a timestamp), so a
 * recurrence that crosses a DST boundary keeps the same local start time
 * instead of drifting by an hour.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recurrence engine.
 */
class Encore_Recurrence {

	/** Safety ceiling on candidate dates considered in one generate() call, guarding against a misconfigured series looping indefinitely. */
	const MAX_CANDIDATES = 5000;

	/**
	 * Generate occurrence dates for a series.
	 *
	 * @param array                  $config     Recurrence config, see Encore_Series::default_config() for the full shape.
	 * @param array|Closure          $exclusions Map of 'Y-m-d' => reason, or a Closure taking a four-digit year and
	 *                                           returning that year's map (resolved lazily, once per year, so an
	 *                                           unbounded series is never limited to a precomputed span of years).
	 *                                           Excluded dates are skipped and do not count toward end_count.
	 * @param DateTimeZone           $tz         Site or event timezone.
	 * @param DateTimeImmutable|null $after      Exclusive lower bound (the latest existing occurrence). Null starts at config start_date.
	 * @param DateTimeImmutable|null $window_end Inclusive upper bound (cron rolling window). Null means no window cap.
	 * @param int|null               $max_new    Cap on the number of included dates this call returns (a batch size or remaining hard-limit budget). Null means no cap here.
	 * @return array{included: string[], skipped: array<string,string>}
	 */
	public static function generate( array $config, $exclusions, DateTimeZone $tz, ?DateTimeImmutable $after = null, ?DateTimeImmutable $window_end = null, ?int $max_new = null ) {
		$included = array();
		$skipped  = array();
		$by_year  = array();

		if ( null !== $max_new && $max_new <= 0 ) {
			// An exhausted budget (a hard limit already reached) creates nothing.
			return array(
				'included' => $included,
				'skipped'  => $skipped,
			);
		}

		$end_date_limit = null;
		if ( 'date' === ( $config['end_type'] ?? '' ) && ! empty( $config['end_date'] ) ) {
			$end_date_limit = new DateTimeImmutable( $config['end_date'], $tz );
		}

		$end_count_limit = null;
		if ( 'count' === ( $config['end_type'] ?? '' ) && ! empty( $config['end_count'] ) ) {
			$end_count_limit = (int) $config['end_count'];
		}

		$existing_count = (int) ( $config['existing_count'] ?? 0 );

		$candidates = self::candidates( $config, $tz );
		$seen       = 0;

		foreach ( $candidates as $candidate ) {
			++$seen;
			if ( $seen > self::MAX_CANDIDATES ) {
				break;
			}

			$date        = $candidate['date'];
			$skip_reason = $candidate['skip_reason'];

			if ( $after && $date <= $after ) {
				continue;
			}

			if ( $window_end && $date > $window_end ) {
				break;
			}

			if ( $end_date_limit && $date > $end_date_limit ) {
				break;
			}

			if ( null !== $skip_reason ) {
				// A calendar fact (e.g. no 31st in this month), not an
				// exclusion: shown in the preview's skipped list, keyed by
				// year-month since there is no real day, but never counted
				// toward end_count (Decision 21; the visibility is new,
				// Decision 14 of the item-16 batch).
				$skipped[ $date->format( 'Y-m' ) ] = $skip_reason;
				continue;
			}

			if ( $end_count_limit && ( $existing_count + count( $included ) ) >= $end_count_limit ) {
				break;
			}

			$key = $date->format( 'Y-m-d' );

			if ( $exclusions instanceof Closure ) {
				$year = (int) $date->format( 'Y' );
				if ( ! isset( $by_year[ $year ] ) ) {
					$by_year[ $year ] = (array) $exclusions( $year );
				}
				$excluded = $by_year[ $year ];
			} else {
				$excluded = (array) $exclusions;
			}

			if ( isset( $excluded[ $key ] ) ) {
				$skipped[ $key ] = $excluded[ $key ];
				continue;
			}

			$included[] = $key;

			if ( null !== $max_new && count( $included ) >= $max_new ) {
				break;
			}
		}

		return array(
			'included' => $included,
			'skipped'  => $skipped,
		);
	}

	/**
	 * Build the ascending candidate date sequence for a recurrence config,
	 * ignoring exclusions and end conditions (generate() above applies
	 * those). Returns a Generator so an unbounded pattern never has to be
	 * materialized in full.
	 *
	 * @param array        $config Recurrence config.
	 * @param DateTimeZone $tz     Series timezone.
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function candidates( array $config, DateTimeZone $tz ) {
		$pattern = $config['pattern'] ?? 'daily';
		$start   = new DateTimeImmutable( $config['start_date'], $tz );

		switch ( $pattern ) {
			case 'daily':
				return self::interval_days( $start, max( 1, (int) ( $config['interval'] ?? 1 ) ) );

			case 'weekly':
				return self::interval_weeks( $start, max( 1, (int) ( $config['interval'] ?? 1 ) ), self::normalize_weekdays( $config['days_of_week'] ?? array() ) );

			case 'monthly_date':
				return self::interval_months_by_date( $start, max( 1, (int) ( $config['interval'] ?? 1 ) ), (int) ( $config['month_day'] ?? $start->format( 'j' ) ) );

			case 'monthly_weekday':
				return self::interval_months_by_weekday( $start, max( 1, (int) ( $config['interval'] ?? 1 ) ), (int) ( $config['month_weekday'] ?? 1 ), $config['month_week_position'] ?? 1 );

			case 'custom':
				return self::custom( $start, $config, $tz );

			default:
				return self::empty_generator();
		}
	}

	/**
	 * A generator that yields nothing (an unknown pattern).
	 *
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function empty_generator() {
		yield from array();
	}

	/**
	 * Every N days starting at $start.
	 *
	 * @param DateTimeImmutable $start    First date.
	 * @param int               $interval Days between dates.
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function interval_days( DateTimeImmutable $start, $interval ) {
		$date = $start;
		while ( true ) {
			yield array(
				'date'        => $date,
				'skip_reason' => null,
			);
			$date = $date->modify( '+' . $interval . ' days' );
		}
	}

	/**
	 * One or more weekdays, every N weeks, counted in whole weeks from the
	 * Monday of $start's week.
	 *
	 * @param DateTimeImmutable $start    First date.
	 * @param int               $interval Weeks between active weeks.
	 * @param int[]             $weekdays ISO-8601 weekdays (1 Monday through 7 Sunday).
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function interval_weeks( DateTimeImmutable $start, $interval, array $weekdays ) {
		if ( empty( $weekdays ) ) {
			$weekdays = array( (int) $start->format( 'N' ) );
		}
		sort( $weekdays );

		$start_monday = $start->modify( '-' . ( ( (int) $start->format( 'N' ) ) - 1 ) . ' days' )->setTime( 0, 0 );
		$date         = $start_monday;
		$week_index   = 0;

		while ( true ) {
			if ( 0 === ( $week_index % $interval ) ) {
				foreach ( $weekdays as $weekday ) {
					$candidate = $date->modify( '+' . ( $weekday - 1 ) . ' days' );
					if ( $candidate >= $start ) {
						yield array(
							'date'        => $candidate,
							'skip_reason' => null,
						);
					}
				}
			}
			$date = $date->modify( '+7 days' );
			++$week_index;
		}
	}

	/**
	 * The same day-of-month every N months. A month that has no such day
	 * (e.g. day 31 in February) yields a `skip_reason` entry instead of a
	 * real date (Decision 62, item 14): a calendar fact, not an exclusion,
	 * so it is shown in the preview's skipped list but never counts toward
	 * an end count. The loop is bounded at MAX_CANDIDATES months and always
	 * yields (a real date or a skip reason) every iteration, so a day that
	 * never exists in the month a fixed interval keeps landing on (Custom
	 * every 12 months from a month with no 31st, for example) terminates
	 * instead of hanging: generate()'s own guard only counts yielded dates,
	 * so a generator that never yields would otherwise never return control.
	 *
	 * @param DateTimeImmutable $start    First date.
	 * @param int               $interval Months between dates.
	 * @param int               $day      Day of the month, 1-31.
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function interval_months_by_date( DateTimeImmutable $start, $interval, $day ) {
		$interval    = max( 1, (int) $interval ); // Every unit is handled, including an interval of 0.
		$month_start = $start->modify( 'first day of this month' )->setTime( 0, 0 );
		$i           = 0;

		while ( $i <= self::MAX_CANDIDATES ) {
			$month_cursor  = $month_start->modify( '+' . ( $i * $interval ) . ' months' );
			$days_in_month = (int) $month_cursor->format( 't' );

			if ( $day <= $days_in_month ) {
				$candidate = $month_cursor->modify( '+' . ( $day - 1 ) . ' days' );
				if ( $candidate >= $start ) {
					yield array(
						'date'        => $candidate,
						'skip_reason' => null,
					);
				}
			} elseif ( $month_cursor >= $start ) {
				yield array(
					'date'        => $month_cursor,
					'skip_reason' => sprintf(
						/* translators: %s: ordinal day of the month, e.g. "31st". */
						__( 'No %s in this month', 'encore-events' ),
						self::ordinal( $day )
					),
				);
			}

			++$i;
		}
	}

	/**
	 * The Nth (or last) weekday of the month, every N months. Every month
	 * has at least four of any weekday, so positions 1 through 4 and
	 * "last" always exist; the loop is still bounded at MAX_CANDIDATES for
	 * the same defense-in-depth reason as interval_months_by_date().
	 *
	 * @param DateTimeImmutable $start    First date.
	 * @param int               $interval Months between dates.
	 * @param int               $weekday  ISO-8601 weekday, 1-7.
	 * @param int|string        $position 1-4, or the string 'last'.
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function interval_months_by_weekday( DateTimeImmutable $start, $interval, $weekday, $position ) {
		$interval    = max( 1, (int) $interval ); // Every unit is handled, including an interval of 0.
		$month_start = $start->modify( 'first day of this month' )->setTime( 0, 0 );
		$i           = 0;

		while ( $i <= self::MAX_CANDIDATES ) {
			$month_cursor = $month_start->modify( '+' . ( $i * $interval ) . ' months' );
			$year         = (int) $month_cursor->format( 'Y' );
			$month        = (int) $month_cursor->format( 'n' );

			$candidate = ( 'last' === $position )
				? Encore_Holidays::last_weekday_of_month( $year, $month, $weekday )
				: Encore_Holidays::nth_weekday_of_month( $year, $month, $weekday, (int) $position );

			if ( $candidate >= $start ) {
				yield array(
					'date'        => $candidate,
					'skip_reason' => null,
				);
			}

			++$i;
		}
	}

	/**
	 * An ordinal suffix for a day of the month (31 -> "31st").
	 *
	 * @param int $day Day of the month.
	 * @return string
	 */
	private static function ordinal( $day ) {
		$day = (int) $day;
		if ( $day % 100 >= 11 && $day % 100 <= 13 ) {
			return $day . 'th';
		}
		switch ( $day % 10 ) {
			case 1:
				return $day . 'st';
			case 2:
				return $day . 'nd';
			case 3:
				return $day . 'rd';
			default:
				return $day . 'th';
		}
	}

	/**
	 * Custom pattern: an interval in days/weeks/months (optional), merged
	 * with a hand-picked list of dates (optional). At least one of the two
	 * is expected to be configured; an empty config yields nothing.
	 *
	 * @param DateTimeImmutable $start  First date.
	 * @param array             $config Recurrence config.
	 * @param DateTimeZone      $tz     Series timezone.
	 * @return Generator<array{date:DateTimeImmutable, skip_reason:?string}>
	 */
	private static function custom( DateTimeImmutable $start, array $config, DateTimeZone $tz ) {
		$interval = (int) ( $config['interval'] ?? 0 );
		$unit     = $config['unit'] ?? 'days';

		$interval_gen = null;
		if ( $interval > 0 ) {
			switch ( $unit ) {
				case 'weeks':
					$interval_gen = self::interval_weeks( $start, $interval, self::normalize_weekdays( $config['days_of_week'] ?? array() ) );
					break;
				case 'months':
					$interval_gen = self::interval_months_by_date( $start, $interval, (int) ( $config['month_day'] ?? $start->format( 'j' ) ) );
					break;
				case 'days':
				default:
					$interval_gen = self::interval_days( $start, $interval );
					break;
			}
		}

		$picked = array();
		foreach ( (array) ( $config['custom_dates'] ?? array() ) as $raw ) {
			try {
				$picked[] = new DateTimeImmutable( $raw, $tz );
			} catch ( Exception $e ) {
				continue;
			}
		}
		sort( $picked );

		if ( ! $interval_gen ) {
			foreach ( $picked as $date ) {
				yield array(
					'date'        => $date,
					'skip_reason' => null,
				);
			}
			return;
		}

		// Merge the interval generator (now internally bounded even for
		// 'months', Decision 62) with the finite, sorted hand-picked list,
		// always emitting in ascending order.
		$picked_index = 0;
		$picked_count = count( $picked );
		foreach ( $interval_gen as $candidate ) {
			$candidate_date = $candidate['date'];
			while ( $picked_index < $picked_count && $picked[ $picked_index ] < $candidate_date ) {
				yield array(
					'date'        => $picked[ $picked_index ],
					'skip_reason' => null,
				);
				++$picked_index;
			}
			if ( null === $candidate['skip_reason'] && $picked_index < $picked_count && $picked[ $picked_index ]->format( 'Y-m-d' ) === $candidate_date->format( 'Y-m-d' ) ) {
				++$picked_index; // Dedup: same date from both sources.
			}
			yield $candidate;
		}

		// The interval generator ended (bounded by MAX_CANDIDATES months, for
		// 'months'): flush any hand-picked dates later than its last candidate.
		while ( $picked_index < $picked_count ) {
			yield array(
				'date'        => $picked[ $picked_index ],
				'skip_reason' => null,
			);
			++$picked_index;
		}
	}

	/**
	 * Normalize a days-of-week input (ints or numeric strings) to a sorted,
	 * deduped array of ISO-8601 weekdays.
	 *
	 * @param array $weekdays Raw weekday values.
	 * @return int[]
	 */
	private static function normalize_weekdays( array $weekdays ) {
		$weekdays = array_values( array_unique( array_map( 'intval', $weekdays ) ) );
		$weekdays = array_filter(
			$weekdays,
			function ( $w ) {
				return $w >= 1 && $w <= 7;
			}
		);
		sort( $weekdays );
		return $weekdays;
	}

	/**
	 * Build a wall-clock DateTimeImmutable for a clone: the given date
	 * combined with the given time-of-day, in the given timezone. Always
	 * constructed from a date+time string (never by adding seconds to a
	 * timestamp), so the local clock time is preserved across a DST
	 * transition between the original and the clone.
	 *
	 * @param string       $date Y-m-d.
	 * @param string       $time H:i:s.
	 * @param DateTimeZone $tz   Series timezone.
	 * @return DateTimeImmutable
	 */
	public static function combine( $date, $time, DateTimeZone $tz ) {
		return new DateTimeImmutable( $date . ' ' . $time, $tz );
	}
}
