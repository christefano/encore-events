<?php
/**
 * The "Encore Recurring Events" WP_List_Table: columns, status views, search,
 * sortable date, row actions, and bulk actions. Every state-changing
 * action is performed by Encore_Admin_List::handle_actions() on
 * admin_init, behind a nonce and a per-post capability check.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List of every clone.
 */
class Encore_List_Table extends WP_List_Table {

	const PER_PAGE = 50;

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'recurring_event',
				'plural'   => 'recurring_events',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Column headers.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox">',
			'title'    => __( 'Title', 'encore-events' ),
			'date'     => __( 'Date', 'encore-events' ),
			'series'   => __( 'Series', 'encore-events' ),
			'status'   => __( 'Status', 'encore-events' ),
			'detached' => __( 'Detached', 'encore-events' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'date' => array( 'date', false ),
		);
	}

	/**
	 * The series filter from the query string (0 for none).
	 *
	 * @return int
	 */
	private function series_filter() {
		return isset( $_GET['series'] ) ? absint( $_GET['series'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	}

	/**
	 * The current status view.
	 *
	 * @return string
	 */
	private function current_view() {
		$view = isset( $_GET['status_view'] ) ? sanitize_key( wp_unslash( $_GET['status_view'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		return in_array( $view, array( 'all', 'publish', 'draft', 'canceled', 'trash' ), true ) ? $view : 'all';
	}

	/**
	 * Status view links with counts (which follow the series filter).
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$base    = remove_query_arg( array( 'status_view', 'paged', 'encore_done', 'encore_failed' ) );
		$current = $this->current_view();
		$counts  = $this->status_counts();
		$labels  = array(
			'all'      => __( 'All', 'encore-events' ),
			'publish'  => __( 'Published', 'encore-events' ),
			'draft'    => __( 'Draft', 'encore-events' ),
			'canceled' => __( 'Canceled', 'encore-events' ),
			'trash'    => __( 'Trash', 'encore-events' ),
		);

		$views = array();
		foreach ( $labels as $key => $label ) {
			$count = $counts[ $key ] ?? 0;
			if ( 'all' !== $key && 0 === $count ) {
				continue;
			}
			$url           = 'all' === $key ? $base : add_query_arg( 'status_view', $key, $base );
			$attrs         = $current === $key ? ' class="current" aria-current="page"' : '';
			$views[ $key ] = sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $url ), $attrs, esc_html( $label ), $count );
		}

		return $views;
	}

	/**
	 * Clone counts per view. "Canceled" is TEC postmeta
	 * (`_tribe_events_status` = 'canceled') and not a post_status, so a
	 * canceled clone counts under Canceled and not under its own
	 * Published/Draft, the same way Trash takes priority over both.
	 *
	 * @return array<string,int>
	 */
	private function status_counts() {
		global $wpdb;

		$counts = array(
			'all'      => 0,
			'publish'  => 0,
			'draft'    => 0,
			'canceled' => 0,
			'trash'    => 0,
		);

		$series = $this->series_filter();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- grouped counts across every clone status, including trash, in one query; starts from the meta_key index on Encore's own key.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_status, cancel_meta.meta_value AS cancel_status, COUNT(*) AS total
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s AND ( %d = 0 OR pm.meta_value = %s )
				 LEFT JOIN {$wpdb->postmeta} cancel_meta ON cancel_meta.post_id = p.ID AND cancel_meta.meta_key = '_tribe_events_status'
				 WHERE p.post_type = 'tribe_events'
				 GROUP BY p.post_status, cancel_meta.meta_value",
				ENCORE_META_SERIES_ID,
				$series,
				(string) $series
			)
		);

		foreach ( $rows as $row ) {
			if ( 'trash' === $row->post_status ) {
				$counts['trash'] += (int) $row->total;
				continue; // "All" excludes Trash, matching WordPress's own list tables.
			}
			if ( 'canceled' === $row->cancel_status ) {
				$counts['canceled'] += (int) $row->total;
			} elseif ( isset( $counts[ $row->post_status ] ) ) {
				$counts[ $row->post_status ] += (int) $row->total;
			}
			$counts['all'] += (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Query the current page of clones.
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );

		$paged       = $this->get_pagenum();
		$search      = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search.
		$order       = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'ASC' : 'DESC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only sort direction.
		$status_view = $this->current_view();
		$series      = $this->series_filter();
		$live        = array( 'publish', 'future', 'draft', 'pending', 'private' );

		$args = array(
			'post_type'      => 'tribe_events',
			'posts_per_page' => self::PER_PAGE,
			'paged'          => $paged,
			'orderby'        => 'meta_value',
			'meta_key'       => ENCORE_META_OCCURRENCE_DATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- sort key is Encore's own occurrence-date meta, one row per clone.
			'order'          => $order,
			's'              => $search,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- filters on Encore's own series meta and TEC's status meta only.
				'relation' => 'AND',
				array(
					'key'     => ENCORE_META_SERIES_ID,
					'compare' => 'EXISTS',
				),
			),
		);

		$not_canceled = array(
			'relation' => 'OR',
			array(
				'key'     => '_tribe_events_status',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => '_tribe_events_status',
				'value'   => 'canceled',
				'compare' => '!=',
			),
		);

		if ( 'trash' === $status_view ) {
			$args['post_status'] = 'trash';
		} elseif ( 'canceled' === $status_view ) {
			$args['post_status']  = $live;
			$args['meta_query'][] = array(
				'key'   => '_tribe_events_status',
				'value' => 'canceled',
			);
		} elseif ( in_array( $status_view, array( 'publish', 'draft' ), true ) ) {
			$args['post_status']  = $status_view;
			$args['meta_query'][] = $not_canceled;
		} else {
			$args['post_status']  = $live;
			$args['meta_query'][] = $not_canceled;
		}

		if ( $series ) {
			$args['meta_query'][] = array(
				'key'   => ENCORE_META_SERIES_ID,
				'value' => (string) $series,
			);
		}

		$query = new WP_Query( $args );

		// WP_Query already primed this page's postmeta in one query; prime
		// the series originals the same way so the Series column never
		// queries once per row.
		$series_ids = array();
		foreach ( $query->posts as $post ) {
			$series_ids[] = (int) get_post_meta( $post->ID, ENCORE_META_SERIES_ID, true );
		}
		_prime_post_caches( array_unique( array_filter( $series_ids ) ), false, false );

		$this->items = $query->posts;
		$this->set_pagination_args(
			array(
				'total_items' => $query->found_posts,
				'per_page'    => self::PER_PAGE,
				'total_pages' => $query->max_num_pages,
			)
		);
	}

	/**
	 * Bulk actions for the current view. Delete Permanently is offered
	 * only in the Trash view, matching WordPress's own list tables.
	 *
	 * @return array<string,string>
	 */
	public function get_bulk_actions() {
		if ( 'trash' === $this->current_view() ) {
			return array(
				'restore' => __( 'Restore', 'encore-events' ),
				'delete'  => __( 'Delete Permanently', 'encore-events' ),
			);
		}
		return array(
			'cancel' => __( 'Cancel', 'encore-events' ),
			'detach' => __( 'Detach from series', 'encore-events' ),
			'trash'  => __( 'Move to Trash', 'encore-events' ),
		);
	}

	/**
	 * Perform one action on one clone after checking the current user's
	 * capability for that specific post. Callers verify the nonce.
	 *
	 * A row already in the target state (already trashed, already
	 * canceled, already detached) reports 'already' rather than 'invalid':
	 * a stale list page or a resent action URL (the browser's back button)
	 * is not a permission failure, and the result notice (item 9) reports
	 * it separately instead of as "not permitted" (item 8).
	 *
	 * @param string $action  One of trash, restore, delete, cancel, detach.
	 * @param int    $post_id Clone post ID.
	 * @return string One of 'done', 'already', 'denied', 'invalid'.
	 */
	public static function apply_row_action( $action, $post_id ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || 'tribe_events' !== get_post_type( $post_id ) || ! Encore_Series::is_clone( $post_id ) ) {
			return 'invalid';
		}

		switch ( $action ) {
			case 'trash':
				if ( 'trash' === get_post_status( $post_id ) ) {
					return 'already';
				}
				if ( ! current_user_can( 'delete_post', $post_id ) ) {
					return 'denied';
				}
				return wp_trash_post( $post_id ) ? 'done' : 'invalid';

			case 'restore':
				if ( 'trash' !== get_post_status( $post_id ) ) {
					return 'already';
				}
				if ( ! current_user_can( 'delete_post', $post_id ) ) {
					return 'denied';
				}
				// Restore to the status the clone had before it was trashed,
				// instead of core's default of Draft (Decision 38).
				add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
				$restored = (bool) wp_untrash_post( $post_id );
				remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );
				return $restored ? 'done' : 'invalid';

			case 'delete':
				// Permanent delete only from the Trash, as in WordPress's own lists.
				if ( 'trash' !== get_post_status( $post_id ) ) {
					return 'invalid';
				}
				if ( ! current_user_can( 'delete_post', $post_id ) ) {
					return 'denied';
				}
				return wp_delete_post( $post_id, true ) ? 'done' : 'invalid';

			case 'cancel':
				// TEC's "canceled" event status is postmeta and not a post_status
				// (Tribe\Events\Event_Status\Event_Meta::$key_status), so the
				// event's URL and calendar entry stay where they were. Canceling
				// is an edit, so it takes the capability to edit this event.
				if ( 'canceled' === get_post_meta( $post_id, '_tribe_events_status', true ) ) {
					return 'already';
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return 'denied';
				}
				update_post_meta( $post_id, '_tribe_events_status', 'canceled' );
				return 'canceled' === get_post_meta( $post_id, '_tribe_events_status', true ) ? 'done' : 'invalid';

			case 'detach':
				// Explicit detach (item 7): an attached recurring event only;
				// an already-detached one is a no-op, not an error.
				if ( Encore_Series::is_detached( $post_id ) ) {
					return 'already';
				}
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return 'denied';
				}
				Encore_Cloner::mark_detached( $post_id );
				return Encore_Series::is_detached( $post_id ) ? 'done' : 'invalid';

			default:
				return 'invalid';
		}
	}

	/**
	 * Row checkbox with a screen-reader label naming the event.
	 *
	 * @param WP_Post $item Row post.
	 */
	public function column_cb( $item ) {
		printf(
			'<label class="screen-reader-text" for="encore-cb-%1$d">%2$s</label><input type="checkbox" id="encore-cb-%1$d" name="recurring_event[]" value="%1$d">',
			(int) $item->ID,
			esc_html(
				sprintf(
					/* translators: 1: event title, 2: occurrence date. */
					__( 'Select %1$s, %2$s', 'encore-events' ),
					get_the_title( $item ),
					get_post_meta( $item->ID, ENCORE_META_OCCURRENCE_DATE, true )
				)
			)
		);
	}

	/**
	 * Title column with row actions.
	 *
	 * @param WP_Post $item Row post.
	 */
	public function column_title( $item ) {
		$title     = get_the_title( $item );
		$date      = get_post_meta( $item->ID, ENCORE_META_OCCURRENCE_DATE, true );
		$edit_link = get_edit_post_link( $item->ID );
		$actions   = array();

		if ( $edit_link ) {
			/* translators: 1: event title, 2: occurrence date. */
			$actions['edit'] = $this->action_link( $edit_link, __( 'Edit', 'encore-events' ), __( 'Edit %1$s, %2$s', 'encore-events' ), $title, $date );
		}

		if ( 'trash' === $item->post_status ) {
			/* translators: 1: event title, 2: occurrence date. */
			$actions['restore'] = $this->action_link( $this->row_action_url( 'restore', $item->ID ), __( 'Restore', 'encore-events' ), __( 'Restore %1$s, %2$s', 'encore-events' ), $title, $date );
			if ( current_user_can( 'delete_post', $item->ID ) ) {
				/* translators: 1: event title, 2: occurrence date. */
				$actions['delete'] = $this->action_link( $this->row_action_url( 'delete', $item->ID ), __( 'Delete Permanently', 'encore-events' ), __( 'Delete %1$s, %2$s permanently', 'encore-events' ), $title, $date, 'submitdelete' );
			}
		} else {
			/* translators: 1: event title, 2: occurrence date. */
			$actions['view'] = $this->action_link( get_permalink( $item->ID ), __( 'View', 'encore-events' ), __( 'View %1$s, %2$s', 'encore-events' ), $title, $date );
			if ( 'canceled' !== get_post_meta( $item->ID, '_tribe_events_status', true ) && current_user_can( 'edit_post', $item->ID ) ) {
				/* translators: 1: event title, 2: occurrence date. */
				$actions['cancel'] = $this->action_link( $this->row_action_url( 'cancel', $item->ID ), __( 'Cancel', 'encore-events' ), __( 'Cancel %1$s, %2$s', 'encore-events' ), $title, $date );
			}
			if ( ! Encore_Series::is_detached( $item->ID ) && current_user_can( 'edit_post', $item->ID ) ) {
				/* translators: 1: event title, 2: occurrence date. */
				$actions['detach'] = $this->action_link( $this->row_action_url( 'detach', $item->ID ), __( 'Detach from series', 'encore-events' ), __( 'Detach %1$s, %2$s from its series', 'encore-events' ), $title, $date );
			}
			if ( current_user_can( 'delete_post', $item->ID ) ) {
				/* translators: 1: event title, 2: occurrence date. */
				$actions['trash'] = $this->action_link( $this->row_action_url( 'trash', $item->ID ), __( 'Move to Trash', 'encore-events' ), __( 'Move %1$s, %2$s to the Trash', 'encore-events' ), $title, $date, 'submitdelete' );
			}
		}

		if ( $edit_link ) {
			printf( '<strong><a class="row-title" href="%s">%s</a></strong>', esc_url( $edit_link ), esc_html( $title ) );
		} else {
			printf( '<strong>%s</strong>', esc_html( $title ) );
		}
		echo $this->row_actions( $actions ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every entry was escaped in action_link(); row_actions() only wraps them.
	}

	/**
	 * One escaped row-action link whose accessible name includes the event
	 * title and date, so a screen reader never hears ten identical "Cancel"
	 * links in a row.
	 *
	 * @param string $url         Link target.
	 * @param string $label       Visible label.
	 * @param string $aria_format Accessible name, with %1$s title and %2$s date.
	 * @param string $title       Event title.
	 * @param string $date        Occurrence date.
	 * @param string $css_class   Optional class.
	 * @return string
	 */
	private function action_link( $url, $label, $aria_format, $title, $date, $css_class = '' ) {
		return sprintf(
			'<a href="%s"%s aria-label="%s">%s</a>',
			esc_url( $url ),
			$css_class ? ' class="' . esc_attr( $css_class ) . '"' : '',
			esc_attr( sprintf( $aria_format, $title, $date ) ),
			esc_html( $label )
		);
	}

	/**
	 * A nonce-protected single-row action URL.
	 *
	 * @param string $action  Action key.
	 * @param int    $post_id Clone post ID.
	 * @return string
	 */
	private function row_action_url( $action, $post_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'page'          => Encore_Admin_List::PAGE_SLUG,
					'encore_action' => $action,
					'post'          => (int) $post_id,
				),
				admin_url( 'admin.php' )
			),
			'encore_row_action_' . $action . '_' . (int) $post_id
		);
	}

	/**
	 * Occurrence date column.
	 *
	 * @param WP_Post $item Row post.
	 */
	public function column_date( $item ) {
		echo esc_html( get_post_meta( $item->ID, ENCORE_META_OCCURRENCE_DATE, true ) );
	}

	/**
	 * Series (original) column.
	 *
	 * @param WP_Post $item Row post.
	 */
	public function column_series( $item ) {
		$series_id = (int) get_post_meta( $item->ID, ENCORE_META_SERIES_ID, true );
		if ( ! $series_id || ! get_post( $series_id ) ) {
			esc_html_e( '(deleted)', 'encore-events' );
			return;
		}
		printf(
			'<a href="%s">%s</a>',
			esc_url( Encore_Admin_List::url_for_series( $series_id ) ),
			esc_html( get_the_title( $series_id ) )
		);
	}

	/**
	 * Status column, using the registered status label.
	 *
	 * @param WP_Post $item Row post.
	 */
	public function column_status( $item ) {
		$status_object = get_post_status_object( $item->post_status );
		$label         = $status_object ? $status_object->label : $item->post_status;
		if ( 'canceled' === get_post_meta( $item->ID, '_tribe_events_status', true ) ) {
			$label = sprintf(
				/* translators: %s: the underlying post status (Published, Draft, and so on). */
				__( '%s (Canceled)', 'encore-events' ),
				$label
			);
		}
		echo esc_html( $label );
	}

	/**
	 * Detached column.
	 *
	 * @param WP_Post $item Row post.
	 */
	public function column_detached( $item ) {
		echo Encore_Series::is_detached( $item->ID ) ? esc_html__( 'Yes', 'encore-events' ) : esc_html__( 'No', 'encore-events' );
	}

	/**
	 * Message shown when the table is empty.
	 */
	public function no_items() {
		esc_html_e( 'No recurring events found.', 'encore-events' );
	}
}
