<?php
/**
 * The postmeta keys a clone never inherits from the original event.
 *
 * Tournament association for Ryō Chess, wp-tournament-manager (TM), and
 * wp-etr lives in each plugin's own custom database tables keyed by the
 * event's post ID, not in postmeta on the event post (confirmed by reading
 * their schema and meta box classes), so a clone is never automatically
 * linked to a tournament that references the original. The display
 * toggles those plugins write on the event post (`_ryochess_show_registrations`,
 * `_ryochess_show_photos`, `_ryochess_hidden_sections` and their `_etr_`
 * equivalents) are event-page settings and copy like any other postmeta.
 * Their test-registrant bookkeeping on the event post
 * (`_ryochess_test_used`, `_ryochess_test_avatar_ids` and the `_etr_`
 * equivalents) records which test registrants one event already used, so
 * it is denied.
 *
 * Also denied: TEC's own internal date/occurrence keys (set fresh on every
 * clone by TEC's create call), TEC's event status (a canceled or postponed
 * original must not cancel its clones), post transients (Event Tickets
 * caches an event's attendee list as `_transient_tribe_attendees` postmeta
 * on the event itself), attendee/order keys, edit locks, and Encore's own
 * series bookkeeping.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clone meta denylist.
 */
class Encore_Meta_Denylist {

	/**
	 * Exact postmeta keys never copied to a clone.
	 *
	 * @return string[]
	 */
	public static function keys() {
		$keys = array(
			// Edit locks.
			'_edit_lock',
			'_edit_last',

			// TEC date/occurrence bookkeeping, set fresh by TEC for each clone.
			'_EventStartDate',
			'_EventEndDate',
			'_EventStartDateUTC',
			'_EventEndDateUTC',
			'_EventDuration',
			'_EventTimezoneAbbr', // PST and PDT differ across a DST change.
			'_EventOriginalTimezone',
			'_EventRecurrence',

			// Attendee, order, and sales keys. These belong on attendee,
			// order, and ticket posts and are denied defensively.
			'total_sales',
			'_stock',

			// Ryō Chess and wp-etr test-registrant bookkeeping on the event post,
			// plus their per-attendee keys (defensive).
			'_ryochess_test_used',
			'_ryochess_test_avatar_ids',
			'_ryochess_test_registrant',
			'_ryochess_status',
			'_ryochess_rating_source',
			'_ryochess_rating_checked',
			'_etr_test_used',
			'_etr_test_avatar_ids',
			'_etr_test_registrant',
			'_etr_status',
			'_wpmtm_rating_source',
			'_wpmtm_rating_checked',

			// Encore's own bookkeeping: a clone is not a series definition,
			// and its own series identity is written by Encore_Cloner.
			ENCORE_META_CONFIG,
			ENCORE_META_LAST_RUN,
			ENCORE_META_LAST_ERROR,
			ENCORE_META_IS_ORIGINAL,
			ENCORE_META_SERIES_ID,
			ENCORE_META_OCCURRENCE_DATE,
			ENCORE_META_DETACHED,
		);

		/**
		 * Filter the postmeta keys never copied from the original to a clone.
		 *
		 * @param string[] $keys Exact meta keys.
		 */
		return apply_filters( 'encore_clone_meta_denylist', $keys );
	}

	/**
	 * Key prefixes never copied, for families of keys with variable names.
	 *
	 * @return string[]
	 */
	public static function prefixes() {
		/**
		 * Filter the postmeta key prefixes never copied to a clone.
		 *
		 * @param string[] $prefixes Key prefixes.
		 */
		return (array) apply_filters( 'encore_clone_meta_denylist_prefixes', array( '_tec_tc_', '_tec_tickets_commerce_', '_tribe_', '_transient_' ) );
	}

	/**
	 * Keys under a denied prefix that are event configuration and do copy:
	 * the event's default ticket provider and its shared-capacity settings.
	 *
	 * @return string[]
	 */
	public static function allowed() {
		/**
		 * Filter the postmeta keys copied to a clone despite a denied prefix.
		 *
		 * @param string[] $keys Exact meta keys.
		 */
		return (array) apply_filters(
			'encore_clone_meta_allowlist',
			array(
				'_tribe_default_ticket_provider',
				'_tribe_ticket_use_global_stock',
				'_tribe_ticket_capacity',
				'_tribe_ticket_show_not_going',
				'_tribe_hide_attendees_list',
			)
		);
	}

	/**
	 * Whether a meta key is denied: an exact match, or a prefix match that
	 * allowed() does not exempt.
	 *
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	public static function is_denied( $meta_key ) {
		if ( in_array( $meta_key, self::keys(), true ) ) {
			return true;
		}

		foreach ( self::prefixes() as $prefix ) {
			if ( 0 === strpos( $meta_key, $prefix ) ) {
				return ! in_array( $meta_key, self::allowed(), true );
			}
		}

		return false;
	}
}
