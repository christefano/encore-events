<?php
/**
 * The one generator that "Immediately" (on save), "Save and create events,"
 * the Tools page's "Run now," and the daily cron job all call. Every path
 * runs under the same per-series lock and the same idempotent existence
 * check, so they can never create duplicate clones for each other or for
 * two editors saving at once.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared generation entry point.
 */
class Encore_Generator {

	/**
	 * Clones created per run() call in "Immediately" mode before a follow-up
	 * batch is scheduled, so one long series never times out a page save.
	 */
	const BATCH_SIZE = 25;

	/**
	 * Run generation for a series.
	 *
	 * @param int    $original_id Original post ID.
	 * @param string $mode        'now' (save or follow-up batch), 'cron' (daily job), or 'manual' (a "generate now" request).
	 * @return array{created:int, skipped:int, more:bool, error:string|null}
	 */
	public static function run( $original_id, $mode ) {
		$original_id = (int) $original_id;

		if ( ! Encore_Series::is_original( $original_id ) || 'tribe_events' !== get_post_type( $original_id ) ) {
			return array(
				'created' => 0,
				'skipped' => 0,
				'more'    => false,
				'error'   => __( 'This event is not the original of a recurring series.', 'encore-events' ),
			);
		}

		$result = Encore_Lock::with_lock(
			$original_id,
			function () use ( $original_id ) {
				return self::run_locked( $original_id );
			}
		);

		if ( is_wp_error( $result ) ) {
			Encore_Log::record( $original_id, $mode, 0, 0, $result->get_error_message() );
			return array(
				'created' => 0,
				'skipped' => 0,
				'more'    => false,
				'error'   => $result->get_error_message(),
			);
		}

		Encore_Log::record( $original_id, $mode, $result['created'], $result['skipped'], $result['error'] );
		return $result;
	}

	/**
	 * Work out what a series should generate next: the lower bound, the
	 * rolling-window end, the cap on new clones, and the exclusion resolver.
	 * Shared with the meta box preview so the preview always matches what
	 * a run would do.
	 *
	 * Windowing follows the series' own creation mode, never the caller: a
	 * WP-Cron series only ever fills its rolling window, whether the daily
	 * job, "Run now," or "Save and create events" asked. An "Immediately"
	 * series works through its whole schedule in BATCH_SIZE passes. A
	 * schedule with no end and no window is never generated at all.
	 *
	 * @param int   $original_id Original post ID.
	 * @param array $config      Series config.
	 * @return array{tz:DateTimeZone, after:?DateTimeImmutable, window_end:?DateTimeImmutable, max_new:?int, existing_count:int, exclusions:Closure, error:?string}
	 */
	public static function plan( $original_id, array $config ) {
		$tz             = Encore_Cloner::event_timezone( $original_id );
		$existing_dates = Encore_Series::existing_occurrence_dates( $original_id );
		$existing_count = count( $existing_dates );
		$latest         = empty( $existing_dates ) ? null : end( $existing_dates );

		$plan = array(
			'tz'             => $tz,
			'after'          => $latest ? new DateTimeImmutable( $latest, $tz ) : null,
			'window_end'     => null,
			'max_new'        => self::BATCH_SIZE,
			'existing_count' => $existing_count,
			'exclusions'     => null,
			'error'          => null,
		);

		if ( 'cron' === $config['creation_mode'] ) {
			list( $window_value, $window_unit ) = Encore_Series::clamp_rolling_window(
				$config['rolling_window_value'] ?? 8,
				$config['rolling_window_unit'] ?? 'weeks'
			);
			$plan['window_end']                 = ( new DateTimeImmutable( 'now', $tz ) )->modify( '+' . $window_value . ' ' . $window_unit );
			$plan['max_new']                    = null;

			if ( 'unlimited' !== $config['hard_limit'] && '' !== $config['hard_limit'] ) {
				$plan['max_new'] = max( 0, (int) $config['hard_limit'] - $existing_count );
			}
		} elseif ( 'unlimited' === $config['end_type'] ) {
			$plan['error'] = __( '"Immediately" needs an end date or an occurrence count. It cannot be Unlimited.', 'encore-events' );
		}

		$extra         = array();
		$original_date = Encore_Series::original_date( $original_id );
		if ( $original_date ) {
			$extra[ $original_date ] = __( 'The original event', 'encore-events' );
		}
		$plan['exclusions'] = Encore_Series::exclusion_resolver( $config, $extra );

		return $plan;
	}

	/**
	 * The generation work itself; the caller already holds the series lock.
	 *
	 * @param int $original_id Original post ID.
	 * @return array{created:int, skipped:int, more:bool, error:string|null}
	 */
	private static function run_locked( $original_id ) {
		$config = Encore_Series::get_config( $original_id );
		$plan   = self::plan( $original_id, $config );

		if ( $plan['error'] ) {
			return array(
				'created' => 0,
				'skipped' => 0,
				'more'    => false,
				'error'   => $plan['error'],
			);
		}

		$generate_config                   = $config;
		$generate_config['existing_count'] = $plan['existing_count'];

		$generated = Encore_Recurrence::generate( $generate_config, $plan['exclusions'], $plan['tz'], $plan['after'], $plan['window_end'], $plan['max_new'] );

		$created = 0;
		$error   = null;

		foreach ( $generated['included'] as $date ) {
			$clone_id = Encore_Cloner::clone_for_date( $original_id, $date, $config );
			if ( is_wp_error( $clone_id ) ) {
				$error = $clone_id->get_error_message();
				break; // Stop the batch; the next run retries from the last successful date.
			}
			++$created;

			if ( ! Encore_Lock::refresh( $original_id ) ) {
				// Another process took the lock over (this run outlived
				// STALE_SECONDS); stop writing so the two never overlap.
				$error = __( 'Generation stopped early because another process took over this series. The next run continues where this one stopped.', 'encore-events' );
				break;
			}
		}

		$more = false;
		if ( 'cron' !== $config['creation_mode'] && ! $error && self::BATCH_SIZE === count( $generated['included'] ) ) {
			$more = self::more_remaining( $original_id, $config );
			if ( $more && ! wp_next_scheduled( 'encore_continue_batch', array( $original_id ) ) ) {
				wp_schedule_single_event( time() + 5, 'encore_continue_batch', array( $original_id ) );
			}
		}

		return array(
			'created' => $created,
			'skipped' => count( $generated['skipped'] ),
			'more'    => $more,
			'error'   => $error,
		);
	}

	/**
	 * Whether generating further would still produce at least one more date
	 * (used only to decide whether to schedule an "Immediately" follow-up).
	 *
	 * @param int   $original_id Original post ID.
	 * @param array $config      Series config.
	 * @return bool
	 */
	private static function more_remaining( $original_id, array $config ) {
		$plan                     = self::plan( $original_id, $config );
		$config['existing_count'] = $plan['existing_count'];
		$probe                    = Encore_Recurrence::generate( $config, $plan['exclusions'], $plan['tz'], $plan['after'], $plan['window_end'], 1 );

		return ! empty( $probe['included'] );
	}
}
