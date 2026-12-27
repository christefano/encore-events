<?php
/**
 * Creates one clone of an original TEC event for one occurrence date, and
 * copies the original's content to existing clones on request.
 *
 * Clones are created through TEC's tribe_create_event() advanced function,
 * which funnels through wp_insert_post() and TEC's normal save_post
 * listeners, the same path a human editor's Publish click takes. That is
 * what populates TEC 6's custom tables (tec_events, tec_occurrences); a
 * raw wp_insert_post() call with '_EventStartDate' postmeta would create a
 * post TEC's calendar and list views never find.
 *
 * Slugs: Encore never sets post_name (Decision 31). A clone's slug is
 * whatever WordPress, TEC, and any slug-related plugin on the site produce
 * for its title. The one adjustment is clean_draft_slug(), which keeps the
 * " (DRAFT)" title suffix out of the slug WordPress generates the first
 * time a Draft clone is published (Decision 33).
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clone creation, content propagation, and the Draft title suffix.
 */
class Encore_Cloner {

	/**
	 * Appended to a clone's title while its status is Draft (Decision 32).
	 */
	const DRAFT_TITLE_SUFFIX = ' (DRAFT)';

	/**
	 * Ticket postmeta never copied to a cloned ticket: sales counters, stock,
	 * the event link (set fresh), and the SKU (unique per ticket).
	 */
	const TICKET_META_DENYLIST = array(
		'_stock',
		'_stock_status',
		'total_sales',
		'_tec_tickets_commerce_event',
		'_sku',
	);

	/**
	 * Nesting depth of Encore's own writes to event and ticket posts. While
	 * above zero, the detach listeners ignore saves, since a save Encore
	 * makes is never an independent edit.
	 *
	 * @var int
	 */
	private static $writing = 0;

	/**
	 * Slugs WordPress is about to generate for Draft clones being
	 * published, keyed by post ID (see remember_draft_slug()).
	 *
	 * @var array<int,array{suffixed:string,clean:string}>
	 */
	private static $pending_slugs = array();

	/**
	 * Whether Encore itself is currently writing a clone or ticket.
	 *
	 * @return bool
	 */
	public static function is_writing() {
		return self::$writing > 0;
	}

	/**
	 * Create (or find, when it already exists) the clone for one occurrence
	 * date of a series.
	 *
	 * @param int    $original_id   Post ID of the original event.
	 * @param string $date          Occurrence date, Y-m-d, in the series timezone.
	 * @param array  $series_config Series recurrence config (see Encore_Series).
	 * @return int|WP_Error Clone post ID, or WP_Error on failure.
	 */
	public static function clone_for_date( $original_id, $date, array $series_config ) {
		$existing = self::find_existing_clone( $original_id, $date );
		if ( $existing ) {
			return $existing; // Idempotent, including a trashed clone, so a trashed date is never recreated.
		}

		++self::$writing;
		try {
			return self::create_clone( $original_id, $date, $series_config );
		} finally {
			--self::$writing;
		}
	}

	/**
	 * The body of clone_for_date(), run with the writing flag raised.
	 *
	 * @param int    $original_id   Post ID of the original event.
	 * @param string $date          Occurrence date, Y-m-d.
	 * @param array  $series_config Series recurrence config.
	 * @return int|WP_Error
	 */
	private static function create_clone( $original_id, $date, array $series_config ) {
		$original = get_post( $original_id );
		if ( ! $original || 'tribe_events' !== $original->post_type ) {
			return new WP_Error( 'encore_invalid_original', __( 'The original event could not be found.', 'encore-events' ) );
		}

		if ( ! function_exists( 'tribe_create_event' ) ) {
			return new WP_Error( 'encore_tec_missing', __( 'The Events Calendar is not active.', 'encore-events' ) );
		}

		$tz = self::event_timezone( $original_id );

		$orig_start = get_post_meta( $original_id, '_EventStartDate', true );
		$orig_end   = get_post_meta( $original_id, '_EventEndDate', true );
		if ( empty( $orig_start ) || empty( $orig_end ) ) {
			return new WP_Error( 'encore_missing_dates', __( 'The original event has no start or end date.', 'encore-events' ) );
		}

		$orig_start_dt = new DateTimeImmutable( $orig_start, $tz );
		$orig_end_dt   = new DateTimeImmutable( $orig_end, $tz );
		$duration      = $orig_start_dt->diff( $orig_end_dt ); // Multi-day events keep their duration.

		$new_start_dt = Encore_Recurrence::combine( $date, $orig_start_dt->format( 'H:i:s' ), $tz );
		$new_end_dt   = $new_start_dt->add( $duration );

		$status = ( 'draft' === ( $series_config['clone_status'] ?? '' ) ) ? 'draft' : 'publish';

		$args = array(
			'post_type'        => 'tribe_events',
			// Always the clean title on create and no post_name key at all,
			// so WordPress, TEC, and any slug plugin derive the slug from the
			// clean title. A Draft's " (DRAFT)" suffix is added afterward.
			'post_title'       => $original->post_title,
			'post_content'     => $original->post_content,
			'post_excerpt'     => $original->post_excerpt,
			'post_status'      => $status,
			'post_author'      => $original->post_author,
			'EventStartDate'   => $new_start_dt->format( 'Y-m-d' ),
			'EventStartHour'   => $new_start_dt->format( 'H' ),
			'EventStartMinute' => $new_start_dt->format( 'i' ),
			'EventEndDate'     => $new_end_dt->format( 'Y-m-d' ),
			'EventEndHour'     => $new_end_dt->format( 'H' ),
			'EventEndMinute'   => $new_end_dt->format( 'i' ),
			'EventAllDay'      => (bool) get_post_meta( $original_id, '_EventAllDay', true ),
			'EventTimezone'    => $tz->getName(),
		);

		$venue_id = get_post_meta( $original_id, '_EventVenueID', true );
		if ( $venue_id ) {
			$args['Venue'] = array( 'VenueID' => (int) $venue_id );
		}
		$organizer_id = get_post_meta( $original_id, '_EventOrganizerID', true );
		if ( $organizer_id ) {
			$args['Organizer'] = array( 'OrganizerID' => (int) $organizer_id );
		}

		// tribe_create_event() and not the ORM's tribe_events()->create(): on
		// TEC 6.17 the ORM returned false for every args shape tried, while
		// tribe_create_event() created the post and populated both TEC 6
		// custom tables (Decision 30).
		$clone_id = tribe_create_event( $args );

		if ( ! $clone_id || is_wp_error( $clone_id ) ) {
			return new WP_Error( 'encore_create_failed', __( 'The Events Calendar could not create the recurring event.', 'encore-events' ) );
		}

		// Mark the clone first, so every later step (and any listener those
		// steps trigger) already sees a clone and never an unmarked event.
		self::mark_as_clone( $clone_id, $original_id, $date );
		self::copy_taxonomies( $original_id, $clone_id );
		self::copy_featured_image( $original_id, $clone_id );
		self::copy_meta( $original_id, $clone_id );
		self::clone_tickets( $original_id, $clone_id, $orig_start_dt, $new_start_dt );

		if ( 'draft' === $status ) {
			// Title-only update; post_name is never part of it, and a Draft
			// has no slug yet (WordPress assigns one on first publish).
			wp_update_post(
				array(
					'ID'         => $clone_id,
					'post_title' => wp_slash( $original->post_title . self::DRAFT_TITLE_SUFFIX ),
				)
			);
		}

		/**
		 * Fires after Encore creates one clone.
		 *
		 * @param int    $clone_id    The new clone's post ID.
		 * @param int    $original_id The original's post ID.
		 * @param string $date        Occurrence date, Y-m-d.
		 */
		do_action( 'encore_clone_created', $clone_id, $original_id, $date );

		return (int) $clone_id;
	}

	/**
	 * Find an existing clone for a series/date, including a trashed one, so
	 * generation never recreates a date someone deliberately trashed.
	 *
	 * A direct query, not WP_Query: TEC 6's Custom_Tables\V1\WP_Query\
	 * Modifiers\Events_Only_Modifier rewrites every tribe_events WP_Query to
	 * its custom-tables path except when is_admin() is true, and that path
	 * defaults to "occurrence has not ended yet." WP-Cron requests run with
	 * is_admin() false, so idempotency during the daily job depends on a
	 * lookup that finds past clones as reliably as future ones. The query
	 * starts from the meta_key index on Encore's own keys.
	 *
	 * @param int    $original_id Original post ID.
	 * @param string $date        Occurrence date, Y-m-d.
	 * @return int|null
	 */
	public static function find_existing_clone( $original_id, $date ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see docblock.
		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm1.post_id
				 FROM {$wpdb->postmeta} pm1
				 INNER JOIN {$wpdb->postmeta} pm2 ON pm1.post_id = pm2.post_id AND pm2.meta_key = %s AND pm2.meta_value = %s
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm1.post_id
				 WHERE pm1.meta_key = %s AND pm1.meta_value = %s AND p.post_type = 'tribe_events'
				 LIMIT 1",
				ENCORE_META_OCCURRENCE_DATE,
				$date,
				ENCORE_META_SERIES_ID,
				(string) (int) $original_id
			)
		);

		return $post_id ? (int) $post_id : null;
	}

	/**
	 * Copy postmeta from the original to a clone, skipping denylisted keys.
	 * Values are slashed before writing, since add_post_meta() unslashes
	 * its input and would otherwise strip every backslash from the copy.
	 *
	 * @param int $original_id Original post ID.
	 * @param int $clone_id    Clone post ID.
	 */
	public static function copy_meta( $original_id, $clone_id ) {
		$all_meta = get_post_meta( $original_id );
		if ( ! is_array( $all_meta ) ) {
			return;
		}

		foreach ( $all_meta as $key => $values ) {
			if ( Encore_Meta_Denylist::is_denied( $key ) ) {
				continue;
			}
			delete_post_meta( $clone_id, $key );
			foreach ( $values as $value ) {
				add_post_meta( $clone_id, wp_slash( $key ), wp_slash( maybe_unserialize( $value ) ) );
			}
		}

		// A shared-capacity event starts its clone with the full shared
		// capacity; the remaining level is a sales count and is never copied.
		if ( get_post_meta( $clone_id, '_tribe_ticket_use_global_stock', true ) ) {
			$capacity = get_post_meta( $clone_id, '_tribe_ticket_capacity', true );
			if ( '' !== $capacity ) {
				update_post_meta( $clone_id, '_tribe_ticket_global_stock_level', $capacity );
			}
		}
	}

	/**
	 * Copy every taxonomy's terms (categories, tags) from original to clone.
	 *
	 * @param int $original_id Original post ID.
	 * @param int $clone_id    Clone post ID.
	 */
	public static function copy_taxonomies( $original_id, $clone_id ) {
		foreach ( get_object_taxonomies( 'tribe_events' ) as $taxonomy ) {
			$terms = wp_get_object_terms( $original_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) ) {
				wp_set_object_terms( $clone_id, $terms, $taxonomy );
			}
		}
	}

	/**
	 * Copy the featured image reference from original to clone, or remove
	 * the clone's when the original no longer has one.
	 *
	 * @param int $original_id Original post ID.
	 * @param int $clone_id    Clone post ID.
	 */
	public static function copy_featured_image( $original_id, $clone_id ) {
		$thumbnail_id = get_post_thumbnail_id( $original_id );
		if ( $thumbnail_id ) {
			set_post_thumbnail( $clone_id, $thumbnail_id );
		} else {
			delete_post_thumbnail( $clone_id );
		}
	}

	/**
	 * Write Encore's own series bookkeeping meta onto a new clone.
	 *
	 * @param int    $clone_id    Clone post ID.
	 * @param int    $original_id Original post ID.
	 * @param string $date        Occurrence date, Y-m-d.
	 */
	public static function mark_as_clone( $clone_id, $original_id, $date ) {
		update_post_meta( $clone_id, ENCORE_META_SERIES_ID, (int) $original_id );
		update_post_meta( $clone_id, ENCORE_META_OCCURRENCE_DATE, $date );
		update_post_meta( $clone_id, ENCORE_META_DETACHED, 0 );
		delete_post_meta( $clone_id, ENCORE_META_IS_ORIGINAL );
	}

	/**
	 * Duplicate every Tickets Commerce ticket on the original event to the
	 * clone. The sale window shifts by the same number of days as the event
	 * date and keeps its stored format (TC stores a date and a time in
	 * separate keys); stock starts fresh at the ticket's capacity; sales
	 * counters, the SKU, attendees, and orders are never copied.
	 *
	 * @param int               $original_id Original post ID.
	 * @param int               $clone_id    Clone post ID.
	 * @param DateTimeImmutable $orig_start  Original's start.
	 * @param DateTimeImmutable $new_start   Clone's start.
	 */
	public static function clone_tickets( $original_id, $clone_id, DateTimeImmutable $orig_start, DateTimeImmutable $new_start ) {
		if ( ! post_type_exists( 'tec_tc_ticket' ) ) {
			return; // Event Tickets / Tickets Commerce not active.
		}

		$offset_days = self::day_offset( $orig_start, $new_start );

		$ticket_ids = get_posts(
			array(
				'post_type'      => 'tec_tc_ticket',
				'posts_per_page' => 100,
				'post_status'    => 'any',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'menu_order ID',
				'order'          => 'ASC',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one lookup per clone of the original's own ticket set, not a listing query.
					array(
						'key'   => '_tec_tickets_commerce_event',
						'value' => (int) $original_id,
					),
				),
			)
		);

		++self::$writing;
		try {
			foreach ( $ticket_ids as $ticket_id ) {
				self::clone_ticket( $ticket_id, $clone_id, $offset_days );
			}
		} finally {
			--self::$writing;
		}
	}

	/**
	 * Copy one ticket to a clone.
	 *
	 * @param int $ticket_id   Source ticket post ID.
	 * @param int $clone_id    Clone post ID.
	 * @param int $offset_days Days to shift the sale window by.
	 */
	private static function clone_ticket( $ticket_id, $clone_id, $offset_days ) {
		$ticket = get_post( $ticket_id );
		if ( ! $ticket ) {
			return;
		}

		$new_ticket_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'tec_tc_ticket',
					'post_title'   => $ticket->post_title,
					'post_content' => $ticket->post_content,
					'post_excerpt' => $ticket->post_excerpt,
					'post_status'  => $ticket->post_status,
					'post_author'  => $ticket->post_author,
					'menu_order'   => $ticket->menu_order,
				)
			),
			true
		);

		if ( is_wp_error( $new_ticket_id ) ) {
			return;
		}

		foreach ( get_post_meta( $ticket_id ) as $key => $values ) {
			if ( in_array( $key, self::TICKET_META_DENYLIST, true ) || 0 === strpos( $key, '_tec_tc_ticket_status_count' ) ) {
				continue;
			}
			foreach ( $values as $value ) {
				add_post_meta( $new_ticket_id, wp_slash( $key ), wp_slash( maybe_unserialize( $value ) ) );
			}
		}

		update_post_meta( $new_ticket_id, '_tec_tickets_commerce_event', (int) $clone_id );

		foreach ( array( '_ticket_start_date', '_ticket_end_date', '_sale_price_start_date', '_sale_price_end_date' ) as $date_key ) {
			$raw = (string) get_post_meta( $ticket_id, $date_key, true );
			if ( '' !== $raw ) {
				$shifted = self::shift_date_string( $raw, $offset_days );
				if ( null !== $shifted ) {
					update_post_meta( $new_ticket_id, $date_key, $shifted );
				}
			}
		}

		// Capacity is configuration and copies over; stock is a sales count
		// and starts fresh at that capacity. A capacity of -1 is unlimited
		// and has no stock number at all.
		$capacity = get_post_meta( $ticket_id, '_tribe_ticket_capacity', true );
		if ( '' !== $capacity && (int) $capacity >= 0 ) {
			update_post_meta( $new_ticket_id, '_stock', (int) $capacity );
		}
		update_post_meta( $new_ticket_id, '_stock_status', 'instock' );
	}

	/**
	 * Whole calendar days from one date to another, counted on the dates
	 * alone so a DST change between them can never make it off by one.
	 *
	 * @param DateTimeImmutable $from Earlier date.
	 * @param DateTimeImmutable $to   Later date.
	 * @return int
	 */
	public static function day_offset( DateTimeImmutable $from, DateTimeImmutable $to ) {
		$utc = new DateTimeZone( 'UTC' );
		$a   = new DateTimeImmutable( $from->format( 'Y-m-d' ), $utc );
		$b   = new DateTimeImmutable( $to->format( 'Y-m-d' ), $utc );
		return (int) $a->diff( $b )->format( '%r%a' );
	}

	/**
	 * Shift a stored date by a number of days, keeping its format: a bare
	 * 'Y-m-d' stays a bare date and a 'Y-m-d H:i:s' keeps its time.
	 *
	 * @param string $raw         Stored value.
	 * @param int    $offset_days Days to add (negative to subtract).
	 * @return string|null Null when the value is not a recognizable date.
	 */
	public static function shift_date_string( $raw, $offset_days ) {
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(\s+\d{1,2}:\d{2}(:\d{2})?)?$/', trim( $raw ), $m ) ) {
			return null;
		}
		$utc     = new DateTimeZone( 'UTC' );
		$shifted = ( new DateTimeImmutable( $m[1], $utc ) )->modify( sprintf( '%+d days', (int) $offset_days ) )->format( 'Y-m-d' );
		return isset( $m[2] ) ? $shifted . ' ' . trim( $m[2] ) : $shifted;
	}

	/**
	 * Copy the original's current content and meta to every clone in the
	 * series that is not detached and not past. Never runs automatically,
	 * only from the meta box's "Apply changes to future recurring events"
	 * button. Runs under the series lock so it never interleaves with a
	 * generation run creating clones of the same series. A clone the
	 * current user cannot edit is skipped.
	 *
	 * @param int $original_id Original post ID.
	 * @return int|WP_Error Number of clones updated, or WP_Error when the series is busy.
	 */
	public static function apply_changes_to_future( $original_id ) {
		$original = get_post( $original_id );
		if ( ! $original || 'tribe_events' !== $original->post_type ) {
			return 0;
		}

		return Encore_Lock::with_lock(
			$original_id,
			function () use ( $original, $original_id ) {
				++self::$writing;
				try {
					return self::apply_changes_locked( $original, $original_id );
				} finally {
					--self::$writing;
				}
			}
		);
	}

	/**
	 * The body of apply_changes_to_future(), run under the lock.
	 *
	 * @param WP_Post $original    The original post.
	 * @param int     $original_id Original post ID.
	 * @return int
	 */
	private static function apply_changes_locked( WP_Post $original, $original_id ) {
		global $wpdb;

		$today = ( new DateTimeImmutable( 'now', self::event_timezone( $original_id ) ) )->format( 'Y-m-d' );

		// A direct query and not WP_Query, for the reason on find_existing_clone().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see comment above.
		$clone_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} series ON series.post_id = p.ID AND series.meta_key = %s AND series.meta_value = %s
				 INNER JOIN {$wpdb->postmeta} detached ON detached.post_id = p.ID AND detached.meta_key = %s AND detached.meta_value = '0'
				 INNER JOIN {$wpdb->postmeta} occ ON occ.post_id = p.ID AND occ.meta_key = %s AND occ.meta_value >= %s
				 WHERE p.post_type = 'tribe_events' AND p.post_status IN ('publish','future','draft','pending','private')",
				ENCORE_META_SERIES_ID,
				(string) (int) $original_id,
				ENCORE_META_DETACHED,
				ENCORE_META_OCCURRENCE_DATE,
				$today
			)
		);

		$check_caps = is_user_logged_in();
		$updated    = 0;
		foreach ( array_map( 'intval', $clone_ids ) as $clone_id ) {
			if ( $check_caps && ! current_user_can( 'edit_post', $clone_id ) ) {
				continue;
			}

			// A Draft clone keeps its " (DRAFT)" suffix (Decision 32); any
			// other status never has it. post_name is never part of this update.
			$title = 'draft' === get_post_status( $clone_id )
				? $original->post_title . self::DRAFT_TITLE_SUFFIX
				: $original->post_title;

			wp_update_post(
				wp_slash(
					array(
						'ID'           => $clone_id,
						'post_title'   => $title,
						'post_content' => $original->post_content,
						'post_excerpt' => $original->post_excerpt,
					)
				)
			);
			self::copy_taxonomies( $original_id, $clone_id );
			self::copy_featured_image( $original_id, $clone_id );
			self::copy_meta( $original_id, $clone_id );
			update_post_meta( $clone_id, ENCORE_META_SERIES_ID, (int) $original_id );
			update_post_meta( $clone_id, ENCORE_META_DETACHED, 0 );
			++$updated;
		}

		return $updated;
	}

	/**
	 * Mark a clone detached: an edit to its own content, tickets, venue, or
	 * any other field means it no longer follows the original, and
	 * apply_changes_to_future() skips it from then on.
	 *
	 * @param int $clone_id Clone post ID.
	 */
	public static function mark_detached( $clone_id ) {
		update_post_meta( $clone_id, ENCORE_META_DETACHED, 1 );
	}

	/**
	 * Whether a title ends with the Draft suffix.
	 *
	 * @param string $title Post title.
	 * @return bool
	 */
	public static function has_draft_suffix( $title ) {
		$suffix_len = strlen( self::DRAFT_TITLE_SUFFIX );
		return strlen( (string) $title ) > $suffix_len && substr( (string) $title, -$suffix_len ) === self::DRAFT_TITLE_SUFFIX;
	}

	/**
	 * A title without the Draft suffix.
	 *
	 * @param string $title Post title.
	 * @return string
	 */
	public static function strip_draft_suffix( $title ) {
		return self::has_draft_suffix( $title ) ? substr( $title, 0, -strlen( self::DRAFT_TITLE_SUFFIX ) ) : (string) $title;
	}

	/**
	 * Remove a clone's " (DRAFT)" title suffix when it leaves Draft for
	 * Published, Scheduled, or Private, from the post editor, Quick Edit,
	 * bulk edit, or code (Decision 32). Hooked to `wp_insert_post_data`.
	 *
	 * @param array $data    Sanitized post data about to be saved.
	 * @param array $postarr Raw post data passed to wp_insert_post().
	 * @return array
	 */
	public static function maybe_strip_draft_suffix( array $data, array $postarr ) {
		$live = array( 'publish', 'future', 'private' );
		if ( 'tribe_events' !== ( $data['post_type'] ?? '' ) || ! in_array( $data['post_status'] ?? '', $live, true ) ) {
			return $data;
		}

		$post_id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! $post_id || in_array( get_post_status( $post_id ), $live, true ) || ! Encore_Series::is_clone( $post_id ) ) {
			return $data;
		}

		// $data is slashed here; the suffix itself has no characters wp_slash() changes.
		$data['post_title'] = self::strip_draft_suffix( $data['post_title'] );
		return $data;
	}

	/**
	 * First half of the Draft slug fix (Decision 33). WordPress generates a
	 * Draft's first slug from the incoming title before any filter that can
	 * change that title runs, so a clone titled "Club night (DRAFT)" would
	 * get the slug "club-night-draft" on first publish. This listener runs
	 * on `wp_insert_post_empty_content`, the one filter core fires after
	 * reading the title and before generating the slug, and records the
	 * slug core is about to derive from the suffixed title together with
	 * the slug the clean title gives. It changes nothing itself and always
	 * returns $maybe_empty untouched.
	 *
	 * @param bool  $maybe_empty Whether core considers the post empty.
	 * @param array $postarr     Sanitized post data (title as core will use it).
	 * @return bool
	 */
	public static function remember_draft_slug( $maybe_empty, $postarr ) {
		$post_id = (int) ( $postarr['ID'] ?? 0 );
		unset( self::$pending_slugs[ $post_id ] );

		$title  = (string) ( $postarr['post_title'] ?? '' );
		$status = (string) ( $postarr['post_status'] ?? '' );

		if ( $post_id
			&& 'tribe_events' === ( $postarr['post_type'] ?? '' )
			&& empty( $postarr['post_name'] )
			&& '' === (string) get_post_field( 'post_name', $post_id )
			&& ! in_array( $status, array( 'draft', 'pending', 'auto-draft', 'inherit' ), true )
			&& self::has_draft_suffix( $title )
			&& Encore_Series::is_clone( $post_id )
		) {
			self::$pending_slugs[ $post_id ] = array(
				'suffixed' => sanitize_title( $title ),
				'clean'    => sanitize_title( self::strip_draft_suffix( $title ) ),
			);
		}

		return $maybe_empty;
	}

	/**
	 * Second half of the Draft slug fix (Decision 33), on
	 * `wp_unique_post_slug`. When the slug core derived is exactly the one
	 * remember_draft_slug() predicted from the suffixed title, the slug is
	 * recomputed through core's own wp_unique_post_slug() from the clean
	 * title instead, so the result is what WordPress (and every slug
	 * filter on the site) would give a hand-made event with the clean
	 * title. Any other slug passes through untouched: Encore imposes no
	 * slug scheme of its own.
	 *
	 * @param string $slug          Unique slug core computed.
	 * @param int    $post_id       Post ID.
	 * @param string $post_status   Post status.
	 * @param string $post_type     Post type.
	 * @param int    $post_parent   Parent post ID.
	 * @param string $original_slug Slug before uniqueness was applied.
	 * @return string
	 */
	public static function clean_draft_slug( $slug, $post_id, $post_status, $post_type, $post_parent, $original_slug ) {
		if ( empty( self::$pending_slugs[ $post_id ] ) ) {
			return $slug;
		}

		$pending = self::$pending_slugs[ $post_id ];
		unset( self::$pending_slugs[ $post_id ] ); // Also stops the nested call below from re-entering.

		if ( $original_slug !== $pending['suffixed'] || '' === $pending['clean'] ) {
			return $slug;
		}

		return wp_unique_post_slug( $pending['clean'], $post_id, $post_status, $post_type, $post_parent );
	}

	/**
	 * The timezone to use for a series: the event's own configured timezone
	 * when set, otherwise the site timezone (Decision 24).
	 *
	 * @param int $event_id Event post ID.
	 * @return DateTimeZone
	 */
	public static function event_timezone( $event_id ) {
		$tz_string = get_post_meta( $event_id, '_EventTimezone', true );
		if ( $tz_string ) {
			try {
				return new DateTimeZone( $tz_string );
			} catch ( Exception $e ) {
				unset( $e ); // An unknown timezone string falls through to the site timezone.
			}
		}
		return wp_timezone();
	}
}
