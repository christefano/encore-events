<?php
/**
 * Admin menu registration and the "Encore Recurring Events" list page.
 *
 * Menu placement (Decision 51, supersedes Decision 16/27): when Ryō Chess
 * is active, Encore's three pages become submenus of its top-level menu;
 * otherwise Encore gets its own top-level menu, right after Events. Either
 * way the pages and every action use Encore's own capability checks and
 * never a menu parent's capability.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu registration, the list page, and its row and bulk action handler.
 */
class Encore_Admin_List {

	const PAGE_SLUG = 'ryochess-recurring-events';

	/**
	 * Series bookkeeping for the current core Events list page (item 7b),
	 * computed once per request. Null until first needed.
	 *
	 * @var array{originals:array<int,int>, counts:array<int,int>}|null
	 */
	private $series_list_cache = null;

	/**
	 * Wire the admin hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 20 );
		add_action( 'admin_head', array( $this, 'hide_nested_submenu_rows' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );

		// Series visibility on the core Events list (item 7).
		add_filter( 'display_post_states', array( $this, 'add_post_states' ), 10, 2 );
		add_filter( 'manage_tribe_events_posts_columns', array( $this, 'add_series_column' ) );
		add_action( 'manage_tribe_events_posts_custom_column', array( $this, 'render_series_column' ), 10, 2 );
	}

	/**
	 * Whether Ryō Chess is active, detected by its defining class or
	 * constant (its menu slug is not knowable this early).
	 *
	 * @return bool
	 */
	public static function ryochess_active() {
		return class_exists( 'Ryochess_Admin' ) || defined( 'RYOCHESS_CAPABILITY' );
	}

	/**
	 * The parent menu slug for Encore's pages: Ryō Chess's own top-level
	 * menu when it is active, otherwise Encore's own top-level menu
	 * (self::PAGE_SLUG, registered by register_menu() below), since
	 * WordPress admin menus nest only one level (item 3, supersedes
	 * Decision 16/27).
	 *
	 * @return string
	 */
	public static function parent_slug() {
		return self::ryochess_active() ? 'ryochess' : self::PAGE_SLUG;
	}

	/**
	 * The name of the list page and its menu row. "Recurring Events" inside
	 * Ryō Chess's menu (owner request, 2026-10-09: the Ryō menu already says
	 * what it is, and Tools and Settings are tabs on this page), otherwise
	 * Encore's own "Encore Recurring Events".
	 *
	 * @return string
	 */
	public static function list_label() {
		return self::ryochess_active()
			? __( 'Recurring Events', 'encore-events' )
			: __( 'Encore Recurring Events', 'encore-events' );
	}

	/**
	 * Inside Ryō Chess's menu, Tools and Settings are tabs on the Recurring
	 * Events page (Encore_Admin_Header::render_tabs()), so their menu rows are
	 * hidden with CSS. Both pages stay registered: remove_submenu_page() would
	 * make a direct load of their URLs fail the capability check, because
	 * WordPress resolves a plugin page's parent by scanning $submenu.
	 */
	public function hide_nested_submenu_rows() {
		if ( ! self::ryochess_active() ) {
			return;
		}
		echo '<style>#adminmenu .wp-submenu a[href*="page=encore-tools"],#adminmenu .wp-submenu a[href*="page=encore-settings"]{display:none}</style>';
	}

	/**
	 * The page header of the Tools and Settings pages. Inside Ryō Chess's menu
	 * they are tabs of the Recurring Events page and read "Tools" and
	 * "Settings", as "Recurring Events" drops its "Encore" there. Standalone
	 * they are separate menu pages and read "Encore Tools" and "Encore
	 * Settings".
	 *
	 * @param string $page 'tools' or 'settings'.
	 * @return string
	 */
	public static function page_heading( $page ) {
		if ( 'tools' === $page ) {
			return self::ryochess_active() ? __( 'Tools', 'encore-events' ) : __( 'Encore Tools', 'encore-events' );
		}
		return self::ryochess_active() ? __( 'Settings', 'encore-events' ) : __( 'Encore Settings', 'encore-events' );
	}

	/**
	 * Register Encore's three admin pages.
	 *
	 * When Ryō Chess is not active, Encore gets its own top-level menu
	 * ("Encore Recurring Events," positioned right after The Events
	 * Calendar's own Events menu, which registers its tribe_events CPT
	 * menu at position 6) with the list, Tools, and Settings as its
	 * submenus, labeled plainly since the top-level menu already carries
	 * the "Encore" name.
	 *
	 * When Ryō Chess is active, WordPress admin menus nest only one level,
	 * so the three pages become adjacent submenus of Ryō's own top-level
	 * menu instead. The Tools and Settings rows are hidden there and reached
	 * by tabs, with page_heading() naming each page.
	 */
	public function register_menu() {
		$ryochess = self::ryochess_active();
		$parent   = self::parent_slug();

		if ( ! $ryochess ) {
			add_menu_page(
				__( 'Encore Recurring Events', 'encore-events' ),
				__( 'Encore Recurring Events', 'encore-events' ),
				ENCORE_CAP_VIEW,
				self::PAGE_SLUG,
				array( $this, 'render_list_page' ),
				'dashicons-controls-repeat',
				'6.1' // Right after Events (Tribe__Events__Main registers tribe_events at menu_position 6); a string, since a bare float used as an array key gets truncated to 6 by PHP and would collide with Events itself.
			);
		}

		add_submenu_page(
			$parent,
			self::list_label(),
			self::list_label(),
			ENCORE_CAP_VIEW,
			self::PAGE_SLUG,
			array( $this, 'render_list_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Tools', 'encore-events' ),
			__( 'Tools', 'encore-events' ),
			ENCORE_CAP_SETTINGS,
			'encore-tools',
			array( Encore_Tools::instance(), 'render_page' )
		);

		add_submenu_page(
			$parent,
			__( 'Settings', 'encore-events' ),
			__( 'Settings', 'encore-events' ),
			ENCORE_CAP_SETTINGS,
			'encore-settings',
			array( Encore_Settings::instance(), 'render_page' )
		);
	}

	/**
	 * Post states shown next to a tribe_events title on the core Events
	 * list (item 7a).
	 *
	 * @param string[] $states Existing post states.
	 * @param WP_Post  $post   Row post.
	 * @return string[]
	 */
	public function add_post_states( $states, $post ) {
		if ( ! $post || 'tribe_events' !== $post->post_type ) {
			return $states;
		}
		if ( Encore_Series::is_original( $post->ID ) ) {
			$states['encore'] = __( 'Recurring: original', 'encore-events' );
		} elseif ( Encore_Series::is_clone( $post->ID ) ) {
			$states['encore'] = Encore_Series::is_detached( $post->ID )
				? __( 'Recurring: detached', 'encore-events' )
				: __( 'Recurring', 'encore-events' );
		}
		return $states;
	}

	/**
	 * Add the "Series" column to the core Events list (item 7b).
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public function add_series_column( $columns ) {
		$columns['encore_series'] = __( 'Series', 'encore-events' );
		return $columns;
	}

	/**
	 * Render the "Series" column: a clone links to its original, an
	 * original with at least one recurring event links to the filtered
	 * Encore list, and anything else is empty.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Row post ID.
	 */
	public function render_series_column( $column, $post_id ) {
		if ( 'encore_series' !== $column ) {
			return;
		}

		$data = $this->series_list_data();

		if ( isset( $data['originals'][ $post_id ] ) ) {
			$series_id = $data['originals'][ $post_id ];
			$original  = get_post( $series_id );
			if ( $original ) {
				printf( '<a href="%s">%s</a>', esc_url( (string) get_edit_post_link( $series_id ) ), esc_html( get_the_title( $series_id ) ) );
			} else {
				esc_html_e( '(deleted)', 'encore-events' );
			}
			return;
		}

		if ( ! Encore_Series::is_original( $post_id ) ) {
			return;
		}

		$count = $data['counts'][ $post_id ] ?? 0;
		if ( $count > 0 ) {
			printf(
				'<a href="%s">%s</a>',
				esc_url( self::url_for_series( $post_id ) ),
				esc_html(
					sprintf(
						/* translators: %d: number of recurring events. */
						_n( '%d recurring event', '%d recurring events', $count, 'encore-events' ),
						$count
					)
				)
			);
		}
	}

	/**
	 * Series data for the core Events list's current page, computed once
	 * per request from the posts the list's own WP_Query already loaded
	 * (no N+1): every clone's original is primed with _prime_post_caches(),
	 * and every original's clone count is fetched in one grouped query.
	 *
	 * @return array{originals:array<int,int>, counts:array<int,int>}
	 */
	private function series_list_data() {
		if ( null !== $this->series_list_cache ) {
			return $this->series_list_cache;
		}

		global $wp_query;
		$post_ids  = wp_list_pluck( (array) ( $wp_query->posts ?? array() ), 'ID' );
		$originals = array();
		foreach ( $post_ids as $post_id ) {
			$series_id = Encore_Series::get_series_id_for_clone( $post_id );
			if ( $series_id ) {
				$originals[ $post_id ] = $series_id;
			}
		}
		_prime_post_caches( array_unique( array_values( $originals ) ), false, false );

		$original_ids = array();
		foreach ( $post_ids as $post_id ) {
			if ( Encore_Series::is_original( $post_id ) ) {
				$original_ids[] = $post_id;
			}
		}

		$this->series_list_cache = array(
			'originals' => $originals,
			'counts'    => Encore_Series::clone_counts_for_series_ids( $original_ids ),
		);
		return $this->series_list_cache;
	}

	/**
	 * Load Encore's admin stylesheet on its own pages.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue( $hook ) {
		unset( $hook );
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- decides only which stylesheet to load.
		if ( in_array( $page, array( self::PAGE_SLUG, 'encore-settings', 'encore-tools' ), true ) ) {
			wp_enqueue_style( 'encore-admin', ENCORE_URL . 'assets/css/admin.css', array(), ENCORE_VERSION );
		}
	}

	/**
	 * The Encore Recurring Events list URL, optionally filtered to one series.
	 *
	 * @param int $series_id Original post ID, or 0 for every series.
	 * @return string
	 */
	public static function url_for_series( $series_id ) {
		$args = array( 'page' => self::PAGE_SLUG );
		if ( $series_id ) {
			$args['series'] = (int) $series_id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Perform a row action (a nonce-protected link) or a bulk action (the
	 * list form) on admin_init, before any output, then redirect back to
	 * the list so a reload never repeats the action. The nonce is checked
	 * first and each post's own capability is checked in
	 * Encore_List_Table::apply_row_action().
	 */
	public function handle_actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing only; each branch verifies its nonce before acting.
		if ( empty( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] ) {
			return;
		}

		$allowed = array( 'trash', 'restore', 'delete', 'cancel', 'detach' );
		$ids     = array();
		$action  = '';

		if ( ! empty( $_GET['encore_action'] ) && ! empty( $_GET['post'] ) ) {
			$action  = sanitize_key( wp_unslash( $_GET['encore_action'] ) );
			$post_id = absint( $_GET['post'] );
			check_admin_referer( 'encore_row_action_' . $action . '_' . $post_id );
			$ids = array( $post_id );
		} elseif ( ! empty( $_GET['recurring_event'] ) ) {
			$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '-1';
			if ( '-1' === $action && isset( $_GET['action2'] ) ) {
				$action = sanitize_key( wp_unslash( $_GET['action2'] ) );
			}
			if ( ! in_array( $action, $allowed, true ) ) {
				return;
			}
			check_admin_referer( 'bulk-recurring_events' );
			$ids = array_filter( array_map( 'absint', (array) wp_unslash( $_GET['recurring_event'] ) ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $action || ! $ids || ! in_array( $action, $allowed, true ) ) {
			return;
		}

		if ( ! current_user_can( ENCORE_CAP_VIEW ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		// Tally by reason, not just success/failure (item 8): a row already
		// in the target state (a stale list page, or the browser's back
		// button resending a row action's GET URL with a still-valid
		// nonce) is reported separately from a real permission failure.
		$tally = array(
			'done'    => 0,
			'already' => 0,
			'denied'  => 0,
			'invalid' => 0,
		);
		foreach ( $ids as $id ) {
			$result = Encore_List_Table::apply_row_action( $action, $id );
			++$tally[ isset( $tally[ $result ] ) ? $result : 'invalid' ];
		}

		$redirect = remove_query_arg( array( 'encore_action', 'post', '_wpnonce', '_wp_http_referer', 'action', 'action2', 'recurring_event', 'encore_result_action', 'encore_done', 'encore_already', 'encore_failed' ) );
		$redirect = add_query_arg(
			array(
				'encore_result_action' => $action,
				'encore_done'          => $tally['done'],
				'encore_already'       => $tally['already'],
				'encore_failed'        => $tally['denied'] + $tally['invalid'],
			),
			$redirect
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Render the Encore Recurring Events list page.
	 */
	public function render_list_page() {
		if ( ! current_user_can( ENCORE_CAP_VIEW ) ) {
			wp_die( esc_html__( 'Permission denied.', 'encore-events' ), '', array( 'response' => 403 ) );
		}

		$table = new Encore_List_Table();
		$table->prepare_items();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( self::list_label() ); ?></h1>
			<?php Encore_Admin_Header::render_tabs( self::PAGE_SLUG ); ?>
			<?php Encore_Admin_Header::render(); ?>
			<?php $this->render_result_notice(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
				<?php
				foreach ( array( 'series', 'status_view' ) as $keep ) {
					if ( ! empty( $_GET[ $keep ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters carried through the form.
						printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $keep ), esc_attr( sanitize_key( wp_unslash( $_GET[ $keep ] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters carried through the form.
					}
				}
				$table->views();
				$table->search_box( __( 'Search recurring events', 'encore-events' ), 'encore-search' );
				$table->display();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * The result of the last row or bulk action, worded per action (item
	 * 9) with a separate, non-alarming line for a row already in the
	 * target state (item 8) rather than folding it into "not permitted."
	 */
	private function render_result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only counts for a notice.
		if ( ! isset( $_GET['encore_done'] ) ) {
			return;
		}
		$action  = isset( $_GET['encore_result_action'] ) ? sanitize_key( wp_unslash( $_GET['encore_result_action'] ) ) : '';
		$done    = absint( $_GET['encore_done'] );
		$already = isset( $_GET['encore_already'] ) ? absint( $_GET['encore_already'] ) : 0;
		$failed  = isset( $_GET['encore_failed'] ) ? absint( $_GET['encore_failed'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$parts = array();
		if ( $done ) {
			$parts[] = $this->result_message_done( $action, $done );
		}
		if ( $already ) {
			$parts[] = $this->result_message_already( $action, $already );
		}
		if ( $failed ) {
			$parts[] = $this->result_message_failed( $action, $failed );
		}
		if ( ! $parts ) {
			return;
		}

		printf(
			'<div class="notice %s is-dismissible" role="status"><p>%s</p></div>',
			$failed ? 'notice-warning' : 'notice-success',
			esc_html( implode( ' ', $parts ) )
		);
	}

	/**
	 * The "done" line of the result notice, worded per action.
	 *
	 * @param string $action Action key.
	 * @param int    $count  Number of recurring events changed.
	 * @return string
	 */
	private function result_message_done( $action, $count ) {
		switch ( $action ) {
			case 'trash':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event moved to the Trash.', '%d recurring events moved to the Trash.', $count, 'encore-events' ), $count );
			case 'restore':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event restored from the Trash.', '%d recurring events restored from the Trash.', $count, 'encore-events' ), $count );
			case 'delete':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event permanently deleted.', '%d recurring events permanently deleted.', $count, 'encore-events' ), $count );
			case 'cancel':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event canceled.', '%d recurring events canceled.', $count, 'encore-events' ), $count );
			case 'detach':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event detached from its series.', '%d recurring events detached from their series.', $count, 'encore-events' ), $count );
			default:
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event updated.', '%d recurring events updated.', $count, 'encore-events' ), $count );
		}
	}

	/**
	 * The "already" line of the result notice: a row already in the
	 * target state, reported as a no-op and not a failure (item 8).
	 *
	 * @param string $action Action key.
	 * @param int    $count  Number of recurring events already in that state.
	 * @return string
	 */
	private function result_message_already( $action, $count ) {
		switch ( $action ) {
			case 'trash':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was already in the Trash.', '%d recurring events were already in the Trash.', $count, 'encore-events' ), $count );
			case 'restore':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was already out of the Trash.', '%d recurring events were already out of the Trash.', $count, 'encore-events' ), $count );
			case 'cancel':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was already canceled.', '%d recurring events were already canceled.', $count, 'encore-events' ), $count );
			case 'detach':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was already detached.', '%d recurring events were already detached.', $count, 'encore-events' ), $count );
			default:
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event needed no change.', '%d recurring events needed no change.', $count, 'encore-events' ), $count );
		}
	}

	/**
	 * The "failed" line of the result notice: not permitted, or not in a
	 * state that allows the action (a genuine failure, unlike "already").
	 *
	 * @param string $action Action key.
	 * @param int    $count  Number of recurring events not changed.
	 * @return string
	 */
	private function result_message_failed( $action, $count ) {
		switch ( $action ) {
			case 'trash':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was not moved to the Trash (not permitted, or not in a state that allows it).', '%d recurring events were not moved to the Trash (not permitted, or not in a state that allows it).', $count, 'encore-events' ), $count );
			case 'restore':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was not restored from the Trash (not permitted, or not in a state that allows it).', '%d recurring events were not restored from the Trash (not permitted, or not in a state that allows it).', $count, 'encore-events' ), $count );
			case 'delete':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was not permanently deleted (not permitted, or not in a state that allows it).', '%d recurring events were not permanently deleted (not permitted, or not in a state that allows it).', $count, 'encore-events' ), $count );
			case 'cancel':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was not canceled (not permitted, or not in a state that allows it).', '%d recurring events were not canceled (not permitted, or not in a state that allows it).', $count, 'encore-events' ), $count );
			case 'detach':
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was not detached (not permitted, or not in a state that allows it).', '%d recurring events were not detached (not permitted, or not in a state that allows it).', $count, 'encore-events' ), $count );
			default:
				/* translators: %d: number of recurring events. */
				return sprintf( _n( '%d recurring event was not changed (not permitted, or not in a state that allows it).', '%d recurring events were not changed (not permitted, or not in a state that allows it).', $count, 'encore-events' ), $count );
		}
	}
}
