<?php
/**
 * Boot class: TEC presence checks, admin notices, plugin action links,
 * and wiring every other class together. init() runs on plugins_loaded
 * (see encore_boot()), so The Events Calendar has already registered its
 * post types and classes.
 *
 * @package Encore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin bootstrap.
 */
class Encore_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Encore_Plugin|null
	 */
	private static $instance = null;

	/**
	 * The shared instance.
	 *
	 * @return Encore_Plugin
	 */
	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire every hook. Does nothing beyond the "TEC missing" notice when
	 * The Events Calendar is not active.
	 */
	public function init() {
		add_filter( 'plugin_action_links_' . ENCORE_BASENAME, array( $this, 'plugin_action_links' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );

		if ( ! self::tec_active() ) {
			return;
		}

		new Encore_Meta_Box();
		new Encore_Admin_List();
		new Encore_Cron();
		// Settings and Tools register admin_post_* handlers in their
		// constructors, so they are built on every request: admin-post.php
		// never fires admin_menu.
		Encore_Settings::instance();
		Encore_Tools::instance();

		add_filter( 'wp_insert_post_data', array( 'Encore_Cloner', 'maybe_strip_draft_suffix' ), 10, 2 );
		add_filter( 'wp_insert_post_empty_content', array( 'Encore_Cloner', 'remember_draft_slug' ), 999, 2 );
		add_filter( 'wp_unique_post_slug', array( 'Encore_Cloner', 'clean_draft_slug' ), 1, 6 );

		add_action( 'save_post_tec_tc_ticket', array( $this, 'detach_on_ticket_edit' ), 20, 2 );
		add_action( 'save_post_tribe_events', array( $this, 'detach_on_list_edit' ), 20, 1 );
	}

	/**
	 * Whether The Events Calendar (free) is active, checked through its own
	 * class so it also works on the front end.
	 *
	 * @return bool
	 */
	public static function tec_active() {
		return class_exists( 'Tribe__Events__Main' ) && function_exists( 'tribe_events' );
	}

	/**
	 * Whether Events Calendar Pro is active (its recurrence UI could be
	 * used on the same event).
	 *
	 * @return bool
	 */
	public static function tec_pro_active() {
		return class_exists( 'Tribe__Events__Pro__Main' ) || class_exists( 'Tribe\Events\Pro\Custom_Tables\V1\Provider' );
	}

	/**
	 * TEC-missing, Pro-active, and orphaned-series notices.
	 */
	public function admin_notices() {
		if ( ! self::tec_active() ) {
			if ( current_user_can( 'activate_plugins' ) ) {
				printf(
					'<div class="notice notice-error"><p>%s</p></div>',
					esc_html__( 'Encore Recurring Events requires The Events Calendar to be installed and active. Encore does nothing until then.', 'encore-events' )
				);
			}
			return;
		}

		if ( self::tec_pro_active() && current_user_can( 'activate_plugins' ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html__( 'Events Calendar Pro is active alongside Encore. Encore still works, but each has its own recurrence system: use one or the other for a given event, never both.', 'encore-events' )
			);
		}

		$this->maybe_render_orphaned_series_notice();
		$this->maybe_render_series_position_notice();
	}

	/**
	 * On a clone's edit screen, a notice when its original has been trashed
	 * or deleted (Decision 7).
	 */
	private function maybe_render_orphaned_series_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || 'tribe_events' !== $screen->post_type ) {
			return;
		}

		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, decides only whether to print a notice.
		if ( ! $post_id || ! Encore_Series::is_clone( $post_id ) ) {
			return;
		}

		$series_id = Encore_Series::get_series_id_for_clone( $post_id );
		$original  = get_post( $series_id );

		if ( $original && 'trash' !== $original->post_status ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'The original event for this recurring series has been trashed or deleted. This event and the rest of the series are unaffected.', 'encore-events' ),
			esc_url( Encore_Admin_List::url_for_series( $series_id ) ),
			esc_html__( 'View the series', 'encore-events' )
		);
	}

	/**
	 * On an event's edit screen, a notice naming its place in a recurring
	 * series (item 7c): an original with recurring events, an attached
	 * recurring event, or a detached one. Skipped when the original is
	 * trashed or deleted, since maybe_render_orphaned_series_notice()
	 * already covers that case.
	 */
	private function maybe_render_series_position_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || 'tribe_events' !== $screen->post_type ) {
			return;
		}

		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, decides only whether to print a notice.
		if ( ! $post_id ) {
			return;
		}

		if ( Encore_Series::is_original( $post_id ) ) {
			$count = Encore_Series::clone_count_for_series( $post_id );
			if ( $count < 1 ) {
				printf(
					'<div class="notice notice-info"><p>%s</p></div>',
					esc_html__( 'This is the original event of a recurring series. It has no recurring events yet.', 'encore-events' )
				);
				return;
			}
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'This is the original event of a recurring series.', 'encore-events' ),
				esc_url( Encore_Admin_List::url_for_series( $post_id ) ),
				esc_html(
					sprintf(
						/* translators: %d: number of recurring events. */
						_n( 'View its %d recurring event', 'View its %d recurring events', $count, 'encore-events' ),
						$count
					)
				)
			);
			return;
		}

		if ( ! Encore_Series::is_clone( $post_id ) ) {
			return;
		}

		$series_id = Encore_Series::get_series_id_for_clone( $post_id );
		$original  = get_post( $series_id );
		if ( ! $original || 'trash' === $original->post_status ) {
			return; // Covered by maybe_render_orphaned_series_notice() instead.
		}

		$original_link = '<a href="' . esc_url( (string) get_edit_post_link( $series_id ) ) . '">' . esc_html( get_the_title( $series_id ) ) . '</a>';

		if ( Encore_Series::is_detached( $post_id ) ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				wp_kses_post(
					sprintf(
						/* translators: %s: the original event, linked. */
						__( 'This recurring event is detached from the series started by %s, so updates from the original skip it.', 'encore-events' ),
						$original_link
					)
				)
			);
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			wp_kses_post(
				sprintf(
					/* translators: %s: the original event, linked. */
					__( 'This is a recurring event in the series started by %s. Saving changes here detaches it from the series, so updates from the original skip it.', 'encore-events' ),
					$original_link
				)
			)
		);
	}

	/**
	 * Detach a clone when one of its tickets is edited (Decision 25).
	 * Encore's own ticket copies never count as an edit.
	 *
	 * @param int     $ticket_id Ticket post ID.
	 * @param WP_Post $ticket    Ticket post.
	 */
	public function detach_on_ticket_edit( $ticket_id, $ticket ) {
		unset( $ticket );
		if ( Encore_Cloner::is_writing() || wp_is_post_revision( $ticket_id ) || wp_is_post_autosave( $ticket_id ) ) {
			return;
		}
		$event_id = (int) get_post_meta( $ticket_id, '_tec_tickets_commerce_event', true );
		if ( $event_id && Encore_Series::is_clone( $event_id ) ) {
			Encore_Cloner::mark_detached( $event_id );
		}
	}

	/**
	 * Detach a clone edited through Quick Edit or Bulk Edit on the Events
	 * list. Those paths skip the meta box (and its nonce), so
	 * Encore_Meta_Box::save() never sees them. Core has already verified
	 * their nonces (inline-save and bulk-posts) before saving.
	 *
	 * @param int $post_id Post ID.
	 */
	public function detach_on_list_edit( $post_id ) {
		if ( Encore_Cloner::is_writing() || ! Encore_Series::is_clone( $post_id ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- core verified these requests' nonces before this save ran; only their shape is read here.
		$quick_edit = wp_doing_ajax() && isset( $_POST['action'] ) && 'inline-save' === $_POST['action'];
		$bulk_edit  = isset( $_REQUEST['bulk_edit'] );
		// phpcs:enable WordPress.Security.NonceVerification
		if ( $quick_edit || $bulk_edit ) {
			Encore_Cloner::mark_detached( $post_id );
		}
	}

	/**
	 * Settings and Donate links on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function plugin_action_links( $links ) {
		$settings = '<a href="' . esc_url( admin_url( 'admin.php?page=encore-settings' ) ) . '">' . esc_html__( 'Settings', 'encore-events' ) . '</a>';
		$donate   = '<a href="https://macchess.org/donate" target="_blank" rel="noopener">' . esc_html__( 'Donate', 'encore-events' ) . '</a>';
		array_unshift( $links, $settings );
		$links[] = $donate;
		return $links;
	}
}
